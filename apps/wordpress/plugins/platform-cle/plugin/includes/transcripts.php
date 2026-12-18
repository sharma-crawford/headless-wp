<?php
/**
 * Transcripts: the text of a video, kept with the module that shows it.
 *
 * A video is hosted elsewhere (YouTube, Vimeo, Google Drive; see embeds.php),
 * so its captions are that host's to carry and this platform cannot add them.
 * What it can do is keep a written transcript beside the video, which is the
 * text alternative an attorney who cannot watch it needs, and the thing a bar
 * asks for when it asks about accessibility.
 *
 * Plain text, one meta value per module. It is not registered on the REST
 * meta (wp/v2), so it travels only in the routes that have already checked
 * who may see the module: the participant module route and the builder's.
 *
 * @package Platform_CLE
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Module meta: the transcript text. */
const PCLE_TRANSCRIPT_META = '_pcle_transcript';

/** The longest transcript kept, in characters. A two-hour talk runs well under it. */
const PCLE_TRANSCRIPT_MAX = 100000;

/**
 * A module's transcript.
 *
 * @param int $module_id Module ID.
 * @return string Empty when there is none.
 */
function pcle_get_transcript( $module_id ) {
	return (string) get_post_meta( (int) $module_id, PCLE_TRANSCRIPT_META, true );
}

/**
 * Cleans transcript text from a request: no markup, paragraphs kept.
 *
 * sanitize_textarea_field() would do the first half, but it also collapses
 * the blank lines between paragraphs, which is what makes a transcript
 * readable.
 *
 * @param mixed $text Raw text.
 * @return string
 */
function pcle_sanitize_transcript( $text ) {
	$text = wp_strip_all_tags( (string) $text );
	$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
	$text = preg_replace( "/[ \t]+\n/", "\n", $text );
	$text = preg_replace( "/\n{3,}/", "\n\n", $text );

	return mb_substr( trim( $text ), 0, PCLE_TRANSCRIPT_MAX );
}

/**
 * Saves or clears a module's transcript.
 *
 * @param int    $module_id Module ID.
 * @param string $text      Transcript; empty removes it.
 * @return true|WP_Error
 */
function pcle_set_transcript( $module_id, $text ) {
	if ( 'pcle_module' !== get_post_type( $module_id ) ) {
		return new WP_Error(
			'pcle_transcript_unsupported',
			__( 'Only a module can have a transcript.', 'platform-cle' ),
			array( 'status' => 400 )
		);
	}

	$clean = pcle_sanitize_transcript( $text );

	if ( '' === $clean ) {
		delete_post_meta( $module_id, PCLE_TRANSCRIPT_META );
	} else {
		update_post_meta( $module_id, PCLE_TRANSCRIPT_META, $clean );
	}

	return true;
}

/**
 * Whether a module's body carries a video.
 *
 * An authored "@ url" becomes a native embed block (authoring-content.php); a
 * video block or a bare video tag counts too. Judged from what is stored, so a
 * module is not flagged for a link that merely sits in a paragraph.
 *
 * @param WP_Post|int $module Module.
 * @return bool
 */
function pcle_module_has_video( $module ) {
	$module = get_post( $module );

	if ( ! $module ) {
		return false;
	}

	return false !== strpos( $module->post_content, '<!-- wp:embed' )
		|| false !== strpos( $module->post_content, '<!-- wp:video' )
		|| false !== strpos( $module->post_content, '<video' );
}
