<?php
/**
 * PayPal subscriptions: paying for a plan, and what happens when payment stops.
 *
 * How it fits the rest of the platform: a plan already opens programmes
 * (plans.php) and a person already holds one "until" a date. Payment changes
 * nothing about that model. It only decides the date. While a subscription
 * keeps being paid, the plan's end date keeps moving forward; when it stops, the
 * date stops moving and access ends on it. Nothing else here decides who sees what.
 *
 * The end date is:  next charge date + grace days.
 *
 * So a failed renewal costs nobody access on the day it fails. PayPal retries
 * for its own period, and the person keeps their plan for the grace period
 * (14 days unless an administrator changes it) past the date they should have
 * been charged. Cancelling is different, because it is a choice: access runs to
 * the end of what was paid for, with no grace.
 *
 * The state is PayPal's, not the browser's and not the webhook's body. Every
 * path (the return from PayPal, a webhook) re-reads the subscription from
 * PayPal with our own credentials and applies that, so replays, reordering and
 * forged payloads cannot grant anything. Applying is idempotent.
 *
 * Credentials are constants in wp-config.php, never the database or the repo:
 *
 *   PCLE_PAYPAL_CLIENT_ID, PCLE_PAYPAL_SECRET, PCLE_PAYPAL_WEBHOOK_ID,
 *   PCLE_PAYPAL_MODE ('live' or 'sandbox'; anything else is sandbox)
 *
 * Refunds are made in PayPal. Nothing here refunds, because that is a policy
 * decision and a person's decision.
 *
 * @package Platform_CLE
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Option: days of access past the date a payment was due. Absent means the default. */
const PCLE_BILLING_GRACE_OPTION = 'pcle_billing_grace_days';

/** The grace period when nobody has set one. */
const PCLE_BILLING_GRACE_DEFAULT = 14;

/** The most grace an administrator can give. */
const PCLE_BILLING_GRACE_MAX = 90;

/** User meta: the PayPal subscription id. */
const PCLE_USER_PP_SUB_META = '_pcle_pp_sub';

/** User meta: PayPal's last reported status for it. */
const PCLE_USER_PP_STATUS_META = '_pcle_pp_status';

/** User meta: the day the paid period ends (the next charge date), 'Y-m-d'. */
const PCLE_USER_PP_PAID_THROUGH_META = '_pcle_pp_paid_through';

/** User meta: a subscription started and not yet approved at PayPal: id and plan. */
const PCLE_USER_PP_PENDING_META = '_pcle_pp_pending';

/** User meta: how many payments PayPal reports failed on the current subscription. */
const PCLE_USER_PP_FAILED_META = '_pcle_pp_failed';

/* =========================================================================
 * 1) CONFIGURATION
 * ========================================================================= */

/**
 * Whether sandbox or live.
 *
 * @return string 'live' or 'sandbox'.
 */
function pcle_paypal_mode() {
	return ( defined( 'PCLE_PAYPAL_MODE' ) && 'live' === PCLE_PAYPAL_MODE ) ? 'live' : 'sandbox';
}

/**
 * Whether the credentials needed to take a subscription are present.
 *
 * @return bool
 */
function pcle_paypal_configured() {
	return defined( 'PCLE_PAYPAL_CLIENT_ID' ) && PCLE_PAYPAL_CLIENT_ID
		&& defined( 'PCLE_PAYPAL_SECRET' ) && PCLE_PAYPAL_SECRET;
}

/**
 * Whether webhooks can be verified, which renewals and cancellations depend on.
 *
 * @return bool
 */
function pcle_paypal_webhook_ready() {
	return defined( 'PCLE_PAYPAL_WEBHOOK_ID' ) && PCLE_PAYPAL_WEBHOOK_ID;
}

/**
 * PayPal's API address for the current mode.
 *
 * @return string
 */
function pcle_paypal_base() {
	return 'live' === pcle_paypal_mode() ? 'https://api-m.paypal.com' : 'https://api-m.sandbox.paypal.com';
}

/**
 * Days of access past a missed payment.
 *
 * @return int
 */
function pcle_billing_grace_days() {
	$days = get_option( PCLE_BILLING_GRACE_OPTION, null );

	return ( null === $days || '' === $days ) ? PCLE_BILLING_GRACE_DEFAULT : max( 0, min( PCLE_BILLING_GRACE_MAX, (int) $days ) );
}

/* =========================================================================
 * 2) THE PAYPAL CLIENT
 * ========================================================================= */

/**
 * Where the access token is cached.
 *
 * The key includes which credentials the token was made for. Without that, after
 * the Client ID and Secret were replaced (a new app, a rotated secret) the old
 * app's token stayed cached for hours and was still used: PayPal then answered
 * "not found" for the new app's plans, with nothing wrong in the configuration.
 *
 * @return string
 */
function pcle_paypal_token_key() {
	$who = defined( 'PCLE_PAYPAL_CLIENT_ID' ) ? PCLE_PAYPAL_CLIENT_ID : '';

	return 'pcle_pp_token_' . pcle_paypal_mode() . '_' . substr( hash( 'sha256', (string) $who ), 0, 12 );
}

/**
 * An access token, cached until just before it expires.
 *
 * @return string|WP_Error
 */
function pcle_paypal_token() {
	if ( ! pcle_paypal_configured() ) {
		return new WP_Error( 'pcle_paypal_unconfigured', __( 'Payments are not set up yet.', 'platform-cle' ), array( 'status' => 503 ) );
	}

	$cache_key = pcle_paypal_token_key();
	$cached    = get_transient( $cache_key );

	if ( is_string( $cached ) && '' !== $cached ) {
		return $cached;
	}

	$response = wp_remote_post(
		pcle_paypal_base() . '/v1/oauth2/token',
		array(
			'timeout' => 20,
			'headers' => array(
				'Authorization' => 'Basic ' . base64_encode( PCLE_PAYPAL_CLIENT_ID . ':' . PCLE_PAYPAL_SECRET ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
				'Accept'        => 'application/json',
			),
			'body'    => array( 'grant_type' => 'client_credentials' ),
		)
	);

	$body = is_wp_error( $response ) ? null : json_decode( wp_remote_retrieve_body( $response ), true );

	if ( ! is_array( $body ) || empty( $body['access_token'] ) ) {
		return new WP_Error( 'pcle_paypal_auth', __( 'PayPal could not be reached. Please try again.', 'platform-cle' ), array( 'status' => 502 ) );
	}

	set_transient( $cache_key, (string) $body['access_token'], max( 60, (int) ( $body['expires_in'] ?? 300 ) - 60 ) );

	return (string) $body['access_token'];
}

/**
 * Calls PayPal.
 *
 * @param string     $method GET or POST.
 * @param string     $path   Path under the API base.
 * @param array|null $body   JSON body, or null.
 * @param string     $raw    A ready-made JSON string to send instead of $body.
 * @return array|WP_Error Decoded JSON (empty array for no content).
 */
function pcle_paypal_request( $method, $path, $body = null, $raw = '' ) {
	$token = pcle_paypal_token();

	if ( is_wp_error( $token ) ) {
		return $token;
	}

	$args = array(
		'method'  => $method,
		'timeout' => 25,
		'headers' => array(
			'Authorization' => 'Bearer ' . $token,
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json',
		),
	);

	if ( '' !== $raw ) {
		$args['body'] = $raw;
	} elseif ( null !== $body ) {
		$args['body'] = wp_json_encode( $body );
	}

	$response = wp_remote_request( pcle_paypal_base() . $path, $args );

	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'pcle_paypal_unreachable', __( 'PayPal could not be reached. Please try again.', 'platform-cle' ), array( 'status' => 502 ) );
	}

	$code = (int) wp_remote_retrieve_response_code( $response );
	$data = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( $code >= 400 ) {
		// A 401 means the cached token went stale; the next call gets a new one.
		if ( 401 === $code ) {
			delete_transient( pcle_paypal_token_key() );
		}

		return new WP_Error(
			'pcle_paypal_refused',
			__( 'PayPal did not accept that. Please try again, or contact us.', 'platform-cle' ),
			array(
				'status' => 502,
				'paypal' => is_array( $data ) ? ( $data['name'] ?? '' ) : '',
			)
		);
	}

	return is_array( $data ) ? $data : array();
}

/* =========================================================================
 * 3) PLANS AND PEOPLE
 * ========================================================================= */

/**
 * The local plan that a PayPal billing plan id belongs to.
 *
 * @param string $paypal_plan_id PayPal's id (P-...).
 * @return array|null
 */
function pcle_billing_plan_for_paypal( $paypal_plan_id ) {
	foreach ( pcle_get_plans() as $plan ) {
		if ( '' !== (string) ( $plan['paypal_plan_id'] ?? '' ) && $plan['paypal_plan_id'] === (string) $paypal_plan_id ) {
			return $plan;
		}
	}

	return null;
}

/**
 * A day, 'Y-m-d' in the site's timezone, from an ISO time PayPal gave.
 *
 * @param string $iso Time like 2027-01-19T10:00:00Z.
 * @return string Empty when it cannot be read.
 */
function pcle_billing_day( $iso ) {
	$time = strtotime( (string) $iso );

	return $time ? wp_date( 'Y-m-d', $time ) : '';
}

/**
 * A day a number of days on.
 *
 * @param string $day  'Y-m-d'.
 * @param int    $days Days to add.
 * @return string
 */
function pcle_billing_add_days( $day, $days ) {
	$date = date_create_immutable_from_format( '!Y-m-d', $day, wp_timezone() );

	return $date ? $date->modify( sprintf( '+%d days', (int) $days ) )->format( 'Y-m-d' ) : $day;
}

/**
 * Applies a subscription as PayPal reports it to the person it belongs to.
 *
 * A pure function of PayPal's state, so running it twice, or out of order, ends
 * in the same place.
 *
 * @param int   $user_id User ID.
 * @param array $sub     The subscription, as PayPal returned it.
 * @return array|WP_Error What was done: status, plan id, until.
 */
function pcle_billing_apply_subscription( $user_id, $sub ) {
	$user_id = (int) $user_id;
	$plan    = pcle_billing_plan_for_paypal( (string) ( $sub['plan_id'] ?? '' ) );

	if ( ! $plan ) {
		return new WP_Error( 'pcle_billing_unknown_plan', __( 'That subscription is for a plan this site does not have.', 'platform-cle' ), array( 'status' => 409 ) );
	}

	$status = strtoupper( (string) ( $sub['status'] ?? '' ) );

	update_user_meta( $user_id, PCLE_USER_PP_SUB_META, (string) $sub['id'] );
	update_user_meta( $user_id, PCLE_USER_PP_STATUS_META, $status );

	$failed = (int) ( $sub['billing_info']['failed_payments_count'] ?? 0 );

	if ( $failed > 0 ) {
		update_user_meta( $user_id, PCLE_USER_PP_FAILED_META, $failed );
	} else {
		delete_user_meta( $user_id, PCLE_USER_PP_FAILED_META );
	}

	$until = (string) get_user_meta( $user_id, PCLE_USER_PLAN_UNTIL_META, true );

	// Changes made while applying PayPal's state are PayPal's in the history.
	$source_before = pcle_plan_event_source( 'paypal' );

	switch ( $status ) {
		case 'ACTIVE':
			$paid_through = pcle_billing_day( $sub['billing_info']['next_billing_time'] ?? '' );

			if ( '' === $paid_through ) {
				// No next date given: a month past the last payment is a safe reading.
				$last         = pcle_billing_day( $sub['billing_info']['last_payment']['time'] ?? '' );
				$paid_through = '' !== $last ? pcle_billing_add_days( $last, 31 ) : pcle_billing_add_days( wp_date( 'Y-m-d' ), 31 );
			}

			update_user_meta( $user_id, PCLE_USER_PP_PAID_THROUGH_META, $paid_through );
			delete_user_meta( $user_id, PCLE_USER_PP_PENDING_META );

			$until = pcle_billing_add_days( $paid_through, pcle_billing_grace_days() );
			pcle_set_user_plan( $user_id, $plan['id'], $until );
			break;

		case 'CANCELLED':
			// A choice, so no grace: access runs to the end of what was paid for.
			$paid_through = (string) get_user_meta( $user_id, PCLE_USER_PP_PAID_THROUGH_META, true );

			if ( '' !== $paid_through && (string) get_user_meta( $user_id, PCLE_USER_PLAN_META, true ) === $plan['id'] ) {
				$until = $paid_through;
				pcle_set_user_plan( $user_id, $plan['id'], $until );
			}
			break;

		default:
			// Suspended, expired, or not yet approved: the end date already holds
			// the grace period, so leaving it alone is what lets it run out.
			break;
	}

	/**
	 * Fires after PayPal's state for someone's subscription has been applied.
	 *
	 * @param int    $user_id User ID.
	 * @param string $status  PayPal's status.
	 * @param string $plan_id Local plan id.
	 * @param string $until   The plan's end date now, or ''.
	 */
	do_action( 'pcle_billing_changed', $user_id, $status, $plan['id'], $until );
	pcle_plan_event_source( $source_before );

	return array(
		'status'  => $status,
		'plan_id' => $plan['id'],
		'until'   => $until,
	);
}

/**
 * Re-reads a subscription from PayPal and applies it.
 *
 * @param string $subscription_id PayPal's id.
 * @param int    $user_id         The person it should belong to.
 * @return array|WP_Error
 */
function pcle_billing_sync( $subscription_id, $user_id ) {
	if ( ! preg_match( '/^[A-Za-z0-9-]{6,64}$/', (string) $subscription_id ) ) {
		return new WP_Error( 'pcle_billing_bad_id', __( 'That is not a subscription.', 'platform-cle' ), array( 'status' => 400 ) );
	}

	$sub = pcle_paypal_request( 'GET', '/v1/billing/subscriptions/' . rawurlencode( $subscription_id ) );

	if ( is_wp_error( $sub ) ) {
		return $sub;
	}

	// The subscription must be the one this person started, or already holds.
	$pending = get_user_meta( $user_id, PCLE_USER_PP_PENDING_META, true );
	$known   = (string) get_user_meta( $user_id, PCLE_USER_PP_SUB_META, true );
	$owned   = ( is_array( $pending ) && ( $pending['id'] ?? '' ) === $subscription_id ) || $known === $subscription_id;

	if ( ! $owned || (string) ( $sub['custom_id'] ?? '' ) !== (string) $user_id ) {
		return new WP_Error( 'pcle_billing_not_yours', __( 'That subscription is not yours.', 'platform-cle' ), array( 'status' => 403 ) );
	}

	$sub['id'] = $subscription_id;

	return pcle_billing_apply_subscription( $user_id, $sub );
}

/**
 * A person's billing, as the account page shows it.
 *
 * @param int $user_id User ID.
 * @return array
 */
function pcle_billing_status( $user_id ) {
	$user_id = (int) $user_id;
	$sub     = (string) get_user_meta( $user_id, PCLE_USER_PP_SUB_META, true );
	$status  = (string) get_user_meta( $user_id, PCLE_USER_PP_STATUS_META, true );
	$through = (string) get_user_meta( $user_id, PCLE_USER_PP_PAID_THROUGH_META, true );
	$plan    = pcle_get_user_plan( $user_id );
	$today   = wp_date( 'Y-m-d' );

	return array(
		'configured'    => pcle_paypal_configured(),
		'subscribed'    => '' !== $sub && '' !== $status,
		'status'        => $status,
		'plan'          => $plan ? array( 'id' => $plan['id'], 'name' => $plan['name'] ) : null,
		'paid_through'  => $through,
		'access_until'  => $plan ? $plan['until'] : '',
		'renews'        => 'ACTIVE' === $status && '' !== $through,
		// Past the date a payment was due, held only by the grace period.
		'in_grace'      => 'CANCELLED' !== $status && '' !== $through && $through < $today && null !== $plan,
		'payment_failed' => (int) get_user_meta( $user_id, PCLE_USER_PP_FAILED_META, true ) > 0,
		'grace_days'    => pcle_billing_grace_days(),
		'can_cancel'    => 'ACTIVE' === $status || 'SUSPENDED' === $status,
	);
}

/* =========================================================================
 * 4) ROUTES
 * ========================================================================= */

/**
 * Registers the billing routes.
 */
function pcle_register_billing_routes() {
	$member = fn() => is_user_logged_in();
	$admin  = fn() => current_user_can( 'manage_options' );

	register_rest_route(
		'platform-cle/v1',
		'/billing',
		array(
			'methods'             => 'GET',
			'permission_callback' => $member,
			'callback'            => fn() => rest_ensure_response( pcle_billing_status( get_current_user_id() ) ),
		)
	);

	register_rest_route(
		'platform-cle/v1',
		'/billing/subscribe',
		array(
			'methods'             => 'POST',
			'permission_callback' => $member,
			'callback'            => 'pcle_rest_billing_subscribe',
			'args'                => array(
				'plan' => array(
					'required' => true,
					'type'     => 'string',
				),
			),
		)
	);

	register_rest_route(
		'platform-cle/v1',
		'/billing/confirm',
		array(
			'methods'             => 'POST',
			'permission_callback' => $member,
			'callback'            => 'pcle_rest_billing_confirm',
			'args'                => array(
				'subscription_id' => array(
					'required' => true,
					'type'     => 'string',
				),
			),
		)
	);

	register_rest_route(
		'platform-cle/v1',
		'/billing/cancel',
		array(
			'methods'             => 'POST',
			'permission_callback' => $member,
			'callback'            => 'pcle_rest_billing_cancel',
		)
	);

	register_rest_route(
		'platform-cle/v1',
		'/billing/webhook',
		array(
			'methods'             => 'POST',
			// Public by necessity: PayPal calls it. The signature is the check.
			'permission_callback' => '__return_true',
			'callback'            => 'pcle_rest_billing_webhook',
		)
	);

	register_rest_route(
		'platform-cle/v1',
		'/billing/test',
		array(
			'methods'             => 'POST',
			'permission_callback' => $admin,
			'callback'            => fn() => rest_ensure_response( array( 'checks' => pcle_paypal_diagnose() ) ),
		)
	);

	register_rest_route(
		'platform-cle/v1',
		'/billing/settings',
		array(
			array(
				'methods'             => 'GET',
				'permission_callback' => $admin,
				'callback'            => fn() => rest_ensure_response( pcle_billing_settings() ),
			),
			array(
				'methods'             => 'POST',
				'permission_callback' => $admin,
				'callback'            => 'pcle_rest_set_billing_settings',
				'args'                => array(
					'grace_days' => array(
						'required' => true,
						'type'     => 'integer',
					),
				),
			),
		)
	);
}
add_action( 'rest_api_init', 'pcle_register_billing_routes' );

/**
 * Asks PayPal, for real, whether this site's setup works, and says what is wrong.
 *
 * The status line on the Payments screen only says the settings exist. This
 * makes the calls: the credentials, each plan id saved on a plan here, and the
 * webhook. Each answer is PayPal's, in plain words. Never returns a credential.
 *
 * @return array<int,array{ok:bool,label:string,detail:string}>
 */
function pcle_paypal_diagnose() {
	$out = array();
	$add = static function ( $ok, $label, $detail ) use ( &$out ) {
		$out[] = array( 'ok' => (bool) $ok, 'label' => $label, 'detail' => $detail );
	};

	if ( ! pcle_paypal_configured() ) {
		$add( false, 'Credentials', 'The PayPal Client ID or Secret is missing from wp-config.php.' );

		return $out;
	}

	$add( true, 'Mode', pcle_paypal_mode() . ' (' . pcle_paypal_base() . ')' );

	// A fresh token, bypassing the cache, so this tests the credentials as they are now.
	$response = wp_remote_post(
		pcle_paypal_base() . '/v1/oauth2/token',
		array(
			'timeout' => 20,
			'headers' => array(
				'Authorization' => 'Basic ' . base64_encode( PCLE_PAYPAL_CLIENT_ID . ':' . PCLE_PAYPAL_SECRET ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
				'Accept'        => 'application/json',
			),
			'body'    => array( 'grant_type' => 'client_credentials' ),
		)
	);

	if ( is_wp_error( $response ) ) {
		$add( false, 'Reaching PayPal', 'This server could not connect: ' . $response->get_error_message() );

		return $out;
	}

	$body = json_decode( wp_remote_retrieve_body( $response ), true );

	if ( ! is_array( $body ) || empty( $body['access_token'] ) ) {
		$why = is_array( $body ) ? trim( ( $body['error'] ?? '' ) . ' ' . ( $body['error_description'] ?? '' ) ) : 'no readable answer';
		$add( false, 'Credentials', 'PayPal refused the Client ID and Secret in wp-config.php (' . ( '' !== $why ? $why : 'HTTP ' . wp_remote_retrieve_response_code( $response ) ) . '). They must be the pair from the app\'s ' . pcle_paypal_mode() . ' tab.' );

		return $out;
	}

	// Use this fresh token from here on, replacing anything stale.
	set_transient( pcle_paypal_token_key(), (string) $body['access_token'], max( 60, (int) ( $body['expires_in'] ?? 300 ) - 60 ) );
	$add( true, 'Credentials', 'PayPal accepted the Client ID and Secret.' );

	$any = false;

	foreach ( pcle_get_plans() as $plan ) {
		$paypal_id = (string) ( $plan['paypal_plan_id'] ?? '' );

		if ( '' === $paypal_id ) {
			continue;
		}

		$any  = true;
		$name = 'Plan "' . $plan['name'] . '"';
		$got  = pcle_paypal_request( 'GET', '/v1/billing/plans/' . rawurlencode( $paypal_id ) );

		if ( is_wp_error( $got ) ) {
			$data = $got->get_error_data();
			$name_from_paypal = is_array( $data ) && ! empty( $data['paypal'] ) ? (string) $data['paypal'] : '';
			$add(
				false,
				$name,
				'RESOURCE_NOT_FOUND' === $name_from_paypal
					? 'PayPal has no plan ' . $paypal_id . ' under this app. It was probably made in a different PayPal account than the app, or the id has a typo.'
					: 'PayPal did not accept the request' . ( '' !== $name_from_paypal ? ' (' . $name_from_paypal . ')' : '' ) . '.'
			);
			continue;
		}

		$status = (string) ( $got['status'] ?? '' );
		$add( 'ACTIVE' === $status, $name, 'ACTIVE' === $status ? 'Found at PayPal and active.' : 'Found at PayPal but its status is ' . ( '' !== $status ? $status : 'unknown' ) . '; it must be ACTIVE.' );
	}

	if ( ! $any ) {
		$add( false, 'Plans', 'No plan here has a PayPal plan id yet, so nothing can be bought online.' );
	}

	if ( pcle_paypal_webhook_ready() ) {
		$hook = pcle_paypal_request( 'GET', '/v1/notifications/webhooks/' . rawurlencode( (string) PCLE_PAYPAL_WEBHOOK_ID ) );

		if ( is_wp_error( $hook ) ) {
			$add( false, 'Webhook', 'PayPal has no webhook with the id in wp-config.php under this app. Check PCLE_PAYPAL_WEBHOOK_ID.' );
		} elseif ( untrailingslashit( (string) ( $hook['url'] ?? '' ) ) !== untrailingslashit( rest_url( 'platform-cle/v1/billing/webhook' ) ) ) {
			$add( false, 'Webhook', 'The webhook exists, but PayPal will call ' . ( $hook['url'] ?? 'another address' ) . ', not this site\'s address.' );
		} else {
			$add( true, 'Webhook', 'Found at PayPal, and it points at this site.' );
		}
	} else {
		$add( false, 'Webhook', 'No webhook id in wp-config.php, so renewals and cancellations will not be seen.' );
	}

	return $out;
}

/**
 * What an administrator needs to see about payments.
 *
 * Never the credentials themselves: only whether they are there.
 *
 * @return array
 */
function pcle_billing_settings() {
	return array(
		'grace_days'     => pcle_billing_grace_days(),
		'grace_max'      => PCLE_BILLING_GRACE_MAX,
		'grace_default'  => PCLE_BILLING_GRACE_DEFAULT,
		'configured'     => pcle_paypal_configured(),
		'webhook_ready'  => pcle_paypal_webhook_ready(),
		'mode'           => pcle_paypal_mode(),
		'webhook_url'    => rest_url( 'platform-cle/v1/billing/webhook' ),
	);
}

/**
 * POST /billing/settings: the grace period.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function pcle_rest_set_billing_settings( $request ) {
	$days = (int) $request['grace_days'];

	if ( $days < 0 || $days > PCLE_BILLING_GRACE_MAX ) {
		return new WP_Error(
			'pcle_grace_invalid',
			/* translators: %d: the most days allowed. */
			sprintf( __( 'Grace is a number of days from 0 to %d.', 'platform-cle' ), PCLE_BILLING_GRACE_MAX ),
			array( 'status' => 400 )
		);
	}

	update_option( PCLE_BILLING_GRACE_OPTION, $days, false );

	return rest_ensure_response( pcle_billing_settings() );
}

/**
 * POST /billing/subscribe: starts a subscription and returns where to approve it.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function pcle_rest_billing_subscribe( $request ) {
	$user_id = get_current_user_id();
	$plan    = pcle_get_plan( (string) $request['plan'] );

	if ( ! pcle_paypal_configured() ) {
		return new WP_Error( 'pcle_paypal_unconfigured', __( 'Payments are not set up yet.', 'platform-cle' ), array( 'status' => 503 ) );
	}

	if ( ! $plan || '' === (string) ( $plan['paypal_plan_id'] ?? '' ) ) {
		return new WP_Error( 'pcle_plan_not_purchasable', __( 'That plan cannot be bought online.', 'platform-cle' ), array( 'status' => 404 ) );
	}

	$status = (string) get_user_meta( $user_id, PCLE_USER_PP_STATUS_META, true );

	if ( in_array( $status, array( 'ACTIVE', 'SUSPENDED' ), true ) ) {
		return new WP_Error(
			'pcle_already_subscribed',
			__( 'You already have a subscription. Cancel it from your billing page before choosing another plan.', 'platform-cle' ),
			array( 'status' => 409 )
		);
	}

	$user = wp_get_current_user();
	$sub  = pcle_paypal_request(
		'POST',
		'/v1/billing/subscriptions',
		array(
			'plan_id'             => $plan['paypal_plan_id'],
			'custom_id'           => (string) $user_id,
			'subscriber'          => array( 'email_address' => $user->user_email ),
			'application_context' => array(
				'brand_name'          => 'The Pen & Sword',
				'locale'              => 'en-US',
				'shipping_preference' => 'NO_SHIPPING',
				'user_action'         => 'SUBSCRIBE_NOW',
				'return_url'          => pcle_app_url( '/account/billing' ),
				'cancel_url'          => pcle_app_url( '/pricing' ),
			),
		)
	);

	if ( is_wp_error( $sub ) ) {
		return $sub;
	}

	$approve = '';

	foreach ( (array) ( $sub['links'] ?? array() ) as $link ) {
		if ( 'approve' === ( $link['rel'] ?? '' ) ) {
			$approve = (string) $link['href'];
		}
	}

	// Only ever send a person to PayPal itself.
	$host = (string) wp_parse_url( $approve, PHP_URL_HOST );

	if ( empty( $sub['id'] ) || '' === $approve || 'https' !== wp_parse_url( $approve, PHP_URL_SCHEME ) || ! preg_match( '/(^|\.)paypal\.com$/', $host ) ) {
		return new WP_Error( 'pcle_paypal_refused', __( 'PayPal did not accept that. Please try again, or contact us.', 'platform-cle' ), array( 'status' => 502 ) );
	}

	update_user_meta(
		$user_id,
		PCLE_USER_PP_PENDING_META,
		array(
			'id'   => (string) $sub['id'],
			'plan' => $plan['id'],
		)
	);

	return rest_ensure_response( array( 'approve_url' => $approve ) );
}

/**
 * POST /billing/confirm: the person is back from PayPal; read the result.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function pcle_rest_billing_confirm( $request ) {
	$applied = pcle_billing_sync( (string) $request['subscription_id'], get_current_user_id() );

	if ( is_wp_error( $applied ) ) {
		return $applied;
	}

	return rest_ensure_response(
		array(
			// Not active yet is normal for a moment after approval; the webhook finishes it.
			'active'  => 'ACTIVE' === $applied['status'],
			'billing' => pcle_billing_status( get_current_user_id() ),
		)
	);
}

/**
 * POST /billing/cancel: ends the subscription at PayPal; access runs to the paid date.
 *
 * @return WP_REST_Response|WP_Error
 */
function pcle_rest_billing_cancel() {
	$user_id = get_current_user_id();
	$sub_id  = (string) get_user_meta( $user_id, PCLE_USER_PP_SUB_META, true );

	if ( '' === $sub_id ) {
		return new WP_Error( 'pcle_no_subscription', __( 'You have no subscription to cancel.', 'platform-cle' ), array( 'status' => 404 ) );
	}

	$cancelled = pcle_paypal_request( 'POST', '/v1/billing/subscriptions/' . rawurlencode( $sub_id ) . '/cancel', array( 'reason' => 'Cancelled by the subscriber.' ) );

	if ( is_wp_error( $cancelled ) ) {
		return $cancelled;
	}

	$applied = pcle_billing_sync( $sub_id, $user_id );

	if ( is_wp_error( $applied ) ) {
		return $applied;
	}

	return rest_ensure_response( pcle_billing_status( $user_id ) );
}

/* =========================================================================
 * 5) WEBHOOKS
 * ========================================================================= */

/** Events worth re-reading a subscription for. */
const PCLE_PAYPAL_EVENTS = array(
	'BILLING.SUBSCRIPTION.ACTIVATED',
	'BILLING.SUBSCRIPTION.UPDATED',
	'BILLING.SUBSCRIPTION.RE-ACTIVATED',
	'BILLING.SUBSCRIPTION.CANCELLED',
	'BILLING.SUBSCRIPTION.SUSPENDED',
	'BILLING.SUBSCRIPTION.EXPIRED',
	'BILLING.SUBSCRIPTION.PAYMENT.FAILED',
	'PAYMENT.SALE.COMPLETED',
);

/**
 * Whether PayPal sent this, asked of PayPal.
 *
 * The body is passed through exactly as it arrived: PayPal signs the bytes, and
 * decoding then encoding again can change them.
 *
 * @param WP_REST_Request $request Request.
 * @param string          $raw     Raw body.
 * @return bool
 */
function pcle_paypal_verify_webhook( $request, $raw ) {
	if ( ! pcle_paypal_webhook_ready() ) {
		return false;
	}

	$headers = array(
		'auth_algo'         => (string) $request->get_header( 'paypal-auth-algo' ),
		'cert_url'          => (string) $request->get_header( 'paypal-cert-url' ),
		'transmission_id'   => (string) $request->get_header( 'paypal-transmission-id' ),
		'transmission_sig'  => (string) $request->get_header( 'paypal-transmission-sig' ),
		'transmission_time' => (string) $request->get_header( 'paypal-transmission-time' ),
	);

	foreach ( $headers as $value ) {
		if ( '' === $value ) {
			return false;
		}
	}

	$envelope = wp_json_encode( $headers + array( 'webhook_id' => PCLE_PAYPAL_WEBHOOK_ID ) );
	// Splice the untouched body in as the last member.
	$envelope = substr( $envelope, 0, -1 ) . ',"webhook_event":' . $raw . '}';

	$result = pcle_paypal_request( 'POST', '/v1/notifications/verify-webhook-signature', null, $envelope );

	return ! is_wp_error( $result ) && 'SUCCESS' === ( $result['verification_status'] ?? '' );
}

/**
 * The subscription id an event is about.
 *
 * @param array $event Event.
 * @return string
 */
function pcle_paypal_event_subscription( $event ) {
	$resource = (array) ( $event['resource'] ?? array() );

	// A payment names its subscription as the "billing agreement"; the rest are the subscription.
	if ( 'PAYMENT.SALE.COMPLETED' === ( $event['event_type'] ?? '' ) ) {
		return (string) ( $resource['billing_agreement_id'] ?? '' );
	}

	return (string) ( $resource['id'] ?? '' );
}

/**
 * POST /billing/webhook.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function pcle_rest_billing_webhook( $request ) {
	$raw = (string) $request->get_body();

	if ( ! pcle_paypal_verify_webhook( $request, $raw ) ) {
		return new WP_Error( 'pcle_webhook_unverified', __( 'Not verified.', 'platform-cle' ), array( 'status' => 400 ) );
	}

	$event = json_decode( $raw, true );
	$type  = is_array( $event ) ? (string) ( $event['event_type'] ?? '' ) : '';
	$id    = is_array( $event ) ? (string) ( $event['id'] ?? '' ) : '';

	// Events we do not act on are acknowledged, so PayPal does not keep retrying them.
	if ( ! in_array( $type, PCLE_PAYPAL_EVENTS, true ) ) {
		return rest_ensure_response( array( 'ignored' => true ) );
	}

	$seen = 'pcle_pp_evt_' . md5( $id );

	if ( '' !== $id && false !== get_transient( $seen ) ) {
		return rest_ensure_response( array( 'duplicate' => true ) );
	}

	$sub_id = pcle_paypal_event_subscription( $event );

	if ( '' === $sub_id || ! preg_match( '/^[A-Za-z0-9-]{6,64}$/', $sub_id ) ) {
		return rest_ensure_response( array( 'ignored' => true ) );
	}

	// Ask PayPal, not the payload, who this is and what state it is in.
	$sub = pcle_paypal_request( 'GET', '/v1/billing/subscriptions/' . rawurlencode( $sub_id ) );

	if ( is_wp_error( $sub ) ) {
		// A server error makes PayPal retry later, which is what is wanted.
		return new WP_Error( 'pcle_webhook_retry', __( 'Try again.', 'platform-cle' ), array( 'status' => 503 ) );
	}

	$user_id = (int) ( $sub['custom_id'] ?? 0 );
	$user    = $user_id ? get_userdata( $user_id ) : false;

	if ( ! $user ) {
		return rest_ensure_response( array( 'ignored' => true ) );
	}

	$sub['id'] = $sub_id;
	$known     = (string) get_user_meta( $user_id, PCLE_USER_PP_SUB_META, true );
	$pending   = get_user_meta( $user_id, PCLE_USER_PP_PENDING_META, true );
	$started   = is_array( $pending ) && ( $pending['id'] ?? '' ) === $sub_id;

	// A subscription this person did not start, and does not hold, is not applied to them.
	if ( $known !== $sub_id && ! $started ) {
		return rest_ensure_response( array( 'ignored' => true ) );
	}

	$applied = pcle_billing_apply_subscription( $user_id, $sub );

	if ( ! is_wp_error( $applied ) && '' !== $id ) {
		set_transient( $seen, 1, WEEK_IN_SECONDS );
	}

	return rest_ensure_response( array( 'ok' => ! is_wp_error( $applied ) ) );
}
