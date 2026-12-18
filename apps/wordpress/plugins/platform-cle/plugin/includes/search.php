<?php
/**
 * Search inside the content a person can open.
 *
 * Programmes, units and modules, matched on title, body and excerpt, and on a
 * module's transcript. Every hit is checked against the same single gate
 * everything else uses (pcle_can_access_post), and against holds and webinar
 * structure, so a search cannot show a snippet of something its reader could
 * not open. A held unit or module (release.php) is not searched at all: its
 * text is not for anyone yet.
 *
 * Deliberately a plain match, not a ranking engine: whole-phrase, case
 * insensitive, titles first. Fine at this size, and honest about what it is.
 *
 * @package Platform_CLE
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Shortest and longest search accepted. */
const PCLE_SEARCH_MIN = 2;
const PCLE_SEARCH_MAX = 80;

/** Most results returned. */
const PCLE_SEARCH_LIMIT = 40;

/**
 * Registers GET /search.
 */
function pcle_register_search_route() {
	register_rest_route(
		'platform-cle/v1',
		'/search',
		array(
			'methods'             => 'GET',
			'permission_callback' => fn() => is_user_logged_in(),
			'callback'            => 'pcle_rest_search',
			'args'                => array(
				'q' => array(
					'required' => true,
					'type'     => 'string',
				),
			),
		)
	);
}
add_action( 'rest_api_init', 'pcle_register_search_route' );

/**
 * A short piece of text around the first match.
 *
 * @param string $text  Plain text.
 * @param string $query The search.
 * @return string
 */
function pcle_search_snippet( $text, $query ) {
	$text = trim( preg_replace( '/\s+/', ' ', $text ) );
	$pos  = mb_stripos( $text, $query );

	if ( false === $pos ) {
		return mb_strlen( $text ) > 160 ? mb_substr( $text, 0, 160 ) . '…' : $text;
	}

	$start   = max( 0, $pos - 70 );
	$snippet = mb_substr( $text, $start, mb_strlen( $query ) + 140 );

	return ( $start > 0 ? '…' : '' ) . $snippet . ( $start + mb_strlen( $snippet ) < mb_strlen( $text ) ? '…' : '' );
}

/**
 * Finds what matches, for one reader.
 *
 * @param string $query   The search, already trimmed.
 * @param int    $user_id Who is searching.
 * @return array[] Results: id, type, title, snippet, in (title|text|transcript), program, unit.
 */
function pcle_search( $query, $user_id ) {
	global $wpdb;

	$types = array( 'pcle_program', 'pcle_unit', 'pcle_module' );
	$ids   = get_posts(
		array(
			'post_type'        => $types,
			'post_status'      => 'publish',
			's'                => $query,
			'posts_per_page'   => 200,
			'fields'           => 'ids',
			'suppress_filters' => false,
			'orderby'          => 'relevance',
		)
	);

	// A transcript is module meta, which WordPress search does not read.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$by_transcript = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT m.post_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = %s AND m.meta_value LIKE %s AND p.post_status = 'publish' AND p.post_type = 'pcle_module' LIMIT 200",
			PCLE_TRANSCRIPT_META,
			'%' . $wpdb->esc_like( $query ) . '%'
		)
	);

	$results = array();

	foreach ( array_unique( array_merge( array_map( 'intval', $ids ), array_map( 'intval', $by_transcript ) ) ) as $id ) {
		$post = get_post( $id );

		if ( ! $post || ! pcle_can_access_post( $id, $user_id ) || pcle_has_held_ancestor( $id ) ) {
			continue;
		}

		$program_id = pcle_get_program_for_post( $id );

		// A webinar's unit is plumbing; its module is the page people want.
		if ( 'pcle_unit' === $post->post_type && $program_id && pcle_is_webinar( $program_id ) ) {
			continue;
		}

		$title = html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' );
		$body  = wp_strip_all_tags( strip_shortcodes( $post->post_content . ' ' . $post->post_excerpt ) );
		$tr    = 'pcle_module' === $post->post_type ? pcle_get_transcript( $id ) : '';
		$in    = false !== mb_stripos( $title, $query ) ? 'title' : ( false !== mb_stripos( $body, $query ) ? 'text' : 'transcript' );
		$text  = 'transcript' === $in ? $tr : $body;

		$unit_id = 'pcle_module' === $post->post_type ? pcle_get_parent_id( $id ) : 0;

		$results[] = array(
			'id'      => $id,
			'type'    => str_replace( 'pcle_', '', $post->post_type ),
			'title'   => $title,
			'snippet' => 'title' === $in ? pcle_search_snippet( $body, $query ) : pcle_search_snippet( $text, $query ),
			'in'      => $in,
			'program' => ( $program_id && $program_id !== $id ) ? pcle_rest_shape_ref( get_post( $program_id ) ) : null,
			'unit'    => ( $unit_id && ! ( $program_id && pcle_is_webinar( $program_id ) ) ) ? pcle_rest_shape_ref( get_post( $unit_id ) ) : null,
		);
	}

	// Titles first, then text, then transcripts; a stable order within each.
	$rank = array( 'title' => 0, 'text' => 1, 'transcript' => 2 );
	usort( $results, fn( $a, $b ) => $rank[ $a['in'] ] <=> $rank[ $b['in'] ] );

	return array_slice( $results, 0, PCLE_SEARCH_LIMIT );
}

/**
 * GET /search?q=
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function pcle_rest_search( $request ) {
	$query = trim( wp_strip_all_tags( (string) $request['q'] ) );

	if ( mb_strlen( $query ) < PCLE_SEARCH_MIN ) {
		return new WP_Error(
			'pcle_search_short',
			/* translators: %d: fewest characters. */
			sprintf( __( 'Search for at least %d characters.', 'platform-cle' ), PCLE_SEARCH_MIN ),
			array( 'status' => 400 )
		);
	}

	$query = mb_substr( $query, 0, PCLE_SEARCH_MAX );

	return rest_ensure_response(
		array(
			'query'   => $query,
			'results' => pcle_search( $query, get_current_user_id() ),
			'limit'   => PCLE_SEARCH_LIMIT,
		)
	);
}
