<?php
/**
 * Sends the site's email through Resend, when it is set up.
 *
 * Why: WordPress's own mail goes out from the web host's servers, which the
 * domain's SPF record does not list, with no DKIM signature. Gmail and Outlook
 * treat that as spam or reject it. Resend signs with the domain's own DKIM and
 * is listed in its SPF, so sign-up, verification, password-reset and
 * reminder emails arrive. See docs/email-delivery.md.
 *
 * Every wp_mail() call goes through here, WordPress's own as well as ours.
 *
 * Off unless BOTH constants are in wp-config.php (never in the repo or the
 * database):
 *
 *   define( 'PCLE_RESEND_API_KEY', 're_...' );
 *   define( 'PCLE_MAIL_FROM', 'The Armory <no-reply@mail.example.org>' );
 *
 * Optional: PCLE_MAIL_REPLY_TO, an address replies should go to.
 *
 * With either missing, WordPress sends as it always did. Nothing breaks.
 *
 * @package Platform_CLE
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Resend's send endpoint. */
const PCLE_RESEND_ENDPOINT = 'https://api.resend.com/emails';

/**
 * The mail settings, or null when sending through Resend is not set up.
 *
 * @return array{key:string,from:string,reply_to:string}|null
 */
function pcle_mail_config() {
	$config = array(
		'key'      => defined( 'PCLE_RESEND_API_KEY' ) ? (string) PCLE_RESEND_API_KEY : '',
		'from'     => defined( 'PCLE_MAIL_FROM' ) ? (string) PCLE_MAIL_FROM : '',
		'reply_to' => defined( 'PCLE_MAIL_REPLY_TO' ) ? (string) PCLE_MAIL_REPLY_TO : '',
	);

	// Lets the smoke test supply settings without defining constants for the whole run.
	$config = apply_filters( 'pcle_mail_config', $config );

	if ( '' === trim( $config['key'] ) || '' === trim( $config['from'] ) ) {
		return null;
	}

	return $config;
}

/**
 * Removes anything that could start a new header line.
 *
 * @param string $value Header value.
 * @return string
 */
function pcle_mail_clean_header( $value ) {
	return trim( preg_replace( '/[\r\n]+/', ' ', (string) $value ) );
}

/**
 * Splits a wp_mail recipient list ("a@x.org, B <b@x.org>") into valid addresses,
 * keeping a display name when there is one.
 *
 * @param string|string[] $list Recipients.
 * @return string[]
 */
function pcle_mail_addresses( $list ) {
	$list = is_array( $list ) ? $list : explode( ',', (string) $list );
	$out  = array();

	foreach ( $list as $item ) {
		$item = pcle_mail_clean_header( $item );

		if ( preg_match( '/^(.*)<([^>]+)>$/', $item, $found ) ) {
			$address = trim( $found[2] );
			$name    = trim( $found[1], " \t\"" );
		} else {
			$address = $item;
			$name    = '';
		}

		if ( is_email( $address ) ) {
			$out[] = '' !== $name ? "{$name} <{$address}>" : $address;
		}
	}

	return $out;
}

/**
 * Reads the headers wp_mail was given.
 *
 * @param string|string[] $headers Headers.
 * @return array{html:bool,reply_to:string[],cc:string[],bcc:string[]}
 */
function pcle_mail_parse_headers( $headers ) {
	$lines  = is_array( $headers ) ? $headers : preg_split( '/\r\n|\r|\n/', (string) $headers );
	$parsed = array( 'html' => false, 'reply_to' => array(), 'cc' => array(), 'bcc' => array() );

	foreach ( $lines as $line ) {
		if ( false === strpos( (string) $line, ':' ) ) {
			continue;
		}

		list( $name, $value ) = array_map( 'trim', explode( ':', (string) $line, 2 ) );

		switch ( strtolower( $name ) ) {
			case 'content-type':
				$parsed['html'] = false !== stripos( $value, 'text/html' );
				break;
			case 'reply-to':
				$parsed['reply_to'] = array_merge( $parsed['reply_to'], pcle_mail_addresses( $value ) );
				break;
			case 'cc':
				$parsed['cc'] = array_merge( $parsed['cc'], pcle_mail_addresses( $value ) );
				break;
			case 'bcc':
				$parsed['bcc'] = array_merge( $parsed['bcc'], pcle_mail_addresses( $value ) );
				break;
			// From is ignored on purpose: only PCLE_MAIL_FROM is a verified sender.
		}
	}

	return $parsed;
}

/**
 * Sends through Resend instead of the host's mailer.
 *
 * Hooked to pre_wp_mail: returning null lets WordPress send as usual, true or
 * false means "handled".
 *
 * @param null|bool $short_circuit Earlier filter's answer.
 * @param array     $atts          wp_mail arguments.
 * @return null|bool
 */
function pcle_mail_send_with_resend( $short_circuit, $atts ) {
	if ( null !== $short_circuit ) {
		return $short_circuit;
	}

	$config = pcle_mail_config();

	// Not set up, or an attachment (Resend needs it encoded; nothing here sends one).
	if ( ! $config || ! empty( $atts['attachments'] ) ) {
		return null;
	}

	$to = pcle_mail_addresses( $atts['to'] ?? array() );

	if ( ! $to ) {
		return false;
	}

	$headers = pcle_mail_parse_headers( $atts['headers'] ?? '' );
	$body    = array(
		'from'    => pcle_mail_clean_header( $config['from'] ),
		'to'      => $to,
		'subject' => pcle_mail_clean_header( $atts['subject'] ?? '' ),
	);

	$body[ $headers['html'] ? 'html' : 'text' ] = (string) ( $atts['message'] ?? '' );

	$reply_to = $headers['reply_to'] ?: ( '' !== trim( $config['reply_to'] ) ? pcle_mail_addresses( $config['reply_to'] ) : array() );

	if ( $reply_to ) {
		$body['reply_to'] = $reply_to;
	}
	if ( $headers['cc'] ) {
		$body['cc'] = $headers['cc'];
	}
	if ( $headers['bcc'] ) {
		$body['bcc'] = $headers['bcc'];
	}

	$response = wp_remote_post(
		PCLE_RESEND_ENDPOINT,
		array(
			'timeout' => 15,
			'headers' => array(
				'Authorization' => 'Bearer ' . $config['key'],
				'Content-Type'  => 'application/json',
			),
			'body'    => wp_json_encode( $body ),
		)
	);

	if ( is_wp_error( $response ) ) {
		$error = $response;
	} elseif ( wp_remote_retrieve_response_code( $response ) >= 300 ) {
		$detail = json_decode( wp_remote_retrieve_body( $response ), true );
		$error  = new WP_Error(
			'pcle_mail_refused',
			is_array( $detail ) && ! empty( $detail['message'] ) ? (string) $detail['message'] : 'Resend refused the message.',
			array( 'status' => wp_remote_retrieve_response_code( $response ) )
		);
	} else {
		return true;
	}

	// Never the recipient, subject or key: only what went wrong.
	error_log( 'platform-cle mail: ' . $error->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	do_action( 'wp_mail_failed', $error );

	return false;
}
add_filter( 'pre_wp_mail', 'pcle_mail_send_with_resend', 10, 2 );
