<?php
/**
 * Plan events: a history of who held which plan, and the monthly count built on it.
 *
 * A plan is stored as "this person holds plan X until D" (plans.php), which is
 * the present only: when it changes, the earlier fact is gone. The question
 * "how many active subscribers did we have last March?" needs that history, so
 * every change to what someone holds is recorded here as it happens: a
 * snapshot of plan and end date, with where the change came from.
 *
 * Because a snapshot carries its own end date, nothing has to be logged when a
 * plan simply runs out. "Was active on the 31st" is "the latest snapshot at
 * that moment, and its end date had not passed". So there is no cron job, and a
 * month can be recomputed at any time.
 *
 * History starts the day this was installed. Whoever already held a plan is
 * recorded then, as a baseline; earlier months are not known and are not shown.
 *
 * @package Platform_CLE
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** The most months the report looks back. */
const PCLE_SUBSCRIBER_REPORT_MAX_MONTHS = 36;

/**
 * Who a change is attributed to: 'paypal' while a subscription is being
 * applied, otherwise 'manual' (an administrator, or the plan screens).
 *
 * @param string|null $set A source to switch to, or null to read.
 * @return string
 */
function pcle_plan_event_source( $set = null ) {
	static $source = 'manual';

	if ( null === $set ) {
		return $source;
	}

	// Setting hands back what it was, so a caller can put it back.
	$was    = $source;
	$source = $set;

	return $was;
}

/**
 * Records a snapshot of what someone holds.
 *
 * @param int    $user_id User ID.
 * @param string $event   What happened: granted, changed, extended, shortened, removed, baseline, billing_*.
 * @param string $plan_id Plan held, or '' for none.
 * @param string $until   End date 'Y-m-d', or '' for none.
 * @param bool   $by_state Skip if the latest snapshot already says the same plan and date.
 * @return bool Whether a row was written.
 */
function pcle_log_plan_event( $user_id, $event, $plan_id, $until, $by_state = true ) {
	global $wpdb;

	$table   = pcle_plan_events_table();
	$user_id = (int) $user_id;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
	$last = $wpdb->get_row( $wpdb->prepare( "SELECT event, plan_id, until_date FROM {$table} WHERE user_id = %d ORDER BY id DESC LIMIT 1", $user_id ), ARRAY_A );

	if ( $by_state && $last && (string) $last['plan_id'] === (string) $plan_id && (string) $last['until_date'] === (string) $until ) {
		return false;
	}

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
	$wpdb->insert(
		$table,
		array(
			'user_id'     => $user_id,
			'event'       => substr( (string) $event, 0, 40 ),
			'plan_id'     => substr( (string) $plan_id, 0, 64 ),
			'source'      => 'paypal' === pcle_plan_event_source() ? 'paypal' : 'manual',
			'until_date'  => '' === (string) $until ? null : $until,
			'occurred_at' => gmdate( 'Y-m-d H:i:s' ),
		),
		array( '%d', '%s', '%s', '%s', '%s', '%s' )
	);

	return true;
}

/**
 * Hooked after a plan is set: names what kind of change it was and records it.
 *
 * @param int    $user_id  User ID.
 * @param string $plan_id  New plan id, or ''.
 * @param string $until    New end date, or ''.
 * @param string $old_plan Plan held before, or ''.
 * @param string $old_until End date before, or ''.
 */
function pcle_on_user_plan_set( $user_id, $plan_id, $until, $old_plan, $old_until ) {
	if ( '' === (string) $plan_id ) {
		$event = 'removed';
	} elseif ( '' === (string) $old_plan ) {
		$event = 'granted';
	} elseif ( $old_plan !== (string) $plan_id ) {
		$event = 'changed';
	} elseif ( '' === (string) $until || ( '' !== (string) $old_until && $until > $old_until ) ) {
		$event = 'extended';
	} else {
		$event = 'shortened';
	}

	pcle_log_plan_event( $user_id, $event, (string) $plan_id, (string) $until );
}
add_action( 'pcle_user_plan_set', 'pcle_on_user_plan_set', 10, 5 );

/**
 * A subscription's status changing is worth a row of its own (cancelled,
 * suspended, ...), even when the dates did not move.
 *
 * @param int    $user_id User ID.
 * @param string $status  PayPal status.
 */
function pcle_on_billing_changed( $user_id, $status ) {
	global $wpdb;

	$table = pcle_plan_events_table();
	$label = 'billing_' . strtolower( (string) $status );

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
	$last = $wpdb->get_var( $wpdb->prepare( "SELECT event FROM {$table} WHERE user_id = %d AND event LIKE %s ORDER BY id DESC LIMIT 1", (int) $user_id, 'billing\_%' ) );

	if ( $last === $label ) {
		return;
	}

	$previous = pcle_plan_event_source( 'paypal' );
	pcle_log_plan_event(
		$user_id,
		$label,
		(string) get_user_meta( $user_id, PCLE_USER_PLAN_META, true ),
		(string) get_user_meta( $user_id, PCLE_USER_PLAN_UNTIL_META, true ),
		false
	);
	pcle_plan_event_source( $previous );
}
add_action( 'pcle_billing_changed', 'pcle_on_billing_changed', 10, 2 );

/**
 * A deleted person's history goes with them, as their other records do.
 *
 * @param int $user_id User ID.
 */
function pcle_delete_plan_events_for_user( $user_id ) {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
	$wpdb->delete( pcle_plan_events_table(), array( 'user_id' => (int) $user_id ), array( '%d' ) );
}
add_action( 'deleted_user', 'pcle_delete_plan_events_for_user' );

/**
 * Records everyone who already holds a plan, once, when this is first installed.
 *
 * @return int Rows written.
 */
function pcle_seed_plan_events() {
	global $wpdb;

	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
	if ( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . pcle_plan_events_table() ) > 0 ) {
		return 0;
	}

	$written = 0;

	foreach ( get_users( array( 'meta_key' => PCLE_USER_PLAN_META, 'fields' => 'ID' ) ) as $user_id ) { // phpcs:ignore WordPress.DB.SlowDBQuery
		$written += pcle_log_plan_event(
			(int) $user_id,
			'baseline',
			(string) get_user_meta( $user_id, PCLE_USER_PLAN_META, true ),
			(string) get_user_meta( $user_id, PCLE_USER_PLAN_UNTIL_META, true ),
			false
		) ? 1 : 0;
	}

	return $written;
}

/* =========================================================================
 * THE MONTHLY REPORT
 * ========================================================================= */

/**
 * What each month looked like at its end.
 *
 * "Active" is holding a plan whose end date had not passed at that moment. The
 * month still in progress is measured as of now and marked partial.
 *
 * @param int $max_months How far back, at most.
 * @return array{months:array,plans:array,since:string}
 */
function pcle_subscriber_report( $max_months = 24 ) {
	global $wpdb;

	$max_months = max( 1, min( PCLE_SUBSCRIBER_REPORT_MAX_MONTHS, (int) $max_months ) );
	$table      = pcle_plan_events_table();
	$tz         = wp_timezone();

	// Only people who still exist: a deleted account is not a subscriber.
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table.
	$rows = $wpdb->get_results( "SELECT e.user_id, e.event, e.plan_id, e.source, e.until_date, e.occurred_at FROM {$table} e INNER JOIN {$wpdb->users} u ON u.ID = e.user_id ORDER BY e.user_id, e.id", ARRAY_A );

	$by_user = array();
	$first   = null;

	foreach ( $rows as $row ) {
		$row['ts']                    = (int) strtotime( $row['occurred_at'] . ' UTC' );
		$by_user[ $row['user_id'] ][] = $row;
		$first                        = null === $first ? $row['ts'] : min( $first, $row['ts'] );
	}

	$plans = array_map( fn( $p ) => array( 'id' => $p['id'], 'name' => $p['name'] ), pcle_get_plans() );

	if ( null === $first ) {
		return array( 'months' => array(), 'plans' => $plans, 'since' => '' );
	}

	// The instants to measure: the end of each month from the first event's, and now.
	$now      = time();
	$cursor   = ( new DateTimeImmutable( '@' . $first ) )->setTimezone( $tz )->modify( 'first day of this month' )->setTime( 0, 0 );
	$current  = ( new DateTimeImmutable( '@' . $now ) )->setTimezone( $tz )->modify( 'first day of this month' )->setTime( 0, 0 );
	$starts   = array();

	while ( $cursor <= $current ) {
		$starts[] = $cursor;
		$cursor   = $cursor->modify( 'first day of next month' );
	}

	$starts = array_slice( $starts, -$max_months );

	$state_at = function ( $events, $ts, $day ) {
		$held = null;

		foreach ( $events as $event ) {
			if ( $event['ts'] > $ts ) {
				break;
			}
			$held = $event;
		}

		if ( ! $held || '' === $held['plan_id'] ) {
			return null;
		}

		if ( null !== $held['until_date'] && '' !== $held['until_date'] && $held['until_date'] < $day ) {
			return null;
		}

		return $held;
	};

	$months   = array();
	$previous = null; // user_id => true, active at the previous measurement.

	// Who was active just before the first month shown, so "started" is honest for it.
	if ( count( $starts ) > 0 ) {
		$before_ts  = $starts[0]->getTimestamp() - 1;
		$before_day = ( new DateTimeImmutable( '@' . $before_ts ) )->setTimezone( $tz )->format( 'Y-m-d' );
		$previous   = array();

		foreach ( $by_user as $uid => $events ) {
			if ( $state_at( $events, $before_ts, $before_day ) ) {
				$previous[ $uid ] = true;
			}
		}
	}

	foreach ( $starts as $start ) {
		$end     = $start->modify( 'last day of this month' )->setTime( 23, 59, 59 );
		$partial = $end->getTimestamp() > $now;
		$at      = $partial ? $now : $end->getTimestamp();
		$day     = ( new DateTimeImmutable( '@' . $at ) )->setTimezone( $tz )->format( 'Y-m-d' );

		$active  = array();
		$paid    = 0;
		$by_plan = array();

		foreach ( $by_user as $uid => $events ) {
			$held = $state_at( $events, $at, $day );

			if ( ! $held ) {
				continue;
			}

			$active[ $uid ] = true;
			if ( 'paypal' === $held['source'] ) {
				++$paid;
			}
			$by_plan[ $held['plan_id'] ] = ( $by_plan[ $held['plan_id'] ] ?? 0 ) + 1;
		}

		$months[] = array(
			'month'   => $start->format( 'Y-m' ),
			'partial' => $partial,
			'active'  => count( $active ),
			'paid'    => $paid,
			'manual'  => count( $active ) - $paid,
			'started' => count( array_diff_key( $active, $previous ) ),
			'ended'   => count( array_diff_key( $previous, $active ) ),
			'by_plan' => $by_plan,
		);

		$previous = $active;
	}

	return array(
		'months' => $months,
		'plans'  => $plans,
		'since'  => wp_date( 'Y-m-d', $first ),
	);
}

/**
 * The report as CSV rows, header first.
 *
 * @param array $report Result of pcle_subscriber_report().
 * @return array<int,array<int,string>>
 */
function pcle_subscriber_report_csv( $report ) {
	$header = array( 'Month', 'Active subscribers', 'Paying via PayPal', 'Granted by hand', 'Started', 'Ended' );

	foreach ( $report['plans'] as $plan ) {
		$header[] = pcle_csv_safe( $plan['name'] );
	}

	$rows = array( $header );

	foreach ( $report['months'] as $m ) {
		$row = array(
			$m['month'] . ( $m['partial'] ? ' (so far)' : '' ),
			(string) $m['active'],
			(string) $m['paid'],
			(string) $m['manual'],
			(string) $m['started'],
			(string) $m['ended'],
		);

		foreach ( $report['plans'] as $plan ) {
			$row[] = (string) ( $m['by_plan'][ $plan['id'] ] ?? 0 );
		}

		$rows[] = $row;
	}

	return $rows;
}

/**
 * Registers GET /reports/subscribers and /reports/subscribers/csv.
 */
function pcle_register_subscriber_report_routes() {
	$admin = fn() => current_user_can( 'manage_options' );

	register_rest_route(
		'platform-cle/v1',
		'/reports/subscribers',
		array(
			'methods'             => 'GET',
			'permission_callback' => $admin,
			'callback'            => fn( $request ) => rest_ensure_response( pcle_subscriber_report( (int) ( $request['months'] ?: 24 ) ) ),
			'args'                => array(
				'months' => array(
					'type'    => 'integer',
					'default' => 24,
				),
			),
		)
	);

	register_rest_route(
		'platform-cle/v1',
		'/reports/subscribers/csv',
		array(
			'methods'             => 'GET',
			'permission_callback' => $admin,
			'callback'            => fn() => rest_ensure_response(
				array(
					'filename' => sprintf( 'subscribers-%s.csv', gmdate( 'Y-m-d' ) ),
					'rows'     => pcle_subscriber_report_csv( pcle_subscriber_report( PCLE_SUBSCRIBER_REPORT_MAX_MONTHS ) ),
				)
			),
		)
	);
}
add_action( 'rest_api_init', 'pcle_register_subscriber_report_routes' );
