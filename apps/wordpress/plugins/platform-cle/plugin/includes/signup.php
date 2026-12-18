<?php
/**
 * Self sign-up: someone makes their own account, proving the address is theirs.
 *
 * The flow reuses what already exists rather than adding a second way in:
 *
 *   1. POST /account/signup   name and email. Nothing is created yet; a
 *                             one-time link goes to that address.
 *   2. POST /account/verify   the link's key. This is where the account is
 *                             made (CLE Student, enrolled in nothing), and the
 *                             answer is a set-password key for the page the
 *                             app already has (/reset-password).
 *
 * So, as everywhere else here, no password is ever chosen, sent or seen on the
 * way: the person sets it themselves on the same screen as a forgotten one.
 *
 * Nobody is created before the address is proven, which is what keeps this from
 * becoming a way to fill the user table with other people's addresses.
 *
 * Open or closed is a switch an administrator holds. It starts closed: whether
 * sign-up is open to the public is a decision for the organisation, and an
 * unannounced door should not appear because code was deployed.
 *
 * The routes answer the same whether or not an address already has an account,
 * for the same reason /account/forgot does.
 *
 * @package Platform_CLE
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Option: whether the public may sign themselves up. Absent means closed. */
const PCLE_SIGNUP_OPEN_OPTION = 'pcle_signup_open';

/** User meta: the plan someone said they were interested in when they signed up. */
const PCLE_USER_SIGNUP_PLAN_META = '_pcle_signup_plan';

/** How long a verification link lives. */
const PCLE_SIGNUP_LINK_TTL = DAY_IN_SECONDS;

/** Sign-ups accepted from one network address per hour. */
const PCLE_SIGNUP_PER_IP_HOUR = 5;

/**
 * Whether sign-up is open to the public.
 *
 * @return bool
 */
function pcle_signup_is_open() {
	return (bool) get_option( PCLE_SIGNUP_OPEN_OPTION, false );
}

/**
 * Registers the routes.
 */
function pcle_register_signup_routes() {
	register_rest_route(
		'platform-cle/v1',
		'/account/signup',
		array(
			'methods'             => 'POST',
			'callback'            => 'pcle_rest_signup',
			'permission_callback' => '__return_true',
			'args'                => array(
				'email'   => array(
					'required' => true,
					'type'     => 'string',
				),
				'name'    => array(
					'type'    => 'string',
					'default' => '',
				),
				'plan'    => array(
					'type'    => 'string',
					'default' => '',
				),
				// A field no person fills in. Bots that fill every box do.
				'website' => array(
					'type'    => 'string',
					'default' => '',
				),
			),
		)
	);

	register_rest_route(
		'platform-cle/v1',
		'/account/verify',
		array(
			'methods'             => 'POST',
			'callback'            => 'pcle_rest_signup_verify',
			'permission_callback' => '__return_true',
			'args'                => array(
				'key' => array(
					'required' => true,
					'type'     => 'string',
				),
			),
		)
	);

	register_rest_route(
		'platform-cle/v1',
		'/signup-settings',
		array(
			array(
				'methods'             => 'GET',
				// Public: the sign-in page decides whether to offer "Create an account".
				'permission_callback' => '__return_true',
				'callback'            => fn() => rest_ensure_response( array( 'open' => pcle_signup_is_open() ) ),
			),
			array(
				'methods'             => 'POST',
				'permission_callback' => fn() => current_user_can( 'manage_options' ),
				'callback'            => 'pcle_rest_set_signup_open',
				'args'                => array(
					'open' => array(
						'required' => true,
						'type'     => 'boolean',
					),
				),
			),
		)
	);
}
add_action( 'rest_api_init', 'pcle_register_signup_routes' );

/**
 * POST /signup-settings: an administrator opens or closes sign-up.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response
 */
function pcle_rest_set_signup_open( $request ) {
	update_option( PCLE_SIGNUP_OPEN_OPTION, rest_sanitize_boolean( $request['open'] ) ? 1 : 0, false );

	return rest_ensure_response( array( 'open' => pcle_signup_is_open() ) );
}

/**
 * A key, as it is stored: hashed, so a copy of the database holds no usable link.
 *
 * @param string $key Key from the emailed link.
 * @return string
 */
function pcle_signup_key_hash( $key ) {
	return hash( 'sha256', $key );
}

/**
 * The reader's network address, for throttling only.
 *
 * @return string
 */
function pcle_signup_client_ip() {
	return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
}

/**
 * POST /account/signup: starts a sign-up by emailing a link.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function pcle_rest_signup( $request ) {
	if ( ! pcle_signup_is_open() ) {
		return new WP_Error(
			'pcle_signup_closed',
			__( 'Sign-up is not open. Ask your programme administrator for an invitation.', 'platform-cle' ),
			array( 'status' => 403 )
		);
	}

	$same = rest_ensure_response( array( 'sent' => true ) );

	// A bot filled the box no person sees: look satisfied, send nothing.
	if ( '' !== trim( (string) $request['website'] ) ) {
		return $same;
	}

	$email = sanitize_email( (string) $request['email'] );

	if ( ! is_email( $email ) ) {
		return new WP_Error(
			'pcle_signup_email_invalid',
			__( 'Enter a valid email address.', 'platform-cle' ),
			array( 'status' => 400 )
		);
	}

	// Per network address: says nothing about any account, so it may be said plainly.
	$ip_key = 'pcle_signup_ip_' . md5( pcle_signup_client_ip() );
	$count  = (int) get_transient( $ip_key );

	if ( $count >= PCLE_SIGNUP_PER_IP_HOUR ) {
		return new WP_Error(
			'pcle_signup_throttled',
			__( 'Too many sign-up attempts from here. Try again in an hour.', 'platform-cle' ),
			array( 'status' => 429 )
		);
	}

	set_transient( $ip_key, $count + 1, HOUR_IN_SECONDS );

	// Per address: one email a minute, so this cannot fill anyone's inbox.
	$lower    = strtolower( $email );
	$throttle = 'pcle_signup_mail_' . md5( $lower );

	if ( false !== get_transient( $throttle ) ) {
		return $same;
	}

	set_transient( $throttle, 1, MINUTE_IN_SECONDS );

	$existing = get_user_by( 'email', $email );

	if ( $existing ) {
		pcle_signup_send_existing_account_email( $existing );

		return $same;
	}

	$name = mb_substr( trim( sanitize_text_field( (string) $request['name'] ) ), 0, 80 );
	$plan = sanitize_key( (string) $request['plan'] );
	$plan = ( '' !== $plan && function_exists( 'pcle_get_plan' ) && pcle_get_plan( $plan ) ) ? $plan : '';

	// One live link per address: asking again replaces the last.
	$index = 'pcle_signup_for_' . md5( $lower );
	$old   = get_transient( $index );

	if ( is_string( $old ) ) {
		delete_transient( 'pcle_signup_' . $old );
	}

	$key  = wp_generate_password( 40, false );
	$hash = pcle_signup_key_hash( $key );

	set_transient(
		'pcle_signup_' . $hash,
		array(
			'email' => $email,
			'name'  => $name,
			'plan'  => $plan,
		),
		PCLE_SIGNUP_LINK_TTL
	);
	set_transient( $index, $hash, PCLE_SIGNUP_LINK_TTL );

	$link = add_query_arg( array( 'key' => $key ), pcle_app_url( '/verify-email' ) );

	wp_mail(
		$email,
		__( 'Confirm your email for the Pen & Sword Armory', 'platform-cle' ),
		implode(
			"\n",
			array(
				'' === $name ? __( 'Hello,', 'platform-cle' ) : sprintf( /* translators: %s: name */ __( 'Hello %s,', 'platform-cle' ), $name ),
				'',
				__( 'Someone asked to make an account on the Pen & Sword Armory with this address. If that was you, confirm it here:', 'platform-cle' ),
				$link,
				'',
				__( 'You will choose your password on the next screen. The link works once, for 24 hours. If it was not you, ignore this email: no account is made.', 'platform-cle' ),
			)
		),
		pcle_email_headers()
	);

	return $same;
}

/**
 * Tells someone who asked to sign up that they already have an account.
 *
 * Said by email rather than on screen, so the screen can answer the same for
 * everyone.
 *
 * @param WP_User $user The existing user.
 */
function pcle_signup_send_existing_account_email( $user ) {
	$name = pcle_greeting_name( $user );

	wp_mail(
		$user->user_email,
		__( 'You already have a Pen & Sword Armory account', 'platform-cle' ),
		implode(
			"\n",
			array(
				'' === $name ? __( 'Hello,', 'platform-cle' ) : sprintf( /* translators: %s: name */ __( 'Hello %s,', 'platform-cle' ), $name ),
				'',
				__( 'Someone tried to sign up with this address, which already has an account.', 'platform-cle' ),
				'',
				/* translators: %s: sign-in address */
				sprintf( __( 'Sign in here: %s', 'platform-cle' ), pcle_app_url( '/login' ) ),
				/* translators: %s: forgot-password address */
				sprintf( __( 'Forgotten your password? %s', 'platform-cle' ), pcle_app_url( '/forgot-password' ) ),
				'',
				__( 'If it was not you, ignore this email: nothing changes.', 'platform-cle' ),
			)
		),
		pcle_email_headers()
	);
}

/**
 * POST /account/verify: the link was followed, so make the account.
 *
 * @param WP_REST_Request $request Request.
 * @return WP_REST_Response|WP_Error
 */
function pcle_rest_signup_verify( $request ) {
	$invalid = new WP_Error(
		'pcle_signup_link_invalid',
		__( 'This link has expired or was already used. Start again to get a new one.', 'platform-cle' ),
		array( 'status' => 400 )
	);

	$key = (string) $request['key'];

	if ( strlen( $key ) < 20 || strlen( $key ) > 100 ) {
		return $invalid;
	}

	$hash    = pcle_signup_key_hash( $key );
	$pending = get_transient( 'pcle_signup_' . $hash );

	if ( ! is_array( $pending ) || empty( $pending['email'] ) ) {
		return $invalid;
	}

	// Spent whatever happens next: a link is never good twice.
	delete_transient( 'pcle_signup_' . $hash );
	delete_transient( 'pcle_signup_for_' . md5( strtolower( $pending['email'] ) ) );

	if ( ! pcle_signup_is_open() ) {
		return new WP_Error(
			'pcle_signup_closed',
			__( 'Sign-up is not open. Ask your programme administrator for an invitation.', 'platform-cle' ),
			array( 'status' => 403 )
		);
	}

	// Someone got there first (an invitation, or this link followed twice and the first made it).
	if ( get_user_by( 'email', $pending['email'] ) ) {
		return new WP_Error(
			'pcle_signup_exists',
			__( 'This address already has an account. Sign in, or use "Forgot your password?".', 'platform-cle' ),
			array( 'status' => 409 )
		);
	}

	$fields = array(
		'user_login' => pcle_unique_login_from_email( $pending['email'] ),
		'user_email' => $pending['email'],
		'user_pass'  => wp_generate_password( 24 ),
		'role'       => 'pcle_student',
	);

	if ( '' !== $pending['name'] ) {
		$fields['display_name'] = $pending['name'];
		$fields['first_name']   = $pending['name'];
	}

	$user_id = wp_insert_user( $fields );

	if ( is_wp_error( $user_id ) ) {
		return new WP_Error(
			'pcle_signup_failed',
			__( 'The account could not be made. Please try again.', 'platform-cle' ),
			array( 'status' => 500 )
		);
	}

	update_user_meta( $user_id, '_pcle_email_verified', time() );

	if ( ! empty( $pending['plan'] ) ) {
		update_user_meta( $user_id, PCLE_USER_SIGNUP_PLAN_META, $pending['plan'] );
	}

	$user = get_userdata( $user_id );
	$key  = get_password_reset_key( $user );

	if ( is_wp_error( $key ) ) {
		return new WP_Error(
			'pcle_signup_failed',
			__( 'The account was made, but the link to choose a password could not be. Use "Forgot your password?".', 'platform-cle' ),
			array( 'status' => 500 )
		);
	}

	pcle_signup_send_welcome_email( $user );

	/**
	 * Fires after someone has made their own account.
	 *
	 * @param int    $user_id User ID.
	 * @param string $plan    The plan id they said they were interested in, or "".
	 */
	do_action( 'pcle_user_signed_up', $user_id, (string) $pending['plan'] );

	return rest_ensure_response(
		array(
			'login' => $user->user_login,
			'key'   => $key,
		)
	);
}

/**
 * The welcome email: what the account is for, and where to sign in.
 *
 * Carries no password link: that is on the screen they land on, and "Forgot
 * your password?" is there for anyone who closed it.
 *
 * @param WP_User $user New user.
 */
function pcle_signup_send_welcome_email( $user ) {
	$name = pcle_greeting_name( $user );

	wp_mail(
		$user->user_email,
		__( 'Welcome to the Pen & Sword Armory', 'platform-cle' ),
		implode(
			"\n",
			array(
				'' === $name ? __( 'Hello,', 'platform-cle' ) : sprintf( /* translators: %s: name */ __( 'Hello %s,', 'platform-cle' ), $name ),
				'',
				__( 'Your email is confirmed and your account is made. The Armory is where the Pen & Sword keeps its courses and webinars.', 'platform-cle' ),
				'',
				/* translators: %s: library address */
				sprintf( __( 'Look around the Library: %s', 'platform-cle' ), pcle_app_url( '/castle#list' ) ),
				/* translators: %s: sign-in address */
				sprintf( __( 'Sign in: %s', 'platform-cle' ), pcle_app_url( '/login' ) ),
				/* translators: %s: forgot-password address */
				sprintf( __( 'Not set a password yet, or forgotten it? %s', 'platform-cle' ), pcle_app_url( '/forgot-password' ) ),
			)
		),
		pcle_email_headers()
	);
}
