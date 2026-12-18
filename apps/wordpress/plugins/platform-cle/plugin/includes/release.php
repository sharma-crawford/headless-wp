<?php
/**
 * Scheduled release: a unit or module that opens on a date.
 *
 * WordPress already has the mechanism: a post that is published with a date in
 * the future is stored as status "future" and flipped to "publish" when the
 * date arrives. This file adds what the platform needs around it:
 *
 *   - one way to set or clear the date from the builder (release_at);
 *   - the "Coming soon" shape participants get for a held item: its title and
 *     date, never its body, files or links;
 *   - a sweep that publishes what is due, so a release does not depend on
 *     WP-Cron running on time. WP-Cron fires only when someone visits, and a
 *     host with caching or a real-cron setup can leave it late.
 *
 * Only units and modules can be held. A programme is hidden until published
 * (the catalogue lists published ones only), and a webinar already has a live
 * session date of its own.
 *
 * @package Platform_CLE
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The post types that can be scheduled.
 *
 * @return string[]
 */
function pcle_release_types() {
	return array( 'pcle_unit', 'pcle_module' );
}

/**
 * When a held item opens, as ISO 8601 in the site's timezone.
 *
 * Only an item that is actually held ("future") has one. A draft is not
 * waiting for a date; it is waiting for an author.
 *
 * @param int|WP_Post $post Post.
 * @return string Empty when the item is not held.
 */
function pcle_get_release_at( $post ) {
	$post = get_post( $post );

	if ( ! $post || 'future' !== $post->post_status ) {
		return '';
	}

	$when = get_post_datetime( $post, 'date' );

	return $when ? $when->format( DATE_ATOM ) : '';
}

/**
 * Turns the builder's release_at into changes for wp_update_post().
 *
 * "" clears it: a held item opens now. A date must lie ahead; an author
 * choosing one in the past almost certainly meant something else, and
 * publishing on the spot would be a surprise.
 *
 * The item has to end up published for the date to matter, so a scheduled
 * item is published with that date, which is what makes WordPress hold it.
 *
 * @param int    $id      Post ID.
 * @param string $release Local date and time (Y-m-d\TH:i or Y-m-d H:i), or "".
 * @return array|WP_Error Fields to merge into the update.
 */
function pcle_release_changes( $id, $release ) {
	if ( ! in_array( get_post_type( $id ), pcle_release_types(), true ) ) {
		return new WP_Error(
			'pcle_release_unsupported',
			__( 'Only a unit or a module can have a release date.', 'platform-cle' ),
			array( 'status' => 400 )
		);
	}

	$release = trim( $release );

	if ( '' === $release ) {
		// Only a held item has anything to clear; touching a published one would move its date.
		if ( 'future' !== get_post_status( $id ) ) {
			return array();
		}

		return array(
			'post_status'   => 'publish',
			'post_date'     => current_time( 'mysql' ),
			'post_date_gmt' => current_time( 'mysql', true ),
			'edit_date'     => true,
		);
	}

	$when = date_create_immutable_from_format( 'Y-m-d\TH:i', str_replace( ' ', 'T', $release ), wp_timezone() );

	if ( ! $when ) {
		return new WP_Error(
			'pcle_release_invalid',
			__( 'The release date could not be read. Use a date and a time.', 'platform-cle' ),
			array( 'status' => 400 )
		);
	}

	if ( $when->getTimestamp() <= time() ) {
		return new WP_Error(
			'pcle_release_past',
			__( 'The release date has to be in the future. To open it now, publish it without a date.', 'platform-cle' ),
			array( 'status' => 400 )
		);
	}

	return array(
		'post_status'   => 'publish',
		'post_date'     => $when->format( 'Y-m-d H:i:s' ),
		'post_date_gmt' => $when->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' ),
		'edit_date'     => true,
	);
}

/**
 * What a participant is told about an item that is held.
 *
 * A title and a date. Not the excerpt, the colour of its contents, a link or a
 * body: the point of holding it is that it is not yet theirs to read.
 *
 * @param WP_Post $post Held unit or module.
 * @return array
 */
function pcle_rest_shape_coming_soon( $post ) {
	$card = array(
		'id'          => (int) $post->ID,
		'title'       => get_the_title( $post ),
		'excerpt'     => '',
		'completed'   => false,
		'color'       => pcle_participant_colour( $post->ID ),
		'draft'       => false,
		'coming_soon' => true,
		'releases_at' => pcle_get_release_at( $post ),
	);

	// A unit is listed with the same fields as an open one, all of them empty.
	if ( 'pcle_unit' === $post->post_type ) {
		$card['progress'] = pcle_rest_shape_progress( array( 'completed' => 0, 'total' => 0, 'percent' => 0 ) );
		$card['modules']  = array();
		$card['events']   = array();
	}

	return $card;
}

/**
 * Publishes every held unit and module whose date has passed.
 *
 * WordPress does this by itself through WP-Cron. This is the safety net that
 * makes a release land when the next person asks for the curriculum, however
 * the host runs cron. It is cheap — one indexed query, at most once every
 * thirty seconds — and wp_publish_post() runs the same hooks WP-Cron would.
 *
 * @return int How many it published.
 */
function pcle_publish_due_releases() {
	if ( get_transient( 'pcle_release_sweep' ) ) {
		return 0;
	}

	set_transient( 'pcle_release_sweep', 1, 30 );

	$due = get_posts(
		array(
			'post_type'      => pcle_release_types(),
			'post_status'    => 'future',
			'posts_per_page' => 100,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'date_query'     => array(
				array(
					'column' => 'post_date_gmt',
					'before' => gmdate( 'Y-m-d H:i:s' ),
				),
			),
		)
	);

	foreach ( $due as $id ) {
		wp_publish_post( (int) $id );
	}

	return count( $due );
}
add_action( 'rest_api_init', 'pcle_publish_due_releases' );

/**
 * Whether an ancestor of this item is held.
 *
 * A module inside a held unit is not open to read, whatever its own status.
 *
 * @param int $post_id Post ID.
 * @return bool
 */
function pcle_has_held_ancestor( $post_id ) {
	$guard = 0;
	$id    = (int) $post_id;

	while ( $id && $guard++ < 5 ) {
		$id = pcle_get_parent_id( $id );

		if ( $id && 'future' === get_post_status( $id ) ) {
			return true;
		}
	}

	return false;
}
