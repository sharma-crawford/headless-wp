<?php
/**
 * Slowing down password guessing.
 *
 * After too many wrong passwords for one account in a short while, that
 * account refuses sign-in attempts for a while, correct password included. A
 * guess made during the lock tells an attacker nothing, so a guesser gains
 * nothing by continuing.
 *
 * The key is the name that was typed, not the network address. The app calls
 * WordPress from its own servers, so every sign-in arrives from the same
 * address, and an address-based limit would lock out everyone because of one.
 * The cost of keying on the name is that someone can lock a known account for
 * a few minutes by guessing at it; the lock is short, a success clears it, and
 * the alternative (no limit) is worse. A name that does not exist locks exactly
 * the same way, so the lock cannot be used to learn who has an account.
 *
 * It also makes every failure look the same. WordPress's own answers
 * differ for "no such user" and "wrong password", and the JWT plugin passes
 * that through, which would answer the question the paragraph above protects.
 *
 * @package Platform_CLE
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Wrong passwords allowed in a window before the account locks. */
const PCLE_LOGIN_MAX_FAILURES = 8;

/** The window, and how long a lock lasts, in seconds. */
const PCLE_LOGIN_WINDOW = 15 * MINUTE_IN_SECONDS;

/**
 * The transient key for a typed name.
 *
 * @param string $name Username or email as typed.
 * @return string
 */
function pcle_login_throttle_key( $name ) {
	return 'pcle_login_fail_' . md5( strtolower( trim( (string) $name ) ) );
}

/**
 * Seconds left on a lock, or 0 when not locked.
 *
 * @param string $name Username or email as typed.
 * @return int
 */
function pcle_login_locked_for( $name ) {
	$state = get_transient( pcle_login_throttle_key( $name ) );

	if ( ! is_array( $state ) || (int) ( $state['count'] ?? 0 ) < PCLE_LOGIN_MAX_FAILURES ) {
		return 0;
	}

	return max( 0, (int) $state['since'] + PCLE_LOGIN_WINDOW - time() );
}

/**
 * Counts a wrong password.
 *
 * @param string $name Username or email as typed.
 */
function pcle_login_record_failure( $name ) {
	$key   = pcle_login_throttle_key( $name );
	$state = get_transient( $key );

	// A new window starts at the first failure; the count that fills it also starts the lock.
	if ( ! is_array( $state ) || (int) $state['since'] + PCLE_LOGIN_WINDOW <= time() ) {
		$state = array( 'count' => 0, 'since' => time() );
	}

	++$state['count'];

	// Reaching the limit restarts the clock, so the lock lasts a full window from the last failure that earned it.
	if ( PCLE_LOGIN_MAX_FAILURES === $state['count'] ) {
		$state['since'] = time();
	}

	set_transient( $key, $state, PCLE_LOGIN_WINDOW );
}

/**
 * Refuses while locked, whatever the password turned out to be.
 *
 * @param WP_User|WP_Error|null $user     Result so far.
 * @param string                $username Name as typed.
 * @return WP_User|WP_Error|null
 */
function pcle_login_guard( $user, $username ) {
	if ( '' === (string) $username ) {
		return $user;
	}

	$left = pcle_login_locked_for( $username );

	if ( $left > 0 ) {
		return new WP_Error(
			'pcle_login_locked',
			/* translators: %d: minutes. */
			sprintf( _n( 'Too many wrong passwords. Try again in %d minute, or use "Forgot your password?".', 'Too many wrong passwords. Try again in %d minutes, or use "Forgot your password?".', max( 1, (int) ceil( $left / 60 ) ), 'platform-cle' ), max( 1, (int) ceil( $left / 60 ) ) ),
			array( 'status' => 429, 'retry_after' => $left )
		);
	}

	return $user;
}
/*
 * Late, not first. WordPress's own checks (priority 20) ignore an error an
 * earlier filter returned and decide for themselves, so a guard at the front
 * would be overridden. At 98 it has the last word, and the right password
 * during a lock is turned into the refusal.
 */
add_filter( 'authenticate', 'pcle_login_guard', 98, 2 );

/**
 * Makes "no such user" and "wrong password" the same answer.
 *
 * @param WP_User|WP_Error|null $user Result.
 * @return WP_User|WP_Error|null
 */
function pcle_login_uniform_failure( $user, $username = '' ) {
	// A success clears the count. wp_login only fires for cookie sign-in, not for the token route.
	if ( $user instanceof WP_User && '' !== (string) $username ) {
		delete_transient( pcle_login_throttle_key( $username ) );
	}

	if ( is_wp_error( $user ) && array_intersect( $user->get_error_codes(), array( 'invalid_username', 'incorrect_password', 'invalid_email' ) ) ) {
		return new WP_Error( 'pcle_login_failed', __( 'Invalid username or password.', 'platform-cle' ) );
	}

	return $user;
}
add_filter( 'authenticate', 'pcle_login_uniform_failure', 99, 2 );

/**
 * Counts a failed sign-in, unless it was refused for being locked (which would extend the lock forever).
 *
 * @param string        $username Name as typed.
 * @param WP_Error|null $error    The failure.
 */
function pcle_login_on_failure( $username, $error = null ) {
	if ( '' === (string) $username || ( $error instanceof WP_Error && in_array( 'pcle_login_locked', $error->get_error_codes(), true ) ) ) {
		return;
	}

	pcle_login_record_failure( $username );
}
add_action( 'wp_login_failed', 'pcle_login_on_failure', 10, 2 );

/**
 * A success clears the count.
 *
 * @param string  $login Login name.
 * @param WP_User $user  User.
 */
function pcle_login_on_success( $login, $user ) {
	delete_transient( pcle_login_throttle_key( $login ) );
	delete_transient( pcle_login_throttle_key( $user->user_email ) );
}
add_action( 'wp_login', 'pcle_login_on_success', 10, 2 );
