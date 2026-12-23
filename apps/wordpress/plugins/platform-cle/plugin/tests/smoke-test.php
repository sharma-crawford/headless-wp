<?php
/**
 * Platform CLE — dependency-free smoke tests.
 *
 * Boots WordPress, creates isolated fixtures, asserts the critical paths
 * (access control, enrollment, progress, protected files, REST guard), then
 * cleans everything up. No PHPUnit / composer required.
 *
 * Exit code is non-zero on failure, so it can gate CI later.
 *
 * Usage (from the site root, with Local's socket):
 *   php -d mysqli.default_socket=<sock> wp-content/plugins/platform-cle/tests/smoke-test.php
 *
 * @package Platform_CLE
 */

if ( 'cli' !== php_sapi_name() ) {
	exit( 'Run from CLI only.' );
}

// Load WordPress.
$dir = __DIR__;
while ( '/' !== $dir && ! file_exists( $dir . '/wp-load.php' ) ) {
	$dir = dirname( $dir );
}
if ( ! file_exists( $dir . '/wp-load.php' ) ) {
	fwrite( STDERR, "wp-load.php not found\n" );
	exit( 2 );
}
require $dir . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

/* ------------------------------------------------------------------ */
/* Tiny assertion framework                                            */
/* ------------------------------------------------------------------ */

$GLOBALS['pcle_t'] = array(
	'pass' => 0,
	'fail' => 0,
);

function pcle_ok( $cond, $msg ) {
	if ( $cond ) {
		$GLOBALS['pcle_t']['pass']++;
		return;
	}
	$GLOBALS['pcle_t']['fail']++;
	echo "  \033[31mFAIL\033[0m  {$msg}\n";
}

function pcle_eq( $actual, $expected, $msg ) {
	pcle_ok(
		$actual === $expected,
		$msg . ' (got ' . var_export( $actual, true ) . ', expected ' . var_export( $expected, true ) . ')'
	);
}

function pcle_section( $name ) {
	echo "\n{$name}\n";
}

// Capture outgoing mail instead of sending it (no MTA on dev; keeps tests quiet).
$GLOBALS['pcle_mail'] = array();
add_filter(
	'pre_wp_mail',
	function ( $null, $atts ) {
		// An earlier filter that already answered (the Resend sender) keeps its answer.
		if ( null !== $null ) {
			return $null;
		}
		$GLOBALS['pcle_mail'][] = $atts;
		return true;
	},
	10,
	2
);

/* ------------------------------------------------------------------ */
/* Fixtures                                                            */
/* ------------------------------------------------------------------ */

function pcle_make_post( $type, $title, $meta = array(), $content = '' ) {
	$id = wp_insert_post(
		array(
			'post_type'    => $type,
			'post_title'   => $title,
			'post_content' => $content,
			'post_status'  => 'publish',
		)
	);
	update_post_meta( $id, '_pcle_test', 1 );
	foreach ( $meta as $k => $v ) {
		update_post_meta( $id, $k, $v );
	}
	return (int) $id;
}

$created_posts   = array();
$created_users   = array();
$created_files   = array();

/**
 * Deletes everything the run created. Safe to call more than once.
 *
 * Registered as a shutdown function as well as called at the end, because
 * the end is not always reached: a fatal error or an uncaught exception
 * part-way through used to leave that run's programmes, posts and accounts in
 * the database. They then sat first in lists the e2e suite reads — "the first
 * published programme" became a test fixture with no quiz — and failed tests
 * that had nothing to do with the crash.
 */
function pcle_smoke_teardown() {
	static $done = false;

	if ( $done ) {
		return;
	}
	$done = true;

	// The plans section replaces the site's plans; put the real ones back.
	if ( array_key_exists( 'pcle_plans_backup', $GLOBALS ) ) {
		update_option( PCLE_PLANS_OPTION, $GLOBALS['pcle_plans_backup'], false );
	}
	foreach ( $GLOBALS['created_posts'] ?? array() as $pid ) {
		wp_delete_post( $pid, true );
	}
	foreach ( $GLOBALS['created_users'] ?? array() as $uid ) {
		wp_delete_user( $uid );
	}
	foreach ( $GLOBALS['created_files'] ?? array() as $f ) {
		if ( file_exists( $f ) ) {
			unlink( $f );
		}
	}
	if ( ! empty( $GLOBALS['pdir'] ) ) {
		@rmdir( $GLOBALS['pdir'] ); // phpcs:ignore
	}
}
register_shutdown_function( 'pcle_smoke_teardown' );

/**
 * Deletes what an EARLIER run left behind, before this one starts.
 *
 * The teardown above only knows what this run created, and a run that is
 * killed (Ctrl-C, a container stopped, a CI timeout) never reaches it: no
 * shutdown function runs. Those leftovers used to stay for good — on one
 * machine "TEST Program A" from a run weeks earlier was the first published
 * programme, and two e2e tests that read "the first published programme"
 * failed against it.
 *
 * Only what this file marks as its own: posts carrying `_pcle_test`, and
 * accounts whose email is `test+…@example.test`, a shape nothing else uses
 * (the demo seeder and the e2e suite both write `name@example.test`).
 */
function pcle_smoke_sweep_leftovers() {
	global $wpdb;

	$posts = get_posts(
		array(
			'post_type'   => array_values( get_post_types() ),
			'post_status' => 'any',
			'numberposts' => -1,
			'meta_key'    => '_pcle_test', // phpcs:ignore WordPress.DB.SlowDBQuery
			'fields'      => 'ids',
		)
	);

	foreach ( $posts as $pid ) {
		wp_delete_post( $pid, true );
	}

	$users = $wpdb->get_col(
		$wpdb->prepare(
			"SELECT ID FROM {$wpdb->users} WHERE user_email LIKE %s AND user_email LIKE %s",
			$wpdb->esc_like( 'test+' ) . '%',
			'%' . $wpdb->esc_like( '@example.test' )
		)
	);

	foreach ( $users as $uid ) {
		wp_delete_user( (int) $uid );
	}

	if ( $posts || $users ) {
		printf( "Swept %d post(s) and %d account(s) left by an earlier run.\n", count( $posts ), count( $users ) );
	}
}
pcle_smoke_sweep_leftovers();

// Program A (student enrolled) → Unit → Module; plus a Case Update.
$prog_a  = pcle_make_post( 'pcle_program', 'TEST Program A' );
$prog_b  = pcle_make_post( 'pcle_program', 'TEST Program B' );
$unit    = pcle_make_post( 'pcle_unit', 'TEST Unit 1', array( '_pcle_program_id' => $prog_a ) );
$module  = pcle_make_post( 'pcle_module', 'TEST Module 1', array( '_pcle_unit_id' => $unit ) );
$module2 = pcle_make_post( 'pcle_module', 'TEST Module 2', array( '_pcle_unit_id' => $unit ) );
$case    = pcle_make_post( 'pcle_case_update', 'TEST Case Update' );

// A scenario carrying a model answer, so we can assert it never reaches a
// reader without access to the program it belongs to.
$scenario = pcle_make_post(
	'pcle_scenario',
	'TEST Scenario',
	array( '_pcle_module_id' => $module ),
	'The prompt. [pcle_model_answer]PCLE_SECRET_ANSWER[/pcle_model_answer]'
);
$created_posts = array( $prog_a, $prog_b, $unit, $module, $module2, $case, $scenario );

/**
 * Creates a throwaway CLE student.
 *
 * @return int User ID.
 */
function pcle_make_student() {
	return wp_insert_user(
		array(
			'user_login' => 'pcle_test_student_' . wp_generate_password( 5, false ),
			'user_email' => 'test+' . wp_generate_password( 6, false ) . '@example.test',
			'user_pass'  => wp_generate_password( 20 ),
			'role'       => 'pcle_student',
		)
	);
}

// A student enrolled in Program A only, and an admin.
$student         = pcle_make_student();
$created_users[] = $student;
pcle_enroll_user( $prog_a, $student );

// A student enrolled in NOTHING — the "has an account but hasn't paid /
// isn't in this cohort" case. They hold view_cle_content and
// reveal_model_answers by virtue of the role, so they are the sharpest test
// of whether access is really decided by enrollment.
$outsider        = pcle_make_student();
$created_users[] = $outsider;

$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
$admin  = $admins ? (int) $admins[0] : 0;

echo "Platform CLE smoke tests\n======================";

/* ------------------------------------------------------------------ */
/* 1) Access control (per program)                                    */
/* ------------------------------------------------------------------ */
pcle_section( '# Access control' );
pcle_eq( pcle_can_access_post( $prog_a, 0 ), false, 'anonymous cannot access a program' );
pcle_eq( pcle_can_access_post( $prog_a, $admin ), true, 'staff can access any program' );
pcle_eq( pcle_can_access_post( $prog_a, $student ), true, 'enrolled student can access their program' );
pcle_eq( pcle_can_access_post( $module, $student ), true, 'enrolled student can access a module in their program' );
pcle_eq( pcle_can_access_post( $prog_b, $student ), false, 'student cannot access a program they are NOT enrolled in' );
pcle_eq( pcle_can_access_post( $case, $student ), true, 'case updates are visible to any participant' );

/* ------------------------------------------------------------------ */
/* 2) Enrollment                                                      */
/* ------------------------------------------------------------------ */
pcle_section( '# Enrollment' );
pcle_eq( pcle_is_enrolled( $prog_a, $student ), true, 'is_enrolled true after enroll' );
pcle_eq( pcle_is_enrolled( $prog_b, $student ), false, 'is_enrolled false for other program' );
pcle_eq( in_array( $prog_a, pcle_get_enrolled_programs( $student ), true ), true, 'enrolled programs list contains program A' );
pcle_eq( pcle_enroll_user( $module, $student ), false, 'cannot enroll into a non-program id' );
pcle_unenroll_user( $prog_a, $student );
pcle_eq( pcle_is_enrolled( $prog_a, $student ), false, 'unenroll removes enrollment' );
pcle_enroll_user( $prog_a, $student ); // restore for later tests
pcle_eq( pcle_user_is_staff( $admin ), true, 'admin is staff' );
pcle_eq( pcle_user_is_staff( $student ), false, 'student is not staff' );

/* ------------------------------------------------------------------ */
/* 3) Progress                                                        */
/* ------------------------------------------------------------------ */
pcle_section( '# Progress' );
pcle_eq( pcle_mark_module_complete( $prog_a, $student ), false, 'cannot mark a non-module complete' );
pcle_mark_module_complete( $module, $student );
pcle_eq( pcle_is_module_complete( $module, $student ), true, 'module marked complete' );
$wp = pcle_get_unit_progress( $unit, $student );
pcle_eq( $wp['total'], 2, 'unit has 2 modules' );
pcle_eq( $wp['completed'], 1, 'unit shows 1 completed' );
pcle_eq( $wp['percent'], 50, 'unit progress is 50%' );
$pp = pcle_get_program_progress( $prog_a, $student );
pcle_eq( $pp['completed'], 1, 'program shows 1 completed' );
pcle_eq( $pp['total'], 2, 'program total is 2' );
pcle_mark_module_complete( $module2, $student );
pcle_eq( pcle_get_unit_progress( $unit, $student )['percent'], 100, 'unit is 100% after both modules' );
pcle_unmark_module_complete( $module, $student );
pcle_eq( pcle_is_module_complete( $module, $student ), false, 'unmark removes completion' );

/* ------------------------------------------------------------------ */
/* 4) Relationships                                                   */
/* ------------------------------------------------------------------ */
pcle_section( '# Relationships' );
pcle_eq( pcle_get_program_for_post( $module ), $prog_a, 'get_program_for_post walks module → program' );
pcle_eq( pcle_get_program_for_post( $unit ), $prog_a, 'get_program_for_post walks unit → program' );
pcle_eq( pcle_get_program_for_post( $case ), 0, 'case update has no program' );
pcle_eq( count( pcle_get_modules( $unit ) ), 2, 'unit has 2 child modules' );
pcle_eq( count( pcle_get_units( $prog_a ) ), 1, 'program A has 1 unit' );

/* ------------------------------------------------------------------ */
/* 5) Protected files                                                 */
/* ------------------------------------------------------------------ */
pcle_section( '# Protected files' );
$up = wp_get_upload_dir();

// Protected attachment.
$pdir = $up['basedir'] . '/pcle-protected/testfix';
wp_mkdir_p( $pdir );
$pfile = $pdir . '/brief.txt';
file_put_contents( $pfile, 'secret' );
$created_files[] = $pfile;
$patt = wp_insert_attachment(
	array( 'post_mime_type' => 'text/plain', 'post_status' => 'inherit', 'post_parent' => $module ),
	$pfile,
	$module
);
update_post_meta( $patt, '_wp_attached_file', 'pcle-protected/testfix/brief.txt' );
$created_posts[] = $patt;

// Public attachment.
$ufile = $up['basedir'] . '/pcle-test-public.txt';
file_put_contents( $ufile, 'public' );
$created_files[] = $ufile;
$uatt = wp_insert_attachment(
	array( 'post_mime_type' => 'text/plain', 'post_status' => 'inherit' ),
	$ufile
);
update_post_meta( $uatt, '_wp_attached_file', 'pcle-test-public.txt' );
$created_posts[] = $uatt;

pcle_eq( pcle_is_protected_attachment( $patt ), true, 'file in pcle-protected/ is detected as protected' );
pcle_eq( pcle_is_protected_attachment( $uatt ), false, 'file in uploads root is NOT protected' );
pcle_ok( false !== strpos( pcle_protected_file_url( $patt ), 'pcle_download=' . $patt ), 'protected file URL uses the guarded endpoint' );
pcle_ok( false !== strpos( wp_get_attachment_url( $patt ), 'pcle_download=' ), 'wp_get_attachment_url is rewritten for protected files' );
pcle_eq( strpos( wp_get_attachment_url( $uatt ), 'pcle_download=' ), false, 'wp_get_attachment_url is untouched for public files' );

/* ------------------------------------------------------------------ */
/* 6) REST guard (per program)                                        */
/* ------------------------------------------------------------------ */
pcle_section( '# REST guard' );
function pcle_rest_status( $uid, $route ) {
	wp_set_current_user( $uid );
	return rest_do_request( new WP_REST_Request( 'GET', $route ) )->get_status();
}
pcle_eq( pcle_rest_status( 0, "/wp/v2/pcle_program/{$prog_a}" ), 401, 'anon REST read → 401' );
pcle_eq( pcle_rest_status( $student, "/wp/v2/pcle_program/{$prog_a}" ), 200, 'enrolled student REST read → 200' );
pcle_eq( pcle_rest_status( $student, "/wp/v2/pcle_program/{$prog_b}" ), 403, 'non-enrolled student REST read → 403' );
pcle_eq( pcle_rest_status( $admin, "/wp/v2/pcle_program/{$prog_b}" ), 200, 'staff REST read → 200' );
wp_set_current_user( 0 );

/*
 * User enumeration. Core answers /wp/v2/users for anyone, so the status alone
 * is not the assertion: an empty list is also a 200, and a user with no
 * published posts is refused by core whether or not our guard exists. Assert
 * the error code too, so this fails if the guard is ever removed and core's
 * own, laxer answer takes over.
 */
$anon_users = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/users' ) );
pcle_eq( $anon_users->get_status(), 401, 'anon user listing → 401' );
pcle_eq( $anon_users->as_error()->get_error_code(), 'pcle_rest_forbidden', 'the refusal is ours, not core listing published authors' );

$anon_user = rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/users/{$admin}" ) );
pcle_eq( $anon_user->get_status(), 401, 'anon single user read → 401' );
pcle_eq( $anon_user->as_error()->get_error_code(), 'pcle_rest_forbidden', 'single user read is refused by the guard too' );

pcle_eq( pcle_rest_status( $student, '/wp/v2/users' ), 200, 'signed-in participant user listing → 200' );
pcle_eq( pcle_rest_status( $student, "/wp/v2/users/{$student}" ), 200, 'signed-in participant reads their own user → 200' );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
/* 7) REST: my-training                                               */
/* ------------------------------------------------------------------ */
pcle_section( '# REST my-training' );
function pcle_rest_my_training( $uid ) {
	wp_set_current_user( $uid );
	return rest_do_request( new WP_REST_Request( 'GET', '/platform-cle/v1/my-training' ) );
}

$anon_res = pcle_rest_my_training( 0 );
pcle_eq( $anon_res->get_status(), 401, 'anonymous my-training request → 401' );

$student_res  = pcle_rest_my_training( $student );
$student_data = $student_res->get_data();
pcle_eq( $student_res->get_status(), 200, 'enrolled student my-training request → 200' );
pcle_eq( count( $student_data['programs'] ), 1, 'student sees only their enrolled program' );
pcle_eq( $student_data['programs'][0]['id'], $prog_a, 'student sees Program A' );
pcle_eq( $student_data['programs'][0]['title'], 'TEST Program A', 'program title is present' );
pcle_eq( $student_data['programs'][0]['progress']['total'], 2, 'program progress total is 2 modules' );
pcle_eq( $student_data['programs'][0]['progress']['completed'], 1, 'program progress completed matches earlier fixture state (module2 completed)' );
pcle_eq( $student_data['programs'][0]['progress']['percentage'], 50, 'program progress percentage matches completed/total' );
pcle_ok( ! isset( $student_data['programs'][0]['post_type'] ), 'response does not leak raw WP_Post fields' );
pcle_ok( is_string( $student_data['programs'][0]['excerpt'] ), 'each program carries a plain-text excerpt for its card' );
pcle_ok( false === strpos( $student_data['programs'][0]['excerpt'], '<' ), 'the excerpt is plain text, not markup' );

$admin_res  = pcle_rest_my_training( $admin );
$admin_data = $admin_res->get_data();
pcle_eq( $admin_res->get_status(), 200, 'staff my-training request → 200' );
pcle_ok( count( $admin_data['programs'] ) >= 2, 'staff sees all programs, not just enrolled ones' );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
/* 8) REST guard: collection listings                                 */
/* ------------------------------------------------------------------ */
/*
 * The per-item guard (section 6) is not enough on its own: /wp/v2/pcle_module
 * without an ID is a different route, and answering it with "is this a
 * participant?" hands the whole curriculum to anyone holding a student
 * account. These assert that a listing is narrowed to what the reader is
 * actually enrolled in.
 */
pcle_section( '# REST guard (collections)' );

/**
 * Requests a collection route and returns the post IDs it yielded, or the
 * HTTP status when the request was refused outright.
 *
 * @param int    $uid   User to run as (0 = anonymous).
 * @param string $route REST route.
 * @return int[]|int
 */
function pcle_rest_collection( $uid, $route ) {
	wp_set_current_user( $uid );
	$request = new WP_REST_Request( 'GET', $route );
	$request->set_param( 'per_page', 100 );
	$response = rest_do_request( $request );

	if ( 200 !== $response->get_status() ) {
		return $response->get_status();
	}

	return wp_list_pluck( $response->get_data(), 'id' );
}

/**
 * Number of items a listing returned, or the refusal status.
 *
 * @param int[]|int $result Result of pcle_rest_collection().
 * @return int
 */
function pcle_rest_count( $result ) {
	return is_array( $result ) ? count( $result ) : $result;
}

pcle_eq( pcle_rest_collection( 0, '/wp/v2/pcle_program' ), 401, 'anonymous program listing → 401' );

$student_programs = pcle_rest_collection( $student, '/wp/v2/pcle_program' );
pcle_ok( is_array( $student_programs ) && in_array( $prog_a, $student_programs, true ), 'student listing includes their enrolled program' );
pcle_ok( is_array( $student_programs ) && ! in_array( $prog_b, $student_programs, true ), 'student listing EXCLUDES a program they are not enrolled in' );

$student_modules = pcle_rest_collection( $student, '/wp/v2/pcle_module' );
pcle_ok( is_array( $student_modules ) && in_array( $module, $student_modules, true ), 'student listing includes modules of their own program' );

pcle_eq( pcle_rest_count( pcle_rest_collection( $outsider, '/wp/v2/pcle_module' ) ), 0, 'student enrolled in nothing gets an empty module listing' );
pcle_eq( pcle_rest_count( pcle_rest_collection( $outsider, '/wp/v2/pcle_scenario' ) ), 0, 'student enrolled in nothing gets an empty scenario listing' );
pcle_eq( pcle_rest_count( pcle_rest_collection( $outsider, '/wp/v2/pcle_program' ) ), 0, 'student enrolled in nothing gets an empty program listing' );

$admin_programs = pcle_rest_collection( $admin, '/wp/v2/pcle_program' );
pcle_ok( is_array( $admin_programs ) && in_array( $prog_b, $admin_programs, true ), 'staff listing still sees every program' );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
/* 9) Model answers                                                   */
/* ------------------------------------------------------------------ */
/*
 * reveal_model_answers comes with the student role, so the capability alone
 * says nothing about whether this reader belongs in this program.
 */
pcle_section( '# Model answers' );

/**
 * Renders a post's content as a given user, the way the_content would.
 *
 * @param int $uid     User to run as (0 = anonymous).
 * @param int $post_id Post to render.
 * @return string Rendered HTML.
 */
function pcle_render_as( $uid, $post_id ) {
	wp_set_current_user( $uid );

	$post            = get_post( $post_id );
	$GLOBALS['post'] = $post;
	setup_postdata( $post );

	$html = apply_filters( 'the_content', $post->post_content );

	$GLOBALS['post'] = null;
	return $html;
}

pcle_ok( false !== strpos( pcle_render_as( $student, $scenario ), 'PCLE_SECRET_ANSWER' ), 'enrolled student still sees the model answer' );
pcle_ok( false !== strpos( pcle_render_as( $admin, $scenario ), 'PCLE_SECRET_ANSWER' ), 'staff still sees the model answer' );
pcle_ok( false === strpos( pcle_render_as( $outsider, $scenario ), 'PCLE_SECRET_ANSWER' ), 'student without access to the program does NOT receive the model answer' );
pcle_ok( false === strpos( pcle_render_as( 0, $scenario ), 'PCLE_SECRET_ANSWER' ), 'anonymous does not receive the model answer' );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
/* 10) Curriculum endpoints                                           */
/* ------------------------------------------------------------------ */
pcle_section( '# Curriculum endpoints' );

/**
 * Runs a curriculum route as a user.
 *
 * @param int    $uid   User to run as (0 = anonymous).
 * @param string $route REST route.
 * @return WP_REST_Response
 */
function pcle_rest_get( $uid, $route ) {
	wp_set_current_user( $uid );
	return rest_do_request( new WP_REST_Request( 'GET', $route ) );
}

// Access: the whole point of these routes is that enrollment is checked once.
foreach ( array( "/platform-cle/v1/programs/{$prog_a}", "/platform-cle/v1/units/{$unit}", "/platform-cle/v1/modules/{$module}" ) as $route ) {
	pcle_eq( pcle_rest_get( 0, $route )->get_status(), 401, "anonymous {$route} → 401" );
	pcle_eq( pcle_rest_get( $outsider, $route )->get_status(), 403, "non-enrolled {$route} → 403" );
	pcle_eq( pcle_rest_get( $student, $route )->get_status(), 200, "enrolled {$route} → 200" );
	pcle_eq( pcle_rest_get( $admin, $route )->get_status(), 200, "staff {$route} → 200" );
}

// A program the student is not enrolled in stays closed on the new routes too.
pcle_eq( pcle_rest_get( $student, "/platform-cle/v1/programs/{$prog_b}" )->get_status(), 403, 'enrolled student cannot open another program' );

// Wrong post type for the route, and a missing id, are both 404 — not a 200
// shaped from whatever post happened to carry that ID.
pcle_eq( pcle_rest_get( $student, "/platform-cle/v1/programs/{$module}" )->get_status(), 404, 'module id on the programs route → 404' );
pcle_eq( pcle_rest_get( $student, '/platform-cle/v1/modules/99999999' )->get_status(), 404, 'unknown id → 404' );

// Shape: a program carries its units, and each unit its modules and events.
$program_data = pcle_rest_get( $student, "/platform-cle/v1/programs/{$prog_a}" )->get_data();
pcle_eq( $program_data['id'], $prog_a, 'program response carries the id' );
pcle_eq( count( $program_data['units'] ), 1, 'program response carries its units' );
pcle_eq( count( $program_data['units'][0]['modules'] ), 2, 'unit carries its modules' );
pcle_ok( isset( $program_data['units'][0]['events'] ), 'unit carries an events list' );

// Progress is spelled the same way on every route that reports it.
$expected_progress_keys = array( 'completed', 'total', 'percentage' );
pcle_eq( array_keys( $program_data['progress'] ), $expected_progress_keys, 'program progress keys' );
pcle_eq( array_keys( $program_data['units'][0]['progress'] ), $expected_progress_keys, 'unit progress keys' );
$my_training_data = pcle_rest_my_training( $student );
pcle_eq( array_keys( $my_training_data->get_data()['programs'][0]['progress'] ), $expected_progress_keys, 'my-training progress keys match' );

// Module detail: breadcrumb refs, children, and the completion flag.
$module_data = pcle_rest_get( $student, "/platform-cle/v1/modules/{$module}" )->get_data();
pcle_eq( $module_data['unit']['id'], $unit, 'module response points at its unit' );
pcle_eq( $module_data['program']['id'], $prog_a, 'module response points at its program' );
pcle_eq( count( $module_data['scenarios'] ), 1, 'module carries its scenarios' );
pcle_eq( $module_data['completed'], pcle_is_module_complete( $module, $student ), 'module completion flag matches stored progress' );

/*
 * The model answer has to survive the trip through REST. The shortcode fails
 * closed when it cannot tell which post it is inside, so rendering without
 * the global post set up would strip answers from everyone, silently.
 */
pcle_ok( false !== strpos( $module_data['scenarios'][0]['content'], 'PCLE_SECRET_ANSWER' ), 'enrolled reader receives the model answer through the API' );

// Excerpts are built from stripped shortcodes, so a listing never carries an
// answer in plain text even where the reader is allowed to see the scenario.
$scenario_post = get_post( $scenario );
pcle_ok( false === strpos( pcle_rest_excerpt( $scenario_post ), 'PCLE_SECRET_ANSWER' ), 'excerpts do not carry model answers' );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
/* 11) Progress endpoint                                              */
/* ------------------------------------------------------------------ */
pcle_section( '# Progress endpoint' );

/**
 * Posts a progress toggle as a user.
 *
 * @param int  $uid       User to run as.
 * @param int  $module_id Module.
 * @param bool $completed Desired state.
 * @return WP_REST_Response
 */
function pcle_rest_post_progress( $uid, $module_id, $completed ) {
	wp_set_current_user( $uid );
	$request = new WP_REST_Request( 'POST', '/platform-cle/v1/progress' );
	$request->set_body_params(
		array(
			'module_id' => $module_id,
			'completed' => $completed,
		)
	);
	return rest_do_request( $request );
}

pcle_eq( pcle_rest_post_progress( 0, $module, true )->get_status(), 401, 'anonymous cannot record progress' );
pcle_eq( pcle_rest_post_progress( $outsider, $module, true )->get_status(), 403, 'a reader with no access cannot record progress against the module' );
pcle_eq( pcle_is_module_complete( $module, $outsider ), false, 'the refused write left no progress behind' );

// A participant's completion is their instructor's to record, not theirs.
$refused = pcle_rest_post_progress( $student, $module, true );
pcle_eq( $refused->get_status(), 403, 'an enrolled student cannot mark their own module complete' );
pcle_eq( $refused->get_data()['code'], 'pcle_marked_by_instructor', 'and is told who does' );
pcle_eq( pcle_is_module_complete( $module, $student ), false, 'nothing was recorded' );

// Self-study: an author can let learners mark their own progress.
$self_prog = pcle_make_post( 'pcle_program', 'TEST Self-study Programme' );
$self_unit = pcle_make_post( 'pcle_unit', 'TEST Self-study Unit', array( '_pcle_program_id' => $self_prog ) );
$self_mod  = pcle_make_post( 'pcle_module', 'TEST Self-study Module', array( '_pcle_unit_id' => $self_unit ) );
array_push( $created_posts, $self_prog, $self_unit, $self_mod );
pcle_enroll_user( $self_prog, $student );

$patch_self = function ( $on ) use ( $admin, $self_prog ) {
	return pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$self_prog}", array( 'self_completion' => $on ) );
};
$module_view = function ( $uid ) use ( $self_mod ) {
	return pcle_authoring_call( $uid, 'GET', "/platform-cle/v1/modules/{$self_mod}" )->get_data();
};

pcle_eq( pcle_program_allows_self_completion( $self_prog ), false, 'learners cannot mark their own progress until an author says so' );
pcle_eq( pcle_rest_post_progress( $student, $self_mod, true )->get_status(), 403, 'so a learner is refused' );
pcle_eq( $module_view( $student )['can_mark'], false, 'and is not offered the control' );

$opened = $patch_self( true );
pcle_eq( $opened->get_status(), 200, 'an author can open a programme to self-marking' );
pcle_eq( $opened->get_data()['self_completion'], true, 'and the response says so' );
pcle_eq( $module_view( $student )['can_mark'], true, 'then a learner is offered the control' );

$own = pcle_rest_post_progress( $student, $self_mod, true );
pcle_eq( $own->get_status(), 200, 'and can mark their own module' );
pcle_eq( pcle_is_module_complete( $self_mod, $student ), true, 'which is recorded' );
pcle_eq( pcle_get_module_marked_by( $self_mod, $student ), 0, 'as their own doing, not an instructor\'s' );
pcle_eq( pcle_rest_post_progress( $student, $self_mod, false )->get_status(), 200, 'and can take it back' );
pcle_eq( pcle_rest_post_progress( $outsider, $self_mod, true )->get_status(), 403, 'but someone not in the programme still cannot' );

update_post_meta( $self_prog, pcle_credit_hours_meta_key( 'ks' ), 3 );
pcle_eq( pcle_program_allows_self_completion( $self_prog ), false, 'adding CLE credit hours closes self-marking again' );
pcle_eq( pcle_rest_post_progress( $student, $self_mod, true )->get_status(), 403, 'and the learner is refused' );
pcle_eq( $patch_self( true )->get_status(), 409, 'a programme with credit hours cannot be opened to it' );
delete_post_meta( $self_prog, pcle_credit_hours_meta_key( 'ks' ) );
$patch_self( false );
pcle_eq( pcle_program_allows_self_completion( $self_prog ), false, 'and an author can close it' );

// Staff mark their own.
$toggle = pcle_rest_post_progress( $admin, $module, true );
pcle_eq( $toggle->get_status(), 200, 'staff can mark their own module complete' );
pcle_eq( $toggle->get_data()['completed'], true, 'response reports the new state' );
pcle_eq( array_keys( $toggle->get_data()['unit_progress'] ), $expected_progress_keys, 'progress endpoint uses the same progress keys' );
pcle_eq( pcle_is_module_complete( $module, $admin ), true, 'progress was actually stored' );
pcle_eq( pcle_get_module_marked_by( $module, $admin ), 0, 'a completion recorded by its owner has no marker' );

pcle_rest_post_progress( $admin, $module, false ); // restore fixture state
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
/* 12) Storage: tables, timestamps and migration                      */
/* ------------------------------------------------------------------ */
pcle_section( '# Storage' );

global $wpdb;
$enrollments_table = pcle_enrollments_table();
$progress_table    = pcle_progress_table();

// Writes through the public helpers land in the tables, not in user meta.
pcle_eq(
	(int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$enrollments_table} WHERE user_id = %d AND program_id = %d", $student, $prog_a ) ),
	1,
	'enrollment is stored as a row'
);
pcle_eq( get_user_meta( $student, PCLE_ENROLLMENT_META, true ), '', 'enrolling no longer writes the legacy user meta' );

// A new completion is timestamped; that is the whole point of the move.
pcle_mark_module_complete( $module, $student );
$completed_at = pcle_get_module_completed_at( $module, $student );
pcle_ok( is_string( $completed_at ) && '' !== $completed_at, 'a new completion records when it happened' );

/*
 * Re-marking must not move the date. A completion record that silently
 * advances every time a student revisits the page is worthless as evidence
 * of when they did the work.
 */
pcle_mark_module_complete( $module, $student );
pcle_eq( pcle_get_module_completed_at( $module, $student ), $completed_at, 're-marking preserves the original completion date' );

// And unmark/remark is a genuinely new record, not a resurrected one.
pcle_unmark_module_complete( $module, $student );
pcle_eq( pcle_get_module_completed_at( $module, $student ), null, 'unmarking removes the row' );
pcle_mark_module_complete( $module, $student );

// The unique keys, not the callers, are what make double writes harmless.
pcle_enroll_user( $prog_a, $student );
pcle_eq(
	(int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$enrollments_table} WHERE user_id = %d AND program_id = %d", $student, $prog_a ) ),
	1,
	'enrolling twice cannot create a second row'
);

// Migration: a user carrying only legacy meta is brought across, with the
// timestamps left NULL rather than invented.
$legacy_user     = pcle_make_student();
$created_users[] = $legacy_user;
update_user_meta( $legacy_user, PCLE_ENROLLMENT_META, array( $prog_b ) );
update_user_meta( $legacy_user, PCLE_PROGRESS_META, array( $module, $module2 ) );

$migrated = pcle_migrate_legacy_meta();
pcle_ok( $migrated['enrollments'] >= 1, 'migration reports the enrollment it moved' );
pcle_ok( $migrated['progress'] >= 2, 'migration reports the completions it moved' );
pcle_eq( pcle_is_enrolled( $prog_b, $legacy_user ), true, 'legacy enrollment is readable after migration' );
pcle_eq( pcle_is_module_complete( $module, $legacy_user ), true, 'legacy completion is readable after migration' );
pcle_eq( pcle_get_module_completed_at( $module, $legacy_user ), null, 'a migrated completion has no invented date' );
pcle_eq( pcle_get_enrolled_at( $prog_b, $legacy_user ), null, 'a migrated enrollment has no invented date' );

// Running it again must change nothing: it runs on every version bump.
$again = pcle_migrate_legacy_meta();
pcle_eq( $again['enrollments'], 0, 'a second migration pass inserts no enrollments' );
pcle_eq( $again['progress'], 0, 'a second migration pass inserts no completions' );
pcle_eq( count( pcle_get_enrolled_programs( $legacy_user ) ), 1, 'the migrated user is not enrolled twice' );

// The query the old model could not answer at all.
$enrollees = pcle_get_program_enrollee_ids( $prog_b );
pcle_ok( in_array( $legacy_user, $enrollees, true ), 'program roster includes the enrolled user' );
pcle_ok( ! in_array( $outsider, $enrollees, true ), 'program roster excludes a user enrolled in nothing' );

// The cohort view must agree with the per-user computation it replaced.
$participants = pcle_get_participant_progress( $prog_a );
pcle_ok( isset( $participants[ $student ] ), 'participant progress includes the student' );
pcle_eq(
	$participants[ $student ]['progress'],
	pcle_get_program_progress( $prog_a, $student ),
	'cohort progress agrees with the single-user computation'
);
pcle_eq(
	$participants[ $outsider ]['progress']['completed'],
	0,
	'a participant with no completions reports zero rather than being absent'
);

/* ------------------------------------------------------------------ */
/* 13) Credit hours                                                   */
/* ------------------------------------------------------------------ */
pcle_section( '# Credit hours' );

pcle_eq( array_keys( pcle_jurisdictions() ), array( 'ks', 'mo' ), 'jurisdictions are Kansas and Missouri' );
pcle_eq( pcle_has_credit_hours( $prog_a ), false, 'a programme starts with no hours entered' );

update_post_meta( $prog_a, pcle_credit_hours_meta_key( 'ks' ), 3.0 );
update_post_meta( $prog_a, pcle_credit_hours_meta_key( 'mo' ), 2.5 );

pcle_eq( pcle_get_credit_hours( $prog_a ), array( 'ks' => 3.0, 'mo' => 2.5 ), 'hours are stored per jurisdiction' );
pcle_eq( pcle_has_credit_hours( $prog_a ), true, 'a programme with hours reports having them' );
pcle_eq( pcle_get_credit_hours( $prog_b )['ks'], 0.0, 'an unaccredited programme reports zero, not null' );

// Bars award in quarter hours; anything finer is a typo.
pcle_eq( pcle_sanitize_credit_hours( 1.30 ), 1.25, 'hours round to the quarter' );
pcle_eq( pcle_sanitize_credit_hours( 1.9 ), 2.0, 'hours round up to the quarter' );
pcle_eq( pcle_sanitize_credit_hours( -4 ), 0.0, 'negative hours become zero' );
pcle_eq( pcle_sanitize_credit_hours( 'abc' ), 0.0, 'non-numeric hours become zero' );

/*
 * The two figures describe the same seat time approved by two bars. There is
 * deliberately no helper that adds them, because a total would be hours
 * nobody sat.
 */
pcle_eq( function_exists( 'pcle_get_total_credit_hours' ), false, 'no helper invites summing hours across jurisdictions' );

$program_payload = pcle_rest_get( $student, "/platform-cle/v1/programs/{$prog_a}" )->get_data();
pcle_eq( count( $program_payload['credits'] ), 2, 'the programme endpoint reports both jurisdictions' );
pcle_eq( $program_payload['credits'][0]['hours'], 3.0, 'the endpoint reports the Kansas hours' );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
/* 14) Attendance                                                     */
/* ------------------------------------------------------------------ */
pcle_section( '# Attendance' );

$session         = pcle_make_post( 'pcle_event', 'TEST Session A', array( '_pcle_unit_id' => $unit ) );
$created_posts[] = $session;

pcle_eq( pcle_has_attended( $session, $student ), false, 'nobody is present until marked' );
pcle_eq( pcle_mark_attendance( $module, $student, $admin ), false, 'cannot mark attendance against a non-event' );

pcle_mark_attendance( $session, $student, $admin );
pcle_eq( pcle_has_attended( $session, $student ), true, 'marking records attendance' );
pcle_eq( pcle_get_event_attendee_ids( $session ), array( $student ), 'the session roster lists who was there' );

/*
 * Attendance is one person vouching for another, so the record keeps who
 * asserted it — and re-marking must not silently reattribute it to whoever
 * saved the screen last.
 */
global $wpdb;
$attendance_table = pcle_attendance_table();
$marked_by        = (int) $wpdb->get_var( $wpdb->prepare( "SELECT marked_by FROM {$attendance_table} WHERE user_id = %d AND event_id = %d", $student, $session ) );
pcle_eq( $marked_by, $admin, 'the record keeps which instructor marked it' );

pcle_mark_attendance( $session, $student, $outsider );
pcle_eq(
	(int) $wpdb->get_var( $wpdb->prepare( "SELECT marked_by FROM {$attendance_table} WHERE user_id = %d AND event_id = %d", $student, $session ) ),
	$admin,
	're-marking does not reattribute the original assertion'
);

$program_attendance = pcle_get_program_attendance( $prog_a, $student );
pcle_eq( $program_attendance['attended'], 1, 'programme attendance counts the sessions attended' );
pcle_eq( $program_attendance['total'], count( pcle_get_program_event_ids( $prog_a ) ), 'programme attendance counts every session' );

/*
 * The two must stay unlinked: attendance is a record of presence, credit
 * hours are what a bar approved. Wiring one to the other would invent a
 * credit rule nobody approved.
 */
$hours_before = pcle_get_credit_hours( $prog_a );
pcle_unmark_attendance( $session, $student );
pcle_eq( pcle_has_attended( $session, $student ), false, 'unmarking removes attendance' );
pcle_eq( pcle_get_credit_hours( $prog_a ), $hours_before, 'changing attendance does not change credit hours' );
pcle_mark_attendance( $session, $student, $admin );

/* ------------------------------------------------------------------ */
/* 15) Certificates                                                   */
/* ------------------------------------------------------------------ */
/*
 * The safety property of the scaffold: while the accreditation identity is
 * missing, NOTHING may render as a valid certificate. An attorney can rely on
 * one of these to show a bar they met an obligation.
 */
pcle_section( '# Certificates' );

pcle_ok( count( pcle_certificate_blockers( $prog_a ) ) > 0, 'certificates are blocked while accreditation is unset' );
pcle_eq( pcle_certificate_is_issuable( $prog_a ), false, 'and are therefore not issuable' );

$draft = pcle_render_certificate( $prog_a, $student );
pcle_ok( false !== strpos( $draft, 'DRAFT' ), 'the draft says so in the document title' );
pcle_ok( false !== strpos( $draft, 'this document is not valid' ), 'the draft carries the warning banner' );
pcle_ok( false !== strpos( $draft, 'NOT VALID FOR CREDIT' ), 'the draft carries the watermark' );

// It still states the truth about the participant.
$cert = pcle_get_certificate_data( $prog_a, $student );
pcle_eq( $cert['program_id'], $prog_a, 'certificate data names the programme' );
pcle_eq( $cert['credit_hours']['ks'], 3.0, 'certificate data carries the approved hours' );
pcle_eq( $cert['attendance']['attended'], 1, 'certificate data carries attendance' );
pcle_eq( $cert['finished'], true, 'a participant who completed every module is reported finished' );
pcle_eq( pcle_get_certificate_data( $prog_a, $outsider )['finished'], false, 'a participant who completed nothing is not' );

/*
 * A completion carried over from the old storage has no date, and the
 * certificate has to say so rather than substitute a plausible one.
 */
pcle_eq( $cert['dates_complete'], true, 'all completions in this fixture have dates' );
$wpdb->query( $wpdb->prepare( "UPDATE {$progress_table} SET completed_at = NULL WHERE user_id = %d AND module_id = %d", $student, $module ) );
pcle_eq( pcle_get_certificate_data( $prog_a, $student )['dates_complete'], false, 'a completion with no date is flagged, not invented' );
pcle_mark_module_complete( $module, $student );

// And the gate must open once the details exist, or it is not a gate.
$fake_accreditation = function () {
	return array(
		'provider_name'    => 'TEST Provider',
		'provider_numbers' => array( 'ks' => 'KS-TEST' ),
		'signatory_name'   => 'TEST Signatory',
		'signatory_title'  => 'Director',
	);
};
add_filter( 'pcle_certificate_accreditation', $fake_accreditation );

pcle_eq( pcle_certificate_blockers( $prog_a ), array(), 'complete accreditation clears every blocker' );
pcle_eq( pcle_certificate_is_issuable( $prog_a ), true, 'and the certificate becomes issuable' );

$issued = pcle_render_certificate( $prog_a, $student );
pcle_ok( false === strpos( $issued, 'this document is not valid' ), 'an issuable certificate drops the warning banner' );
pcle_ok( false === strpos( $issued, 'NOT VALID FOR CREDIT' ), 'an issuable certificate drops the watermark' );
pcle_ok( false !== strpos( $issued, 'KS-TEST' ), 'an issuable certificate prints the provider number' );

// A programme with no hours stays blocked even with full accreditation:
// hours are what the credit claim rests on.
update_post_meta( $prog_b, PCLE_CLE_APPLIES_META, '1' );
pcle_ok( count( pcle_certificate_blockers( $prog_b ) ) > 0, 'a CLE programme with no approved hours stays blocked' );
update_post_meta( $prog_b, PCLE_CLE_APPLIES_META, '0' );
pcle_eq( pcle_certificate_blockers( $prog_b ), array(), 'without CLE, provider and signatory are enough' );
$plain = pcle_render_certificate( $prog_b, $student );
pcle_ok( false === strpos( $plain, 'credit hours' ) && false === strpos( $plain, 'legal education' ), 'and the certificate says nothing about credit' );
delete_post_meta( $prog_b, PCLE_CLE_APPLIES_META );

remove_filter( 'pcle_certificate_accreditation', $fake_accreditation );
pcle_eq( pcle_certificate_is_issuable( $prog_a ), false, 'removing the accreditation blocks issuing again' );

/* ------------------------------------------------------------------ */
/* 16) Reports                                                        */
/* ------------------------------------------------------------------ */
pcle_section( '# Reports' );

$report = pcle_get_program_report( $prog_a );

pcle_ok( isset( $report[ $student ] ), 'the report includes an enrolled participant' );
pcle_ok( ! isset( $report[ $outsider ] ), 'the report excludes someone enrolled in nothing' );

$student_row = $report[ $student ];

// The report is built from grouped queries rather than the per-user helpers,
// so it has to be checked against them or the two can drift apart silently.
$student_progress = pcle_get_program_progress( $prog_a, $student );
pcle_eq( $student_row['completed'], $student_progress['completed'], 'report progress agrees with the per-user helper' );
pcle_eq( $student_row['total'], $student_progress['total'], 'report total agrees with the per-user helper' );
pcle_eq( $student_row['percent'], $student_progress['percent'], 'report percentage agrees with the per-user helper' );
pcle_eq( $student_row['attended'], pcle_get_program_attendance( $prog_a, $student )['attended'], 'report attendance agrees with the per-user helper' );
pcle_ok( is_string( $student_row['enrolled_at'] ) && '' !== $student_row['enrolled_at'], 'the report carries when the participant enrolled' );

/*
 * A completion with no date must appear as such. A report that quietly
 * counted it as dated would overstate what is actually known about when the
 * work was done.
 */
$wpdb->query( $wpdb->prepare( "UPDATE {$progress_table} SET completed_at = NULL WHERE user_id = %d AND module_id = %d", $student, $module ) );
$undated_row = pcle_get_program_report( $prog_a )[ $student ];
pcle_eq( $undated_row['undated'], 1, 'a completion without a date is counted and surfaced' );
pcle_eq( $undated_row['completed'], $student_row['completed'], 'and still counts as completed' );
pcle_mark_module_complete( $module, $student );

// CSV: a header plus one line per participant.
$csv = pcle_get_program_report_csv( $prog_a );
pcle_ok( count( $csv ) === count( $report ) + 1, 'the CSV has a header row plus one row per participant' );
pcle_ok( in_array( 'Kansas credit hours', $csv[0], true ), 'the CSV names a credit-hours column per jurisdiction' );

/*
 * Display names come from people, and a spreadsheet executes any cell
 * starting `=`, `+`, `-` or `@`. Someone named `=HYPERLINK(...)` must not run
 * on the machine of whoever opens the export.
 */
pcle_eq( pcle_csv_safe( '=HYPERLINK("http://evil","x")' ), '\'=HYPERLINK("http://evil","x")', 'a formula-triggering value is neutralised' );
pcle_eq( pcle_csv_safe( '+1' ), '\'+1', 'a leading plus is neutralised' );
pcle_eq( pcle_csv_safe( '@sum' ), '\'@sum', 'a leading at sign is neutralised' );
pcle_eq( pcle_csv_safe( 'Ana Ruiz' ), 'Ana Ruiz', 'an ordinary name is left alone' );
pcle_eq( pcle_csv_safe( '' ), '', 'an empty value is left alone' );

/*
 * The point of moving to tables: a cohort costs the same as one person.
 * Measured warm, so the curriculum walk is not counted twice.
 */
$cohort = array();
for ( $i = 0; $i < 8; $i++ ) {
	$extra    = pcle_make_student();
	$cohort[] = $extra;
	pcle_enroll_user( $prog_a, $extra );
	pcle_mark_module_complete( $module, $extra );
}
$created_users = array_merge( $created_users, $cohort );

pcle_get_program_report( $prog_a ); // warm the hierarchy cache
$before_queries = $wpdb->num_queries;
pcle_get_program_report( $prog_a );
$cohort_queries = $wpdb->num_queries - $before_queries;

pcle_ok( $cohort_queries <= 6, "a cohort report stays within a fixed query budget (used {$cohort_queries})" );
pcle_eq( count( pcle_get_program_report( $prog_a ) ), count( $cohort ) + 1, 'every enrolled participant appears exactly once' );

/*
 * WordPress cleans up its own usermeta on user deletion; custom tables are
 * not part of that. Without the deleted_user hook these rows would keep
 * showing up as participants who no longer exist.
 */
$doomed = array_pop( $cohort );
$created_users = array_values( array_diff( $created_users, array( $doomed ) ) );
wp_delete_user( $doomed );

pcle_eq(
	(int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$enrollments_table} WHERE user_id = %d", $doomed ) ),
	0,
	'deleting a user removes their enrollment rows'
);
pcle_eq(
	(int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$progress_table} WHERE user_id = %d", $doomed ) ),
	0,
	'deleting a user removes their progress rows'
);
pcle_ok( ! isset( pcle_get_program_report( $prog_a )[ $doomed ] ), 'and they stop appearing in the report' );

/*
 * The same hole on the other side. Deleting a module used to leave its
 * completion rows pointing at a dead ID — invisible, but WordPress reuses
 * auto-increment IDs, so a future post could inherit somebody else's
 * completion history.
 */
$throwaway = pcle_make_post( 'pcle_module', 'TEST Disposable Module', array( '_pcle_unit_id' => $unit ) );
pcle_mark_module_complete( $throwaway, $student );
pcle_eq(
	(int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$progress_table} WHERE module_id = %d", $throwaway ) ),
	1,
	'a completion against a module is stored'
);

wp_delete_post( $throwaway, true );
pcle_eq(
	(int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$progress_table} WHERE module_id = %d", $throwaway ) ),
	0,
	'deleting a module removes the completions that referenced it'
);

$throwaway_event = pcle_make_post( 'pcle_event', 'TEST Disposable Session', array( '_pcle_unit_id' => $unit ) );
pcle_mark_attendance( $throwaway_event, $student, $admin );
wp_delete_post( $throwaway_event, true );
pcle_eq(
	(int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$attendance_table} WHERE event_id = %d", $throwaway_event ) ),
	0,
	'deleting a session removes the attendance that referenced it'
);

/*
 * Tear the cohort down here rather than at the end. It is enrolled in
 * Program A, and anything later that counts enrolled participants — the
 * session reminder, for one — would otherwise be measuring this fixture.
 */
foreach ( $cohort as $extra ) {
	wp_delete_user( $extra );
}
$created_users = array_values( array_diff( $created_users, $cohort ) );
pcle_eq( count( pcle_get_program_report( $prog_a ) ), 1, 'the cohort fixture is cleaned up after itself' );

/* ------------------------------------------------------------------ */
/* 17) Relationship integrity                                         */
/* ------------------------------------------------------------------ */
/*
 * The hierarchy is meta, and until now the only thing validating it was
 * pcle_save_relationship() — which returns early when its nonce is absent,
 * i.e. on every REST and WP-CLI write. So the parent of a module could be a
 * programme, a page, a deleted post, or the module itself, and only absint
 * ever ran.
 *
 * Validating on the metadata write itself covers every path at once.
 */
pcle_section( '# Relationship integrity' );

$orphan_page = wp_insert_post(
	array(
		'post_type'   => 'page',
		'post_title'  => 'TEST Unrelated Page',
		'post_status' => 'publish',
	)
);
$created_posts[] = $orphan_page;

$relationship_victim = pcle_make_post( 'pcle_module', 'TEST Relationship Victim', array( '_pcle_unit_id' => $unit ) );
$created_posts[]     = $relationship_victim;

/**
 * Attempts to repoint a child at a parent and reports what stuck.
 *
 * @param int    $child_id Child post.
 * @param string $meta_key Relationship meta key.
 * @param mixed  $parent   Proposed parent.
 * @return int The parent actually stored afterwards.
 */
function pcle_try_reparent( $child_id, $meta_key, $parent ) {
	update_post_meta( $child_id, $meta_key, $parent );
	return (int) get_post_meta( $child_id, $meta_key, true );
}

pcle_eq( pcle_try_reparent( $relationship_victim, '_pcle_unit_id', $prog_a ), $unit, 'a module cannot be reparented onto a programme' );
pcle_eq( pcle_try_reparent( $relationship_victim, '_pcle_unit_id', $orphan_page ), $unit, 'a module cannot be reparented onto a page' );
pcle_eq( pcle_try_reparent( $relationship_victim, '_pcle_unit_id', 99999999 ), $unit, 'a module cannot be reparented onto a post that does not exist' );
pcle_eq( pcle_try_reparent( $relationship_victim, '_pcle_unit_id', $relationship_victim ), $unit, 'a module cannot be its own parent' );
pcle_eq( pcle_try_reparent( $relationship_victim, '_pcle_unit_id', $module ), $unit, 'a module cannot hang off another module' );

// The legitimate paths must keep working, or this is a regression not a fix.
$second_unit     = pcle_make_post( 'pcle_unit', 'TEST Unit 2', array( '_pcle_program_id' => $prog_a ) );
$created_posts[] = $second_unit;
pcle_eq( pcle_try_reparent( $relationship_victim, '_pcle_unit_id', $second_unit ), $second_unit, 'a module CAN be moved to another unit' );
pcle_eq( pcle_try_reparent( $relationship_victim, '_pcle_unit_id', 0 ), 0, 'a parent can still be cleared' );
pcle_try_reparent( $relationship_victim, '_pcle_unit_id', $unit ); // restore

// And the same rule has to hold through REST, which is the path that had none.
wp_set_current_user( $admin );
$reparent_request = new WP_REST_Request( 'POST', "/wp/v2/pcle_module/{$relationship_victim}" );
$reparent_request->set_body_params( array( 'meta' => array( '_pcle_unit_id' => $prog_a ) ) );
rest_do_request( $reparent_request );
pcle_eq( (int) get_post_meta( $relationship_victim, '_pcle_unit_id', true ), $unit, 'a REST write cannot reparent onto a programme either' );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
/* 18) Credit hours over REST                                         */
/* ------------------------------------------------------------------ */
/*
 * The hours were metabox-only: no register_post_meta, so a headless builder
 * could read them but never set them. They gate certificate issuance, so an
 * authoring UI that cannot touch them cannot finish a programme.
 */
pcle_section( '# Credit hours over REST' );

wp_set_current_user( $admin );
$credits_request = new WP_REST_Request( 'POST', "/wp/v2/pcle_program/{$prog_b}" );
$credits_request->set_body_params( array( 'meta' => array( pcle_credit_hours_meta_key( 'ks' ) => 3.3 ) ) );
$credits_response = rest_do_request( $credits_request );

pcle_eq( $credits_response->get_status(), 200, 'staff can write credit hours over REST' );
pcle_eq( pcle_get_credit_hours( $prog_b )['ks'], 3.25, 'hours written over REST are still rounded to the quarter' );

$credits_read = rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/pcle_program/{$prog_b}" ) )->get_data();
pcle_ok( isset( $credits_read['meta'][ pcle_credit_hours_meta_key( 'ks' ) ] ), 'credit hours are exposed in REST' );

wp_set_current_user( $student );
$student_credits = new WP_REST_Request( 'POST', "/wp/v2/pcle_program/{$prog_b}" );
$student_credits->set_body_params( array( 'meta' => array( pcle_credit_hours_meta_key( 'ks' ) => 99 ) ) );
rest_do_request( $student_credits );
pcle_eq( pcle_get_credit_hours( $prog_b )['ks'], 3.25, 'a student cannot write credit hours' );
wp_set_current_user( 0 );

// Leave the fixture as the later sections expect it.
delete_post_meta( $prog_b, pcle_credit_hours_meta_key( 'ks' ) );

/* ------------------------------------------------------------------ */
/* 19) Ordering for templates and events                              */
/* ------------------------------------------------------------------ */
/*
 * Both lacked page-attributes, so menu_order could never be set from any UI
 * and their children always sorted alphabetically. A reorder endpoint needs
 * somewhere to put the order.
 */
pcle_section( '# Ordering' );

foreach ( array( 'pcle_template', 'pcle_event', 'pcle_module', 'pcle_unit' ) as $ordered_type ) {
	pcle_ok( post_type_supports( $ordered_type, 'page-attributes' ), "{$ordered_type} can carry an order" );
}

$order_b         = pcle_make_post( 'pcle_template', 'TEST Zebra Template', array( '_pcle_module_id' => $module ) );
$order_a         = pcle_make_post( 'pcle_template', 'TEST Alpha Template', array( '_pcle_module_id' => $module ) );
$created_posts[] = $order_b;
$created_posts[] = $order_a;

wp_update_post( array( 'ID' => $order_b, 'menu_order' => 1 ) );
wp_update_post( array( 'ID' => $order_a, 'menu_order' => 2 ) );

$ordered_templates = wp_list_pluck( pcle_get_templates( $module ), 'ID' );
pcle_eq( array_slice( $ordered_templates, 0, 2 ), array( $order_b, $order_a ), 'templates order by menu_order, not alphabetically' );

/* ------------------------------------------------------------------ */
/* 20) Protected uploads over REST                                    */
/* ------------------------------------------------------------------ */
/*
 * The upload router keyed on $_REQUEST['post_id'] — the admin async-upload
 * parameter. The REST media controller sends 'post'. So every file uploaded
 * through the API landed in the PUBLIC uploads root with a directly
 * downloadable URL, defeating protected-files entirely.
 */
pcle_section( '# Protected uploads over REST' );

wp_set_current_user( $admin );

$upload_probe = function ( $params ) {
	$saved   = $_REQUEST;
	$_REQUEST = $params; // phpcs:ignore WordPress.Security.NonceVerification
	$dir     = wp_upload_dir( null, false );
	$_REQUEST = $saved;
	return $dir['subdir'];
};

pcle_ok( false !== strpos( $upload_probe( array( 'post_id' => $module ) ), PCLE_PROTECTED_SUBDIR ), 'the admin upload parameter still routes into the protected directory' );
pcle_ok( false !== strpos( $upload_probe( array( 'post' => $module ) ), PCLE_PROTECTED_SUBDIR ), 'the REST upload parameter routes into the protected directory' );
pcle_eq( strpos( $upload_probe( array( 'post' => $orphan_page ) ), PCLE_PROTECTED_SUBDIR ), false, 'a non-CLE parent is left in the public uploads root' );
pcle_eq( strpos( $upload_probe( array() ), PCLE_PROTECTED_SUBDIR ), false, 'an upload with no parent is left in the public uploads root' );

wp_set_current_user( $student );
pcle_eq( strpos( $upload_probe( array( 'post' => $module ) ), PCLE_PROTECTED_SUBDIR ), false, 'a reader who cannot edit the parent does not steer the upload' );
wp_set_current_user( 0 );

/*
 * The routing above runs inside the `upload_dir` filter, and resolving the
 * uploads directory from in there used to re-enter that same filter — which
 * on a cold cache recursed until PHP died of memory exhaustion, taking the
 * whole request with it. Reproduced before the fix.
 *
 * The probes above would catch a regression only by killing the test run,
 * which is a terrible way to learn about it, so pin the mechanism directly:
 * the basedir must be resolvable from a value the caller already holds.
 */
pcle_ok(
	0 === strpos( pcle_protected_basedir( '/tmp/pcle-probe' ), '/tmp/pcle-probe' ),
	'the protected directory can be resolved without re-entering the uploads filter'
);

/* ------------------------------------------------------------------ */
/* 21) Authoring API                                                  */
/* ------------------------------------------------------------------ */
pcle_section( '# Authoring API' );

// Who am I — the app has no notion of an instructor without this.
wp_set_current_user( $student );
$me_student = rest_do_request( new WP_REST_Request( 'GET', '/platform-cle/v1/me' ) )->get_data();
pcle_eq( $me_student['can_author'], false, 'a participant is not offered authoring' );

wp_set_current_user( $admin );
$me_admin = rest_do_request( new WP_REST_Request( 'GET', '/platform-cle/v1/me' ) )->get_data();
pcle_eq( $me_admin['can_author'], true, 'staff are offered authoring' );
pcle_eq( $me_admin['id'], $admin, 'me reports the signed-in user' );

pcle_eq( rest_do_request( new WP_REST_Request( 'GET', '/platform-cle/v1/me' ) )->get_status(), 200, 'me is readable when signed in' );
wp_set_current_user( 0 );
pcle_eq( rest_do_request( new WP_REST_Request( 'GET', '/platform-cle/v1/me' ) )->get_status(), 401, 'me is closed to anonymous callers' );

// Access to the authoring routes.
foreach ( array( '/platform-cle/v1/authoring/programs', "/platform-cle/v1/authoring/programs/{$prog_a}/tree" ) as $route ) {
	pcle_eq( pcle_rest_get( 0, $route )->get_status(), 401, "anonymous {$route} → 401" );
	pcle_eq( pcle_rest_get( $student, $route )->get_status(), 403, "a participant {$route} → 403" );
	pcle_eq( pcle_rest_get( $admin, $route )->get_status(), 200, "staff {$route} → 200" );
}

// A participant enrolled in the programme still may not author it: reading and
// editing are different questions, and enrolment answers only the first.
pcle_eq( pcle_is_enrolled( $prog_a, $student ), true, 'the participant is genuinely enrolled' );
pcle_eq( pcle_rest_get( $student, "/platform-cle/v1/authoring/programs/{$prog_a}/tree" )->get_status(), 403, 'being enrolled does not confer authoring' );

// Wrong type and unknown ids are 404, not a 200 shaped from whatever that id was.
pcle_eq( pcle_rest_get( $admin, "/platform-cle/v1/authoring/programs/{$module}/tree" )->get_status(), 404, 'a module id on the tree route → 404' );
pcle_eq( pcle_rest_get( $admin, '/platform-cle/v1/authoring/programs/99999999/tree' )->get_status(), 404, 'an unknown id → 404' );

// The tree itself.
$tree = pcle_rest_get( $admin, "/platform-cle/v1/authoring/programs/{$prog_a}/tree" )->get_data();
pcle_eq( $tree['id'], $prog_a, 'the tree is rooted at the programme' );
pcle_eq( $tree['type'], 'pcle_program', 'the root carries its type' );
pcle_eq( $tree['allowed_children'], array( 'pcle_unit' ), 'a programme may only contain units' );
pcle_ok( isset( $tree['credits'] ), 'the root carries its credit hours' );

$tree_unit = $tree['children'][0];
pcle_eq( $tree_unit['id'], $unit, 'the tree carries the unit' );
pcle_ok( in_array( 'pcle_module', $tree_unit['allowed_children'], true ), 'a unit may contain modules' );
pcle_ok( in_array( 'pcle_event', $tree_unit['allowed_children'], true ), 'a unit may contain sessions' );

$tree_module_ids = wp_list_pluck( array_values( array_filter( $tree_unit['children'], fn( $n ) => 'pcle_module' === $n['type'] ) ), 'id' );
pcle_ok( in_array( $module, $tree_module_ids, true ), 'the tree reaches modules' );

/*
 * Drafts are the whole point of an authoring view: the participant routes
 * refuse them, so a builder that could not see them could not build.
 */
$draft_unit = wp_insert_post(
	array(
		'post_type'   => 'pcle_unit',
		'post_title'  => 'TEST Draft Unit',
		'post_status' => 'draft',
	)
);
update_post_meta( $draft_unit, '_pcle_program_id', $prog_a );
update_post_meta( $draft_unit, '_pcle_test', 1 );
$created_posts[] = $draft_unit;

$tree_with_draft = pcle_rest_get( $admin, "/platform-cle/v1/authoring/programs/{$prog_a}/tree" )->get_data();
pcle_ok( in_array( $draft_unit, wp_list_pluck( $tree_with_draft['children'], 'id' ), true ), 'the authoring tree includes drafts' );
pcle_eq( pcle_rest_get( $student, "/platform-cle/v1/units/{$draft_unit}" )->get_status(), 404, 'and the participant route still refuses that draft' );

// The programme list.
$authoring_list = pcle_rest_get( $admin, '/platform-cle/v1/authoring/programs' )->get_data();
$listed         = wp_list_pluck( $authoring_list['programs'], 'id' );
pcle_ok( in_array( $prog_a, $listed, true ), 'the programme list includes a programme staff may edit' );

$listed_a = $authoring_list['programs'][ array_search( $prog_a, $listed, true ) ];
pcle_eq( $listed_a['enrollees'], count( pcle_get_program_enrollee_ids( $prog_a ) ), 'the list reports the enrolee count' );
pcle_eq( $listed_a['modules'], count( pcle_get_program_module_ids( $prog_a ) ), 'the list reports the module count' );

// The child-type map must come from the relationship map, not a second copy.
pcle_eq( pcle_allowed_child_types( 'pcle_module' ), array( 'pcle_scenario', 'pcle_quiz', 'pcle_template' ), 'a module may contain scenarios, quizzes and templates' );
pcle_eq( pcle_allowed_child_types( 'pcle_scenario' ), array(), 'a scenario is a leaf' );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
/* 22) Authoring writes                                               */
/* ------------------------------------------------------------------ */
pcle_section( '# Authoring writes' );

/**
 * Runs an authoring request as a user.
 *
 * @param int    $uid    User to run as (0 = anonymous).
 * @param string $method HTTP method.
 * @param string $route  REST route.
 * @param array  $params Body parameters.
 * @return WP_REST_Response
 */
function pcle_authoring_call( $uid, $method, $route, $params = array() ) {
	wp_set_current_user( $uid );
	$request = new WP_REST_Request( $method, $route );

	foreach ( $params as $key => $value ) {
		$request->set_param( $key, $value );
	}

	return rest_do_request( $request );
}

// Creation is gated on the intended parent, because the post being authorised
// does not exist yet and cannot be walked up from.
pcle_eq(
	pcle_authoring_call( $admin, 'POST', '/platform-cle/v1/authoring/nodes', array( 'type' => 'pcle_module', 'parent_id' => $prog_a, 'title' => 'TEST Wrong Parent' ) )->get_status(),
	400,
	'a module cannot be created directly inside a programme'
);
pcle_eq(
	pcle_authoring_call( $admin, 'POST', '/platform-cle/v1/authoring/nodes', array( 'type' => 'pcle_module', 'parent_id' => 0, 'title' => 'TEST No Parent' ) )->get_status(),
	400,
	'a module cannot be created with no parent at all'
);
pcle_eq(
	pcle_authoring_call( $student, 'POST', '/platform-cle/v1/authoring/nodes', array( 'type' => 'pcle_unit', 'parent_id' => $prog_a, 'title' => 'TEST Student Unit' ) )->get_status(),
	403,
	'a participant cannot create curriculum'
);
pcle_eq(
	pcle_authoring_call( $student, 'POST', '/platform-cle/v1/authoring/nodes', array( 'type' => 'pcle_program', 'title' => 'TEST Student Programme' ) )->get_status(),
	403,
	'a participant cannot create a programme'
);
pcle_eq(
	pcle_authoring_call( 0, 'POST', '/platform-cle/v1/authoring/nodes', array( 'type' => 'pcle_unit', 'parent_id' => $prog_a ) )->get_status(),
	401,
	'an anonymous caller cannot create anything'
);

// The happy path.
$created_unit = pcle_authoring_call( $admin, 'POST', '/platform-cle/v1/authoring/nodes', array( 'type' => 'pcle_unit', 'parent_id' => $prog_a, 'title' => 'TEST Authored Unit' ) )->get_data();
$created_posts[] = $created_unit['id'];

pcle_eq( $created_unit['status'], 'draft', 'a new item starts as a draft, not visible to participants' );
pcle_eq( pcle_get_parent_id( $created_unit['id'] ), $prog_a, 'the new item is linked to the parent it was created in' );
pcle_eq( $created_unit['type'], 'pcle_unit', 'the new item is of the requested type' );

$first_module    = pcle_authoring_call( $admin, 'POST', '/platform-cle/v1/authoring/nodes', array( 'type' => 'pcle_module', 'parent_id' => $created_unit['id'], 'title' => 'TEST Authored Module One' ) )->get_data();
$second_module   = pcle_authoring_call( $admin, 'POST', '/platform-cle/v1/authoring/nodes', array( 'type' => 'pcle_module', 'parent_id' => $created_unit['id'], 'title' => 'TEST Authored Module Two' ) )->get_data();
$created_posts[] = $first_module['id'];
$created_posts[] = $second_module['id'];

pcle_ok( $second_module['menu_order'] > $first_module['menu_order'], 'a new sibling is appended rather than colliding' );

// Updates touch only what was sent.
pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$first_module['id']}", array( 'content' => '<p>Body text</p>' ) );
pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$first_module['id']}", array( 'title' => 'TEST Renamed Module' ) );
$after_rename = get_post( $first_module['id'] );

pcle_eq( $after_rename->post_title, 'TEST Renamed Module', 'a title can be changed' );
pcle_ok( false !== strpos( $after_rename->post_content, 'Body text' ), 'renaming did not blank the body it never sent' );

// Instructors do not hold unfiltered_html, and a builder must not become the
// way round that.
pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$first_module['id']}", array( 'content' => '<p>ok</p><script>alert(1)</script><img src=x onerror=alert(1)>' ) );
$sanitised = get_post( $first_module['id'] )->post_content;
pcle_eq( strpos( $sanitised, '<script' ), false, 'a script tag does not survive an authoring write' );
pcle_eq( strpos( $sanitised, 'onerror' ), false, 'an event-handler attribute does not survive an authoring write' );

pcle_eq(
	pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$first_module['id']}", array( 'status' => 'nonsense' ) )->get_status(),
	400,
	'an unknown status is refused'
);

/*
 * A blank title used to reach wp_update_post, which refused it with "Content,
 * title, and excerpt are empty" — its own wording, naming fields the caller
 * never sent — and this endpoint returned that as a 500. Sending a blank title
 * is a bad request, and a caller that is told 500 cannot tell its own mistake
 * from a broken server.
 */
foreach ( array( '' => 'an empty title', '   ' => 'a whitespace-only title' ) as $blank => $label ) {
	$refused = pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$first_module['id']}", array( 'title' => $blank ) );

	pcle_eq( $refused->get_status(), 400, "{$label} is refused as a bad request, not a server error" );
	pcle_eq( $refused->get_data()['code'], 'pcle_title_required', "{$label} says which field is wrong" );
}

pcle_eq( get_post( $first_module['id'] )->post_title, 'TEST Renamed Module', 'and a refused blank title left the old one intact' );
pcle_eq(
	pcle_authoring_call( $student, 'PATCH', "/platform-cle/v1/authoring/nodes/{$first_module['id']}", array( 'title' => 'hijacked' ) )->get_status(),
	403,
	'a participant cannot edit curriculum'
);
pcle_eq( get_post( $first_module['id'] )->post_title, 'TEST Renamed Module', 'and the refused edit changed nothing' );

// Reordering is all-or-nothing: a half-applied order is one nobody chose.
$order_before = wp_list_pluck( pcle_authoring_get_children( $created_unit['id'], 'pcle_module' ), 'ID' );

$reordered = pcle_authoring_call(
	$admin,
	'POST',
	'/platform-cle/v1/authoring/reorder',
	array( 'parent_id' => $created_unit['id'], 'child_type' => 'pcle_module', 'ids' => array( $second_module['id'], $first_module['id'] ) )
);
pcle_eq( $reordered->get_status(), 200, 'a whole sibling list can be reordered' );
pcle_eq( $reordered->get_data()['ids'], array( $second_module['id'], $first_module['id'] ), 'the response reports the canonical order' );

$foreign = pcle_authoring_call(
	$admin,
	'POST',
	'/platform-cle/v1/authoring/reorder',
	array( 'parent_id' => $created_unit['id'], 'child_type' => 'pcle_module', 'ids' => array( $first_module['id'], $module ) )
);
pcle_eq( $foreign->get_status(), 400, 'a list containing something that is not a sibling is refused' );
pcle_eq(
	wp_list_pluck( pcle_authoring_get_children( $created_unit['id'], 'pcle_module' ), 'ID' ),
	array( $second_module['id'], $first_module['id'] ),
	'and the refused reorder left every sibling exactly where it was'
);

pcle_eq(
	pcle_authoring_call( $admin, 'POST', '/platform-cle/v1/authoring/reorder', array( 'parent_id' => $created_unit['id'], 'child_type' => 'pcle_module', 'ids' => array( $first_module['id'] ) ) )->get_status(),
	400,
	'a partial list is refused rather than silently renumbering the rest'
);

/*
 * Duplicates used to slip through both guards: every id in [A, A] really is a
 * sibling, and the count really does match two siblings. The result named A
 * twice and B not at all, so B kept its old menu_order and tied with A — an
 * order nobody chose, reported as 200 OK.
 */
$dupe_order = wp_list_pluck( pcle_authoring_get_children( $created_unit['id'], 'pcle_module' ), 'ID' );

$duplicated = pcle_authoring_call(
	$admin,
	'POST',
	'/platform-cle/v1/authoring/reorder',
	array( 'parent_id' => $created_unit['id'], 'child_type' => 'pcle_module', 'ids' => array( $first_module['id'], $first_module['id'] ) )
);
pcle_eq( $duplicated->get_status(), 400, 'a list naming the same item twice is refused' );
pcle_eq( $duplicated->get_data()['code'], 'pcle_duplicate_order', 'and says so, rather than reporting an incomplete list' );
pcle_eq(
	wp_list_pluck( pcle_authoring_get_children( $created_unit['id'], 'pcle_module' ), 'ID' ),
	$dupe_order,
	'and the refused reorder left every sibling exactly where it was'
);

$menu_orders = array_map(
	static function ( $sibling ) {
		return (int) $sibling->menu_order;
	},
	pcle_authoring_get_children( $created_unit['id'], 'pcle_module' )
);
pcle_eq( count( array_unique( $menu_orders ) ), count( $menu_orders ), 'no two siblings share a menu_order' );

// Moving.
$move_target     = pcle_authoring_call( $admin, 'POST', '/platform-cle/v1/authoring/nodes', array( 'type' => 'pcle_unit', 'parent_id' => $prog_a, 'title' => 'TEST Move Target Unit' ) )->get_data();
$created_posts[] = $move_target['id'];

pcle_eq(
	pcle_authoring_call( $admin, 'POST', '/platform-cle/v1/authoring/move', array( 'id' => $first_module['id'], 'parent_id' => $prog_a ) )->get_status(),
	400,
	'an item cannot be moved somewhere it could never live'
);
pcle_eq(
	pcle_authoring_call( $student, 'POST', '/platform-cle/v1/authoring/move', array( 'id' => $first_module['id'], 'parent_id' => $move_target['id'] ) )->get_status(),
	403,
	'a participant cannot move curriculum'
);

pcle_eq(
	pcle_authoring_call( $admin, 'POST', '/platform-cle/v1/authoring/move', array( 'id' => $first_module['id'], 'parent_id' => $move_target['id'] ) )->get_status(),
	200,
	'staff can move an item to another unit'
);
pcle_eq( pcle_get_parent_id( $first_module['id'] ), $move_target['id'], 'the move actually reparented it' );

/*
 * The move guard authorises both the source and the destination, so nobody
 * can inject content into a programme they have no rights over. That case
 * cannot be exercised yet: pcle_user_can_edit_program() currently means "is
 * staff", so every author can edit every programme. It becomes testable with
 * per-programme assignment.
 */

// Deleting takes what hangs off it, but says so first.
$delete_refusal = pcle_authoring_call( $admin, 'DELETE', "/platform-cle/v1/authoring/nodes/{$created_unit['id']}" );
pcle_eq( $delete_refusal->get_status(), 409, 'deleting an item with contents is refused' );
pcle_ok( ! empty( $delete_refusal->as_error()->get_error_data()['descendants'] ), 'and the refusal lists what would have gone with it' );
pcle_ok( null !== get_post( $created_unit['id'] ), 'the refused delete removed nothing' );

$deleted = pcle_authoring_call( $admin, 'DELETE', "/platform-cle/v1/authoring/nodes/{$created_unit['id']}", array( 'cascade' => true ) );
pcle_eq( $deleted->get_status(), 200, 'an explicit cascade is accepted' );
pcle_eq( get_post( $created_unit['id'] ), null, 'the item is gone' );
pcle_eq( get_post( $second_module['id'] ), null, 'and so is what it contained' );

wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
/* 23) Authored content                                               */
/* ------------------------------------------------------------------ */
/*
 * The builder sends plain text; the server escapes it and builds the markup.
 * Two properties matter: the round trip must be faithful, or editing loses
 * work, and no markup from a client may ever reach storage, because
 * instructors do not hold unfiltered_html.
 */
pcle_section( '# Authored content' );

$round_trips = array(
	'a paragraph'      => 'Just a paragraph.',
	'a heading'        => "## Foundations\n\nSome text.",
	'a small heading'  => "### Detail\n\nSome text.",
	'a list'           => "- first\n- second\n- third",
	'a quotation'      => '> The writ may not be suspended.',
	'inline emphasis'  => 'Cites **28 U.S.C. § 2241** and *the record*.',
	'a link'           => 'See [the statute](https://example.org/2241) for detail.',
	'the lot'          => "## Title\n\nText with **bold** and a [link](https://example.org/x).\n\n- one\n- two\n\n> Quoted.\n\nClosing.",
);

foreach ( $round_trips as $label => $text ) {
	$stored = pcle_authoring_content_from_text( $text );
	$back   = pcle_authoring_text_from_content( $stored );

	pcle_eq( $back['editable'], true, "{$label} survives as editable" );
	pcle_eq( trim( $back['text'] ), trim( $text ), "{$label} round-trips unchanged" );
}

/*
 * Markers are read per line, not per blank-line chunk. They used to be per
 * chunk, so the first line decided the type and swallowed the rest: a heading
 * followed directly by text and a list became one enormous <h2>. Nothing was
 * lost — it read back out identically, which is why the round-trip assertions
 * above never caught it — but what a participant saw was wrong, and avoiding
 * it meant knowing that blank lines were load-bearing.
 */
$tight   = "## Detention review\nCheck the deadline.\n- First point\n- Second point\n> Worth remembering\nClosing line.";
$tight_b = pcle_authoring_text_to_blocks( $tight );
$types   = array();
foreach ( $tight_b as $block ) {
	$types[] = $block['type'];
}
pcle_eq(
	$types,
	array( 'heading', 'paragraph', 'list', 'quote', 'paragraph' ),
	'markers start a new block without needing a blank line'
);
pcle_eq( count( $tight_b[2]['items'] ), 2, 'consecutive list lines are still one list' );
pcle_eq( $tight_b[0]['text'], 'Detention review', 'the heading takes only its own line' );

$tight_stored = pcle_authoring_content_from_text( $tight );
pcle_eq( substr_count( $tight_stored, '<!-- wp:heading' ), 1, 'and it stores exactly one heading block' );
pcle_ok( false !== strpos( $tight_stored, '<!-- wp:list' ), 'with the list as its own block' );
pcle_ok( false === strpos( $tight_stored, '<h2>Detention review' . "\n" ), 'nothing is swallowed into the heading' );

/*
 * Tight text does not round-trip byte for byte, and should not: reading it
 * back emits one blank line between blocks. What has to hold is that the
 * MEANING survives and then stays put — so the normalised form parses to the
 * same blocks, and saving it again changes nothing.
 */
$tight_back = pcle_authoring_text_from_content( $tight_stored );
pcle_eq( $tight_back['editable'], true, 'tight text survives as editable' );
pcle_eq(
	pcle_authoring_text_to_blocks( $tight_back['text'] ),
	$tight_b,
	'and reads back as the same blocks it was written as'
);
pcle_eq(
	pcle_authoring_content_from_text( $tight_back['text'] ),
	$tight_stored,
	'saving the normalised text again is a no-op'
);

// Blank-line-separated text has to parse exactly as it always did.
$spaced = "## Title\n\nOne.\n\n- a\n- b\n\n> Quoted.";
pcle_eq(
	pcle_authoring_text_to_blocks( $spaced ),
	pcle_authoring_text_to_blocks( "## Title\nOne.\n- a\n- b\n> Quoted." ),
	'blank lines and none produce the same blocks now'
);

// Two paragraphs separated by a blank line stay two paragraphs.
$two = pcle_authoring_text_to_blocks( "First para.\n\nSecond para." );
pcle_eq( count( $two ), 2, 'a blank line still separates two paragraphs' );

// A soft break inside a paragraph still joins.
$soft = pcle_authoring_text_to_blocks( "One line.\nSame paragraph." );
pcle_eq( count( $soft ), 1, 'consecutive plain lines are still one paragraph' );
pcle_eq( $soft[0]['text'], 'One line. Same paragraph.', 'joined with a space' );

// What gets stored is block markup, which is what opens cleanly in wp-admin.
$stored_blocks = pcle_authoring_content_from_text( "## Heading\n\nText." );
pcle_ok( false !== strpos( $stored_blocks, '<!-- wp:heading' ), 'headings are stored as blocks, not bare HTML' );
pcle_ok( false !== strpos( $stored_blocks, '<!-- wp:paragraph' ), 'paragraphs are stored as blocks' );

/*
 * No HTML from the client, ever. Note it is ESCAPED rather than stripped: the
 * author sees what they typed instead of it silently vanishing.
 */
$hostile = pcle_authoring_content_from_text( 'Hi <script>alert(1)</script> <iframe src="x"></iframe> <b>bold</b> <img src=x onerror=alert(1)>' );
pcle_eq( strpos( $hostile, '<script' ), false, 'a script tag cannot be authored' );
pcle_eq( strpos( $hostile, '<iframe' ), false, 'an iframe cannot be authored' );
pcle_eq( strpos( $hostile, '<img' ), false, 'an image tag with an event handler cannot be authored' );
pcle_ok( false !== strpos( $hostile, '&lt;img' ), 'that image tag survives only as escaped, inert text' );
pcle_ok( false !== strpos( $hostile, '&lt;b&gt;' ), 'typed markup is escaped and shown, not silently dropped' );

/*
 * The tags above are neutralised by escaping, not by removal — so the string
 * "onerror" is still present, as text. What must never happen is it becoming
 * an attribute, which is what the assertions above actually check. Confirm the
 * rendered output agrees, since that is what reaches a reader's browser.
 */
$hostile_rendered = apply_filters( 'the_content', $hostile );
pcle_eq( strpos( $hostile_rendered, '<img' ), false, 'and it is still not a tag once rendered' );

// A javascript: URL must not become a link.
$scheme = pcle_authoring_content_from_text( 'Try [this](javascript:alert(1)).' );
pcle_eq( strpos( $scheme, 'javascript:' ), false, 'a javascript URL does not become a link' );
pcle_ok( false !== strpos( $scheme, 'this' ), 'and its label survives as plain text' );

/*
 * Images and embeds are authored syntax now, so they come back as text rather
 * than as a preserved region.
 */
$image_block = "<!-- wp:image {\"id\":1} -->\n<figure class=\"wp-block-image\"><img src=\"/x.png\" alt=\"A map\"/></figure>\n<!-- /wp:image -->";
$image_read  = pcle_authoring_text_from_content( $image_block );
pcle_eq( trim( $image_read['text'] ), '![A map](/x.png)', 'an image block reads back as authored text' );
pcle_eq( count( $image_read['preserved'] ), 0, 'and needs no preserved region' );

$embed_block = "<!-- wp:embed {\"url\":\"https://example.org/v\"} -->\n<figure class=\"wp-block-embed\"></figure>\n<!-- /wp:embed -->";
$embed_read  = pcle_authoring_text_from_content( $embed_block );
pcle_eq( trim( $embed_read['text'] ), '@ https://example.org/v', 'an embed block reads back as authored text' );

$answer_block = "<!-- wp:shortcode -->\n[pcle_model_answer]<p>Because the warden holds them.</p>[/pcle_model_answer]\n<!-- /wp:shortcode -->";
$answer_read  = pcle_authoring_text_from_content( $answer_block );
pcle_eq( trim( $answer_read['text'] ), '! Because the warden holds them.', 'a model answer reads back as authored text' );
pcle_ok(
	false !== strpos( pcle_authoring_content_from_text( $answer_read['text'] ), '[pcle_model_answer]' ),
	'and writes back out as its shortcode'
);

// Widgets: a key on a line of its own, stored as a shortcode the app replaces.
$widget_stored = pcle_authoring_content_from_text( "Before.\n\n[[widget:corporate-veil-tabs]]\n\nAfter." );
pcle_ok( false !== strpos( $widget_stored, '[pcle_widget key="corporate-veil-tabs"]' ), 'a widget key is stored as the widget shortcode' );
$widget_read = pcle_authoring_text_from_content( $widget_stored );
pcle_eq( $widget_read['editable'], true, 'a body holding a widget stays editable' );
pcle_ok( false !== strpos( $widget_read['text'], '[[widget:corporate-veil-tabs]]' ), 'and the widget reads back as its key' );
pcle_eq( trim( do_shortcode( '[pcle_widget key="corporate-veil-tabs"]' ) ), '<div class="pcle-widget" data-widget="corporate-veil-tabs"></div>', 'rendered, it is an empty marker for the app to fill' );
pcle_eq( do_shortcode( '[pcle_widget key="Bad Key<script>"]' ), '', 'a malformed key renders nothing' );
pcle_ok( false === strpos( pcle_authoring_content_from_text( '[[widget:Bad Key]]' ), 'pcle_widget' ), 'and a malformed key is not stored as a widget' );

/*
 * Everything else is preserved rather than refused. Its content is copied from
 * the stored post on save, never rebuilt from the client, so re-serialising
 * something we could not fully parse still never happens.
 */
$preserved_cases = array(
	'pre-block HTML' => '<p>Written before the builder existed.</p>',
	'a table'        => "<!-- wp:table -->\n<figure class=\"wp-block-table\"><table><tr><td>x</td></tr></table></figure>\n<!-- /wp:table -->",
	'another plugin' => "<!-- wp:acme/widget {\"n\":1} /-->",
);

foreach ( $preserved_cases as $label => $content ) {
	$read = pcle_authoring_text_from_content( $content );
	pcle_eq( $read['editable'], true, "{$label} is editable" );
	pcle_eq( count( $read['preserved'] ), 1, "{$label} becomes one preserved region" );
	pcle_eq( trim( $read['text'] ), $read['preserved'][0]['token'], "{$label} is stood in for by its token" );

	// The round trip puts it back exactly as it was found.
	pcle_eq(
		trim( pcle_authoring_content_from_text( $read['text'], $content ) ),
		trim( $content ),
		"{$label} round trips byte for byte"
	);
}

pcle_eq( pcle_authoring_block_label( 'core/table' ), 'Table', 'a preserved region is named for what it is' );
pcle_eq( pcle_authoring_block_label( 'acme/widget' ), 'Widget', 'including one this plugin has never heard of' );
pcle_ok(
	is_wp_error( pcle_authoring_content_from_text( '[[block:0:deadbeef]]', '<p>Something else.</p>' ) ),
	'a token that does not match the stored block is an error'
);

pcle_eq( pcle_authoring_text_from_content( '' )['editable'], true, 'empty content is editable' );

/* ------------------------------------------------------------------ */
/* 24) The node editor endpoint                                       */
/* ------------------------------------------------------------------ */
pcle_section( '# Node editor endpoint' );

$editable_module = pcle_make_post( 'pcle_module', 'TEST Editable Module', array( '_pcle_unit_id' => $unit ) );
$created_posts[] = $editable_module;

pcle_eq( pcle_rest_get( 0, "/platform-cle/v1/authoring/nodes/{$editable_module}" )->get_status(), 401, 'anonymous cannot open a node for editing' );
pcle_eq( pcle_rest_get( $student, "/platform-cle/v1/authoring/nodes/{$editable_module}" )->get_status(), 403, 'a participant cannot open a node for editing' );

$saved = pcle_authoring_call(
	$admin,
	'PATCH',
	"/platform-cle/v1/authoring/nodes/{$editable_module}",
	array( 'body' => "## Section\n\nBody with **emphasis**." )
);
pcle_eq( $saved->get_status(), 200, 'staff can save an authored body' );

$reopened = pcle_rest_get( $admin, "/platform-cle/v1/authoring/nodes/{$editable_module}" )->get_data();
pcle_eq( $reopened['editable'], true, 'what the builder wrote, the builder can reopen' );
pcle_eq( trim( $reopened['body'] ), "## Section\n\nBody with **emphasis**.", 'and it comes back exactly as typed' );
pcle_ok( false !== strpos( $reopened['rendered'], '<strong>emphasis</strong>' ), 'the preview is the server rendering, with the emphasis applied' );
pcle_ok( isset( $reopened['program'] ) && $reopened['program']['id'] === $prog_a, 'the node knows which programme it belongs to' );

// A body written in WordPress opens as a preserved region, not read-only.
wp_update_post( array( 'ID' => $editable_module, 'post_content' => '<p>Legacy HTML from wp-admin.</p>' ) );
$legacy = pcle_rest_get( $admin, "/platform-cle/v1/authoring/nodes/{$editable_module}" )->get_data();
pcle_eq( $legacy['editable'], true, 'content the builder cannot express is still editable' );
pcle_eq( count( $legacy['preserved'] ), 1, 'and is reported as one preserved region' );
pcle_eq( $legacy['preserved'][0]['label'], 'Content written in WordPress', 'named for what it is' );
pcle_eq( trim( $legacy['body'] ), $legacy['preserved'][0]['token'], 'the body is the token standing in for it' );
pcle_ok( false !== strpos( $legacy['rendered'], 'Legacy HTML' ), 'and it is still rendered for reading' );

// Editing around a preserved region keeps it byte-for-byte.
$around = pcle_authoring_call(
	$admin,
	'PATCH',
	"/platform-cle/v1/authoring/nodes/{$editable_module}",
	array( 'body' => "## Before\n\n{$legacy['preserved'][0]['token']}\n\nAfter." )
);
pcle_eq( $around->get_status(), 200, 'a body carrying a preserved token saves' );
$kept = get_post_field( 'post_content', $editable_module );
pcle_ok( false !== strpos( $kept, '<p>Legacy HTML from wp-admin.</p>' ), 'the preserved region survives verbatim' );
pcle_ok( false !== strpos( $kept, '<h2>Before</h2>' ), 'and the authored parts around it were written' );

// A token that no longer matches the stored post is refused, not guessed at.
$stale = pcle_authoring_call(
	$admin,
	'PATCH',
	"/platform-cle/v1/authoring/nodes/{$editable_module}",
	array( 'body' => '[[block:0:deadbeef]]' )
);
pcle_eq( $stale->get_status(), 409, 'a stale preserved token is a conflict' );

// A token cannot be used to reach a block that is not there.
$forged = pcle_authoring_call(
	$admin,
	'PATCH',
	"/platform-cle/v1/authoring/nodes/{$editable_module}",
	array( 'body' => '[[block:99:00000000]]' )
);
pcle_eq( $forged->get_status(), 409, 'a token pointing at nothing is refused' );

// Images, embeds and model answers are first-class authored syntax.
pcle_authoring_call(
	$admin,
	'PATCH',
	"/platform-cle/v1/authoring/nodes/{$editable_module}",
	array( 'body' => "![A filing](https://example.org/a.png)\n\n@ https://example.org/v\n\n! The answer." )
);
$rich = pcle_rest_get( $admin, "/platform-cle/v1/authoring/nodes/{$editable_module}" )->get_data();
pcle_eq( count( $rich['preserved'] ), 0, 'none of it needs preserving' );
pcle_eq(
	trim( $rich['body'] ),
	"![A filing](https://example.org/a.png)\n\n@ https://example.org/v\n\n! The answer.",
	'image, embed and model answer all round trip'
);
$rich_stored = get_post_field( 'post_content', $editable_module );
pcle_ok( false !== strpos( $rich_stored, '<!-- wp:image -->' ), 'the image is stored as a native image block' );
pcle_ok( false !== strpos( $rich_stored, '<!-- wp:embed' ), 'the embed as a native embed block' );
pcle_ok( false !== strpos( $rich_stored, '[pcle_model_answer]' ), 'and the model answer as its shortcode' );

// Google Drive has no oEmbed endpoint, so its links get our own player.
pcle_authoring_call(
	$admin,
	'PATCH',
	"/platform-cle/v1/authoring/nodes/{$editable_module}",
	array( 'body' => '@ https://drive.google.com/file/d/1AbC-d_E2/view?usp=sharing' )
);
pcle_ok(
	false !== strpos( pcle_render_as( $admin, $editable_module ), 'src="https://drive.google.com/file/d/1AbC-d_E2/preview"' ),
	'a Drive link renders as the Drive preview player'
);
pcle_eq(
	trim( pcle_rest_get( $admin, "/platform-cle/v1/authoring/nodes/{$editable_module}" )->get_data()['body'] ),
	'@ https://drive.google.com/file/d/1AbC-d_E2/view?usp=sharing',
	'a Drive embed still reads back as authored text'
);

pcle_authoring_call(
	$admin,
	'PATCH',
	"/platform-cle/v1/authoring/nodes/{$editable_module}",
	array( 'body' => '@ https://drive.google.com/file/d/1AbC-d_E2/view"onload="alert(1)' )
);
pcle_ok( false === strpos( pcle_render_as( $admin, $editable_module ), 'onload' ), 'nothing after the Drive file ID reaches the markup' );
wp_set_current_user( 0 );

// The client still cannot smuggle markup in through the new syntax.
pcle_authoring_call(
	$admin,
	'PATCH',
	"/platform-cle/v1/authoring/nodes/{$editable_module}",
	array( 'body' => '![x"onerror="alert(1)](javascript:alert(1))' )
);
$smuggled = get_post_field( 'post_content', $editable_module );
pcle_ok( false === strpos( $smuggled, 'javascript:' ), 'an image URL with a script scheme is dropped' );
pcle_ok( false === strpos( $smuggled, '"onerror="' ), 'and an alt attribute cannot break out of the tag' );
pcle_ok( false !== strpos( $smuggled, '&quot;onerror=&quot;' ), 'its quotes having been escaped instead' );

// The participant view shows what the author wrote.
pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$editable_module}", array( 'body' => '- alpha', 'status' => 'publish' ) );
$as_participant = pcle_rest_get( $student, "/platform-cle/v1/modules/{$editable_module}" )->get_data();
pcle_ok( false !== strpos( $as_participant['content'], '<li>alpha</li>' ), 'the participant sees the list the author wrote' );

// Creating a programme: the one creation with no parent.
$new_program = pcle_authoring_call( $admin, 'POST', '/platform-cle/v1/authoring/nodes', array( 'type' => 'pcle_program', 'title' => 'TEST Authored Programme' ) );
pcle_eq( $new_program->get_status(), 200, 'staff can create a programme' );
$created_posts[] = $new_program->get_data()['id'];
pcle_eq( $new_program->get_data()['status'], 'draft', 'a new programme starts as a draft' );

$with_credits = pcle_authoring_call(
	$admin,
	'PATCH',
	"/platform-cle/v1/authoring/nodes/{$new_program->get_data()['id']}",
	array( 'credits' => array( 'ks' => 2.6, 'mo' => 0 ) )
);
pcle_eq( $with_credits->get_status(), 200, 'credit hours can be set from the builder' );
pcle_eq( pcle_get_credit_hours( $new_program->get_data()['id'] )['ks'], 2.5, 'and are rounded to the quarter hour' );
pcle_eq( pcle_get_credit_hours( $new_program->get_data()['id'] )['mo'], 0.0, 'a blank jurisdiction stays unaccredited' );

/* ------------------------------------------------------------------ */
/* Attaching files                                                     */
/* ------------------------------------------------------------------ */
pcle_section( '# Attaching files' );

/**
 * Posts a file to the media endpoint the way an upload arrives.
 *
 * The bytes are written to a fresh temp file per call because
 * media_handle_sideload() MOVES what it is given: reusing one path would leave
 * the second call pointing at a file that is no longer there.
 */
function pcle_upload_to_node( $node_id, $filename, $bytes ) {
	// Plain tempnam(): wp_tempnam() lives in wp-admin/includes/file.php, which
	// this CLI context has not loaded.
	$tmp = tempnam( sys_get_temp_dir(), 'pcle' );
	file_put_contents( $tmp, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions

	$request = new WP_REST_Request( 'POST', "/platform-cle/v1/authoring/nodes/{$node_id}/media" );
	$request->set_file_params(
		array(
			'file' => array(
				'name'     => $filename,
				'tmp_name' => $tmp,
				'error'    => 0,
				'size'     => strlen( $bytes ),
			),
		)
	);

	return rest_do_request( $request );
}

$pdf_bytes = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
$png_bytes = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==' );

wp_set_current_user( $admin );

$up_pdf = pcle_upload_to_node( $editable_module, 'brief.pdf', $pdf_bytes );
pcle_eq( $up_pdf->get_status(), 200, 'staff can attach a document' );
$pdf_id = $up_pdf->get_data()['id'];
$created_posts[] = $pdf_id;
pcle_eq( $up_pdf->get_data()['token'], "[[media:{$pdf_id}]]", 'and are given the token for the body' );
pcle_ok( $up_pdf->get_data()['protected'], 'the file lands behind the download gate' );
pcle_ok(
	false !== strpos( get_attached_file( $pdf_id ), '/' . PCLE_PROTECTED_SUBDIR . '/' ),
	'in the protected directory on disk'
);
pcle_ok(
	false !== strpos( wp_get_attachment_url( $pdf_id ), 'pcle_download=' ),
	'and its URL is the gated endpoint, not the raw path'
);

$up_png = pcle_upload_to_node( $editable_module, 'exhibit.png', $png_bytes );
pcle_eq( $up_png->get_status(), 200, 'an image can be attached too' );
$png_id = $up_png->get_data()['id'];
$created_posts[] = $png_id;
pcle_ok( $up_png->get_data()['is_image'], 'and is reported as an image' );

// The allowlist is checked against the bytes, not the name.
$up_php = pcle_upload_to_node( $editable_module, 'shell.php', '<?php echo 1;' );
pcle_eq( $up_php->get_status(), 400, 'a script is refused' );
pcle_eq( $up_php->get_data()['code'], 'pcle_file_type_not_allowed', 'by type, and named as such' );

$up_disguised = pcle_upload_to_node( $editable_module, 'sneaky.pdf', '<?php echo 1;' );
pcle_eq( $up_disguised->get_status(), 400, 'a script wearing a .pdf name is refused' );

// Each kind becomes the block that suits it.
$doc_markup = pcle_authoring_content_from_text( "[[media:{$pdf_id}]]" );
pcle_ok( false !== strpos( $doc_markup, '<!-- wp:file' ), 'a document becomes a file block' );
pcle_ok( false !== strpos( $doc_markup, 'pcle_download=' ), 'pointing at the gated URL' );

$img_markup = pcle_authoring_content_from_text( "[[media:{$png_id}]]" );
pcle_ok( false !== strpos( $img_markup, '<!-- wp:image' ), 'an image becomes an image block' );

// And reads back as the file, not as the URL it currently resolves to.
$media_back = pcle_authoring_text_from_content( $doc_markup . "\n\n" . $img_markup );
pcle_eq(
	trim( $media_back['text'] ),
	"[[media:{$pdf_id}]]\n\n[[media:{$png_id}]]",
	'both round trip as their attachment'
);
pcle_eq( count( $media_back['preserved'] ), 0, 'and neither needs preserving' );

// A reference to something that is not there leaves nothing behind.
pcle_eq(
	trim( pcle_authoring_content_from_text( '[[media:99999999]]' ) ),
	'',
	'a token for a missing attachment writes nothing'
);

// Someone with no rights over the programme cannot attach to it.
wp_set_current_user( $student );
$up_student = pcle_upload_to_node( $editable_module, 'brief.pdf', $pdf_bytes );
pcle_eq( $up_student->get_status(), 403, 'a participant cannot attach files' );

wp_set_current_user( 0 );
$up_out = pcle_upload_to_node( $editable_module, 'brief.pdf', $pdf_bytes );
pcle_eq( $up_out->get_status(), 401, 'nor can a signed-out visitor' );

// Songs: an audio attachment becomes a player, and reads back as its token.
$mp3_bytes = "ID3\x03\x00\x00\x00\x00\x00\x00" . str_repeat( "\xFF\xFB\x90\x64" . str_repeat( "\x00", 413 ), 40 );
wp_set_current_user( $admin );
$up_mp3 = pcle_upload_to_node( $editable_module, 'song.mp3', $mp3_bytes );
pcle_eq( $up_mp3->get_status(), 200, 'staff can attach a song' );
$mp3_id          = $up_mp3->get_data()['id'];
$created_posts[] = $mp3_id;
$audio_markup    = pcle_authoring_media_markup( $mp3_id );
pcle_ok( false !== strpos( $audio_markup, '<audio controls' ), 'a song is drawn as an audio player, not a download link' );
pcle_ok( false !== strpos( $audio_markup, 'wp:audio' ), 'in an audio block' );
pcle_eq( trim( pcle_authoring_text_from_content( $audio_markup )['text'] ), sprintf( '[[media:%d]]', $mp3_id ), 'which reads back as its media token' );

// An audio-only .m4a sniffs as video/mp4; it is accepted when it really is an MP4 container.
$m4a_bytes = "\x00\x00\x00\x20ftypisom\x00\x00\x02\x00isomiso2mp41" . str_repeat( "\x00", 400 );
$up_m4a    = pcle_upload_to_node( $editable_module, 'song.m4a', $m4a_bytes );
pcle_eq( $up_m4a->get_status(), 200, 'an m4a song is accepted' );
$created_posts[] = $up_m4a->get_data()['id'];
pcle_eq( $up_m4a->get_data()['mime'], 'audio/mp4', 'and is stored as audio' );
pcle_eq( pcle_upload_to_node( $editable_module, 'fake.m4a', '<?php echo 1;' )->get_status(), 400, 'a file named .m4a that is not an MP4 container is still refused' );

// Byte ranges, so audio can seek and Safari will play it at all.
pcle_eq( pcle_parse_byte_range( 'bytes=0-99', 1000 ), array( 0, 99 ), 'a range from the start' );
pcle_eq( pcle_parse_byte_range( 'bytes=500-', 1000 ), array( 500, 999 ), 'an open-ended range runs to the end' );
pcle_eq( pcle_parse_byte_range( 'bytes=-100', 1000 ), array( 900, 999 ), 'a suffix range is the last bytes' );
pcle_eq( pcle_parse_byte_range( 'bytes=900-5000', 1000 ), array( 900, 999 ), 'an end past the file is clipped' );
pcle_eq( pcle_parse_byte_range( 'bytes=1000-', 1000 ), false, 'a start past the end is unsatisfiable' );
pcle_eq( pcle_parse_byte_range( 'bytes=5-2', 1000 ), false, 'a backwards range is unsatisfiable' );
pcle_eq( pcle_parse_byte_range( 'items=0-1', 1000 ), null, 'another unit is ignored' );
pcle_eq( pcle_parse_byte_range( 'bytes=0-1,5-9', 1000 ), null, 'several ranges are ignored, the whole file is sent' );

/*
 * Direct uploads: the browser sends the file to a one-time address, so a file
 * larger than the web app's own request cap can still be attached. Held to the
 * same rules as the ordinary route, and the address is good for one file.
 */
pcle_section( '# Learner access (the app, not WordPress)' );

$app_url_filter = function () {
	return 'https://app.test/';
};
add_filter( 'pcle_app_url', $app_url_filter );
pcle_eq( pcle_app_url( '/my-training' ), 'https://app.test/my-training', 'the app address comes from one place' );

$mails = array();
$mail_capture = function ( $null, $atts ) use ( &$mails ) {
	$mails[] = array( 'to' => $atts['to'], 'subject' => $atts['subject'], 'body' => $atts['message'] );
	return true;
};
add_filter( 'pre_wp_mail', $mail_capture, 10, 2 );

$invitee = 'learner.access.' . wp_generate_password( 6, false, false ) . '@example.test';
wp_set_current_user( $admin );
$bulk = pcle_bulk_enroll( $prog_a, array( $invitee ), true );
pcle_eq( $bulk['created'], 1, 'an address with no account gets one' );
$invited = get_user_by( 'email', $invitee );
$created_users[] = $invited->ID;

$by_subject = function ( $needle ) use ( &$mails ) {
	foreach ( $mails as $mail ) {
		if ( false !== strpos( $mail['subject'], $needle ) ) {
			return $mail;
		}
	}
	return null;
};
$welcome = $by_subject( 'Armory account' );
pcle_ok( null !== $welcome, 'the new learner is sent the Armory account email' );
pcle_ok( false !== strpos( $welcome['body'], 'https://app.test/reset-password?login=' ), 'whose link is the app\'s set-password page' );
pcle_ok( false === strpos( $welcome['body'], 'wp-login.php' ), 'and never WordPress\'s login' );
pcle_ok( false === strpos( $welcome['body'], 'Hello ' . $invited->user_login ), 'and does not greet them by a login made from their email' );

$enrolled = $by_subject( 'You are enrolled' );
pcle_ok( null !== $enrolled && false !== strpos( $enrolled['body'], 'https://app.test/programs/' . $prog_a ), 'the enrolment email links to the programme in the app' );
pcle_ok( false === strpos( $enrolled['body'], '/program/' ), 'not to WordPress\'s own page for it' );

// The link in the email sets the password, once.
preg_match( '#reset-password\?login=([^&]+)&key=(\S+)#', $welcome['body'], $link );
$login = rawurldecode( $link[1] );
$key   = $link[2];
$reset = function ( $password ) use ( $login, $key ) {
	return pcle_authoring_call( 0, 'POST', '/platform-cle/v1/account/reset', array( 'login' => $login, 'key' => $key, 'password' => $password ) );
};
pcle_eq( $reset( 'short' )->get_status(), 400, 'a password that is too short is refused' );
pcle_eq( $reset( $invitee )->get_status(), 400, 'so is one that is their own email address' );
$done = $reset( 'a-long-enough-password' );
pcle_eq( $done->get_status(), 200, 'a good password is accepted by the link' );
pcle_ok( ! is_wp_error( wp_authenticate( $login, 'a-long-enough-password' ) ), 'and they can sign in with it' );
pcle_eq( $reset( 'another-long-password-1' )->get_status(), 400, 'the link works once' );
pcle_eq( pcle_authoring_call( 0, 'POST', '/platform-cle/v1/account/reset', array( 'login' => $login, 'key' => 'nonsense', 'password' => 'a-long-enough-password-2' ) )->get_status(), 400, 'a made-up key is refused' );

// Forgot password: the same answer for everyone, one email, and only for real accounts.
$mails = array();
$forgot = function ( $email ) {
	return pcle_authoring_call( 0, 'POST', '/platform-cle/v1/account/forgot', array( 'email' => $email ) );
};
$known = $forgot( $invitee );
pcle_eq( $known->get_data(), array( 'sent' => true ), 'asking to reset says it was sent' );
pcle_eq( count( $mails ), 1, 'and sends one email to a real account' );
pcle_ok( false !== strpos( $mails[0]['body'], 'https://app.test/reset-password?login=' ), 'with the app\'s link' );
pcle_eq( $forgot( 'nobody.here.' . wp_generate_password( 6, false, false ) . '@example.test' )->get_data(), array( 'sent' => true ), 'an address with no account gets the same answer' );
pcle_eq( count( $mails ), 1, 'and nothing is sent' );
$forgot( $invitee );
pcle_eq( count( $mails ), 1, 'asking again at once sends nothing more' );
pcle_eq( $forgot( 'not an email' )->get_status(), 200, 'rubbish is answered the same way' );

remove_filter( 'pre_wp_mail', $mail_capture, 10 );
remove_filter( 'pcle_app_url', $app_url_filter );

pcle_section( '# Direct uploads' );

$ticket_for = function ( $uid, $node ) {
	return pcle_authoring_call( $uid, 'POST', "/platform-cle/v1/authoring/nodes/{$node}/upload-ticket" );
};
$send_to = function ( $ticket, $filename, $bytes ) {
	$tmp = tempnam( sys_get_temp_dir(), 'pcle' );
	file_put_contents( $tmp, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions

	wp_set_current_user( 0 ); // the browser carries no credentials, only the address
	$request = new WP_REST_Request( 'POST', "/platform-cle/v1/upload/{$ticket}" );
	$request->set_file_params( array( 'file' => array( 'name' => $filename, 'tmp_name' => $tmp, 'error' => 0, 'size' => strlen( $bytes ) ) ) );

	return rest_do_request( $request );
};
$ticket_of = function ( $response ) {
	return basename( $response->get_data()['url'] );
};

pcle_eq( $ticket_for( $student, $editable_module )->get_status(), 403, 'a participant cannot be given an upload address' );
pcle_eq( $ticket_for( 0, $editable_module )->get_status(), 401, 'nor can a signed-out visitor' );

$issued = $ticket_for( $admin, $editable_module );
pcle_eq( $issued->get_status(), 200, 'an author is given an upload address' );
pcle_eq( strpos( $issued->get_data()['url'], '/platform-cle/v1/upload/' ) !== false, true, 'it points at the upload route' );
pcle_eq( $issued->get_data()['max_bytes'] > 0, true, 'and says how large a file the server takes' );

$sent = $send_to( $ticket_of( $issued ), 'direct.pdf', $pdf_bytes );
pcle_eq( $sent->get_status(), 200, 'a file sent to it is attached' );
$created_posts[] = $sent->get_data()['id'];
pcle_eq( $sent->get_data()['protected'], true, 'and lands in the protected directory like any other' );

pcle_eq( $send_to( $ticket_of( $issued ), 'again.pdf', $pdf_bytes )->get_status(), 401, 'the address is good for one file' );
pcle_eq( $send_to( str_repeat( 'a', 40 ), 'x.pdf', $pdf_bytes )->get_status(), 401, 'a made-up address is refused' );

$php_ticket = $ticket_for( $admin, $editable_module );
pcle_eq( $send_to( $ticket_of( $php_ticket ), 'shell.php', '<?php echo 1;' )->get_status(), 400, 'a file the builder does not take is refused here too' );
pcle_eq( $send_to( $ticket_of( $php_ticket ), 'retry.pdf', $pdf_bytes )->get_status(), 401, 'and a refused file spends the address' );

$audio_types = array_values( pcle_authoring_upload_types() );
pcle_eq( in_array( 'audio/mpeg', $audio_types, true ) && in_array( 'audio/mp4', $audio_types, true ), true, 'the builder takes songs (mp3 and m4a)' );

/* ------------------------------------------------------------------ */
/* 25) The week-to-unit migration                                     */
/* ------------------------------------------------------------------ */
/*
 * Renaming the concept moved the post type and the relationship meta key, so
 * existing rows have to move with them. This is the only part of the rename
 * that can destroy something: without it an install keeps its units as an
 * unregistered post type — invisible in the admin — and every module and
 * session loses its parent, because the code reads a meta key the rows do not
 * carry.
 */
pcle_section( '# Week to unit migration' );

$legacy_program = pcle_make_post( 'pcle_program', 'TEST Legacy Programme' );
$legacy_unit    = pcle_make_post( 'pcle_unit', 'TEST Legacy Unit', array( '_pcle_program_id' => $legacy_program ) );
$legacy_module  = pcle_make_post( 'pcle_module', 'TEST Legacy Module', array( '_pcle_unit_id' => $legacy_unit ) );
$legacy_event   = pcle_make_post( 'pcle_event', 'TEST Legacy Session', array( '_pcle_unit_id' => $legacy_unit ) );
$created_posts  = array_merge( $created_posts, array( $legacy_program, $legacy_unit, $legacy_module, $legacy_event ) );

pcle_eq( count( pcle_get_units( $legacy_program ) ), 1, 'the fixture starts with a reachable unit' );

// Put this fixture back the way an install looked before the rename.
// phpcs:disable WordPress.DB.DirectDatabaseQuery
$wpdb->update( $wpdb->posts, array( 'post_type' => 'pcle_week' ), array( 'ID' => $legacy_unit ) );
$wpdb->update( $wpdb->postmeta, array( 'meta_key' => '_pcle_week_id' ), array( 'post_id' => $legacy_module, 'meta_key' => '_pcle_unit_id' ) );
$wpdb->update( $wpdb->postmeta, array( 'meta_key' => '_pcle_week_id' ), array( 'post_id' => $legacy_event, 'meta_key' => '_pcle_unit_id' ) );
// phpcs:enable WordPress.DB.DirectDatabaseQuery
wp_cache_flush();

pcle_eq( count( pcle_get_units( $legacy_program ) ), 0, 'before migrating, the old rows are invisible to the new code' );
pcle_eq( count( pcle_get_modules( $legacy_unit ) ), 0, 'and its modules have lost their parent' );

$migrated = pcle_migrate_week_to_unit();

pcle_ok( $migrated['posts'] >= 1, 'the migration reports the units it moved' );
pcle_ok( $migrated['meta'] >= 2, 'and the relationship rows it moved' );
pcle_eq( get_post_type( $legacy_unit ), 'pcle_unit', 'the unit is now of the new type' );
pcle_eq( count( pcle_get_units( $legacy_program ) ), 1, 'the unit is reachable from its programme again' );
pcle_eq( count( pcle_get_modules( $legacy_unit ) ), 1, 'its module found its parent again' );
pcle_eq( count( pcle_get_events( $legacy_unit ) ), 1, 'and so did its session — both hang off the same key' );

// It runs on every version bump, so a second pass must be a no-op.
$again = pcle_migrate_week_to_unit();
pcle_eq( $again['posts'], 0, 'a second migration pass moves no posts' );
pcle_eq( $again['meta'], 0, 'and no relationship rows' );
pcle_eq( count( pcle_get_units( $legacy_program ) ), 1, 'and the hierarchy is still intact afterwards' );

/* ------------------------------------------------------------------ */
/* 26) Emails                                                         */
/* ------------------------------------------------------------------ */
pcle_section( '# Emails' );
$before = count( $GLOBALS['pcle_mail'] );
pcle_enroll_user( $prog_b, $student ); // student not yet in program B
pcle_eq( count( $GLOBALS['pcle_mail'] ) - $before, 1, 'new enrollment fires one confirmation email' );
$last_mail = end( $GLOBALS['pcle_mail'] );
pcle_ok( false !== strpos( $last_mail['subject'], 'TEST Program B' ), 'enrollment email subject names the program' );

$before = count( $GLOBALS['pcle_mail'] );
pcle_enroll_user( $prog_b, $student ); // already enrolled
pcle_eq( count( $GLOBALS['pcle_mail'] ) - $before, 0, 're-enroll does not resend' );

$rem_event       = pcle_make_post( 'pcle_event', 'TEST Session', array( '_pcle_unit_id' => $unit ) );
$created_posts[] = $rem_event;
$rdt = new DateTime( 'now', wp_timezone() );
$rdt->modify( '+2 hours' );
update_post_meta( $rem_event, '_pcle_event_datetime', $rdt->format( 'Y-m-d H:i:s' ) );

/*
 * The reminder de-duplicates through post meta, which is global state another
 * process can consume: any HTTP request to the site can spawn WP-Cron, and if
 * that runs the reminder job first it marks this event as sent and the
 * assertion below sees nothing. Clearing the marker here makes the test own
 * its own state instead of racing whatever else is talking to the site.
 */
delete_post_meta( $rem_event, '_pcle_reminder_sent' );

/**
 * Counts captured mail addressed to one recipient.
 *
 * The reminder job sweeps every session on the site, so on a seeded install
 * it legitimately mails other cohorts too. Counting the global total would
 * make this assertion depend on whatever demo content happens to have a
 * session due — which is exactly how it broke.
 *
 * @param string $email    Recipient to count.
 * @param int    $from     Index to start counting from.
 * @return int
 */
function pcle_mail_count_for( $email, $from ) {
	$found = 0;

	foreach ( array_slice( $GLOBALS['pcle_mail'], $from ) as $mail ) {
		$to = is_array( $mail['to'] ) ? $mail['to'] : array( $mail['to'] );

		if ( in_array( $email, $to, true ) ) {
			$found++;
		}
	}

	return $found;
}

$student_email = get_userdata( $student )->user_email;

$before = count( $GLOBALS['pcle_mail'] );
pcle_send_session_reminders();
pcle_eq( pcle_mail_count_for( $student_email, $before ), 1, 'session reminder emails the enrolled student' );

$before = count( $GLOBALS['pcle_mail'] );
pcle_send_session_reminders();
pcle_eq( pcle_mail_count_for( $student_email, $before ), 0, 'reminder is de-duplicated on re-run' );

/* ------------------------------------------------------------------ */
/* Quizzes                                                            */
/* ------------------------------------------------------------------ */
pcle_section( '# Quizzes' );

$quiz = pcle_make_post( 'pcle_quiz', 'TEST Quiz', array( '_pcle_module_id' => $module ) );
$created_posts[] = $quiz;

// A quiz is curriculum: it hangs off a module and is gated like everything else.
pcle_eq( pcle_get_program_for_post( $quiz ), $prog_a, 'quiz walks up to its programme' );
pcle_eq( in_array( 'pcle_quiz', pcle_allowed_child_types( 'pcle_module' ), true ), true, 'a module may contain a quiz' );
pcle_eq( in_array( 'pcle_quiz', pcle_protected_post_types(), true ), true, 'quizzes are REST-protected' );
pcle_eq( pcle_can_access_post( $quiz, $student ), true, 'enrolled student can access a quiz in their programme' );
pcle_eq( pcle_can_access_post( $quiz, $outsider ), false, 'unenrolled user cannot access a quiz' );

// The sanitiser is the only way questions get stored, so it carries the rules.
$stored = pcle_set_quiz_questions(
	$quiz,
	array(
		array(
			'prompt'   => 'Who is the proper respondent?',
			'type'     => 'single',
			'required' => true,
			'feedback' => 'The immediate custodian.',
			'choices'  => array(
				array( 'text' => 'The facility warden', 'correct' => true ),
				array( 'text' => 'The Attorney General', 'correct' => true ),
				array( 'text' => 'The sentencing judge' ),
			),
		),
		array(
			'prompt'  => 'Which of these are habeas grounds?',
			'type'    => 'multiple',
			'choices' => array(
				array( 'text' => 'Prolonged detention', 'correct' => true ),
				array( 'text' => 'Unlawful custody', 'correct' => true ),
				array( 'text' => 'Dislike of the venue' ),
			),
		),
		array(
			'prompt' => 'What would you argue first, and why?',
			'type'   => 'text',
		),
		// Dropped: no prompt at all.
		array( 'type' => 'single', 'choices' => array( array( 'text' => 'x' ), array( 'text' => 'y' ) ) ),
		// Dropped: a scored question needs something to choose between.
		array( 'prompt' => 'Only one option?', 'type' => 'single', 'choices' => array( array( 'text' => 'x' ) ) ),
	)
);

pcle_eq( count( $stored ), 3, 'sanitiser keeps the three usable questions' );
pcle_eq( $stored[0]['key'], 'q1', 'questions get a generated key' );
pcle_eq( $stored[0]['choices'][1]['correct'], false, '"one correct answer" keeps only the first correct choice' );
pcle_eq( $stored[1]['choices'][0]['correct'], true, 'multiple-answer questions keep every correct choice' );
pcle_eq( $stored[1]['choices'][1]['correct'], true, 'multiple-answer questions keep the second correct choice' );
pcle_eq( count( $stored[2]['choices'] ), 0, 'free-text questions have no choices' );

/*
 * The builder's "Add a question" button sends a placeholder question rather
 * than a blank one, because a blank one is dropped by the rule directly above
 * — which made adding the first question of a quiz impossible. This pins the
 * contract from the other side: whatever the editor sends for a new question
 * has to survive the save that created it.
 *
 * If this fails, check apps/web/src/app/actions/authoring.ts (blankQuestion).
 */
$fresh = pcle_sanitize_quiz_questions(
	array(
		array(
			'key'      => '',
			'type'     => 'single',
			'prompt'   => 'New question',
			'help'     => '',
			'feedback' => '',
			'required' => false,
			'choices'  => array(
				array( 'key' => '', 'text' => 'New answer', 'correct' => false ),
				array( 'key' => '', 'text' => 'New answer', 'correct' => false ),
			),
		),
	)
);
pcle_eq( count( $fresh ), 1, 'a newly added question survives its first save' );
pcle_eq( count( $fresh[0]['choices'] ), 2, 'and keeps both of its blank answers' );
pcle_eq( $fresh[0]['choices'][0]['key'] === $fresh[0]['choices'][1]['key'], false, 'whose keys are distinct despite identical text' );

// A scored question nobody can get right is an authoring slip, not a valid quiz.
$rescued = pcle_sanitize_quiz_questions(
	array(
		array(
			'prompt'  => 'Nothing marked correct',
			'type'    => 'single',
			'choices' => array( array( 'text' => 'a' ), array( 'text' => 'b' ) ),
		),
	)
);
pcle_eq( $rescued[0]['choices'][0]['correct'], true, 'a question with no correct answer gets one' );

// Duplicate keys would make two questions share a form field on submission.
$deduped = pcle_sanitize_quiz_questions(
	array(
		array( 'prompt' => 'First', 'type' => 'text', 'key' => 'same' ),
		array( 'prompt' => 'Second', 'type' => 'text', 'key' => 'same' ),
	)
);
pcle_eq( $deduped[0]['key'] === $deduped[1]['key'], false, 'duplicate question keys are made unique' );

// Free text is deliberately unscored, so it cannot be part of the maximum.
pcle_eq( pcle_quiz_max_score( $quiz ), 2, 'max score counts only the scored questions' );

/*
 * The one that matters. Everything above is correctness; this is the leak the
 * plugin has already had twice in another form.
 */
$taking = pcle_quiz_questions_for_taking( $quiz );
$leaked = 0;
foreach ( $taking as $question ) {
	$leaked += array_key_exists( 'feedback', $question ) ? 1 : 0;

	foreach ( $question['choices'] as $choice ) {
		$leaked += array_key_exists( 'correct', $choice ) ? 1 : 0;
	}
}
pcle_eq( count( $taking ), 3, 'the participant shape has every question' );
pcle_eq( $leaked, 0, 'the participant shape leaks no answers and no feedback' );
pcle_eq( $taking[0]['choices'][0]['text'], 'The facility warden', 'the participant shape keeps the choice text' );

// Gating and pass mark: stored from the start, enforced when scoring lands.
pcle_eq( pcle_quiz_gates_completion( $quiz ), false, 'a quiz does not gate its module by default' );
update_post_meta( $quiz, PCLE_QUIZ_GATES_META, 1 );
pcle_eq( pcle_quiz_gates_completion( $quiz ), true, 'gating can be switched on per quiz' );

/*
 * Switched back off before moving on. This fixture hangs off $module, which
 * later sections complete, and a quiz left gating would block them for the
 * rest of the run — the gating tests below build their own fixture for that.
 */
delete_post_meta( $quiz, PCLE_QUIZ_GATES_META );
pcle_eq( pcle_quiz_gates_completion( $quiz ), false, 'gating can be switched back off' );
pcle_eq( pcle_quiz_pass_mark( $quiz ), PCLE_QUIZ_DEFAULT_PASS_MARK, 'pass mark defaults when unset' );
pcle_eq( pcle_sanitize_quiz_pass_mark( 0 ), 1, 'pass mark cannot be zero' );
pcle_eq( pcle_sanitize_quiz_pass_mark( 250 ), 100, 'pass mark is capped at 100' );

/* ------------------------------------------------------------------ */
/* Quiz marking and attempts                                          */
/* ------------------------------------------------------------------ */
pcle_section( '# Quiz marking' );

$marked_quiz = pcle_make_post( 'pcle_quiz', 'TEST Marked Quiz', array( '_pcle_module_id' => $module2 ) );
$created_posts[] = $marked_quiz;

pcle_set_quiz_questions(
	$marked_quiz,
	array(
		array(
			'key'     => 'respondent',
			'prompt'  => 'Proper respondent?',
			'type'    => 'single',
			'choices' => array(
				array( 'key' => 'warden', 'text' => 'The facility warden', 'correct' => true ),
				array( 'key' => 'ag', 'text' => 'The Attorney General' ),
			),
		),
		array(
			'key'     => 'grounds',
			'prompt'  => 'Valid grounds?',
			'type'    => 'multiple',
			'choices' => array(
				array( 'key' => 'prolonged', 'text' => 'Prolonged detention', 'correct' => true ),
				array( 'key' => 'unlawful', 'text' => 'Unlawful custody', 'correct' => true ),
				array( 'key' => 'venue', 'text' => 'Venue dislike' ),
			),
		),
		array( 'key' => 'thoughts', 'prompt' => 'What would you argue first?', 'type' => 'text' ),
	)
);

// Marking is a pure function of the questions and the answers.
$all_right = pcle_mark_quiz( $marked_quiz, array(
	'respondent' => 'warden',
	'grounds'    => array( 'unlawful', 'prolonged' ), // order must not matter
	'thoughts'   => 'Custody first.',
) );
pcle_eq( $all_right['score'], 2, 'every scored question right gives full marks' );
pcle_eq( $all_right['max_score'], 2, 'the free-text question is not part of the maximum' );
pcle_eq( $all_right['percent'], 100, 'full marks is 100%' );
pcle_eq( $all_right['passed'], true, 'full marks passes' );
pcle_eq( $all_right['questions'][2]['scored'], false, 'free text is recorded but not scored' );
pcle_eq( $all_right['questions'][2]['response'], 'Custody first.', 'the free-text response is kept' );

// All-or-nothing on multiple answers: half right is not half a mark.
$half = pcle_mark_quiz( $marked_quiz, array( 'respondent' => 'warden', 'grounds' => array( 'prolonged' ) ) );
pcle_eq( $half['score'], 1, 'a partially correct multiple answer scores nothing' );
pcle_eq( $half['percent'], 50, 'one of two scored questions is 50%' );
pcle_eq( $half['passed'], false, '50% is below the default pass mark' );

// Choosing a wrong extra is just as wrong as missing one.
$extra = pcle_mark_quiz( $marked_quiz, array( 'grounds' => array( 'prolonged', 'unlawful', 'venue' ) ) );
pcle_eq( $extra['questions'][1]['correct'], false, 'an extra wrong choice fails the question' );

$unanswered = pcle_mark_quiz( $marked_quiz, array() );
pcle_eq( $unanswered['score'], 0, 'answering nothing scores nothing' );
pcle_eq( $unanswered['questions'][0]['answered'], false, 'an unanswered question is reported as such' );

// Recording an attempt.
$attempt = pcle_record_quiz_attempt( $marked_quiz, array( 'respondent' => 'warden', 'grounds' => array( 'prolonged', 'unlawful' ) ), $student );
pcle_eq( is_wp_error( $attempt ), false, 'an attempt can be recorded' );
pcle_eq( $attempt['passed'], true, 'the recorded attempt passed' );
pcle_eq( count( pcle_get_quiz_attempts( $marked_quiz, $student ) ), 1, 'the attempt is stored' );
pcle_eq( pcle_user_passed_quiz( $marked_quiz, $student ), true, 'the student has passed the quiz' );
pcle_eq( pcle_user_passed_quiz( $marked_quiz, $outsider ), false, 'another user has not' );

// Several sittings are all kept, and passing once is permanent.
pcle_record_quiz_attempt( $marked_quiz, array( 'respondent' => 'ag' ), $student );
pcle_eq( count( pcle_get_quiz_attempts( $marked_quiz, $student ) ), 2, 'a second attempt is kept alongside the first' );
pcle_eq( pcle_user_passed_quiz( $marked_quiz, $student ), true, 'a later worse attempt does not undo having passed' );

// A stored grade is a statement about a moment: editing the quiz afterwards
// must not rewrite it.
$before_edit = pcle_get_quiz_attempts( $marked_quiz, $student )[1]['score'];
pcle_set_quiz_questions( $marked_quiz, array_merge(
	pcle_get_quiz_questions( $marked_quiz ),
	array( array( 'key' => 'extra', 'prompt' => 'Added later', 'type' => 'single',
		'choices' => array( array( 'key' => 'a', 'text' => 'A', 'correct' => true ), array( 'key' => 'b', 'text' => 'B' ) ) ) )
) );
pcle_eq( pcle_get_quiz_attempts( $marked_quiz, $student )[1]['score'], $before_edit, 'editing the quiz does not change a recorded grade' );

// Required questions are enforced server-side, not just by the browser.
$req_quiz = pcle_make_post( 'pcle_quiz', 'TEST Required Quiz', array( '_pcle_module_id' => $module2 ) );
$created_posts[] = $req_quiz;
pcle_set_quiz_questions( $req_quiz, array(
	array( 'key' => 'must', 'prompt' => 'Must answer', 'type' => 'single', 'required' => true,
		'choices' => array( array( 'key' => 'a', 'text' => 'A', 'correct' => true ), array( 'key' => 'b', 'text' => 'B' ) ) ),
) );
$refused = pcle_record_quiz_attempt( $req_quiz, array(), $student );
pcle_eq( is_wp_error( $refused ), true, 'a submission missing a required answer is refused' );
pcle_eq( $refused->get_error_data()['status'], 400, 'the refusal is a 400' );
pcle_eq( $refused->get_error_data()['missing'], array( 'must' ), 'the refusal names the missing question' );
pcle_eq( count( pcle_get_quiz_attempts( $req_quiz, $student ) ), 0, 'a refused submission records nothing' );

// Study mode: the answers showing, only where an author allowed it, and
// never for a quiz that counts.
$study_quiz = pcle_make_post( 'pcle_quiz', 'TEST Study Quiz', array( '_pcle_module_id' => $module2 ) );
$created_posts[] = $study_quiz;
pcle_set_quiz_questions( $study_quiz, array(
	array( 'key' => 's1', 'prompt' => 'Pick B', 'type' => 'single', 'feedback' => 'Because B.',
		'choices' => array( array( 'key' => 'a', 'text' => 'A' ), array( 'key' => 'b', 'text' => 'B', 'correct' => true ) ) ),
) );

$study = function ( $uid ) use ( $study_quiz ) {
	return pcle_authoring_call( $uid, 'GET', "/platform-cle/v1/quizzes/{$study_quiz}/study" );
};
$patch_study = function ( $fields ) use ( $admin, $study_quiz ) {
	return pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$study_quiz}", $fields );
};

pcle_eq( pcle_quiz_allows_study( $study_quiz ), false, 'a quiz is closed to study until an author opens it' );
pcle_eq( $study( $student )->get_status(), 403, 'so the study route refuses a learner who has the programme' );
pcle_eq( $patch_study( array( 'study_mode' => true ) )->get_data()['study_mode'], true, 'an author can open a quiz to study' );

$studied = $study( $student );
pcle_eq( $studied->get_status(), 200, 'then a learner who has the programme can study it' );
pcle_eq( $studied->get_data()['questions'][0]['choices'][1]['correct'], true, 'and sees which choice is right' );
pcle_eq( $studied->get_data()['questions'][0]['feedback'], 'Because B.', 'and the feedback' );

$taking = pcle_authoring_call( $student, 'GET', "/platform-cle/v1/quizzes/{$study_quiz}" );
pcle_eq( isset( $taking->get_data()['questions'][0]['choices'][1]['correct'] ), false, 'sitting the quiz still shows no answers' );

$patch_study( array( 'gates_completion' => true ) );
pcle_eq( pcle_quiz_allows_study( $study_quiz ), false, 'a quiz that gates completion is never open to study' );
pcle_eq( $study( $student )->get_status(), 403, 'and the route refuses it, whatever the flag says' );
$patch_study( array( 'gates_completion' => false, 'study_mode' => false ) );
pcle_eq( $study( $student )->get_status(), 403, 'closing study closes the route' );

/*
 * Attempts must not outlive what they point at. WordPress reuses
 * auto-increment IDs, so an orphan row is not merely invisible — it can end up
 * attached to a future quiz, or to a future user, as somebody else's grade.
 */
$doomed = pcle_make_post( 'pcle_quiz', 'TEST Doomed Quiz', array( '_pcle_module_id' => $module2 ) );
pcle_set_quiz_questions( $doomed, array(
	array( 'key' => 'a', 'prompt' => 'A?', 'type' => 'single',
		'choices' => array( array( 'key' => 'y', 'text' => 'Y', 'correct' => true ), array( 'key' => 'n', 'text' => 'N' ) ) ),
) );
pcle_record_quiz_attempt( $doomed, array( 'a' => 'y' ), $student );
pcle_eq( count( pcle_get_quiz_attempts( $doomed, $student ) ), 1, 'the doomed quiz has an attempt' );
wp_delete_post( $doomed, true );
pcle_eq( count( pcle_get_quiz_attempts( $doomed, $student ) ), 0, 'deleting a quiz removes its attempts' );

// An empty quiz cannot be sat at all.
$empty_quiz = pcle_make_post( 'pcle_quiz', 'TEST Empty Quiz', array( '_pcle_module_id' => $module2 ) );
$created_posts[] = $empty_quiz;
pcle_eq( is_wp_error( pcle_record_quiz_attempt( $empty_quiz, array(), $student ) ), true, 'a quiz with no questions cannot be sat' );

/* ------------------------------------------------------------------ */
/* Quiz gating of module completion                                   */
/* ------------------------------------------------------------------ */
pcle_section( '# Quiz gating' );

$gate_quiz = pcle_make_post( 'pcle_quiz', 'TEST Gate Quiz', array( '_pcle_module_id' => $module ) );
$created_posts[] = $gate_quiz;
pcle_set_quiz_questions( $gate_quiz, array(
	array( 'key' => 'q', 'prompt' => 'Gate question', 'type' => 'single',
		'choices' => array( array( 'key' => 'right', 'text' => 'Right', 'correct' => true ), array( 'key' => 'wrong', 'text' => 'Wrong' ) ) ),
) );

pcle_unmark_module_complete( $module, $student );

// Off by default: an ungated quiz changes nothing.
pcle_eq( pcle_module_completion_blockers( $module, $student ), array(), 'an ungated quiz does not block completion' );
pcle_eq( pcle_mark_module_complete( $module, $student ), true, 'the module completes while the quiz is ungated' );

// Switched on, it blocks until passed.
pcle_unmark_module_complete( $module, $student );
update_post_meta( $gate_quiz, PCLE_QUIZ_GATES_META, 1 );
pcle_eq( pcle_module_completion_blockers( $module, $student ), array( $gate_quiz ), 'a required unpassed quiz blocks completion' );
pcle_eq( pcle_mark_module_complete( $module, $student ), false, 'the module refuses to complete' );
pcle_eq( pcle_is_module_complete( $module, $student ), false, 'and nothing was recorded' );

// A draft quiz must not be able to freeze a cohort.
wp_update_post( array( 'ID' => $gate_quiz, 'post_status' => 'draft' ) );
pcle_eq( pcle_module_completion_blockers( $module, $student ), array(), 'an unpublished required quiz does not block' );
wp_update_post( array( 'ID' => $gate_quiz, 'post_status' => 'publish' ) );

// Passing clears it.
pcle_record_quiz_attempt( $gate_quiz, array( 'q' => 'right' ), $student );
pcle_eq( pcle_module_completion_blockers( $module, $student ), array(), 'passing clears the blocker' );
pcle_eq( pcle_mark_module_complete( $module, $student ), true, 'the module completes once the quiz is passed' );

// The gate reaches program-level progress, not just the one call.
pcle_eq( pcle_get_program_progress( $prog_a, $student )['completed'] > 0, true, 'programme progress reflects the completion' );

// Staff marking their own are not held to it: they have not passed it, and need not.
pcle_eq( pcle_user_passed_quiz( $gate_quiz, $admin ), false, 'staff have not passed the required quiz' );
pcle_eq( pcle_module_completion_blockers( $module, $admin ), array(), 'and it does not block them' );
pcle_eq( pcle_rest_post_progress( $admin, $module, true )->get_status(), 200, 'they mark the gated module complete over REST' );
pcle_ok( pcle_is_module_complete( $module, $admin ), 'and it is recorded' );
pcle_unmark_module_complete( $module, $admin );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
/* Quiz results in the cohort report                                  */
/* ------------------------------------------------------------------ */
pcle_section( '# Quiz results in reports' );

/*
 * The report is built from grouped queries rather than the per-user helpers,
 * so — as with progress and attendance above — it has to be checked against
 * them, or the two drift apart without anything failing.
 */
$quiz_report = pcle_get_program_report( $prog_a )[ $student ];

$program_quizzes = pcle_get_program_quiz_ids( $prog_a );
pcle_eq( in_array( $gate_quiz, $program_quizzes, true ), true, 'a quiz is found from its programme' );
pcle_eq( $quiz_report['quizzes'], count( $program_quizzes ), 'the report counts every quiz in the programme' );
pcle_eq( $quiz_report['quizzes_passed'] >= 1, true, 'a passed quiz is counted' );
pcle_eq( $quiz_report['required_outstanding'], 0, 'nothing outstanding once the required quiz is passed' );

// Sitting a passed quiz again must not count twice.
pcle_record_quiz_attempt( $gate_quiz, array( 'q' => 'right' ), $student );
pcle_eq(
	pcle_get_program_report( $prog_a )[ $student ]['quizzes_passed'],
	$quiz_report['quizzes_passed'],
	'passing the same quiz twice still counts as one'
);

// A second required quiz, unpassed, is what the outstanding count is for.
$second_gate = pcle_make_post( 'pcle_quiz', 'TEST Second Gate', array( '_pcle_module_id' => $module2 ) );
$created_posts[] = $second_gate;
pcle_set_quiz_questions( $second_gate, array(
	array( 'key' => 'q', 'prompt' => 'Second gate', 'type' => 'single',
		'choices' => array( array( 'key' => 'a', 'text' => 'A', 'correct' => true ), array( 'key' => 'b', 'text' => 'B' ) ) ),
) );
update_post_meta( $second_gate, PCLE_QUIZ_GATES_META, 1 );

$with_outstanding = pcle_get_program_report( $prog_a )[ $student ];
pcle_eq( $with_outstanding['required_outstanding'], 1, 'an unpassed required quiz is reported as outstanding' );
pcle_eq(
	in_array( $second_gate, pcle_get_program_required_quiz_ids( $prog_a ), true ),
	true,
	'and it is listed among the programme required quizzes'
);

// An optional quiz left unsat is a different fact, and must not be counted.
$optional = pcle_make_post( 'pcle_quiz', 'TEST Optional', array( '_pcle_module_id' => $module2 ) );
$created_posts[] = $optional;
pcle_set_quiz_questions( $optional, array(
	array( 'key' => 'q', 'prompt' => 'Optional', 'type' => 'single',
		'choices' => array( array( 'key' => 'a', 'text' => 'A', 'correct' => true ), array( 'key' => 'b', 'text' => 'B' ) ) ),
) );
$with_optional = pcle_get_program_report( $prog_a )[ $student ];
pcle_eq( $with_optional['required_outstanding'], 1, 'an unsat optional quiz is not outstanding' );
pcle_eq( $with_optional['quizzes'], count( $program_quizzes ) + 2, 'but it does count towards the total' );

// A draft required quiz must not be chased, the same way it does not gate.
wp_update_post( array( 'ID' => $second_gate, 'post_status' => 'draft' ) );
pcle_eq(
	pcle_get_program_report( $prog_a )[ $student ]['required_outstanding'],
	0,
	'an unpublished required quiz is not reported as outstanding'
);
wp_update_post( array( 'ID' => $second_gate, 'post_status' => 'publish' ) );

// The CSV carries the same three facts, in the same order as the header.
$csv    = pcle_get_program_report_csv( $prog_a );
$header = $csv[0];
foreach ( array( 'Quizzes passed', 'Quizzes total', 'Required quizzes outstanding' ) as $column ) {
	pcle_ok( in_array( $column, $header, true ), "the CSV header carries \"{$column}\"" );
}
/*
 * Find the participant's own line rather than trusting the first data row:
 * rows are ordered by display name, so $csv[1] is whoever sorts first and the
 * assertion would pass for the wrong reason.
 */
$passed_col = array_search( 'Quizzes passed', $header, true );
$name_col   = array_search( 'Participant', $header, true );
$student_line = null;
foreach ( array_slice( $csv, 1 ) as $line ) {
	if ( get_userdata( $student )->display_name === $line[ $name_col ] ) {
		$student_line = $line;
	}
}
pcle_ok( null !== $student_line, 'the CSV has a line for the participant' );
pcle_eq(
	$student_line[ $passed_col ],
	(string) pcle_get_program_report( $prog_a )[ $student ]['quizzes_passed'],
	'and its quizzes-passed cell matches the report row'
);
pcle_eq( count( $csv[0] ), count( $csv[1] ), 'every CSV row is as wide as its header' );

/* ------------------------------------------------------------------ */
/* The report over REST                                               */
/* ------------------------------------------------------------------ */
pcle_section( '# Reports over REST' );

$report_route = "/platform-cle/v1/reports/programs/{$prog_a}";

/*
 * A cohort report is a list of other people's records, so it takes the
 * staff gate rather than the participant one. view_cle_content only says
 * somebody is enrolled somewhere.
 */
pcle_eq( pcle_rest_status( 0, $report_route ), 401, 'anonymous cannot read a report' );
pcle_eq( pcle_rest_status( $student, $report_route ), 403, 'a participant cannot read a report' );
pcle_eq( pcle_rest_status( $outsider, $report_route ), 403, 'nor can someone enrolled in nothing' );
pcle_eq( pcle_rest_status( $admin, $report_route ), 200, 'staff can' );
pcle_eq( pcle_rest_status( $admin, "/platform-cle/v1/reports/programs/{$module}" ), 404, 'a non-programme id is a 404' );

wp_set_current_user( $admin );
$report_body = rest_do_request( new WP_REST_Request( 'GET', $report_route ) )->get_data();

pcle_ok( isset( $report_body['participants'] ), 'the response carries participants' );
pcle_eq( $report_body['program']['id'], $prog_a, 'and names the programme' );

$rest_row = null;
foreach ( $report_body['participants'] as $participant ) {
	if ( (int) $participant['id'] === $student ) {
		$rest_row = $participant;
	}
}
pcle_ok( null !== $rest_row, 'the participant appears in the response' );

// The shaped row has to agree with the report it came from, or the API and
// the admin table will drift apart without anything failing.
$direct = pcle_get_program_report( $prog_a )[ $student ];
foreach ( array( 'completed', 'total', 'attended', 'sessions', 'quizzes_passed', 'quizzes', 'required_outstanding' ) as $field ) {
	pcle_eq( $rest_row[ $field ], (int) $direct[ $field ], "the API row agrees on {$field}" );
}

// The CSV route hands back rows, not a rendered file, so the columns are
// decided in one place only.
$csv_body = rest_do_request( new WP_REST_Request( 'GET', $report_route . '/csv' ) )->get_data();
pcle_eq( $csv_body['rows'][0], pcle_get_program_report_csv( $prog_a )[0], 'the CSV route returns the same header' );
pcle_ok( '' !== $csv_body['filename'], 'and suggests a filename' );
pcle_eq( pcle_rest_status( $student, $report_route . '/csv' ), 403, 'a participant cannot download the CSV either' );

wp_set_current_user( 0 );



/* ------------------------------------------------------------------ */
/* Enrollment over REST                                              */
/* ------------------------------------------------------------------ */
/*
 * The frontend's half of the Participants screen. The gate is the staff one,
 * the same as reports: the screen that lists a cohort is the screen that
 * changes it.
 */
pcle_section( '# Enrollment over REST' );

/**
 * Posts an enrollment request as a given user.
 *
 * @param int    $uid        User to run as (0 = anonymous).
 * @param int    $program_id Programme id to send.
 * @param string $emails     The pasted list.
 * @return WP_REST_Response
 */
function pcle_rest_enroll_as( $uid, $program_id, $emails ) {
	wp_set_current_user( $uid );
	$request = new WP_REST_Request( 'POST', '/platform-cle/v1/enrollments' );
	$request->set_body_params(
		array(
			'program_id' => $program_id,
			'emails'     => $emails,
		)
	);
	return rest_do_request( $request );
}

$outsider_email = get_userdata( $outsider )->user_email;

pcle_eq( pcle_rest_enroll_as( 0, $prog_b, $outsider_email )->get_status(), 401, 'anonymous cannot enrol anyone' );
pcle_eq( pcle_rest_enroll_as( $student, $prog_b, $outsider_email )->get_status(), 403, 'a participant cannot enrol anyone' );
pcle_eq( pcle_rest_enroll_as( $outsider, $prog_b, $outsider_email )->get_status(), 403, 'nor can someone enrolled in nothing' );
pcle_eq( pcle_rest_enroll_as( $admin, $module, $outsider_email )->get_status(), 404, 'a non-programme id is a 404' );

// Staff enrolling someone who already has an account.
$enrol = pcle_rest_enroll_as( $admin, $prog_b, $outsider_email );
$body  = $enrol->get_data();
pcle_eq( $enrol->get_status(), 200, 'staff can enrol an existing account' );
pcle_eq( $body['enrolled'], 1, 'and it reports one enrollment' );
pcle_eq( $body['people'][0]['outcome'], 'enrolled', 'the outcome names what happened' );
pcle_eq( $body['people'][0]['user_id'], $outsider, 'and identifies who' );
pcle_ok( pcle_is_enrolled( $prog_b, $outsider ), 'the enrollment is really there' );

// Again, unchanged. Re-pasting a list is the normal way this screen is used.
$again = pcle_rest_enroll_as( $admin, $prog_b, $outsider_email )->get_data();
pcle_eq( $again['enrolled'], 0, 'enrolling the same person again enrols nobody' );
pcle_eq( $again['people'][0]['outcome'], 'already', 'and says they were already enrolled' );

/*
 * An address with no account. This route never creates one: account creation
 * sends mail to a stranger and is awkward to undo, so it stays in wp-admin
 * until it is built here deliberately.
 */
$stranger = 'test+stranger_' . wp_generate_password( 6, false ) . '@example.test';
$unknown  = pcle_rest_enroll_as( $admin, $prog_b, $stranger )->get_data();
pcle_eq( $unknown['skipped'], 1, 'an unknown address is skipped' );
pcle_eq( $unknown['created'], 0, 'and nothing is created' );
pcle_eq( $unknown['people'][0]['outcome'], 'unknown', 'the outcome says why' );
pcle_ok( false === get_user_by( 'email', $stranger ), 'no account appeared for it' );

// A list, pasted the way people paste lists.
$mixed = pcle_rest_enroll_as( $admin, $prog_b, "{$outsider_email}, not-an-email; {$stranger}" )->get_data();
pcle_eq( count( $mixed['people'] ), 3, 'commas and semicolons separate a list' );
$outcomes = array_column( $mixed['people'], 'outcome' );
pcle_ok( in_array( 'invalid', $outcomes, true ), 'a malformed address is reported as invalid' );
pcle_ok( in_array( 'already', $outcomes, true ), 'and the known one as already enrolled' );

// Removing someone.
function pcle_rest_unenroll_as( $uid, $program_id, $user_id ) {
	wp_set_current_user( $uid );
	$request = new WP_REST_Request( 'DELETE', '/platform-cle/v1/enrollments' );
	$request->set_query_params(
		array(
			'program_id' => $program_id,
			'user_id'    => $user_id,
		)
	);
	return rest_do_request( $request );
}

pcle_eq( pcle_rest_unenroll_as( $student, $prog_b, $outsider )->get_status(), 403, 'a participant cannot remove anyone' );
pcle_eq( pcle_rest_unenroll_as( $admin, $prog_b, 99999999 )->get_status(), 404, 'removing a user who does not exist is a 404' );

$removed = pcle_rest_unenroll_as( $admin, $prog_b, $outsider );
pcle_eq( $removed->get_status(), 200, 'staff can remove a participant' );
pcle_ok( ! pcle_is_enrolled( $prog_b, $outsider ), 'and the enrollment is gone' );
pcle_ok( false !== get_userdata( $outsider ), 'while the account itself is untouched' );

/* ------------------------------------------------------------------ */
/* Invitations                                                        */
/* ------------------------------------------------------------------ */
/*
 * Creating an account for an address nobody holds. The capability is
 * create_users, which an administrator has and an instructor does not, and
 * asking for it without the capability has to be harmless rather than fatal:
 * the known addresses in the same paste still get enrolled.
 */
pcle_section( '# Invitations' );

/**
 * Posts an enrollment request that asks for accounts to be created.
 *
 * @param int    $uid        User to run as.
 * @param int    $program_id Programme id.
 * @param string $emails     The pasted list.
 * @return WP_REST_Response
 */
function pcle_rest_invite_as( $uid, $program_id, $emails ) {
	wp_set_current_user( $uid );
	$request = new WP_REST_Request( 'POST', '/platform-cle/v1/enrollments' );
	$request->set_body_params(
		array(
			'program_id' => $program_id,
			'emails'     => $emails,
			'create'     => true,
		)
	);
	return rest_do_request( $request );
}

// An instructor: staff enough to enrol, not to create accounts.
$instructor = wp_insert_user(
	array(
		'user_login' => 'pcle_test_instructor_' . wp_generate_password( 5, false ),
		'user_email' => 'test+teacher_' . wp_generate_password( 6, false ) . '@example.test',
		'user_pass'  => wp_generate_password( 20 ),
		'role'       => 'pcle_instructor',
	)
);
$created_users[] = (int) $instructor;

pcle_ok( pcle_user_is_staff( $instructor ), 'an instructor counts as staff' );
pcle_ok( ! user_can( $instructor, 'create_users' ), 'but cannot create accounts' );

$stranger_two    = 'test+stranger2_' . wp_generate_password( 6, false ) . '@example.test';
$instructor_body = pcle_rest_invite_as( $instructor, $prog_b, "{$outsider_email}, {$stranger_two}" )->get_data();

pcle_eq( $instructor_body['create_requested'], true, 'the request asked for accounts' );
pcle_eq( $instructor_body['create_permitted'], false, 'and is told it was not allowed to' );
pcle_eq( $instructor_body['created'], 0, 'nothing was created' );
pcle_ok( false === get_user_by( 'email', $stranger_two ), 'the stranger has no account' );
pcle_eq( $instructor_body['enrolled'], 1, 'while the address that had one was still enrolled' );
pcle_ok( pcle_is_enrolled( $prog_b, $outsider ), 'really enrolled' );

// An administrator, same request.
$GLOBALS['pcle_mail'] = array();
$invited              = 'test+invited_' . wp_generate_password( 6, false ) . '@example.test';
$admin_body           = pcle_rest_invite_as( $admin, $prog_b, $invited )->get_data();

pcle_eq( $admin_body['create_permitted'], true, 'an administrator may create accounts' );
pcle_eq( $admin_body['created'], 1, 'and one was created' );
pcle_eq( $admin_body['people'][0]['outcome'], 'created', 'the outcome says created' );

$invited_user = get_user_by( 'email', $invited );
pcle_ok( false !== $invited_user, 'the account exists' );
if ( $invited_user ) {
	$created_users[] = (int) $invited_user->ID;
	pcle_ok( in_array( 'pcle_student', (array) $invited_user->roles, true ), 'as a CLE student' );
	pcle_ok( pcle_is_enrolled( $prog_b, (int) $invited_user->ID ), 'enrolled in the programme' );
	pcle_eq( $admin_body['people'][0]['user_id'], (int) $invited_user->ID, 'and the response identifies them' );
}

$invite_mail = false;
foreach ( $GLOBALS['pcle_mail'] as $mail ) {
	if ( false !== strpos( implode( ',', (array) $mail['to'] ), $invited ) ) {
		$invite_mail = true;
	}
}
pcle_ok( $invite_mail, 'WordPress mailed them to set a password' );

// Enrolling without asking still never creates anything, whoever asks.
$quiet_stranger = 'test+quiet_' . wp_generate_password( 6, false ) . '@example.test';
$quiet          = pcle_rest_enroll_as( $admin, $prog_b, $quiet_stranger )->get_data();
pcle_eq( $quiet['create_requested'], false, 'a request without the field asks for nothing' );
pcle_eq( $quiet['created'], 0, 'and creates nothing' );
pcle_ok( false === get_user_by( 'email', $quiet_stranger ), 'no account appeared' );

// /me carries the capability the frontend hides the control behind.
wp_set_current_user( $admin );
$me_admin = rest_do_request( new WP_REST_Request( 'GET', '/platform-cle/v1/me' ) )->get_data();
pcle_eq( $me_admin['can_invite'], true, '/me tells an administrator they may invite' );

wp_set_current_user( $instructor );
$me_teacher = rest_do_request( new WP_REST_Request( 'GET', '/platform-cle/v1/me' ) )->get_data();
pcle_eq( $me_teacher['can_invite'], false, 'and tells an instructor they may not' );
pcle_eq( $me_teacher['can_author'], true, 'while still confirming they may author' );

wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
/* People and roles                                                   */
/* ------------------------------------------------------------------ */
/*
 * Changing what someone may do is the most dangerous thing this API offers,
 * so the rules are asserted rather than trusted: only two roles are grantable,
 * never your own, never an administrator's, and never by someone who only
 * teaches.
 */
pcle_section( '# People and roles' );

/**
 * Sends a role change as a given user.
 *
 * @param int    $uid    User to run as.
 * @param int    $target Whose role to change.
 * @param string $role   Role slug to grant.
 * @return WP_REST_Response
 */
function pcle_rest_set_role_as( $uid, $target, $role ) {
	wp_set_current_user( $uid );
	$request = new WP_REST_Request( 'PATCH', "/platform-cle/v1/people/{$target}" );
	$request->set_body_params( array( 'role' => $role ) );
	return rest_do_request( $request );
}

$people_route = '/platform-cle/v1/people';

pcle_eq( pcle_rest_status( 0, $people_route ), 401, 'anonymous cannot list people' );
pcle_eq( pcle_rest_status( $student, $people_route ), 403, 'a participant cannot list people' );
pcle_eq( pcle_rest_status( $instructor, $people_route ), 200, 'an instructor can' );

wp_set_current_user( $instructor );
$people_body = rest_do_request( new WP_REST_Request( 'GET', $people_route ) )->get_data();

pcle_ok( isset( $people_body['people'] ), 'the response carries people' );
pcle_eq( count( $people_body['roles'] ), 2, 'and exactly two grantable roles' );
$grantable = array_column( $people_body['roles'], 'role' );
pcle_ok( in_array( 'pcle_student', $grantable, true ), 'CLE Student is grantable' );
pcle_ok( in_array( 'pcle_instructor', $grantable, true ), 'CLE Instructor is grantable' );
pcle_ok( ! in_array( 'administrator', $grantable, true ), 'administrator is not' );

$listed = null;
foreach ( $people_body['people'] as $person ) {
	if ( (int) $person['id'] === $student ) {
		$listed = $person;
	}
}
pcle_ok( null !== $listed, 'the participant is in the list' );
if ( $listed ) {
	pcle_eq( $listed['role'], 'pcle_student', 'with their role' );
	pcle_eq( $listed['role_label'], 'CLE Student', 'and its label' );
	pcle_ok( ! $listed['editable'], 'an instructor is told they may not change it' );
}

// An instructor may read the list and may not act on it.
pcle_eq( pcle_rest_set_role_as( $instructor, $student, 'pcle_instructor' )->get_status(), 403, 'an instructor cannot promote anyone' );
pcle_ok( ! user_can( $student, 'edit_pcle_contents' ), 'and the attempt changed nothing' );

// An administrator may.
$promoted = pcle_rest_set_role_as( $admin, $student, 'pcle_instructor' );
pcle_eq( $promoted->get_status(), 200, 'an administrator can promote' );
pcle_eq( $promoted->get_data()['role'], 'pcle_instructor', 'the response reports the new role' );
pcle_ok( user_can( $student, 'edit_pcle_contents' ), 'and the capabilities followed' );

// And back, because later sections expect a participant.
$demoted = pcle_rest_set_role_as( $admin, $student, 'pcle_student' );
pcle_eq( $demoted->get_status(), 200, 'and demote' );
pcle_ok( ! user_can( $student, 'edit_pcle_contents' ), 'losing the capabilities again' );

/*
 * The three refusals. Each is a way an account takes power it was not given,
 * or a way an administrator locks themselves out while alone in the system.
 */
$own = pcle_rest_set_role_as( $admin, $admin, 'pcle_student' );
pcle_eq( $own->get_status(), 403, 'nobody changes their own role' );
pcle_eq( $own->as_error()->get_error_code(), 'pcle_cannot_change_own_role', 'and is told which rule it was' );
pcle_ok( user_can( $admin, 'manage_options' ), 'the administrator is still an administrator' );

$other_admin = wp_insert_user(
	array(
		'user_login' => 'pcle_test_admin_' . wp_generate_password( 5, false ),
		'user_email' => 'test+admin_' . wp_generate_password( 6, false ) . '@example.test',
		'user_pass'  => wp_generate_password( 20 ),
		'role'       => 'administrator',
	)
);
$created_users[] = (int) $other_admin;

$theirs = pcle_rest_set_role_as( $admin, (int) $other_admin, 'pcle_student' );
pcle_eq( $theirs->get_status(), 403, "nobody changes an administrator's role from here" );
pcle_eq( $theirs->as_error()->get_error_code(), 'pcle_cannot_change_administrator', 'and is told which rule it was' );
pcle_ok( user_can( (int) $other_admin, 'manage_options' ), 'who is still an administrator' );

$ungrantable = pcle_rest_set_role_as( $admin, $student, 'administrator' );
pcle_eq( $ungrantable->get_status(), 400, 'administrator cannot be granted from here' );
pcle_ok( ! user_can( $student, 'manage_options' ), 'and the attempt changed nothing' );

pcle_eq( pcle_rest_set_role_as( $admin, 99999999, 'pcle_student' )->get_status(), 404, 'a person who does not exist is a 404' );

// What the administrator is shown about their own row, and their colleague's.
wp_set_current_user( $admin );
$admin_view = rest_do_request( new WP_REST_Request( 'GET', $people_route ) )->get_data();
foreach ( $admin_view['people'] as $person ) {
	if ( (int) $person['id'] === $admin ) {
		pcle_ok( ! $person['editable'], 'an administrator is told they may not change their own role' );
	}
	if ( (int) $person['id'] === (int) $other_admin ) {
		pcle_ok( ! $person['editable'], "nor another administrator's" );
	}
	if ( (int) $person['id'] === $student ) {
		pcle_ok( $person['editable'], "but may change a participant's" );
	}
}

wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
/* Preview as a participant                                           */
/* ------------------------------------------------------------------ */
/*
 * Staff open a programme shaped by their own records. Preview answers as a
 * reader with none, so an author sees the first morning rather than their
 * own. It reports differently and writes nothing.
 */
pcle_section( '# Preview as a participant' );

/**
 * Reads a curriculum route, optionally asking for the participant's view.
 *
 * @param int    $uid     User to run as.
 * @param string $route   Route to read.
 * @param bool   $preview Ask for preview.
 * @return array
 */
function pcle_rest_curriculum_as( $uid, $route, $preview = false ) {
	wp_set_current_user( $uid );
	$request = new WP_REST_Request( 'GET', $route );

	if ( $preview ) {
		$request->set_param( 'preview', true );
	}

	return rest_do_request( $request )->get_data();
}

/*
 * A module of this section's own, so the history being hidden is one this
 * section put there. The shared fixtures carry gating quizzes from the
 * sections above, and a module nobody can complete is no use for showing
 * that a completion is hidden.
 */
$preview_module  = pcle_make_post( 'pcle_module', 'TEST Preview Module', array( '_pcle_unit_id' => $unit ) );
$created_posts[] = $preview_module;

pcle_mark_module_complete( $preview_module, $instructor );
pcle_ok( pcle_is_module_complete( $preview_module, $instructor ), 'the author finished a module' );

$teacher_view = pcle_rest_curriculum_as( $instructor, "/platform-cle/v1/programs/{$prog_a}" );
$preview_view = pcle_rest_curriculum_as( $instructor, "/platform-cle/v1/programs/{$prog_a}", true );

pcle_eq( $teacher_view['progress']['completed'], 1, "an author's own progress counts for them" );
pcle_eq( $preview_view['progress']['completed'], 0, 'and counts for nobody in preview' );
pcle_eq( $preview_view['progress']['percentage'], 0, 'the percentage goes with it' );
/*
 * The same programme, drafts included: preview shows what is being written,
 * and the sections above leave a draft module or two in it.
 */
pcle_previewing_as_participant( true );
$modules_in_preview = count( pcle_get_program_module_ids( $prog_a ) );
pcle_previewing_as_participant( false );
pcle_eq(
	$preview_view['progress']['total'],
	$modules_in_preview,
	'while the programme is still the same size, drafts and all'
);

$teacher_module = pcle_rest_curriculum_as( $instructor, "/platform-cle/v1/modules/{$preview_module}" );
$preview_modul3 = pcle_rest_curriculum_as( $instructor, "/platform-cle/v1/modules/{$preview_module}", true );

pcle_eq( $teacher_module['completed'], true, 'the module they finished reads as finished' );
pcle_eq( $preview_modul3['completed'], false, 'and as untouched in preview' );

/*
 * A participant asking for preview is already seeing what it would show, so
 * honouring it would only hide their own progress from them.
 */
$student_plain   = pcle_rest_curriculum_as( $student, "/platform-cle/v1/programs/{$prog_a}" );
$student_preview = pcle_rest_curriculum_as( $student, "/platform-cle/v1/programs/{$prog_a}", true );

pcle_eq(
	$student_preview['progress']['completed'],
	$student_plain['progress']['completed'],
	'a participant asking for preview still sees their own progress'
);

// Nothing was written, cleared or moved by looking.
pcle_ok( pcle_is_module_complete( $preview_module, $instructor ), 'preview left the record it hid alone' );

/*
 * The builder creates everything as a draft, so the programme being written
 * is the one preview most needs to show. It used to answer 404.
 */
$draft_programme = pcle_make_post( 'pcle_program', 'TEST Draft Programme' );
$draft_unit      = pcle_make_post( 'pcle_unit', 'TEST Draft Unit', array( '_pcle_program_id' => $draft_programme ) );
$draft_in_prog_a = pcle_make_post( 'pcle_unit', 'TEST Draft Unit In A', array( '_pcle_program_id' => $prog_a ) );
array_push( $created_posts, $draft_programme, $draft_unit, $draft_in_prog_a );
foreach ( array( $draft_programme, $draft_unit, $draft_in_prog_a ) as $draft_id ) {
	wp_update_post( array( 'ID' => $draft_id, 'post_status' => 'draft' ) );
}

wp_set_current_user( $instructor );
$draft_request = new WP_REST_Request( 'GET', "/platform-cle/v1/programs/{$draft_programme}" );
pcle_eq( rest_do_request( $draft_request )->get_status(), 404, 'a draft programme is not readable outside preview' );
$draft_request->set_param( 'preview', true );
$draft_response = rest_do_request( $draft_request );
pcle_eq( $draft_response->get_status(), 200, 'but an author can preview it' );
pcle_eq(
	wp_list_pluck( $draft_response->get_data()['units'] ?? array(), 'id' ),
	array( $draft_unit ),
	'with its draft units in it'
);

pcle_ok(
	in_array( $draft_in_prog_a, wp_list_pluck( pcle_rest_curriculum_as( $instructor, "/platform-cle/v1/programs/{$prog_a}", true )['units'], 'id' ), true ),
	'a draft unit shows in the preview of a published programme'
);
pcle_ok(
	! in_array( $draft_in_prog_a, wp_list_pluck( pcle_rest_curriculum_as( $student, "/platform-cle/v1/programs/{$prog_a}", true )['units'], 'id' ), true ),
	'and never to a participant, preview or not'
);

wp_set_current_user( $student );
$student_draft = new WP_REST_Request( 'GET', "/platform-cle/v1/units/{$draft_in_prog_a}" );
$student_draft->set_param( 'preview', true );
pcle_eq( rest_do_request( $student_draft )->get_status(), 404, 'a participant cannot open a draft by asking for preview' );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
/* Who made it, and who last touched it                               */
/* ------------------------------------------------------------------ */
pcle_section( '# Authorship' );

$made = pcle_authoring_call(
	$instructor,
	'POST',
	'/platform-cle/v1/authoring/nodes',
	array( 'type' => 'pcle_module', 'parent_id' => $unit, 'title' => 'TEST Authored By' )
)->get_data();
$created_posts[] = (int) $made['id'];

pcle_eq( $made['created_by']['id'], (int) $instructor, 'the builder records who created an item' );
pcle_ok( is_string( $made['created_by']['name'] ) && '' !== $made['created_by']['name'], 'and names them' );
pcle_ok( false !== strtotime( (string) $made['created_at'] ), 'a draft still has a creation date' );
pcle_eq( $made['edited_by']['id'], (int) $instructor, 'the creator is its first editor' );

// A colleague edits it: the creator stays, the editor changes.
pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$made['id']}", array( 'title' => 'TEST Authored By, edited' ) );
$node = pcle_authoring_call( $admin, 'GET', "/platform-cle/v1/authoring/nodes/{$made['id']}" )->get_data();

pcle_eq( $node['created_by']['id'], (int) $instructor, 'an edit does not change who created it' );
pcle_eq( $node['edited_by']['id'], $admin, 'but records who edited it last' );

// A write that only touches meta is still an edit.
$quiz_made = pcle_authoring_call(
	$instructor,
	'POST',
	'/platform-cle/v1/authoring/nodes',
	array( 'type' => 'pcle_quiz', 'parent_id' => $made['id'], 'title' => 'TEST Authored Quiz' )
)->get_data();
$created_posts[] = (int) $quiz_made['id'];

pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$quiz_made['id']}", array( 'pass_mark' => 80 ) );
$quiz_node = pcle_authoring_call( $admin, 'GET', "/platform-cle/v1/authoring/nodes/{$quiz_made['id']}" )->get_data();
pcle_eq( $quiz_node['edited_by']['id'], $admin, 'changing only a pass mark records the editor' );

// The tree and the programme list carry it too.
$tree_nodes = array();
$walk       = function ( $n ) use ( &$walk, &$tree_nodes ) {
	$tree_nodes[ $n['id'] ] = $n;
	foreach ( $n['children'] as $child ) {
		$walk( $child );
	}
};
$walk( pcle_authoring_call( $admin, 'GET', "/platform-cle/v1/authoring/programs/{$prog_a}/tree" )->get_data() );
pcle_eq( $tree_nodes[ $made['id'] ]['created_by']['id'], (int) $instructor, 'the tree says who created each item' );

$listed = wp_list_filter(
	pcle_authoring_call( $admin, 'GET', '/platform-cle/v1/authoring/programs' )->get_data()['programs'],
	array( 'id' => $prog_a )
);
pcle_ok( array_key_exists( 'edited_at', reset( $listed ) ), 'the programme list says when each was last edited' );

// Content last changed before this was recorded names nobody, rather than guessing.
delete_post_meta( $made['id'], '_edit_last' );
pcle_eq(
	pcle_authoring_shape_authorship( get_post( $made['id'] ) )['edited_by'],
	null,
	'an unrecorded editor is null, not the author'
);

// An account that has gone keeps its id, loses its name.
pcle_eq( pcle_authoring_shape_person( 99999999 ), array( 'id' => 99999999, 'name' => null ), 'a deleted account is named as nobody' );
pcle_eq( pcle_authoring_shape_person( 0 ), null, 'and no account at all is null' );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
/* An instructor marks a participant's module                         */
/* ------------------------------------------------------------------ */
pcle_section( '# Marking a participant complete' );

/**
 * Reads or writes one participant's progress in a programme's report.
 *
 * @param int       $uid        User to run as.
 * @param int       $program_id Programme.
 * @param int       $user_id    Participant.
 * @param int|null  $module_id  Module to set, or null to read.
 * @param bool|null $completed  Desired state when setting.
 * @return WP_REST_Response
 */
function pcle_rest_participant_as( $uid, $program_id, $user_id, $module_id = null, $completed = null ) {
	wp_set_current_user( $uid );
	$route = "/platform-cle/v1/reports/programs/{$program_id}/participants/{$user_id}";

	if ( null === $module_id ) {
		return rest_do_request( new WP_REST_Request( 'GET', $route ) );
	}

	$request = new WP_REST_Request( 'POST', "{$route}/progress" );
	$request->set_body_params(
		array(
			'module_id' => $module_id,
			'completed' => $completed,
		)
	);

	return rest_do_request( $request );
}

$marking_module  = pcle_make_post( 'pcle_module', 'TEST Marking Module', array( '_pcle_unit_id' => $unit ) );
$created_posts[] = $marking_module;
pcle_unmark_module_complete( $marking_module, $student );

// Who may.
pcle_eq( pcle_rest_participant_as( 0, $prog_a, $student )->get_status(), 401, 'anonymous cannot read a participant' );
pcle_eq( pcle_rest_participant_as( $student, $prog_a, $student )->get_status(), 403, 'nor can the participant, through the report' );
pcle_eq( pcle_rest_participant_as( $student, $prog_a, $student, $marking_module, true )->get_status(), 403, 'or mark themselves through it' );
pcle_eq( pcle_rest_participant_as( $instructor, $prog_a, $outsider )->get_status(), 404, 'somebody not enrolled has no page here' );
pcle_eq( pcle_rest_participant_as( $instructor, $prog_a, $outsider, $marking_module, true )->get_status(), 404, 'and nothing can be recorded for them' );
pcle_eq( pcle_is_module_complete( $marking_module, $outsider ), false, 'nothing was' );

// The page.
$page = pcle_rest_participant_as( $instructor, $prog_a, $student );
pcle_eq( $page->get_status(), 200, 'an instructor reads a participant module by module' );
$page_modules = array();
foreach ( $page->get_data()['units'] as $page_unit ) {
	foreach ( $page_unit['modules'] as $page_module ) {
		$page_modules[ $page_module['id'] ] = $page_module;
	}
}
pcle_eq( $page_modules[ $marking_module ]['completed'], false, 'the module starts not complete' );

// Marking it.
$marked = pcle_rest_participant_as( $instructor, $prog_a, $student, $marking_module, true );
pcle_eq( $marked->get_status(), 200, 'the instructor marks it complete' );
pcle_ok( pcle_is_module_complete( $marking_module, $student ), 'the completion is the participant\'s' );
pcle_ok( ! pcle_is_module_complete( $marking_module, $instructor ), 'not the instructor\'s' );
pcle_eq( pcle_get_module_marked_by( $marking_module, $student ), (int) $instructor, 'and it records who marked it' );
pcle_ok( null !== pcle_get_module_completed_at( $marking_module, $student ), 'and when' );

$marked_modules = array();
foreach ( $marked->get_data()['units'] as $page_unit ) {
	foreach ( $page_unit['modules'] as $page_module ) {
		$marked_modules[ $page_module['id'] ] = $page_module;
	}
}
pcle_eq( $marked_modules[ $marking_module ]['marked_by']['id'], (int) $instructor, 'the page names who marked it' );

// And taking it back.
pcle_eq( pcle_rest_participant_as( $instructor, $prog_a, $student, $marking_module, false )->get_status(), 200, 'the instructor can undo it' );
pcle_ok( ! pcle_is_module_complete( $marking_module, $student ), 'and it is gone' );

// A module from another programme cannot be written through this one.
$other_unit      = pcle_make_post( 'pcle_unit', 'TEST Other Unit', array( '_pcle_program_id' => $prog_b ) );
$other_module    = pcle_make_post( 'pcle_module', 'TEST Other Module', array( '_pcle_unit_id' => $other_unit ) );
$created_posts[] = $other_unit;
$created_posts[] = $other_module;
pcle_eq( pcle_rest_participant_as( $instructor, $prog_a, $student, $other_module, true )->get_status(), 400, 'a module from another programme is refused' );
pcle_ok( ! pcle_is_module_complete( $other_module, $student ), 'and nothing was recorded against it' );

// The participant's quiz gate holds for the instructor's tick.
$marking_quiz    = pcle_make_post( 'pcle_quiz', 'TEST Marking Gate', array( '_pcle_module_id' => $marking_module ) );
$created_posts[] = $marking_quiz;
pcle_set_quiz_questions( $marking_quiz, array(
	array( 'key' => 'q', 'prompt' => 'Gate', 'type' => 'single',
		'choices' => array( array( 'key' => 'a', 'text' => 'A', 'correct' => true ), array( 'key' => 'b', 'text' => 'B' ) ) ),
) );
update_post_meta( $marking_quiz, PCLE_QUIZ_GATES_META, 1 );

$gated = pcle_rest_participant_as( $instructor, $prog_a, $student, $marking_module, true );
pcle_eq( $gated->get_status(), 409, 'a participant who has not passed the required quiz cannot be marked complete' );
pcle_eq( $gated->get_data()['data']['quizzes'][0]['id'], (int) $marking_quiz, 'and the refusal names the quiz' );
pcle_ok( ! pcle_is_module_complete( $marking_module, $student ), 'nothing was recorded' );

// Who the module screen offers the control to.
pcle_eq( pcle_rest_curriculum_as( $student, "/platform-cle/v1/modules/{$marking_module}" )['can_mark'], false, 'a participant is not offered the button' );
pcle_eq( pcle_rest_curriculum_as( $instructor, "/platform-cle/v1/modules/{$marking_module}" )['can_mark'], true, 'an instructor is' );
pcle_eq( pcle_rest_curriculum_as( $instructor, "/platform-cle/v1/modules/{$marking_module}", true )['can_mark'], false, 'but not in preview, where it would write to their own record' );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
/* Programme backups                                                  */
/* ------------------------------------------------------------------ */
pcle_section( '# Programme backups' );

// A programme with one of everything the file has to carry.
$bk_prog     = pcle_make_post( 'pcle_program', 'TEST Backup Programme' );
$bk_unit     = pcle_make_post( 'pcle_unit', 'TEST Backup Unit', array( '_pcle_program_id' => $bk_prog ) );
$bk_unit2    = pcle_make_post( 'pcle_unit', 'TEST Backup Unit Two', array( '_pcle_program_id' => $bk_prog ) );
$bk_module   = pcle_make_post( 'pcle_module', 'TEST Backup Module', array( '_pcle_unit_id' => $bk_unit ), '<!-- wp:paragraph --><p>Backed-up body.</p><!-- /wp:paragraph -->' );
$bk_event    = pcle_make_post( 'pcle_event', 'TEST Backup Session', array( '_pcle_unit_id' => $bk_unit, PCLE_EVENT_DATETIME_META => '2026-10-01 18:00:00' ) );
$bk_quiz     = pcle_make_post( 'pcle_quiz', 'TEST Backup Quiz', array( '_pcle_module_id' => $bk_module ) );
$bk_scenario = pcle_make_post( 'pcle_scenario', 'TEST Backup Scenario', array( '_pcle_module_id' => $bk_module ) );
wp_update_post( array( 'ID' => $bk_scenario, 'post_status' => 'draft' ) );
wp_update_post( array( 'ID' => $bk_unit, 'menu_order' => 1 ) );
wp_update_post( array( 'ID' => $bk_unit2, 'menu_order' => 2 ) );
update_post_meta( $bk_prog, pcle_credit_hours_meta_key( array_key_first( pcle_jurisdictions() ) ), 2.5 );
pcle_set_quiz_questions( $bk_quiz, array(
	array( 'key' => 'q1', 'prompt' => 'Backed-up question', 'type' => 'single',
		'choices' => array( array( 'key' => 'a', 'text' => 'Right', 'correct' => true ), array( 'key' => 'b', 'text' => 'Wrong' ) ) ),
) );
update_post_meta( $bk_quiz, PCLE_QUIZ_PASS_MARK_META, 80 );
update_post_meta( $bk_quiz, PCLE_QUIZ_GATES_META, 1 );
pcle_enroll_user( $bk_prog, $student );
array_push( $created_posts, $bk_prog, $bk_unit, $bk_unit2, $bk_module, $bk_event, $bk_quiz, $bk_scenario );

$export_route = "/platform-cle/v1/authoring/programs/{$bk_prog}/export";
pcle_eq( pcle_rest_status( 0, $export_route ), 401, 'anonymous cannot take a backup' );
pcle_eq( pcle_rest_status( $student, $export_route ), 403, 'nor can a participant' );

$export = pcle_authoring_call( $instructor, 'GET', $export_route );
pcle_eq( $export->get_status(), 200, 'an instructor takes a backup' );

// Through JSON and back, exactly as a downloaded file would travel.
$file = json_decode( wp_json_encode( $export->get_data() ), true );
pcle_eq( $file['format'], PCLE_BACKUP_FORMAT, 'the file says what it is' );
pcle_eq( $file['version'], PCLE_BACKUP_VERSION, 'and which version' );
pcle_eq( $file['programme']['type'], 'programme', 'types have neutral names, not post types' );
pcle_eq( wp_list_pluck( $file['programme']['children'], 'title' ), array( 'TEST Backup Unit', 'TEST Backup Unit Two' ), 'children are in curriculum order' );
pcle_eq( array_keys( $file ), array( 'format', 'version', 'exported_at', 'exported_by', 'site', 'programme' ), 'the file carries the programme and nothing about its people' );

// Restoring.
$import_route = '/platform-cle/v1/authoring/programs/import';

/**
 * Posts a backup file's contents to the import route.
 *
 * @param int   $uid  User to run as.
 * @param mixed $data File contents.
 * @return WP_REST_Response
 */
function pcle_rest_import_as( $uid, $data ) {
	wp_set_current_user( $uid );
	$request = new WP_REST_Request( 'POST', '/platform-cle/v1/authoring/programs/import' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( $data ) );

	return rest_do_request( $request );
}

pcle_eq( pcle_rest_import_as( $student, $file )->get_status(), 403, 'a participant cannot restore a backup' );

$restored = pcle_rest_import_as( $instructor, $file );
pcle_eq( $restored->get_status(), 201, 'an instructor restores it' );
$new_prog = (int) $restored->get_data()['id'];
$created_posts[] = $new_prog;
foreach ( pcle_authoring_descendants( $new_prog ) as $restored_child ) {
	$created_posts[] = (int) $restored_child->ID;
}

pcle_ok( $new_prog && $new_prog !== $bk_prog, 'as a new programme, not over the old one' );
pcle_eq( get_post_status( $new_prog ), 'draft', 'which comes back as a draft' );
pcle_eq( $restored->get_data()['items'], 7, 'with every item' );
pcle_eq( pcle_get_program_enrollee_ids( $new_prog ), array(), 'and nobody enrolled in it' );
pcle_eq( pcle_get_credit_hours( $new_prog ), pcle_get_credit_hours( $bk_prog ), 'credit hours survive' );

// The restored programme exports to the same file, bar ids and the programme's status.
$strip = function ( $node ) use ( &$strip ) {
	unset( $node['source_id'], $node['attachments'] );
	$node['children'] = array_map( $strip, $node['children'] );
	return $node;
};
$again         = json_decode( wp_json_encode( pcle_authoring_call( $instructor, 'GET', "/platform-cle/v1/authoring/programs/{$new_prog}/export" )->get_data() ), true );
$first_tree    = $strip( $file['programme'] );
$restored_tree = $strip( $again['programme'] );
unset( $first_tree['status'], $restored_tree['status'] );
pcle_eq( $restored_tree, $first_tree, 'everything else round-trips exactly: titles, order, bodies, quiz, session, drafts' );

// Refusals, and that a refused restore leaves nothing behind.
$programme_count = function () {
	return count( get_posts( array( 'post_type' => 'pcle_program', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids' ) ) );
};
$before = $programme_count();

pcle_eq( pcle_rest_import_as( $instructor, array( 'format' => 'something-else' ) )->get_status(), 400, 'a file that is not a backup is refused' );

$too_new            = $file;
$too_new['version'] = PCLE_BACKUP_VERSION + 1;
$too_new_response   = pcle_rest_import_as( $instructor, $too_new );
pcle_eq( $too_new_response->get_status(), 400, 'a backup from a newer platform is refused' );
pcle_eq( $too_new_response->get_data()['code'], 'pcle_backup_too_new', 'and says so' );

$misplaced                                = $file;
$misplaced['programme']['children'][0]['children'][0]['type'] = 'unit'; // A unit inside a unit.
pcle_eq( pcle_rest_import_as( $instructor, $misplaced )->get_status(), 400, 'an item in a place it cannot be is refused' );

$unknown                                     = $file;
$unknown['programme']['children'][1]['type'] = 'podcast';
pcle_eq( pcle_rest_import_as( $instructor, $unknown )->get_status(), 400, 'a kind of item the platform does not know is refused' );

pcle_eq( $programme_count(), $before, 'no refused restore created anything' );

// A file is anyone's to edit, so it is filtered like the builder is.
$hostile                                   = $file;
$hostile['programme']['children'][0]['children'][0]['content'] = '<p>Fine.</p><script>alert(1)</script>';
$hostile_prog                              = (int) pcle_rest_import_as( $instructor, $hostile )->get_data()['id'];
$created_posts[]                           = $hostile_prog;
$hostile_descendants                       = pcle_authoring_descendants( $hostile_prog );
foreach ( $hostile_descendants as $restored_child ) {
	$created_posts[] = (int) $restored_child->ID;
}
$hostile_module = wp_list_filter( $hostile_descendants, array( 'post_type' => 'pcle_module' ) );
pcle_ok( false === strpos( reset( $hostile_module )->post_content, '<script' ), 'a script in a backup does not survive an instructor restoring it' );

// Older files are brought forward before anything reads them.
pcle_eq( pcle_backup_migrate( $file )['version'], PCLE_BACKUP_VERSION, 'a current file passes through migration unchanged' );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
/* One's own account                                                  */
/* ------------------------------------------------------------------ */
/*
 * Changing your own username and password. Both ask for the current
 * password, and a new password signs every other session out.
 */
pcle_section( '# Account' );

$account_login   = 'pcle_test_account_' . strtolower( wp_generate_password( 5, false ) );
$account_pass    = 'first-password-' . wp_generate_password( 8, false );
$account_user    = wp_insert_user(
	array(
		'user_login' => $account_login,
		'user_email' => 'test+' . wp_generate_password( 6, false ) . '@example.test',
		'user_pass'  => $account_pass,
		'role'       => 'pcle_student',
	)
);
$created_users[] = $account_user;

/**
 * Posts to an account route as a given user.
 *
 * @param int    $uid   User.
 * @param string $route Route under /platform-cle/v1/account.
 * @param array  $body  Parameters.
 * @return WP_REST_Response
 */
function pcle_account_call( $uid, $route, $body ) {
	// A fresh user object each call, as each real request would have.
	wp_set_current_user( 0 );
	wp_set_current_user( $uid );
	$request = new WP_REST_Request( 'POST', '/platform-cle/v1/account' . $route );
	foreach ( $body as $key => $value ) {
		$request->set_param( $key, $value );
	}
	return rest_do_request( $request );
}

wp_set_current_user( 0 );
pcle_eq( rest_do_request( new WP_REST_Request( 'GET', '/platform-cle/v1/account' ) )->get_status(), 401, 'nobody signed in has no account to read' );
wp_set_current_user( $account_user );
pcle_eq( rest_do_request( new WP_REST_Request( 'GET', '/platform-cle/v1/account' ) )->get_data()['username'], $account_login, 'a person reads their own username' );

// Username.
$renamed = $account_login . '.renamed';
pcle_eq( pcle_account_call( $account_user, '/username', array( 'username' => $renamed, 'current_password' => 'wrong' ) )->get_status(), 403, 'a username change without the current password is refused' );
pcle_eq( pcle_account_call( $account_user, '/username', array( 'username' => get_userdata( $student )->user_login, 'current_password' => $account_pass ) )->get_status(), 409, "someone else's username is refused" );
pcle_eq( pcle_account_call( $account_user, '/username', array( 'username' => 'has space', 'current_password' => $account_pass ) )->get_status(), 400, 'a username with a space is refused' );
pcle_eq( pcle_account_call( $account_user, '/username', array( 'username' => 'me@example.test', 'current_password' => $account_pass ) )->get_status(), 400, 'a username shaped like an email is refused' );

$rename = pcle_account_call( $account_user, '/username', array( 'username' => $renamed, 'current_password' => $account_pass ) );
pcle_eq( $rename->get_status(), 200, 'a username can be changed' );
pcle_eq( $rename->get_data()['username'], $renamed, 'and the response says what it is now' );
pcle_eq( (int) username_exists( $renamed ), (int) $account_user, 'the new username finds the account' );
pcle_ok( ! username_exists( $account_login ), 'the old one finds nothing' );
pcle_ok( ! is_wp_error( wp_authenticate( $renamed, $account_pass ) ), 'and signing in with the new username works' );
pcle_ok( is_wp_error( wp_authenticate( $account_login, $account_pass ) ), 'while the old username no longer signs in' );

// Password.
$new_pass = 'second-password-' . wp_generate_password( 8, false );
pcle_eq( pcle_account_call( $account_user, '/password', array( 'current_password' => 'wrong', 'new_password' => $new_pass ) )->get_status(), 403, 'a password change without the current password is refused' );
pcle_eq( pcle_account_call( $account_user, '/password', array( 'current_password' => $account_pass, 'new_password' => 'short' ) )->get_status(), 400, 'a short password is refused' );
pcle_eq( pcle_account_call( $account_user, '/password', array( 'current_password' => $account_pass, 'new_password' => $account_pass ) )->get_status(), 400, 'the same password is refused' );
pcle_eq( pcle_account_call( $account_user, '/password', array( 'current_password' => $account_pass, 'new_password' => $renamed ) )->get_status(), 400, 'the username as a password is refused' );

/**
 * A bearer token for this user and generation, as the JWT plugin would issue.
 * The signature is not checked by the code under test, so it is left empty.
 *
 * @param int $uid        User.
 * @param int $generation Generation claim.
 * @return string Authorization header value.
 */
function pcle_bearer_for( $uid, $generation ) {
	$encode = static function ( $data ) {
		return rtrim( strtr( base64_encode( wp_json_encode( $data ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
	};

	return 'Bearer ' . $encode( array( 'alg' => 'HS256' ) ) . '.' . $encode( array( 'data' => array( 'user' => array( 'id' => $uid, 'gen' => $generation ) ) ) ) . '.sig';
}

$generation_before = pcle_token_generation( $account_user );
$_SERVER['HTTP_AUTHORIZATION'] = pcle_bearer_for( $account_user, $generation_before );
pcle_eq( pcle_refuse_stale_tokens( $account_user ), $account_user, 'a current token is honoured' );

$changed = pcle_account_call( $account_user, '/password', array( 'current_password' => $account_pass, 'new_password' => $new_pass ) );
pcle_eq( $changed->get_status(), 200, 'a password can be changed' );
pcle_ok( ! is_wp_error( wp_authenticate( $renamed, $new_pass ) ), 'the new password signs in' );
pcle_ok( is_wp_error( wp_authenticate( $renamed, $account_pass ) ), 'the old one does not' );
pcle_eq( pcle_token_generation( $account_user ), $generation_before + 1, 'the token generation moved on' );
pcle_eq( pcle_refuse_stale_tokens( $account_user ), false, 'so a token issued before the change no longer signs anyone in' );

$_SERVER['HTTP_AUTHORIZATION'] = pcle_bearer_for( $account_user, $generation_before + 1 );
pcle_eq( pcle_refuse_stale_tokens( $account_user ), $account_user, 'while one issued after it does' );

$_SERVER['HTTP_AUTHORIZATION'] = pcle_bearer_for( $student, 0 );
pcle_eq( pcle_refuse_stale_tokens( $account_user ), $account_user, "another user's token is not this check's business" );

$stamped = pcle_stamp_token_generation( array( 'data' => array( 'user' => array( 'id' => $account_user ) ) ), get_userdata( $account_user ) );
pcle_eq( $stamped['data']['user']['gen'], $generation_before + 1, 'new tokens carry the current generation' );

unset( $_SERVER['HTTP_AUTHORIZATION'] );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
pcle_section( '# Webinars' );
/* ------------------------------------------------------------------ */

$patch_format = function ( $id, $format ) use ( $admin ) {
	return pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$id}", array( 'format' => $format ) );
};

// The shape production had before the format existed: a unit carrying the
// video in its own body, and no module at all.
$web_prog = pcle_make_post( 'pcle_program', 'TEST Webinar' );
$web_unit = pcle_make_post( 'pcle_unit', 'TEST Webinar Unit', array( '_pcle_program_id' => $web_prog ), 'PCLE_WEBINAR_VIDEO' );
$created_posts[] = $web_prog;
$created_posts[] = $web_unit;

pcle_eq( pcle_get_program_format( $web_prog ), 'series', 'a programme is a series until told otherwise' );

$became = $patch_format( $web_prog, 'webinar' );
pcle_eq( $became->get_status(), 200, 'a programme with one unit can become a webinar' );
pcle_eq( $became->get_data()['format'], 'webinar', 'and the response says so' );

$web_modules = pcle_authoring_get_children( $web_unit, 'pcle_module' );
foreach ( $web_modules as $m ) {
	$created_posts[] = (int) $m->ID;
}
pcle_eq( count( $web_modules ), 1, 'becoming a webinar creates its one module' );
pcle_ok( false !== strpos( $web_modules[0]->post_content, 'PCLE_WEBINAR_VIDEO' ), "the unit's body moves to the module" );
pcle_eq( trim( get_post_field( 'post_content', $web_unit ) ), '', 'and leaves the unit' );
pcle_eq( $web_modules[0]->post_status, 'publish', 'the module takes the published programme\'s status, so the video is not hidden' );

$web_data = pcle_rest_get( $admin, "/platform-cle/v1/programs/{$web_prog}" )->get_data();
pcle_eq( $web_data['format'], 'webinar', 'the participant route says it is a webinar' );
pcle_eq( $web_data['webinar_module'], (int) $web_modules[0]->ID, 'and where to send the participant' );
pcle_eq( pcle_rest_get( $admin, "/platform-cle/v1/modules/{$web_modules[0]->ID}" )->get_data()['format'], 'webinar', 'the module knows it stands for a webinar' );

// Progress and certificates keep working because the module is real.
pcle_eq( pcle_get_program_progress( $web_prog, $admin )['total'], 1, 'a webinar counts as one module of progress' );

// A second unit, module or session would never be shown, so it is refused.
foreach ( array( array( 'pcle_unit', $web_prog ), array( 'pcle_module', $web_unit ), array( 'pcle_event', $web_unit ) ) as $attempt ) {
	pcle_eq(
		pcle_authoring_call( $admin, 'POST', '/platform-cle/v1/authoring/nodes', array( 'type' => $attempt[0], 'parent_id' => $attempt[1], 'title' => 'TEST Extra' ) )->get_status(),
		409,
		"a webinar refuses another {$attempt[0]}"
	);
}
pcle_eq(
	pcle_authoring_call( $admin, 'POST', '/platform-cle/v1/authoring/move', array( 'id' => $module2, 'parent_id' => $web_unit ) )->get_status(),
	409,
	'nor can a module be moved into one'
);

$web_quiz = pcle_authoring_call( $admin, 'POST', '/platform-cle/v1/authoring/nodes', array( 'type' => 'pcle_quiz', 'parent_id' => $web_modules[0]->ID, 'title' => 'TEST Webinar Quiz' ) );
pcle_eq( $web_quiz->get_status(), 200, 'but its module takes a quiz' );
$created_posts[] = (int) $web_quiz->get_data()['id'];

// The unit is hidden from its author, so the programme's status carries it.
$patch_status = function ( $status ) use ( $admin, $web_prog ) {
	pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$web_prog}", array( 'status' => $status ) );
};
$patch_status( 'draft' );
pcle_eq( get_post_status( $web_unit ), 'draft', "unpublishing a webinar takes its unit with it" );
pcle_eq( get_post_status( $web_modules[0]->ID ), 'draft', 'and its module' );
$patch_status( 'publish' );
pcle_eq( get_post_status( $web_unit ), 'publish', 'publishing it brings them back' );
pcle_eq( get_post_status( $web_modules[0]->ID ), 'publish', 'both of them' );
pcle_eq( get_post_status( $web_quiz->get_data()['id'] ), 'draft', 'while a quiz keeps its own status' );

// Switching again is idempotent, and going back is always allowed.
pcle_eq( $patch_format( $web_prog, 'webinar' )->get_status(), 200, 'asking twice is harmless' );
pcle_eq( count( pcle_authoring_get_children( $web_unit, 'pcle_module' ) ), 1, 'and creates nothing more' );
pcle_eq( $patch_format( $web_prog, 'series' )->get_status(), 200, 'a webinar can go back to a series' );
pcle_eq( pcle_get_program_format( $web_prog ), 'series', 'and is one again' );
pcle_eq( $patch_format( $web_prog, 'podcast' )->get_status(), 400, 'an unknown format is refused' );

// The room theme: a short list an author chooses from, default until chosen.
$patch_theme = function ( $id, $theme ) use ( $admin ) {
	return pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$id}", array( 'room_theme' => $theme ) );
};

pcle_eq( pcle_get_room_theme( $web_prog ), 'default', 'a programme has the default room until one is chosen' );
$themed = $patch_theme( $web_prog, 'infernal' );
pcle_eq( $themed->get_status(), 200, 'an author can choose a room theme' );
pcle_eq( $themed->get_data()['room_theme'], 'infernal', 'the response says which' );
pcle_eq( pcle_get_room_theme( $web_prog ), 'infernal', 'and it is stored' );
pcle_eq( $patch_theme( $web_prog, 'sparkles' )->get_status(), 400, 'an unknown room theme is refused' );
pcle_eq( pcle_get_room_theme( $web_prog ), 'infernal', 'and changes nothing' );
pcle_eq( $patch_theme( $web_prog, 'default' )->get_status(), 200, 'the default can be chosen again' );
pcle_eq( pcle_get_room_theme( $web_prog ), 'default', 'and clears the choice' );
pcle_eq( get_post_meta( $web_prog, PCLE_ROOM_THEME_META, true ), '', 'leaving nothing stored' );

// A programme with more than one of anything cannot be squeezed into one.
$refused = $patch_format( $prog_a, 'webinar' );
pcle_eq( $refused->get_status(), 409, 'a programme with two modules cannot become a webinar' );
pcle_eq( $refused->as_error()->get_error_code(), 'pcle_webinar_shape', 'and says why' );
pcle_eq( pcle_get_program_format( $prog_a ), 'series', 'and stays a series' );

// From nothing: an empty programme gets both levels.
$empty_prog      = pcle_make_post( 'pcle_program', 'TEST Empty Webinar' );
$created_posts[] = $empty_prog;
pcle_eq( $patch_format( $empty_prog, 'webinar' )->get_status(), 200, 'an empty programme can become a webinar' );
$empty_units = pcle_authoring_get_children( $empty_prog, 'pcle_unit' );
foreach ( $empty_units as $u ) {
	$created_posts[] = (int) $u->ID;
	foreach ( pcle_authoring_get_children( $u->ID, 'pcle_module' ) as $m ) {
		$created_posts[] = (int) $m->ID;
	}
}
pcle_eq( count( $empty_units ), 1, 'with one unit' );
pcle_eq( count( pcle_get_program_module_ids( $empty_prog ) ), 1, 'holding one module' );

// The builder list and a backup both carry the format.
$patch_format( $web_prog, 'webinar' );
wp_set_current_user( $admin );
$web_backup = pcle_backup_export_program( $web_prog );
pcle_eq( $web_backup['programme']['program_format'], 'webinar', 'a backup records the format' );
$listed = wp_list_filter( pcle_rest_get( $admin, '/platform-cle/v1/authoring/programs' )->get_data()['programs'], array( 'id' => $web_prog ) );
pcle_eq( reset( $listed )['format'], 'webinar', 'the builder list shows the format' );

wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
pcle_section( '# Colours' );
/* ------------------------------------------------------------------ */

$patch_colour = function ( $id, $colour ) use ( $admin ) {
	return pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$id}", array( 'color' => $colour ) );
};

$col_prog   = pcle_make_post( 'pcle_program', 'TEST Colour Programme' );
$col_unit   = pcle_make_post( 'pcle_unit', 'TEST Colour Unit', array( '_pcle_program_id' => $col_prog ) );
$col_module = pcle_make_post( 'pcle_module', 'TEST Colour Module', array( '_pcle_unit_id' => $col_unit ) );
array_push( $created_posts, $col_prog, $col_unit, $col_module );

pcle_eq( count( pcle_colour_swatches() ), 32, 'the palette has 32 swatches' );
pcle_eq( pcle_get_effective_colour( $col_module ), null, 'nothing is coloured until someone chooses' );

$col_modified = get_post_field( 'post_modified_gmt', $col_prog );
sleep( 1 );
$coloured = $patch_colour( $col_prog, 'teal-strong' );
pcle_eq( $coloured->get_status(), 200, 'an author can colour a programme' );
pcle_eq( $coloured->get_data()['color'], 'teal-strong', 'and the response says so' );
clean_post_cache( $col_prog );
pcle_eq( get_post_field( 'post_modified_gmt', $col_prog ), $col_modified, 'choosing a colour is not recorded as an edit' );
pcle_eq( pcle_get_effective_colour( $col_module ), 'teal-strong', 'everything inside it takes the colour' );

pcle_eq( $patch_colour( $col_unit, 'plum-soft' )->get_status(), 200, 'an item inside can have its own' );
pcle_eq( pcle_get_effective_colour( $col_module ), 'plum-soft', 'which its own contents take instead' );
pcle_eq( pcle_get_effective_colour( $col_prog ), 'teal-strong', 'while the programme keeps its own' );

$bad = $patch_colour( $col_unit, '#ff0000' );
pcle_eq( $bad->get_status(), 400, 'a colour value is refused: only swatch names are stored' );
pcle_eq( $bad->as_error()->get_error_code(), 'pcle_invalid_colour', 'and says why' );
pcle_eq( pcle_get_colour( $col_unit ), 'plum-soft', 'and the colour already there stays' );

update_post_meta( $col_module, PCLE_COLOUR_META, 'retired-soft' );
pcle_eq( pcle_get_colour( $col_module ), null, 'a stored name no longer in the palette reads as none' );
pcle_eq( pcle_get_effective_colour( $col_module ), 'plum-soft', 'so the item inherits instead' );
delete_post_meta( $col_module, PCLE_COLOUR_META );

$col_tree = pcle_rest_get( $admin, "/platform-cle/v1/authoring/nodes/{$col_module}" )->get_data();
pcle_eq( $col_tree['color'], null, 'the editor gets the item\'s own colour' );
pcle_eq( $col_tree['inherited_color'], 'plum-soft', 'and the one it shows without it' );

$col_program = pcle_rest_get( $admin, "/platform-cle/v1/programs/{$col_prog}" )->get_data();
pcle_eq( $col_program['color'], 'teal-strong', 'the participant route carries the programme colour' );
pcle_eq( $col_program['units'][0]['color'], 'plum-soft', 'a unit carries the colour it shows' );
pcle_eq( $col_program['units'][0]['modules'][0]['color'], 'plum-soft', 'and so does a module' );

wp_set_current_user( $admin );
$col_backup = pcle_backup_export_program( $col_prog );
pcle_eq( $col_backup['programme']['color'], 'teal-strong', 'a backup records a programme colour' );
wp_set_current_user( 0 );

pcle_eq( $patch_colour( $col_unit, '' )->get_status(), 200, 'clearing a colour is allowed' );
pcle_eq( pcle_get_colour( $col_unit ), null, 'and the item has none of its own' );
pcle_eq( pcle_get_effective_colour( $col_module ), 'teal-strong', 'so it shows the programme\'s again' );

$listed = wp_list_filter( pcle_rest_get( $admin, '/platform-cle/v1/authoring/programs' )->get_data()['programs'], array( 'id' => $col_prog ) );
pcle_eq( reset( $listed )['color'], 'teal-strong', 'the builder list shows the colour' );

/* ------------------------------------------------------------------ */
pcle_section( '# Colour settings' );
/* ------------------------------------------------------------------ */

$saved_colour_settings = get_option( PCLE_COLOUR_SETTINGS_OPTION, null );
delete_option( PCLE_COLOUR_SETTINGS_OPTION );

$put_settings = function ( $uid, $body ) {
	wp_set_current_user( $uid );
	$request = new WP_REST_Request( 'PUT', '/platform-cle/v1/colour-settings' );
	$request->set_header( 'Content-Type', 'application/json' );
	$request->set_body( wp_json_encode( $body ) );
	return rest_do_request( $request );
};

$read = pcle_rest_get( 0, '/platform-cle/v1/colour-settings' );
pcle_eq( $read->get_status(), 200, 'anyone may read the colour settings, signed in or not' );
pcle_eq( (array) $read->get_data(), array(), 'and with nothing changed there is nothing stored' );

$wanted = array(
	'kinds'        => array( 'pcle_quiz' => 'magenta-soft', 'pcle_unit' => null ),
	'states'       => array( 'draft' => 'gold-soft' ),
	'mark'         => 'tint',
	'participants' => false,
);
pcle_eq( $put_settings( $instructor, $wanted )->get_status(), 403, 'an instructor may not change them' );
pcle_eq( $put_settings( 0, $wanted )->get_status(), 401, 'nor may someone signed out' );

$saved = $put_settings( $admin, $wanted );
pcle_eq( $saved->get_status(), 200, 'an administrator may' );
pcle_eq( pcle_get_colour_settings(), $wanted, 'and what was sent is what is kept, "no colour" included' );

pcle_eq( $put_settings( $admin, array( 'states' => array( 'draft' => '#ffcc00' ) ) )->get_status(), 400, 'a colour value is refused' );
pcle_eq( $put_settings( $admin, array( 'kinds' => array( 'pcle_program' => 'teal-soft' ) ) )->get_status(), 400, 'so is a kind that has no badge' );
pcle_eq( $put_settings( $admin, array( 'theme' => 'dark' ) )->get_status(), 400, 'and a setting that does not exist' );
pcle_eq( pcle_get_colour_settings(), $wanted, 'a refused save changes nothing' );

// Turned off for participants: the participant routes stop reporting colours,
// while the builder still shows them to its authors.
pcle_eq( pcle_colours_shown_to_participants(), false, 'colours can be turned off for participants' );
$hidden = pcle_rest_get( $admin, "/platform-cle/v1/programs/{$col_prog}" )->get_data();
pcle_eq( $hidden['color'], null, 'then the participant route reports no programme colour' );
pcle_eq( $hidden['units'][0]['color'], null, 'nor a unit colour' );
pcle_eq( pcle_rest_get( $admin, "/platform-cle/v1/authoring/nodes/{$col_prog}" )->get_data()['color'], 'teal-strong', 'while the builder still has it' );

update_option( PCLE_COLOUR_SETTINGS_OPTION, array( 'mark' => 'confetti', 'participants' => 'yes' ) );
pcle_eq( pcle_get_colour_settings(), array(), 'a hand-edited option the app cannot use reads as nothing changed' );

if ( null === $saved_colour_settings ) {
	delete_option( PCLE_COLOUR_SETTINGS_OPTION );
} else {
	update_option( PCLE_COLOUR_SETTINGS_OPTION, $saved_colour_settings, false );
}
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
pcle_section( '# My colours' );
/* ------------------------------------------------------------------ */

$put_mine = function ( $uid, $program_id, $colour ) {
	return pcle_authoring_call( $uid, 'PUT', "/platform-cle/v1/me/colours/{$program_id}", array( 'color' => $colour ) );
};

delete_user_meta( $student, PCLE_MY_COLOURS_META );
update_post_meta( $unit, PCLE_COLOUR_META, 'amber-strong' );

$listed_mine = pcle_rest_get( $student, '/platform-cle/v1/me/colours' )->get_data();
$mine_row    = wp_list_filter( $listed_mine['programs'], array( 'id' => $prog_a ) );
pcle_eq( count( $mine_row ), 1, 'a participant\'s own programmes are listed to colour' );
pcle_eq( reset( $mine_row )['color'], null, 'with no colour of their own yet' );
pcle_eq( count( wp_list_filter( $listed_mine['programs'], array( 'id' => $col_prog ) ) ), 0, 'and nobody else\'s' );

pcle_eq( pcle_rest_get( 0, '/platform-cle/v1/me/colours' )->get_status(), 401, 'someone signed out has no colours' );
pcle_eq( $put_mine( $student, $col_prog, 'plum-strong' )->get_status(), 403, 'a programme they are not enrolled in is not theirs to colour' );
pcle_eq( $put_mine( $student, $prog_a, 'purple' )->get_status(), 400, 'an unknown colour is refused' );

pcle_eq( $put_mine( $student, $prog_a, 'plum-strong' )->get_status(), 200, 'a participant can colour their own programme' );
pcle_eq( pcle_rest_get( $student, "/platform-cle/v1/programs/{$prog_a}" )->get_data()['color'], 'plum-strong', 'and sees it on the programme' );
pcle_eq( pcle_rest_get( $student, "/platform-cle/v1/units/{$unit}" )->get_data()['color'], 'plum-strong', 'over a unit with its own colour, too' );
$training_row = wp_list_filter( pcle_rest_get( $student, '/platform-cle/v1/my-training' )->get_data()['programs'], array( 'id' => $prog_a ) );
pcle_eq( reset( $training_row )['color'], 'plum-strong', 'and on My Training' );
pcle_eq( pcle_rest_get( $admin, "/platform-cle/v1/units/{$unit}" )->get_data()['color'], 'amber-strong', 'while nobody else sees it' );

update_option( PCLE_COLOUR_SETTINGS_OPTION, array( 'participants' => false ) );
pcle_eq( pcle_rest_get( $student, "/platform-cle/v1/programs/{$prog_a}" )->get_data()['color'], null, 'with colours hidden from participants, their own colour is hidden too' );
pcle_eq( pcle_rest_get( $student, '/platform-cle/v1/me/colours' )->get_data()['shown'], false, 'and the list says why' );
delete_option( PCLE_COLOUR_SETTINGS_OPTION );

pcle_eq( $put_mine( $student, $prog_a, '' )->get_status(), 200, 'a participant can clear their colour' );
pcle_eq( get_user_meta( $student, PCLE_MY_COLOURS_META, true ), '', 'and nothing is left stored' );
pcle_eq( pcle_rest_get( $student, "/platform-cle/v1/units/{$unit}" )->get_data()['color'], 'amber-strong', 'so the unit shows its own colour again' );

delete_post_meta( $unit, PCLE_COLOUR_META );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
pcle_section( '# Live sessions and the webinars hub' );
/* ------------------------------------------------------------------ */

$site_time = function ( $modify ) {
	return ( new DateTimeImmutable( 'now', wp_timezone() ) )->modify( $modify )->format( 'Y-m-d H:i:s' );
};
$hub_has   = function ( $data, $list, $key, $value ) {
	return count( wp_list_filter( $data[ $list ], array( $key => $value ) ) ) > 0;
};
$hub       = function ( $uid ) {
	return pcle_rest_get( $uid, '/platform-cle/v1/webinars' );
};

// A session's join link and length.
$hub_event       = pcle_make_post( 'pcle_event', 'TEST Hub Session', array( '_pcle_unit_id' => $unit ) );
$created_posts[] = $hub_event;
pcle_eq( pcle_get_event_duration( $hub_event ), PCLE_EVENT_DEFAULT_DURATION, 'a session with no length is an hour' );

pcle_set_event_details( $hub_event, 'http://example.com/join', 0 );
pcle_eq( pcle_get_event_join_url( $hub_event ), '', 'a plain-http join link is refused' );
pcle_set_event_details( $hub_event, 'javascript:alert(1)', null );
pcle_eq( pcle_get_event_join_url( $hub_event ), '', 'so is a script' );
pcle_set_event_details( $hub_event, 'https://zoom.example/j/123', 9999 );
pcle_eq( pcle_get_event_join_url( $hub_event ), 'https://zoom.example/j/123', 'an https link is kept' );
pcle_eq( pcle_get_event_duration( $hub_event ), 600, 'and a length is held to ten hours' );

$registered = get_registered_meta_keys( 'post', 'pcle_event' );
pcle_ok( ! isset( $registered[ PCLE_EVENT_JOIN_URL_META ] ), 'the join link is not on the event\'s REST meta' );

$edited = pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$hub_event}", array( 'join_url' => 'https://teams.example/m/9', 'duration' => 45 ) );
pcle_eq( $edited->get_status(), 200, 'the authoring API edits a session\'s link and length' );
pcle_eq( $edited->get_data()['join_url'], 'https://teams.example/m/9', 'and returns the link' );
pcle_eq( $edited->get_data()['duration'], 45, 'and the length' );

// The hub: a session in the past is not upcoming; one later today is.
update_post_meta( $hub_event, PCLE_EVENT_DATETIME_META, $site_time( '-2 days' ) );
pcle_ok( ! $hub_has( $hub( $student )->get_data(), 'upcoming', 'id', $hub_event ), 'a past session is not upcoming' );

update_post_meta( $hub_event, PCLE_EVENT_DATETIME_META, $site_time( '-20 minutes' ) );
$running = wp_list_filter( $hub( $student )->get_data()['upcoming'], array( 'id' => $hub_event ) );
pcle_eq( count( $running ), 1, 'a session still running stays listed' );
$running = reset( $running );
pcle_eq( $running['join_url'], 'https://teams.example/m/9', 'with its join link, for an enrolled reader' );
pcle_eq( $running['program']['id'], $prog_a, 'naming its programme' );
pcle_eq( $running['href'], "/units/{$unit}", 'and leading to its unit' );
pcle_ok( strtotime( $running['ends_at'] ) - strtotime( $running['starts_at'] ) === 45 * MINUTE_IN_SECONDS, 'ending when its length says' );

pcle_eq( $hub( 0 )->get_status(), 401, 'someone signed out gets no hub' );

// A webinar's own live session, set from the programme.
$live_prog       = pcle_make_post( 'pcle_program', 'TEST Live Webinar' );
$created_posts[] = $live_prog;
pcle_eq( $patch_format( $live_prog, 'webinar' )->get_status(), 200, 'a programme becomes a webinar' );
foreach ( pcle_authoring_get_children( $live_prog, 'pcle_unit' ) as $u ) {
	$created_posts[] = (int) $u->ID;
	foreach ( pcle_authoring_get_children( $u->ID, 'pcle_module' ) as $m ) {
		$created_posts[] = (int) $m->ID;
	}
}

$set_live = function ( $live ) use ( $admin, $live_prog ) {
	return pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$live_prog}", array( 'live' => $live ) );
};

pcle_eq( pcle_authoring_call( $admin, 'GET', "/platform-cle/v1/authoring/nodes/{$live_prog}" )->get_data()['live'], null, 'a new webinar has no live session' );

$went_live = $set_live( array( 'starts_at' => $site_time( '+2 days' ), 'duration' => 90, 'join_url' => 'https://zoom.example/j/777' ) );
pcle_eq( $went_live->get_status(), 200, 'a webinar is given a live session' );
$live_event      = pcle_get_webinar_event_id( $live_prog );
$created_posts[] = $live_event;
pcle_ok( $live_event > 0, 'stored on a session inside it' );
pcle_eq( $went_live->get_data()['live']['duration'], 90, 'and the builder reads it back' );
pcle_eq( pcle_get_program_for_post( $live_event ), $live_prog, 'which belongs to the webinar, so reminders and attendance find it' );

$set_live( array( 'join_url' => 'https://zoom.example/j/778' ) );
pcle_ok( '' !== pcle_get_event_datetime( $live_event ), 'changing only the link leaves the date alone' );
pcle_eq( pcle_get_event_join_url( $live_event ), 'https://zoom.example/j/778', 'and changes the link' );

pcle_eq(
	pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$prog_a}", array( 'live' => array( 'starts_at' => $site_time( '+1 day' ) ) ) )->get_status(),
	409,
	'a series has no live session of its own'
);

// Who sees it.
pcle_ok( ! $hub_has( $hub( $student )->get_data(), 'upcoming', 'id', $live_event ), 'a webinar the reader is not enrolled in is not offered' );
pcle_enroll_user( $live_prog, $student );
$hub_data = $hub( $student )->get_data();
pcle_ok( $hub_has( $hub_data, 'upcoming', 'id', $live_event ), 'enrolled, its session is upcoming' );
pcle_ok( ! $hub_has( $hub_data, 'on_demand', 'id', $live_prog ), 'and the webinar is not yet on demand' );
$live_row = wp_list_filter( $hub_data['upcoming'], array( 'id' => $live_event ) );
pcle_eq( reset( $live_row )['href'], '/modules/' . pcle_get_webinar_module_id( $live_prog ), 'leading to the video page' );

// Once held, it is a recording.
$set_live( array( 'starts_at' => $site_time( '-3 days' ) ) );
$hub_data = $hub( $student )->get_data();
pcle_ok( ! $hub_has( $hub_data, 'upcoming', 'id', $live_event ), 'held, it is no longer upcoming' );
pcle_ok( $hub_has( $hub_data, 'on_demand', 'id', $live_prog ), 'and is on demand' );

// The programme's status carries the hidden session too.
pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$live_prog}", array( 'status' => 'draft' ) );
pcle_eq( get_post_status( $live_event ), 'draft', 'unpublishing a webinar takes its live session with it' );
pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$live_prog}", array( 'status' => 'publish' ) );

// Clearing the date: removed, unless someone was marked as attending.
pcle_mark_attendance( $live_event, $student, $admin );
$set_live( array( 'starts_at' => '' ) );
pcle_ok( (bool) get_post( $live_event ), 'a session with attendance is kept when its date is cleared' );
pcle_eq( pcle_get_event_datetime( $live_event ), '', 'only its date goes' );
pcle_unmark_attendance( $live_event, $student );
$set_live( array( 'starts_at' => '' ) );
pcle_ok( ! get_post( $live_event ), 'with no attendance, the session is removed' );

pcle_unenroll_user( $live_prog, $student );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
pcle_section( '# The public catalogue' );
/* ------------------------------------------------------------------ */
/*
 * The one place the curriculum is readable signed out. What matters most is
 * what it does NOT say: no body, no model answer, no join link, no draft.
 */

$catalogue = function ( $route = '/platform-cle/v1/catalogue' ) {
	return pcle_rest_get( 0, $route );
};

$listing = $catalogue();
pcle_eq( $listing->get_status(), 200, 'the catalogue answers someone signed out' );
$row = wp_list_filter( $listing->get_data()['programs'], array( 'id' => $prog_a ) );
pcle_eq( count( $row ), 1, 'listing a published programme' );
$row = reset( $row );
pcle_eq(
	array_keys( $row ),
	array( 'id', 'title', 'excerpt', 'format', 'color', 'cover', 'topics', 'credits', 'units', 'modules', 'next_live', 'access' ),
	'with exactly the fields chosen for it, and nothing else'
);

$cat_draft       = pcle_make_post( 'pcle_program', 'TEST Catalogue Draft' );
$created_posts[] = $cat_draft;
wp_update_post( array( 'ID' => $cat_draft, 'post_status' => 'draft' ) );
pcle_ok( ! wp_list_filter( $catalogue()->get_data()['programs'], array( 'id' => $cat_draft ) ), 'a draft programme is not listed' );
pcle_eq( $catalogue( "/platform-cle/v1/catalogue/{$cat_draft}" )->get_status(), 404, 'nor found by its id' );
pcle_eq( $catalogue( "/platform-cle/v1/catalogue/{$module}" )->get_status(), 404, 'and a module is not a programme' );

$detail = $catalogue( "/platform-cle/v1/catalogue/{$prog_a}" );
pcle_eq( $detail->get_status(), 200, 'one programme answers someone signed out' );
$outline = $detail->get_data()['outline'];
pcle_eq( $outline[0]['title'], get_the_title( $unit ), 'its outline names its units' );
pcle_ok( in_array( get_the_title( $module ), $outline[0]['modules'], true ), 'and their modules' );

$serialised = wp_json_encode( $listing->get_data() ) . wp_json_encode( $detail->get_data() );
pcle_ok( false === strpos( $serialised, 'PCLE_SECRET_ANSWER' ), 'no model answer reaches the catalogue' );
pcle_ok( false === strpos( $serialised, 'teams.example' ), 'nor any session\'s join link' );
pcle_ok( false === strpos( $serialised, '"content"' ), 'nor any body' );

// The next live session: a date, never a link.
update_post_meta( $hub_event, PCLE_EVENT_DATETIME_META, $site_time( '+4 days' ) );
$next = $catalogue( "/platform-cle/v1/catalogue/{$prog_a}" )->get_data()['next_live'];
pcle_ok( '' !== $next && strtotime( $next ) > time(), 'the next live session\'s date is shown' );

// Topics, written through the builder.
pcle_eq(
	pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$prog_a}", array( 'topics' => 'Detention, Asylum, , Asylum' ) )->get_status(),
	200,
	'an author sets a programme\'s topics'
);
pcle_eq( pcle_get_program_topics( $prog_a ), array( 'Asylum', 'Detention' ), 'blank and repeated names dropped, in order' );
pcle_ok( in_array( 'Detention', $catalogue()->get_data()['topics'], true ), 'and the catalogue lists the topic to filter by' );

// Covers: an image uploaded to the programme, behind protected delivery.
$png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=' ); // phpcs:ignore
$make_cover = function ( $parent ) use ( $png, $admin ) {
	// As an author, the way the builder uploads: routing checks who may edit.
	wp_set_current_user( $admin );
	pcle_protected_upload_override( $parent );
	$bits = wp_upload_bits( 'pcle-test-cover.png', null, $png );
	pcle_protected_upload_override( 0 );
	$GLOBALS['created_files'][] = $bits['file'];

	$id = wp_insert_attachment(
		array(
			'post_mime_type' => 'image/png',
			'post_title'     => 'TEST Cover',
			'post_status'    => 'inherit',
		),
		$bits['file'],
		$parent
	);
	$GLOBALS['created_posts'][] = (int) $id;

	return (int) $id;
};

$cover = $make_cover( $prog_a );
pcle_ok( pcle_is_protected_attachment( $cover ), 'an image uploaded to a programme is protected' );
pcle_ok( ! pcle_is_public_cover( $cover ), 'and not public while it is not the cover' );

$elsewhere = $make_cover( $prog_b );
pcle_eq(
	pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$prog_a}", array( 'cover' => $elsewhere ) )->get_status(),
	400,
	'another programme\'s image cannot be made this one\'s cover'
);
pcle_ok( ! pcle_is_public_cover( $elsewhere ), 'so it stays private' );

$covered = pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$prog_a}", array( 'cover' => $cover ) );
pcle_eq( $covered->get_status(), 200, 'an author sets a programme\'s cover' );
pcle_ok( is_string( $covered->get_data()['cover'] ), 'the builder reads it back' );
pcle_ok( pcle_is_public_cover( $cover ), 'a published programme\'s cover is public' );
pcle_ok( is_string( reset( wp_list_filter( $catalogue()->get_data()['programs'], array( 'id' => $prog_a ) ) )['cover'] ), 'and the catalogue gives its address' );

wp_update_post( array( 'ID' => $prog_a, 'post_status' => 'draft' ) );
pcle_ok( ! pcle_is_public_cover( $cover ), 'unpublishing the programme takes its cover back' );
wp_update_post( array( 'ID' => $prog_a, 'post_status' => 'publish' ) );

pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$prog_a}", array( 'cover' => 0 ) );
pcle_ok( ! pcle_is_public_cover( $cover ), 'and clearing the cover makes the image private again' );

pcle_set_program_topics( $prog_a, array() );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
pcle_section( '# Plans' );
/* ------------------------------------------------------------------ */
/*
 * Ranked tiers, defined by administrators. What matters: a plan opens
 * exactly the programmes at or below its rank, through the same gate as
 * enrolment, and stops when it ends.
 */

$GLOBALS['pcle_plans_backup'] = get_option( PCLE_PLANS_OPTION, array() );

// Someone enrolled in nothing, so only a plan can open anything for them.
$plan_reader     = pcle_make_student();
$created_users[] = $plan_reader;
update_option( PCLE_PLANS_OPTION, array(), false );

$plan_call = function ( $uid, $method, $route, $params = array() ) {
	return pcle_authoring_call( $uid, $method, $route, $params );
};

// Who may define plans.
pcle_eq( $plan_call( $student, 'POST', '/platform-cle/v1/plans', array( 'name' => 'Nope', 'rank' => 1 ) )->get_status(), 403, 'a participant cannot create a plan' );
pcle_eq( $plan_call( $instructor, 'POST', '/platform-cle/v1/plans', array( 'name' => 'Nope', 'rank' => 1 ) )->get_status(), 403, 'nor can an instructor' );

$basic = $plan_call( $admin, 'POST', '/platform-cle/v1/plans', array( 'name' => 'TEST Basic', 'rank' => 1, 'price' => '$99 a year', 'features' => "Live webinars\nOn-demand library\n\n" ) );
pcle_eq( $basic->get_status(), 200, 'an administrator creates a plan' );
$basic_id = $basic->get_data()['id'];
pcle_eq( $basic->get_data()['features'], array( 'Live webinars', 'On-demand library' ), 'its features one per line, blanks dropped' );

$plus    = $plan_call( $admin, 'POST', '/platform-cle/v1/plans', array( 'name' => 'TEST Plus', 'rank' => 2, 'price' => '$199 a year' ) );
$plus_id = $plus->get_data()['id'];
// Whatever this site already has at rank 2 or below; the count below is relative to it.
$plus_opens_before = $plus->get_data()['programs'];
pcle_eq( $plan_call( $admin, 'POST', '/platform-cle/v1/plans', array( 'name' => 'TEST Clash', 'rank' => 2 ) )->get_status(), 409, 'two plans cannot share a rank' );
pcle_eq( $plan_call( $admin, 'POST', '/platform-cle/v1/plans', array( 'name' => '', 'rank' => 3 ) )->get_status(), 400, 'a plan needs a name' );
pcle_eq( $plan_call( $admin, 'PATCH', "/platform-cle/v1/plans/{$plus_id}", array( 'name' => 'TEST Plus', 'rank' => 2, 'price' => '$249 a year' ) )->get_data()['price'], '$249 a year', 'an administrator changes a plan' );
pcle_eq( wp_list_pluck( pcle_get_plans(), 'id' ), array( $basic_id, $plus_id ), 'plans are listed lowest rank first' );

// What a programme is in: only an administrator decides.
$tier = function ( $uid, $program, $access ) use ( $plan_call ) {
	return $plan_call( $uid, 'PATCH', "/platform-cle/v1/authoring/nodes/{$program}", array( 'access' => $access ) );
};
pcle_eq( $tier( $instructor, $prog_b, array( 'min_rank' => 1 ) )->get_status(), 403, 'an instructor cannot put a programme in a plan' );
pcle_eq( pcle_get_program_min_rank( $prog_b ), 0, 'and nothing was written' );
pcle_eq( $tier( $admin, $prog_b, array( 'min_rank' => 2, 'sold_alone' => true, 'price' => '$49' ) )->get_status(), 200, 'an administrator puts a programme in Plus and above' );
$prog_b_access = pcle_shape_program_access( $prog_b );
pcle_eq( $prog_b_access['plan']['id'], $plus_id, 'its entry plan is Plus' );
pcle_eq( $prog_b_access['price'], '$49', 'and it is sold on its own for $49' );

// The gate.
pcle_ok( ! pcle_can_access_post( $prog_b, $plan_reader ), 'with no plan, a programme in a plan stays closed' );
pcle_ok( is_wp_error( pcle_set_user_plan( $plan_reader, 'no-such-plan' ) ), 'an unknown plan cannot be given' );

pcle_set_user_plan( $plan_reader, $basic_id );
pcle_ok( ! pcle_can_access_post( $prog_b, $plan_reader ), 'a lower plan does not open it' );

pcle_set_user_plan( $plan_reader, $plus_id );
pcle_ok( pcle_can_access_post( $prog_b, $plan_reader ), 'its own plan opens it' );
pcle_ok( in_array( $prog_b, wp_list_pluck( pcle_get_visible_programs( $plan_reader ), 'ID' ), true ), 'and it is on their My Training' );
pcle_ok( ! pcle_can_access_post( $prog_a, $plan_reader ), 'a programme in no plan stays closed to a plan holder' );
pcle_ok( in_array( $plan_reader, pcle_get_program_plan_holder_ids( $prog_b ), true ), 'plan holders are among those reminded of its sessions' );
pcle_ok( in_array( $plan_reader, wp_list_pluck( pcle_get_program_students( $prog_b, true ), 'ID' ), true ), 'and on its attendance sheet' );

$me_plan = pcle_rest_get( $plan_reader, '/platform-cle/v1/me' )->get_data()['plan'];
pcle_eq( $me_plan['id'], $plus_id, 'a reader is told which plan they hold' );

// A higher plan opens what a lower one does.
pcle_set_program_access( $prog_b, 1 );
pcle_ok( pcle_can_access_post( $prog_b, $plan_reader ), 'a higher plan opens a lower tier' );
pcle_set_program_access( $prog_b, 2 );

// Ending.
pcle_eq( pcle_set_user_plan( $plan_reader, $plus_id, '2026-02-30' )->get_error_code(), 'pcle_plan_until_invalid', 'an end date must be a real date' );
pcle_set_user_plan( $plan_reader, $plus_id, wp_date( 'Y-m-d' ) );
pcle_ok( pcle_can_access_post( $prog_b, $plan_reader ), 'a plan holds through its last day' );
pcle_set_user_plan( $plan_reader, $plus_id, wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) );
pcle_ok( ! pcle_can_access_post( $prog_b, $plan_reader ), 'and not after it' );
pcle_eq( pcle_rest_get( $plan_reader, '/platform-cle/v1/me' )->get_data()['plan'], null, 'an ended plan is no plan' );

// Over REST, as the People screen sets it.
pcle_eq( $plan_call( $instructor, 'PUT', "/platform-cle/v1/people/{$plan_reader}/plan", array( 'plan' => $plus_id, 'until' => '' ) )->get_status(), 403, 'an instructor cannot give someone a plan' );
$given = $plan_call( $admin, 'PUT', "/platform-cle/v1/people/{$plan_reader}/plan", array( 'plan' => $plus_id, 'until' => '' ) );
pcle_eq( $given->get_status(), 200, 'an administrator gives someone a plan' );
pcle_ok( pcle_can_access_post( $prog_b, $plan_reader ), 'which opens its programmes at once' );

// Enrolment still opens a programme on its own: a purchase is an enrolment.
pcle_ok( pcle_can_access_post( $prog_a, $student ), 'enrolment still opens a programme with no plan' );

// The Pricing page.
$public_plans = pcle_rest_get( 0, '/platform-cle/v1/plans' );
pcle_eq( $public_plans->get_status(), 200, 'plans are readable signed out, for the Pricing page' );
$public_plus = wp_list_filter( $public_plans->get_data()['plans'], array( 'id' => $plus_id ) );
pcle_eq( reset( $public_plus )['programs'], $plus_opens_before + 1, 'each says how many programmes it opens' );
pcle_ok( ! isset( reset( $public_plus )['holders'] ), 'but not who holds it' );

// The catalogue says how a programme can be had.
$cat_b = $catalogue( "/platform-cle/v1/catalogue/{$prog_b}" )->get_data();
pcle_eq( $cat_b['access']['plan']['name'], 'TEST Plus', 'the catalogue names its entry plan' );
pcle_ok( $cat_b['access']['sold_alone'], 'and that it is sold on its own' );

// Deleting a plan leaves its holders with nothing, and their records alone.
pcle_eq( $plan_call( $admin, 'DELETE', "/platform-cle/v1/plans/{$plus_id}" )->get_status(), 200, 'an administrator deletes a plan' );
pcle_ok( ! pcle_can_access_post( $prog_b, $plan_reader ), 'its holders lose what it opened' );
pcle_eq( get_user_meta( $plan_reader, PCLE_USER_PLAN_META, true ), '', 'and hold nothing' );
pcle_eq( $catalogue( "/platform-cle/v1/catalogue/{$prog_b}" )->get_data()['access']['plan'], null, 'a tier no plan reaches shows no plan' );

pcle_set_user_plan( $plan_reader, '' );
pcle_set_program_access( $prog_b, 0, false, '' );
update_option( PCLE_PLANS_OPTION, $GLOBALS['pcle_plans_backup'], false );
unset( $GLOBALS['pcle_plans_backup'] );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
pcle_section( '# Builder at a glance' );
/* ------------------------------------------------------------------ */
/*
 * The checklist is advice and the cohort a summary; what matters is that
 * both describe the programme truthfully, and that they reach the builder.
 */

$checklist = function ( $program ) {
	return array_column( pcle_program_checklist( $program ), null, 'key' );
};

$glance_prog     = pcle_make_post( 'pcle_program', 'TEST Glance Programme' );
$created_posts[] = $glance_prog;
$items           = $checklist( $glance_prog );
pcle_eq( array_keys( $items ), array( 'summary', 'content', 'transcripts', 'quizzes', 'drafts', 'cover' ), 'without CLE credit the checklist says nothing about hours' );
update_post_meta( $glance_prog, PCLE_CLE_APPLIES_META, '1' );
pcle_eq( array_keys( $checklist( $glance_prog ) ), array( 'summary', 'content', 'transcripts', 'credits', 'quizzes', 'drafts', 'cover' ), 'with it, hours are the fourth of seven' );
delete_post_meta( $glance_prog, PCLE_CLE_APPLIES_META );
pcle_ok( ! $items['summary']['done'], 'an empty programme has no summary' );
pcle_ok( ! $items['content']['done'], 'nor any module' );

$glance_unit     = pcle_make_post( 'pcle_unit', 'TEST Glance Unit', array( '_pcle_program_id' => $glance_prog ) );
$glance_module   = pcle_make_post( 'pcle_module', 'TEST Glance Module', array( '_pcle_unit_id' => $glance_unit ) );
$glance_quiz     = pcle_make_post( 'pcle_quiz', 'TEST Glance Quiz', array( '_pcle_module_id' => $glance_module ) );
$created_posts[] = $glance_unit;
$created_posts[] = $glance_module;
$created_posts[] = $glance_quiz;
wp_update_post( array( 'ID' => $glance_module, 'post_status' => 'draft' ) );
wp_update_post( array( 'ID' => $glance_prog, 'post_excerpt' => 'A programme to test the checklist.' ) );

$items = $checklist( $glance_prog );
pcle_ok( $items['summary']['done'], 'a summary ticks its line' );
pcle_ok( $items['content']['done'], 'so does a module, even a draft one' );
pcle_ok( ! $items['quizzes']['done'], 'a quiz with no questions is flagged' );
pcle_eq( $items['quizzes']['node_id'], $glance_quiz, 'and named, so the builder can link to it' );
pcle_ok( ! $items['drafts']['done'], 'a draft inside is flagged' );
pcle_eq( $items['drafts']['node_id'], $glance_module, 'and named too' );

$glance_tree = pcle_authoring_call( $admin, 'GET', "/platform-cle/v1/authoring/programs/{$glance_prog}/tree" )->get_data();
pcle_eq( count( $glance_tree['checklist'] ), 6, 'the builder\'s tree carries the checklist' );
pcle_eq( $glance_tree['cohort'], array( 'participants' => 0, 'percent' => 0 ), 'and an empty cohort' );

$listed = wp_list_filter( pcle_authoring_call( $admin, 'GET', '/platform-cle/v1/authoring/programs' )->get_data()['programs'], array( 'id' => $glance_prog ) );
pcle_ok( isset( reset( $listed )['checklist'], reset( $listed )['cohort'] ), 'so does the Build list' );

wp_update_post( array( 'ID' => $glance_module, 'post_status' => 'publish' ) );
pcle_enroll_user( $glance_prog, $student );
pcle_mark_module_complete( $glance_module, $student, $admin );
$cohort = pcle_program_cohort( $glance_prog );
pcle_eq( $cohort['participants'], 1, 'an enrolled participant is in the cohort' );
pcle_eq( $cohort['percent'], 100, 'and their progress is its average' );
pcle_unmark_module_complete( $glance_module, $student );
pcle_unenroll_user( $glance_prog, $student );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
pcle_section( '# Scheduled release' );
/* ------------------------------------------------------------------ */
/*
 * A unit or module can be held until a date. Participants see a "Coming
 * soon" card with a title and a date and nothing else; staff preview sees it
 * whole; the date arriving publishes it, without WP-Cron.
 */

$rel_prog   = pcle_make_post( 'pcle_program', 'TEST Release Programme' );
$rel_unit   = pcle_make_post( 'pcle_unit', 'TEST Release Unit', array( '_pcle_program_id' => $rel_prog ) );
$rel_open   = pcle_make_post( 'pcle_module', 'TEST Release Open', array( '_pcle_unit_id' => $rel_unit ), 'Open body' );
$rel_held   = pcle_make_post( 'pcle_module', 'TEST Release Held', array( '_pcle_unit_id' => $rel_unit ), 'SECRET held body' );
array_push( $created_posts, $rel_prog, $rel_unit, $rel_open, $rel_held );
pcle_enroll_user( $rel_prog, $student );

$future = wp_date( 'Y-m-d\TH:i', time() + 3 * DAY_IN_SECONDS );
$patch  = fn( $id, $params, $uid = null ) => pcle_authoring_call( $uid ?? $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$id}", $params );

$held = $patch( $rel_held, array( 'release_at' => $future ) );
pcle_eq( $held->get_status(), 200, 'an author can set a release date' );
pcle_eq( get_post_status( $rel_held ), 'future', 'which holds the module as WordPress\'s "future"' );
pcle_ok( '' !== $held->get_data()['release_at'], 'and the builder is told when it opens' );

$past = $patch( $rel_open, array( 'release_at' => wp_date( 'Y-m-d\TH:i', time() - HOUR_IN_SECONDS ) ) );
pcle_eq( $past->get_status(), 400, 'a date in the past is refused' );
pcle_eq( get_post_status( $rel_open ), 'publish', 'and changes nothing' );
pcle_eq( $patch( $rel_open, array( 'release_at' => 'next tuesday-ish' ) )->get_status(), 400, 'so is a date that cannot be read' );
pcle_eq( $patch( $rel_open, array( 'release_at' => $future, 'status' => 'draft' ) )->get_status(), 400, 'a date on something that is not being published is refused' );
pcle_eq( $patch( $rel_prog, array( 'release_at' => $future ) )->get_status(), 400, 'a programme cannot be held' );

$unit_view = pcle_rest_get( $student, "/platform-cle/v1/units/{$rel_unit}" )->get_data();
$by_id     = array_column( $unit_view['modules'], null, 'id' );
pcle_ok( isset( $by_id[ $rel_held ] ), 'a participant sees the held module listed' );
pcle_ok( ! empty( $by_id[ $rel_held ]['coming_soon'] ) && '' !== $by_id[ $rel_held ]['releases_at'], 'as coming soon, with its date' );
pcle_ok( empty( $by_id[ $rel_open ]['coming_soon'] ), 'and the open one as itself' );
pcle_ok( false === strpos( wp_json_encode( $unit_view ), 'SECRET' ), 'the held body is nowhere in the answer' );
pcle_eq( pcle_rest_get( $student, "/platform-cle/v1/modules/{$rel_held}" )->get_status(), 404, 'and cannot be opened directly' );

$preview = pcle_authoring_call( $admin, 'GET', "/platform-cle/v1/units/{$rel_unit}", array( 'preview' => 1 ) )->get_data();
$prev_by = array_column( $preview['modules'], null, 'id' );
pcle_ok( isset( $prev_by[ $rel_held ] ) && empty( $prev_by[ $rel_held ]['coming_soon'] ), 'staff preview lists it as itself' );
pcle_eq( pcle_rest_get( $admin, "/platform-cle/v1/modules/{$rel_held}" )->get_status(), 404, 'staff reading it as a participant is told what a participant is' );
pcle_eq(
	pcle_authoring_call( $admin, 'GET', "/platform-cle/v1/modules/{$rel_held}", array( 'preview' => 1 ) )->get_status(),
	200,
	'but preview opens it'
);

// A held unit hides what is inside it, and is itself a card in the programme.
$rel_unit2  = pcle_make_post( 'pcle_unit', 'TEST Release Unit Two', array( '_pcle_program_id' => $rel_prog ) );
$rel_inside = pcle_make_post( 'pcle_module', 'TEST Release Inside', array( '_pcle_unit_id' => $rel_unit2 ), 'inside' );
array_push( $created_posts, $rel_unit2, $rel_inside );
$patch( $rel_unit2, array( 'release_at' => $future ) );
$program_view = array_column( pcle_rest_get( $student, "/platform-cle/v1/programs/{$rel_prog}" )->get_data()['units'], null, 'id' );
pcle_ok( ! empty( $program_view[ $rel_unit2 ]['coming_soon'] ) && array() === $program_view[ $rel_unit2 ]['modules'], 'a held unit is a card with nothing inside' );
pcle_eq( pcle_rest_get( $student, "/platform-cle/v1/units/{$rel_unit2}" )->get_status(), 404, 'the unit itself cannot be opened' );
pcle_eq( pcle_rest_get( $student, "/platform-cle/v1/modules/{$rel_inside}" )->get_status(), 404, 'nor the module inside it, though that module is published' );

// Clearing the date, or publishing without one, opens it now.
pcle_eq( $patch( $rel_unit2, array( 'release_at' => '' ) )->get_status(), 200, 'clearing the date works' );
pcle_eq( get_post_status( $rel_unit2 ), 'publish', 'and opens it' );
pcle_eq( pcle_rest_get( $student, "/platform-cle/v1/modules/{$rel_inside}" )->get_status(), 200, 'so what is inside is readable' );
$patch( $rel_held, array( 'status' => 'publish' ) );
pcle_eq( get_post_status( $rel_held ), 'publish', 'publishing a held item without a date opens it, not re-holds it' );

// The date arriving publishes it, with no cron.
$patch( $rel_held, array( 'release_at' => $future ) );
// WordPress itself publishes anything saved with a past date, so an overdue
// item (cron late) can only be made by writing the row.
$wpdb->update( $wpdb->posts, array( 'post_status' => 'future', 'post_date' => wp_date( 'Y-m-d H:i:s', time() - 60 ), 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ), array( 'ID' => $rel_held ) );
clean_post_cache( $rel_held );
pcle_eq( get_post_status( $rel_held ), 'future', 'a held module whose date has passed is still held until something sweeps' );
delete_transient( 'pcle_release_sweep' );
// Runs on rest_api_init, which fires once per request in production but only
// once per process here, so it is called directly.
pcle_eq( pcle_publish_due_releases(), 1, 'the sweep publishes what is due' );
pcle_eq( get_post_status( $rel_held ), 'publish', 'so the module opens' );
pcle_eq( pcle_publish_due_releases(), 0, 'and does not run again within thirty seconds' );
pcle_ok( has_action( 'rest_api_init', 'pcle_publish_due_releases' ), 'it is hooked to every REST request' );

// Instructors who may not edit the programme may not schedule in it.
pcle_eq( $patch( $rel_held, array( 'release_at' => $future ), $outsider )->get_status(), 403, 'someone who may not edit the programme cannot schedule it' );

pcle_unenroll_user( $rel_prog, $student );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
pcle_section( '# Self sign-up' );
/* ------------------------------------------------------------------ */
/*
 * Nobody exists until the address is proven; the routes answer alike for
 * everyone; the door is closed until an administrator opens it; and the
 * account that results is a plain student, enrolled in nothing.
 */

$su_mails = array();
$su_capture = function ( $null, $atts ) use ( &$su_mails ) {
	$su_mails[] = array( 'to' => $atts['to'], 'subject' => $atts['subject'], 'body' => $atts['message'] );
	return true;
};
add_filter( 'pre_wp_mail', $su_capture, 10, 2 );
$su_app = function () {
	return 'https://app.test';
};
add_filter( 'pcle_app_url', $su_app );

$su_email = 'test+signup' . wp_generate_password( 6, false, false ) . '@example.test';
$su_post  = function ( $route, $body ) {
	return pcle_authoring_call( 0, 'POST', "/platform-cle/v1/account/{$route}", $body );
};
$su_clear = function () use ( &$su_email ) {
	global $wpdb;
	// Direct deletes, so this works whether or not an object cache holds transients.
	foreach ( $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '\\_transient%pcle\\_signup\\_%'" ) as $name ) {
		delete_option( $name );
	}
	foreach ( array( 'pcle_signup_mail_' . md5( strtolower( $su_email ) ), 'pcle_signup_for_' . md5( strtolower( $su_email ) ) ) as $t ) {
		delete_transient( $t );
	}
};
$su_clear();
delete_option( PCLE_SIGNUP_OPEN_OPTION );

pcle_ok( ! pcle_signup_is_open(), 'sign-up starts closed' );
pcle_eq( pcle_authoring_call( 0, 'GET', '/platform-cle/v1/signup-settings' )->get_data(), array( 'open' => false ), 'and the public can see that it is' );
pcle_eq( $su_post( 'signup', array( 'email' => $su_email ) )->get_status(), 403, 'a closed door refuses a sign-up' );
pcle_eq( count( $su_mails ), 0, 'and sends nothing' );
pcle_eq( pcle_authoring_call( $student, 'POST', '/platform-cle/v1/signup-settings', array( 'open' => true ) )->get_status(), 403, 'a participant cannot open it' );
pcle_eq( pcle_authoring_call( $admin, 'POST', '/platform-cle/v1/signup-settings', array( 'open' => true ) )->get_data(), array( 'open' => true ), 'an administrator can' );
$su_clear();

// A bad address is said so plainly; a bot's filled honeypot looks like success but sends nothing.
pcle_eq( $su_post( 'signup', array( 'email' => 'not an email' ) )->get_status(), 400, 'an invalid address is refused' );
pcle_eq( $su_post( 'signup', array( 'email' => $su_email, 'website' => 'http://spam.test' ) )->get_data(), array( 'sent' => true ), 'a filled honeypot looks accepted' );
pcle_eq( count( $su_mails ), 0, 'but sends nothing' );
pcle_ok( ! get_user_by( 'email', $su_email ), 'and makes nothing' );

$res = $su_post( 'signup', array( 'email' => $su_email, 'name' => 'Sam <b>Signup</b>' ) );
pcle_eq( $res->get_data(), array( 'sent' => true ), 'signing up says the link was sent' );
pcle_eq( count( $su_mails ), 1, 'and sends one email' );
pcle_ok( ! get_user_by( 'email', $su_email ), 'but no account exists until the link is followed' );
preg_match( '#https://app\.test/verify-email\?key=([A-Za-z0-9]+)#', $su_mails[0]['body'], $m );
$su_key = $m[1] ?? '';
pcle_ok( '' !== $su_key, 'the email carries the app\'s verify link' );
pcle_ok( false === get_transient( 'pcle_signup_' . $su_key ), 'and the raw key is not what is stored' );

$su_post( 'signup', array( 'email' => $su_email ) );
pcle_eq( count( $su_mails ), 1, 'asking again at once sends nothing more' );

pcle_eq( $su_post( 'verify', array( 'key' => 'nonsense-nonsense-nonsense' ) )->get_status(), 400, 'a made-up key is refused' );
pcle_eq( $su_post( 'verify', array( 'key' => 'short' ) )->get_status(), 400, 'so is a short one' );

$ok = $su_post( 'verify', array( 'key' => $su_key ) );
pcle_eq( $ok->get_status(), 200, 'the real link makes the account' );
$su_user = get_user_by( 'email', $su_email );
pcle_ok( (bool) $su_user, 'it exists' );
$created_users[] = $su_user->ID;
pcle_eq( $su_user->roles, array( 'pcle_student' ), 'as a plain student' );
pcle_eq( $su_user->display_name, 'Sam Signup', 'with the name cleaned of markup' );
pcle_ok( (int) get_user_meta( $su_user->ID, '_pcle_email_verified', true ) > 0, 'and the address marked verified' );
pcle_eq( count( pcle_get_enrolled_programs( $su_user->ID ) ), 0, 'enrolled in nothing' );
pcle_eq( $ok->get_data()['login'], $su_user->user_login, 'the answer names the login' );
pcle_ok( ! is_wp_error( check_password_reset_key( $ok->get_data()['key'], $su_user->user_login ) ), 'and carries a key the set-password page accepts' );
pcle_ok( null !== ( function () use ( &$su_mails ) { foreach ( $su_mails as $x ) { if ( false !== strpos( $x['subject'], 'Welcome' ) ) { return $x; } } return null; } )(), 'a welcome email goes out' );

pcle_eq( $su_post( 'verify', array( 'key' => $su_key ) )->get_status(), 400, 'the link works once' );

// An address that already has an account: same answer on screen, told by email.
$su_clear();
$before = count( $su_mails );
$same   = $su_post( 'signup', array( 'email' => $su_email ) );
pcle_eq( $same->get_data(), array( 'sent' => true ), 'an existing address gets the same answer' );
pcle_eq( count( $su_mails ), $before + 1, 'and one email, saying so' );
pcle_ok( false !== strpos( end( $su_mails )['subject'], 'already have' ), 'which says so' );
pcle_ok( ! get_user_by( 'email', $su_email ) || 1 === count( get_users( array( 'search' => $su_email, 'search_columns' => array( 'user_email' ) ) ) ), 'and no second account' );

// A link followed after the door closes, or after someone else took the address, makes nothing.
$su_clear();
$late = 'test+late' . wp_generate_password( 6, false, false ) . '@example.test';
$su_post( 'signup', array( 'email' => $late ) );
preg_match( '#key=([A-Za-z0-9]+)#', end( $su_mails )['body'], $m );
update_option( PCLE_SIGNUP_OPEN_OPTION, 0 );
pcle_eq( $su_post( 'verify', array( 'key' => $m[1] ) )->get_status(), 403, 'a link followed after the door closes is refused' );
pcle_ok( ! get_user_by( 'email', $late ), 'and makes nothing' );
update_option( PCLE_SIGNUP_OPEN_OPTION, 1 );

// Per-address throttle is per network address, five an hour.
$su_clear();
$_SERVER['REMOTE_ADDR'] = '203.0.113.' . wp_rand( 2, 250 );
$statuses = array();
for ( $i = 0; $i < 7; $i++ ) {
	$statuses[] = $su_post( 'signup', array( 'email' => "test+flood{$i}" . wp_generate_password( 4, false, false ) . '@example.test' ) )->get_status();
}
pcle_eq( array_count_values( $statuses ), array( 200 => PCLE_SIGNUP_PER_IP_HOUR, 429 => 2 ), 'one network address is limited to a few sign-ups an hour' );
unset( $_SERVER['REMOTE_ADDR'] );

$su_clear();
delete_option( PCLE_SIGNUP_OPEN_OPTION );
remove_filter( 'pre_wp_mail', $su_capture, 10 );
remove_filter( 'pcle_app_url', $su_app );

/* ------------------------------------------------------------------ */
pcle_section( '# Video transcripts' );
/* ------------------------------------------------------------------ */
/*
 * A video is hosted elsewhere, so the platform keeps its text beside it:
 * saved by authors, shown to participants who may see the module, flagged
 * in the checklist while missing, and carried through a backup.
 */

$tr_prog   = pcle_make_post( 'pcle_program', 'TEST Transcript Programme' );
$tr_unit   = pcle_make_post( 'pcle_unit', 'TEST Transcript Unit', array( '_pcle_program_id' => $tr_prog ) );
$tr_video  = pcle_make_post( 'pcle_module', 'TEST Transcript Video', array( '_pcle_unit_id' => $tr_unit ) );
$tr_text   = pcle_make_post( 'pcle_module', 'TEST Transcript Reading', array( '_pcle_unit_id' => $tr_unit ), 'Just words.' );
array_push( $created_posts, $tr_prog, $tr_unit, $tr_video, $tr_text );
wp_update_post( array( 'ID' => $tr_video, 'post_content' => "<!-- wp:embed {\"url\":\"https://www.youtube.com/watch?v=x\"} -->\n<figure class=\"wp-block-embed\"></figure>\n<!-- /wp:embed -->" ) );
pcle_enroll_user( $tr_prog, $student );

pcle_ok( pcle_module_has_video( $tr_video ), 'a module with an embed block has a video' );
pcle_ok( ! pcle_module_has_video( $tr_text ), 'a module of words does not' );

$checks = array_column( pcle_program_checklist( $tr_prog ), null, 'key' );
pcle_ok( ! $checks['transcripts']['done'], 'a video without a transcript is flagged' );
pcle_eq( $checks['transcripts']['node_id'], $tr_video, 'and named, so the builder can link to it' );
pcle_ok( false !== strpos( $checks['transcripts']['label'], '1 video' ), 'and counted' );

$saved = pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$tr_video}", array( 'transcript' => "<b>Welcome</b> to the course.\r\n\r\n\r\n\r\nSecond paragraph.   \n<script>alert(1)</script>" ) );
pcle_eq( $saved->get_status(), 200, 'an author can save a transcript' );
$stored = pcle_get_transcript( $tr_video );
pcle_ok( false === strpos( $stored, '<' ), 'markup is stripped' );
pcle_ok( false !== strpos( $stored, "Welcome to the course.\n\nSecond paragraph." ), 'paragraphs are kept and runs of blank lines collapsed' );
pcle_ok( $saved->get_data()['has_transcript'] && $saved->get_data()['has_video'], 'the builder is told the module has a video and its text' );
pcle_eq( pcle_authoring_call( $admin, 'GET', "/platform-cle/v1/authoring/nodes/{$tr_video}" )->get_data()['transcript'], $stored, 'the builder reads it back whole' );

$checks = array_column( pcle_program_checklist( $tr_prog ), null, 'key' );
pcle_ok( $checks['transcripts']['done'], 'the checklist line ticks once it is written' );

pcle_eq( pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$tr_unit}", array( 'transcript' => 'nope' ) )->get_status(), 400, 'only a module can have one' );

$seen = pcle_rest_get( $student, "/platform-cle/v1/modules/{$tr_video}" );
pcle_eq( $seen->get_data()['transcript'], $stored, 'an enrolled participant gets it with the module' );
pcle_eq( pcle_rest_get( $outsider, "/platform-cle/v1/modules/{$tr_video}" )->get_status(), 403, 'someone not enrolled gets neither' );
$public = pcle_rest_get( $student, "/wp/v2/pcle_module/{$tr_video}" );
pcle_ok( false === strpos( wp_json_encode( $public->get_data() ), 'Second paragraph' ), 'and it is not on the generic wp/v2 route' );
pcle_eq( pcle_rest_get( $student, "/platform-cle/v1/modules/{$tr_text}" )->get_data()['transcript'], '', 'a module without one says so with an empty string' );

$exported = pcle_authoring_call( $admin, 'GET', "/platform-cle/v1/authoring/programs/{$tr_prog}/export" )->get_data();
pcle_ok( false !== strpos( wp_json_encode( $exported ), 'Second paragraph' ), 'a backup carries the transcript' );

pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/{$tr_video}", array( 'transcript' => '' ) );
pcle_eq( pcle_get_transcript( $tr_video ), '', 'saving nothing removes it' );

pcle_unenroll_user( $tr_prog, $student );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
pcle_section( '# PayPal subscriptions' );
/* ------------------------------------------------------------------ */
/*
 * PayPal is faked at the HTTP layer: a table of subscriptions the test edits
 * to say what PayPal would report. What is checked is what this platform does
 * with it: the access end date (next charge + grace), cancel without grace,
 * idempotence, and that nothing is granted on a forged or unverified call.
 */

$pp = array(
	'subs'     => array(),   // id => subscription as PayPal reports it.
	'calls'    => array(),
	'verified' => 'SUCCESS',
	'created'  => 0,
);
$pp_http = function ( $pre, $args, $url ) use ( &$pp ) {
	if ( false === strpos( $url, 'api-m.sandbox.paypal.com' ) ) {
		return $pre;
	}
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	$pp['calls'][] = $args['method'] . ' ' . $path;
	$json = function ( $data, $code = 200 ) {
		return array( 'headers' => array(), 'body' => wp_json_encode( $data ), 'response' => array( 'code' => $code, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	};
	if ( '/v1/oauth2/token' === $path ) {
		return $json( array( 'access_token' => 'tok', 'expires_in' => 3600 ) );
	}
	if ( '/v1/notifications/verify-webhook-signature' === $path ) {
		$pp['verify_body'] = $args['body'];
		return $json( array( 'verification_status' => $pp['verified'] ) );
	}
	if ( 'POST' === $args['method'] && '/v1/billing/subscriptions' === $path ) {
		$body = json_decode( $args['body'], true );
		$id   = 'I-SMOKE' . ( ++$pp['created'] );
		$pp['subs'][ $id ] = array( 'id' => $id, 'status' => 'APPROVAL_PENDING', 'plan_id' => $body['plan_id'], 'custom_id' => $body['custom_id'] );
		$pp['last_create'] = $body;
		return $json( array( 'id' => $id, 'status' => 'APPROVAL_PENDING', 'links' => array( array( 'rel' => 'approve', 'href' => $pp['approve'] ?? "https://www.sandbox.paypal.com/webapps/billing/subscriptions?ba_token=BA-{$id}" ) ) ), 201 );
	}
	if ( preg_match( '#^/v1/billing/subscriptions/([^/]+)/cancel$#', $path, $m ) ) {
		$pp['subs'][ $m[1] ]['status'] = 'CANCELLED';
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => 204, 'message' => '' ), 'cookies' => array(), 'filename' => null );
	}
	if ( preg_match( '#^/v1/billing/subscriptions/([^/]+)$#', $path, $m ) ) {
		return isset( $pp['subs'][ $m[1] ] ) ? $json( $pp['subs'][ $m[1] ] ) : $json( array( 'name' => 'RESOURCE_NOT_FOUND' ), 404 );
	}
	return $json( array(), 404 );
};
add_filter( 'pre_http_request', $pp_http, 10, 3 );

// Not configured: nothing can be bought, and nothing reaches PayPal.
pcle_ok( ! pcle_paypal_configured(), 'without credentials payments are not configured' );
pcle_eq( pcle_get_plan( 'x' ), null, 'sanity: no such plan' );

if ( ! defined( 'PCLE_PAYPAL_CLIENT_ID' ) ) {
	define( 'PCLE_PAYPAL_CLIENT_ID', 'smoke-client' );
	define( 'PCLE_PAYPAL_SECRET', 'smoke-secret' );
	define( 'PCLE_PAYPAL_WEBHOOK_ID', 'WH-SMOKE' );
}
pcle_ok( pcle_paypal_configured() && pcle_paypal_webhook_ready(), 'with credentials they are' );
pcle_eq( pcle_paypal_mode(), 'sandbox', 'and the mode is sandbox unless set to live' );

$pp_plan_a = pcle_save_plan( array( 'name' => 'TEST Pay Plan', 'rank' => 91, 'price' => '$10 a month', 'paypal_plan_id' => 'p-smoketest123456' ) );
pcle_ok( ! is_wp_error( $pp_plan_a ), 'a plan can carry a PayPal plan id' );
pcle_eq( $pp_plan_a['paypal_plan_id'], 'P-SMOKETEST123456', 'normalised to upper case' );
pcle_ok( is_wp_error( pcle_save_plan( array( 'name' => 'TEST Bad', 'rank' => 92, 'paypal_plan_id' => 'nope' ) ) ), 'a malformed one is refused' );
$pp_plan_free = pcle_save_plan( array( 'name' => 'TEST Free Plan', 'rank' => 93 ) );
$pp_shape = pcle_shape_plan( $pp_plan_a );
pcle_ok( $pp_shape['purchasable'], 'it is shown as purchasable' );
wp_set_current_user( 0 );
pcle_ok( ! isset( pcle_shape_plan( $pp_plan_a )['paypal_plan_id'] ), 'without leaking PayPal\'s id to the public' );
pcle_ok( ! pcle_shape_plan( $pp_plan_free )['purchasable'], 'a plan with none is not' );

// Grace is a setting with a default.
delete_option( PCLE_BILLING_GRACE_OPTION );
pcle_eq( pcle_billing_grace_days(), 14, 'grace defaults to 14 days' );
pcle_eq( pcle_authoring_call( $student, 'POST', '/platform-cle/v1/billing/settings', array( 'grace_days' => 3 ) )->get_status(), 403, 'a participant cannot change it' );
pcle_eq( pcle_authoring_call( $admin, 'POST', '/platform-cle/v1/billing/settings', array( 'grace_days' => 500 ) )->get_status(), 400, 'nor can it be absurd' );
pcle_eq( pcle_authoring_call( $admin, 'POST', '/platform-cle/v1/billing/settings', array( 'grace_days' => 7 ) )->get_data()['grace_days'], 7, 'an administrator sets it' );
$pp_settings = wp_json_encode( pcle_authoring_call( $admin, 'GET', '/platform-cle/v1/billing/settings' )->get_data() );
pcle_ok( false === strpos( $pp_settings, 'smoke-secret' ) && false === strpos( $pp_settings, 'smoke-client' ), 'settings never show a credential' );
update_option( PCLE_BILLING_GRACE_OPTION, 14, false );

// Subscribing.
$payer = pcle_make_student();
$created_users[] = $payer;
pcle_eq( pcle_authoring_call( 0, 'POST', '/platform-cle/v1/billing/subscribe', array( 'plan' => $pp_plan_a['id'] ) )->get_status(), 401, 'signing in is required to subscribe' );
pcle_eq( pcle_authoring_call( $payer, 'POST', '/platform-cle/v1/billing/subscribe', array( 'plan' => $pp_plan_free['id'] ) )->get_status(), 404, 'a plan with no PayPal id cannot be bought' );
$sub_res = pcle_authoring_call( $payer, 'POST', '/platform-cle/v1/billing/subscribe', array( 'plan' => $pp_plan_a['id'] ) );
pcle_eq( $sub_res->get_status(), 200, 'subscribing returns where to approve' );
pcle_ok( 0 === strpos( $sub_res->get_data()['approve_url'], 'https://www.sandbox.paypal.com/' ), 'at PayPal' );
pcle_eq( $pp['last_create']['custom_id'], (string) $payer, 'the subscription names the person' );
pcle_eq( $pp['last_create']['plan_id'], 'P-SMOKETEST123456', 'and the plan' );
pcle_ok( null === pcle_get_user_plan( $payer ), 'nothing is granted before approval' );

$pp['approve'] = 'https://evil.example/paypal.com';
pcle_eq( pcle_authoring_call( $payer, 'POST', '/platform-cle/v1/billing/subscribe', array( 'plan' => $pp_plan_a['id'] ) )->get_status(), 502, 'an approval address that is not PayPal is never followed' );
unset( $pp['approve'] );

// Back from PayPal.
$pp_id = 'I-SMOKE1';
$pp['subs'][ $pp_id ]['status'] = 'ACTIVE';
$next = gmdate( 'Y-m-d\TH:i:s\Z', time() + 30 * DAY_IN_SECONDS );
$pp['subs'][ $pp_id ]['billing_info'] = array( 'next_billing_time' => $next, 'failed_payments_count' => 0 );
pcle_eq( pcle_authoring_call( $other_student ?? $student, 'POST', '/platform-cle/v1/billing/confirm', array( 'subscription_id' => $pp_id ) )->get_status(), 403, 'someone else cannot claim the subscription' );
$conf = pcle_authoring_call( $payer, 'POST', '/platform-cle/v1/billing/confirm', array( 'subscription_id' => $pp_id ) );
pcle_eq( $conf->get_status(), 200, 'confirming reads it from PayPal' );
pcle_ok( $conf->get_data()['active'], 'and it is active' );
$held = pcle_get_user_plan( $payer );
pcle_eq( $held['id'], $pp_plan_a['id'], 'the person now holds the plan' );
pcle_eq( $held['until'], pcle_billing_add_days( pcle_billing_day( $next ), 14 ), 'until the next charge date plus 14 days of grace' );
pcle_eq( pcle_authoring_call( $payer, 'POST', '/platform-cle/v1/billing/subscribe', array( 'plan' => $pp_plan_a['id'] ) )->get_status(), 409, 'a second subscription is refused while one is active' );

// Applying again changes nothing.
$until_before = $held['until'];
pcle_authoring_call( $payer, 'POST', '/platform-cle/v1/billing/confirm', array( 'subscription_id' => $pp_id ) );
pcle_eq( pcle_get_user_plan( $payer )['until'], $until_before, 'confirming twice changes nothing' );

// The grace period is the administrator's to change, and applies from the next payment.
update_option( PCLE_BILLING_GRACE_OPTION, 3, false );
pcle_billing_sync( $pp_id, $payer );
pcle_eq( pcle_get_user_plan( $payer )['until'], pcle_billing_add_days( pcle_billing_day( $next ), 3 ), 'a changed grace period is used from the next sync' );
update_option( PCLE_BILLING_GRACE_OPTION, 14, false );
pcle_billing_sync( $pp_id, $payer );

// A renewal pushes the date on.
$next2 = gmdate( 'Y-m-d\TH:i:s\Z', time() + 60 * DAY_IN_SECONDS );
$pp['subs'][ $pp_id ]['billing_info']['next_billing_time'] = $next2;
pcle_billing_sync( $pp_id, $payer );
pcle_eq( pcle_get_user_plan( $payer )['until'], pcle_billing_add_days( pcle_billing_day( $next2 ), 14 ), 'a renewal moves the end date on' );

// A failed payment changes nothing about access.
$pp['subs'][ $pp_id ]['billing_info']['failed_payments_count'] = 1;
pcle_billing_sync( $pp_id, $payer );
$st = pcle_billing_status( $payer );
pcle_ok( $st['payment_failed'], 'a failed payment is noted' );
pcle_eq( pcle_get_user_plan( $payer )['until'], pcle_billing_add_days( pcle_billing_day( $next2 ), 14 ), 'without taking access away' );
$pp['subs'][ $pp_id ]['status'] = 'SUSPENDED';
pcle_billing_sync( $pp_id, $payer );
pcle_eq( pcle_get_user_plan( $payer )['until'], pcle_billing_add_days( pcle_billing_day( $next2 ), 14 ), 'and suspending does not either: the grace period runs out by itself' );
pcle_ok( $st['grace_days'] === 14, 'the status says how long the grace is' );

// Lapse: the date passes, the plan stops opening things.
update_user_meta( $payer, PCLE_USER_PLAN_UNTIL_META, wp_date( 'Y-m-d', time() - DAY_IN_SECONDS ) );
pcle_ok( null === pcle_get_user_plan( $payer ), 'when the date has passed the plan no longer holds' );
$pp['subs'][ $pp_id ]['status'] = 'ACTIVE';
$pp['subs'][ $pp_id ]['billing_info']['failed_payments_count'] = 0;
pcle_billing_sync( $pp_id, $payer );
pcle_ok( null !== pcle_get_user_plan( $payer ), 'and paying again restores it' );

// In grace: past the due date, inside the window.
update_user_meta( $payer, PCLE_USER_PP_PAID_THROUGH_META, wp_date( 'Y-m-d', time() - 3 * DAY_IN_SECONDS ) );
update_user_meta( $payer, PCLE_USER_PLAN_UNTIL_META, wp_date( 'Y-m-d', time() + 11 * DAY_IN_SECONDS ) );
pcle_ok( pcle_billing_status( $payer )['in_grace'], 'three days past due is in grace' );
pcle_billing_sync( $pp_id, $payer );

// Cancelling: no grace, to the end of what was paid.
$can = pcle_authoring_call( $payer, 'POST', '/platform-cle/v1/billing/cancel' );
pcle_eq( $can->get_status(), 200, 'a subscriber can cancel' );
pcle_ok( in_array( 'POST /v1/billing/subscriptions/I-SMOKE1/cancel', $pp['calls'], true ), 'at PayPal' );
pcle_eq( pcle_get_user_plan( $payer )['until'], pcle_billing_day( $next2 ), 'access then runs to the paid date, with no grace' );
pcle_ok( ! $can->get_data()['can_cancel'], 'and there is nothing more to cancel' );
pcle_eq( pcle_authoring_call( $student, 'POST', '/platform-cle/v1/billing/cancel' )->get_status(), 404, 'someone with no subscription has nothing to cancel' );

// A plan with paying subscribers cannot be deleted.
$pp['subs'][ $pp_id ]['status'] = 'ACTIVE';
pcle_billing_sync( $pp_id, $payer );
$del = pcle_delete_plan( $pp_plan_a['id'] );
pcle_ok( is_wp_error( $del ) && 'pcle_plan_has_subscribers' === $del->get_error_code(), 'a plan people are paying for cannot be deleted' );
$pp['subs'][ $pp_id ]['status'] = 'CANCELLED';
pcle_billing_sync( $pp_id, $payer );

// Webhooks.
$hook = function ( $type, $resource, $verified = 'SUCCESS', $event_id = null, $with_headers = true ) use ( &$pp ) {
	$pp['verified'] = $verified;
	$raw = wp_json_encode( array( 'id' => $event_id ?? 'WH-EVT-' . wp_generate_password( 8, false ), 'event_type' => $type, 'resource' => $resource ) );
	$req = new WP_REST_Request( 'POST', '/platform-cle/v1/billing/webhook' );
	$req->set_body( $raw );
	if ( $with_headers ) {
		foreach ( array( 'auth-algo' => 'SHA256withRSA', 'cert-url' => 'https://api.paypal.com/cert', 'transmission-id' => 'tid', 'transmission-sig' => 'sig', 'transmission-time' => '2026-01-01T00:00:00Z' ) as $k => $v ) {
			$req->set_header( 'paypal-' . $k, $v );
		}
	}
	wp_set_current_user( 0 );
	return rest_do_request( $req );
};
$pp['subs'][ $pp_id ]['status'] = 'ACTIVE';
update_user_meta( $payer, PCLE_USER_PLAN_UNTIL_META, wp_date( 'Y-m-d', time() + 1 * DAY_IN_SECONDS ) );
$pp['subs'][ $pp_id ]['billing_info']['next_billing_time'] = $next2;

pcle_eq( $hook( 'PAYMENT.SALE.COMPLETED', array( 'billing_agreement_id' => $pp_id ), 'FAILURE' )->get_status(), 400, 'a webhook PayPal does not vouch for is refused' );
pcle_eq( $hook( 'PAYMENT.SALE.COMPLETED', array( 'billing_agreement_id' => $pp_id ), 'SUCCESS', null, false )->get_status(), 400, 'so is one with no signature headers' );
pcle_eq( pcle_get_user_plan( $payer )['until'], wp_date( 'Y-m-d', time() + DAY_IN_SECONDS ), 'and neither changed anything' );

// Random, because a seen event is remembered for a week and a rerun must not look like a replay.
$evt = 'WH-EVT-' . wp_generate_password( 10, false );
$ok  = $hook( 'PAYMENT.SALE.COMPLETED', array( 'billing_agreement_id' => $pp_id ), 'SUCCESS', $evt );
pcle_eq( $ok->get_status(), 200, 'a verified payment event is accepted' );
pcle_eq( pcle_get_user_plan( $payer )['until'], pcle_billing_add_days( pcle_billing_day( $next2 ), 14 ), 'and extends access' );
pcle_ok( false !== strpos( $pp['verify_body'], '"webhook_event":{"id":"' . $evt . '"' ), 'the body PayPal is asked to verify is the one that arrived, untouched' );
pcle_ok( false !== strpos( $pp['verify_body'], '"webhook_id":"WH-SMOKE"' ), 'with our webhook id' );
pcle_eq( $hook( 'PAYMENT.SALE.COMPLETED', array( 'billing_agreement_id' => $pp_id ), 'SUCCESS', $evt )->get_data(), array( 'duplicate' => true ), 'a replayed event is recognised' );
pcle_eq( $hook( 'CHECKOUT.ORDER.APPROVED', array( 'id' => 'X' ) )->get_data(), array( 'ignored' => true ), 'an event we do not use is acknowledged and ignored' );

// A subscription for somebody it was not started by is not applied.
$stranger = pcle_make_student();
$created_users[] = $stranger;
$pp['subs']['I-FORGED'] = array( 'id' => 'I-FORGED', 'status' => 'ACTIVE', 'plan_id' => 'P-SMOKETEST123456', 'custom_id' => (string) $stranger, 'billing_info' => array( 'next_billing_time' => $next2 ) );
$hook( 'BILLING.SUBSCRIPTION.ACTIVATED', array( 'id' => 'I-FORGED' ) );
pcle_ok( null === pcle_get_user_plan( $stranger ), 'a subscription the person never started grants them nothing' );

// Cancelled by webhook (cancelled at PayPal, not here).
$pp['subs'][ $pp_id ]['status'] = 'CANCELLED';
$hook( 'BILLING.SUBSCRIPTION.CANCELLED', array( 'id' => $pp_id ) );
pcle_eq( pcle_get_user_plan( $payer )['until'], pcle_billing_day( $next2 ), 'a cancellation at PayPal ends access at the paid date' );

remove_filter( 'pre_http_request', $pp_http, 10 );
pcle_delete_plan( $pp_plan_a['id'] );
pcle_delete_plan( $pp_plan_free['id'] );
delete_option( PCLE_BILLING_GRACE_OPTION );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
pcle_section( '# Plan events and the subscriber report' );
/* ------------------------------------------------------------------ */
/*
 * Every change to who holds a plan is recorded as a snapshot, and a month's
 * count is read back from those snapshots. The database may hold other
 * people's history, so the report is checked by what a known history ADDS to
 * it, month by month.
 */

global $wpdb;
$ev_table = pcle_plan_events_table();
$ev_plan  = pcle_save_plan( array( 'name' => 'TEST Event Plan', 'rank' => 94 ) );
$ev_user  = pcle_make_student();
$created_users[] = $ev_user;
$last_event = function ( $uid ) use ( $wpdb, $ev_table ) {
	return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$ev_table} WHERE user_id = %d ORDER BY id DESC LIMIT 1", $uid ), ARRAY_A );
};
$event_count = function ( $uid ) use ( $wpdb, $ev_table ) {
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ev_table} WHERE user_id = %d", $uid ) );
};

pcle_set_user_plan( $ev_user, $ev_plan['id'], '2099-01-31' );
$e = $last_event( $ev_user );
pcle_eq( array( $e['event'], $e['plan_id'], $e['until_date'], $e['source'] ), array( 'granted', $ev_plan['id'], '2099-01-31', 'manual' ), 'granting a plan is recorded, as by hand' );
pcle_set_user_plan( $ev_user, $ev_plan['id'], '2099-01-31' );
pcle_eq( $event_count( $ev_user ), 1, 'setting the same thing again records nothing' );
pcle_set_user_plan( $ev_user, $ev_plan['id'], '2099-06-30' );
pcle_eq( $last_event( $ev_user )['event'], 'extended', 'a later end date is an extension' );
pcle_set_user_plan( $ev_user, $ev_plan['id'], '2099-03-31' );
pcle_eq( $last_event( $ev_user )['event'], 'shortened', 'an earlier one is shortened' );
pcle_set_user_plan( $ev_user, '' );
$e = $last_event( $ev_user );
pcle_eq( array( $e['event'], $e['plan_id'] ), array( 'removed', '' ), 'taking it away is recorded' );
pcle_set_user_plan( $ev_user, $ev_plan['id'], '2099-01-31' );
$deleted_plan = pcle_save_plan( array( 'name' => 'TEST Event Plan Gone', 'rank' => 95 ) );
$gone_user    = pcle_make_student();
$created_users[] = $gone_user;
pcle_set_user_plan( $gone_user, $deleted_plan['id'], '' );
pcle_delete_plan( $deleted_plan['id'] );
pcle_eq( $last_event( $gone_user )['event'], 'removed', 'deleting a plan records its holders losing it' );

// Billing: changes made while applying PayPal are PayPal's.
pcle_plan_event_source( 'paypal' );
pcle_set_user_plan( $ev_user, $ev_plan['id'], '2099-02-28' );
pcle_eq( $last_event( $ev_user )['source'], 'paypal', 'a change made during a PayPal apply is attributed to PayPal' );
pcle_plan_event_source( 'manual' );
pcle_set_user_plan( $ev_user, $ev_plan['id'], '2099-01-31' );
pcle_eq( $last_event( $ev_user )['source'], 'manual', 'and the source goes back' );
do_action( 'pcle_billing_changed', $ev_user, 'CANCELLED', $ev_plan['id'], '2099-01-31' );
pcle_eq( $last_event( $ev_user )['event'], 'billing_cancelled', 'a subscription status change is recorded' );
$n = $event_count( $ev_user );
do_action( 'pcle_billing_changed', $ev_user, 'CANCELLED', $ev_plan['id'], '2099-01-31' );
pcle_eq( $event_count( $ev_user ), $n, 'the same status again is not' );
pcle_eq( pcle_plan_event_source(), 'manual', 'recording it does not leave the source changed' );

// The report, from a history we write ourselves.
$tz         = wp_timezone();
$month_of   = fn( $back ) => ( new DateTimeImmutable( 'now', $tz ) )->modify( 'first day of this month' )->modify( "-{$back} months" );
$stamp      = fn( $back, $day ) => $month_of( $back )->modify( '+' . ( $day - 1 ) . ' days' )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
$by_month   = function ( $report ) {
	return array_column( $report['months'], null, 'month' );
};
$before = $by_month( pcle_subscriber_report( 12 ) );

$r1 = pcle_make_student();
$r2 = pcle_make_student();
$created_users[] = $r1;
$created_users[] = $r2;
$put = function ( $uid, $event, $until, $back, $day, $source ) use ( $wpdb, $ev_table, $ev_plan, $stamp ) {
	$wpdb->insert( $ev_table, array( 'user_id' => $uid, 'event' => $event, 'plan_id' => $ev_plan['id'], 'source' => $source, 'until_date' => $until, 'occurred_at' => $stamp( $back, $day ) ) );
};
$end_m2 = $month_of( 2 )->modify( 'last day of this month' )->format( 'Y-m-d' );
// r1 holds from three months ago, no end. r2 pays from two months ago, and its date is the last day of that month.
$put( $r1, 'granted', null, 3, 15, 'manual' );
$put( $r2, 'granted', $end_m2, 2, 10, 'paypal' );

$after = $by_month( pcle_subscriber_report( 12 ) );
$delta = function ( $month, $field ) use ( $before, $after ) {
	return ( $after[ $month ][ $field ] ?? 0 ) - ( $before[ $month ][ $field ] ?? 0 );
};
$m3 = $month_of( 3 )->format( 'Y-m' );
$m2 = $month_of( 2 )->format( 'Y-m' );
$m1 = $month_of( 1 )->format( 'Y-m' );
$m0 = $month_of( 0 )->format( 'Y-m' );

pcle_eq( array( $delta( $m3, 'active' ), $delta( $m3, 'started' ), $delta( $m3, 'paid' ) ), array( 1, 1, 0 ), 'three months ago: one more active, one started, none paying' );
pcle_eq( array( $delta( $m2, 'active' ), $delta( $m2, 'started' ), $delta( $m2, 'paid' ), $delta( $m2, 'manual' ) ), array( 2, 1, 1, 1 ), 'two months ago: a second, paying through PayPal' );
pcle_eq( array( $delta( $m1, 'active' ), $delta( $m1, 'ended' ) ), array( 1, 1 ), 'last month: the one whose date passed has gone, and is counted as ended' );
pcle_eq( $delta( $m0, 'active' ), 1, 'this month so far: still just the one with no end date' );
pcle_ok( $after[ $m0 ]['partial'] && ! $after[ $m1 ]['partial'], 'only the month in progress is marked partial' );
pcle_eq( ( $after[ $m2 ]['by_plan'][ $ev_plan['id'] ] ?? 0 ), 2, 'the plan breakdown counts both' );
pcle_eq( $after[ $m2 ]['active'], $after[ $m2 ]['paid'] + $after[ $m2 ]['manual'], 'paid and by-hand add up to active' );

// Access.
pcle_eq( pcle_authoring_call( $student, 'GET', '/platform-cle/v1/reports/subscribers' )->get_status(), 403, 'a participant cannot read the report' );
$rest_report = pcle_authoring_call( $admin, 'GET', '/platform-cle/v1/reports/subscribers' );
pcle_eq( $rest_report->get_status(), 200, 'an administrator can' );
pcle_ok( '' !== $rest_report->get_data()['since'], 'and it says when the history begins' );
$csv = pcle_authoring_call( $admin, 'GET', '/platform-cle/v1/reports/subscribers/csv' )->get_data();
pcle_eq( array_slice( $csv['rows'][0], 0, 6 ), array( 'Month', 'Active subscribers', 'Paying via PayPal', 'Granted by hand', 'Started', 'Ended' ), 'the CSV has its header' );
pcle_ok( in_array( 'TEST Event Plan', $csv['rows'][0], true ), 'and a column per plan' );
pcle_eq( pcle_authoring_call( $student, 'GET', '/platform-cle/v1/reports/subscribers/csv' )->get_status(), 403, 'the CSV is as private' );

// A deleted person leaves the history too.
wp_delete_user( $r2 );
pcle_eq( (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$ev_table} WHERE user_id = %d", $r2 ) ), 0, 'a deleted account takes its history with it' );
$created_users = array_values( array_diff( $created_users, array( $r2 ) ) );

// Baseline: only when nothing is recorded yet.
pcle_eq( pcle_seed_plan_events(), 0, 'the baseline does not run twice' );

pcle_delete_plan( $ev_plan['id'] );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
pcle_section( '# Login rate limiting' );
/* ------------------------------------------------------------------ */
/*
 * Wrong passwords lock the account they were tried against, for a window; a
 * lock refuses the right password too; names that do not exist lock the same
 * way; and "no such user" and "wrong password" are one answer.
 */

$lg_user = pcle_make_student();
$created_users[] = $lg_user;
$lg_login = get_userdata( $lg_user )->user_login;
$lg_pass  = 'smoke-login-pass-' . wp_generate_password( 6, false );
wp_set_password( $lg_pass, $lg_user );
delete_transient( pcle_login_throttle_key( $lg_login ) );

$lg_try = fn( $name, $pass ) => wp_authenticate( $name, $pass );

$wrong = $lg_try( $lg_login, 'not-the-password' );
pcle_ok( is_wp_error( $wrong ) && in_array( 'pcle_login_failed', $wrong->get_error_codes(), true ), 'a wrong password gets the one uniform failure' );
$none = $lg_try( 'no-such-person-' . wp_generate_password( 6, false ), 'whatever' );
pcle_eq( $none->get_error_code(), $wrong->get_error_code(), 'and so does a name that does not exist' );
pcle_eq( $none->get_error_message(), $wrong->get_error_message(), 'in the same words' );
pcle_ok( ! is_wp_error( $lg_try( $lg_login, $lg_pass ) ), 'the right password still works under the limit' );

for ( $i = 0; $i < PCLE_LOGIN_MAX_FAILURES; $i++ ) {
	$lg_try( $lg_login, 'guess-' . $i );
}
$locked = $lg_try( $lg_login, $lg_pass );
pcle_ok( is_wp_error( $locked ) && 'pcle_login_locked' === $locked->get_error_code(), 'after too many wrong passwords the account refuses, even the right one' );
pcle_ok( false !== strpos( $locked->get_error_message(), 'minute' ), 'and says for how long' );
pcle_eq( $locked->get_error_data()['status'], 429, 'as a rate limit' );
pcle_ok( pcle_login_locked_for( $lg_login ) > 0 && pcle_login_locked_for( $lg_login ) <= PCLE_LOGIN_WINDOW, 'the lock is bounded by the window' );
pcle_ok( pcle_login_locked_for( strtoupper( $lg_login ) ) > 0, 'upper case does not get round it' );

$left = pcle_login_locked_for( $lg_login );
$lg_try( $lg_login, 'still-guessing' );
pcle_ok( pcle_login_locked_for( $lg_login ) <= $left, 'guessing while locked does not extend the lock' );

$ghost = 'ghost-' . wp_generate_password( 6, false );
for ( $i = 0; $i < PCLE_LOGIN_MAX_FAILURES; $i++ ) {
	$lg_try( $ghost, 'x' . $i );
}
pcle_ok( pcle_login_locked_for( $ghost ) > 0, 'a name that does not exist locks the same way, so the lock reveals nothing' );

// Another person is not affected.
$lg_other = pcle_make_student();
$created_users[] = $lg_other;
$lg_other_pass = 'smoke-other-pass-' . wp_generate_password( 6, false );
wp_set_password( $lg_other_pass, $lg_other );
pcle_ok( ! is_wp_error( $lg_try( get_userdata( $lg_other )->user_login, $lg_other_pass ) ), 'someone else can still sign in' );

// The lock lapses.
set_transient( pcle_login_throttle_key( $lg_login ), array( 'count' => PCLE_LOGIN_MAX_FAILURES, 'since' => time() - PCLE_LOGIN_WINDOW - 5 ), PCLE_LOGIN_WINDOW );
pcle_eq( pcle_login_locked_for( $lg_login ), 0, 'when the window has passed the lock is gone' );
pcle_ok( ! is_wp_error( $lg_try( $lg_login, $lg_pass ) ), 'and the right password works again' );

// A success clears the count.
for ( $i = 0; $i < PCLE_LOGIN_MAX_FAILURES - 1; $i++ ) {
	$lg_try( $lg_login, 'g' . $i );
}
$lg_try( $lg_login, $lg_pass );
for ( $i = 0; $i < PCLE_LOGIN_MAX_FAILURES - 1; $i++ ) {
	$lg_try( $lg_login, 'h' . $i );
}
pcle_eq( pcle_login_locked_for( $lg_login ), 0, 'a successful sign-in starts the count again' );

// The password check behind "change my password" is limited too.
delete_transient( pcle_login_throttle_key( $lg_login ) );
$lg_change = fn( $pw ) => pcle_account_call( $lg_user, '/password', array( 'current_password' => $pw, 'new_password' => 'a-brand-new-long-password-1' ) );
for ( $i = 0; $i < PCLE_LOGIN_MAX_FAILURES; $i++ ) {
	$lg_change( 'wrong-' . $i );
}
$blocked = $lg_change( $lg_pass );
pcle_ok( 200 !== $blocked->get_status() && 'pcle_login_locked' === ( $blocked->get_data()['code'] ?? '' ), 'changing a password cannot be used to keep guessing the current one' );

delete_transient( pcle_login_throttle_key( $lg_login ) );
delete_transient( pcle_login_throttle_key( $ghost ) );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
pcle_section( '# Plan holders in cohort reports' );
/* ------------------------------------------------------------------ */
/*
 * A person whose plan covers a programme is in its cohort just as someone
 * enrolled by hand is: in the report, in the CSV, and open to an instructor.
 */

$ph_plan = pcle_save_plan( array( 'name' => 'TEST Cohort Plan', 'rank' => 96 ) );
$ph_prog = pcle_make_post( 'pcle_program', 'TEST Plan Cohort Programme' );
$ph_unit = pcle_make_post( 'pcle_unit', 'TEST Plan Cohort Unit', array( '_pcle_program_id' => $ph_prog ) );
$ph_mod  = pcle_make_post( 'pcle_module', 'TEST Plan Cohort Module', array( '_pcle_unit_id' => $ph_unit ) );
array_push( $created_posts, $ph_prog, $ph_unit, $ph_mod );
pcle_set_program_access( $ph_prog, 96 );
$ph_enrolled = pcle_make_student();
$ph_holder   = pcle_make_student();
$ph_both     = pcle_make_student();
$ph_lapsed   = pcle_make_student();
array_push( $created_users, $ph_enrolled, $ph_holder, $ph_both, $ph_lapsed );
pcle_enroll_user( $ph_prog, $ph_enrolled );
pcle_enroll_user( $ph_prog, $ph_both );
pcle_set_user_plan( $ph_holder, $ph_plan['id'], '' );
pcle_set_user_plan( $ph_both, $ph_plan['id'], '2099-12-31' );
pcle_set_user_plan( $ph_lapsed, $ph_plan['id'], '2000-01-01' );

$roster = pcle_get_program_roster( $ph_prog );
pcle_eq( $roster[ $ph_enrolled ]['access'], 'enrolled', 'someone enrolled is enrolled' );
pcle_eq( $roster[ $ph_holder ]['access'], 'plan', 'someone whose plan covers it is in the cohort by plan' );
pcle_eq( $roster[ $ph_holder ]['plan'], 'TEST Cohort Plan', 'and the plan is named' );
pcle_eq( $roster[ $ph_both ]['access'], 'both', 'someone who is both is both' );
pcle_ok( ! isset( $roster[ $ph_lapsed ] ), 'a plan that has run out no longer puts someone in the cohort' );
pcle_ok( ! isset( $roster[ $student ] ), 'and nobody else is in it' );

pcle_ok( $ph_mod && true, 'sanity' );
pcle_mark_module_complete( $ph_mod, $ph_holder, $admin );
$report = pcle_get_program_report( $ph_prog );
pcle_eq( $report[ $ph_holder ]['completed'], 1, 'a plan holder\'s completions are in the report' );
pcle_ok( $report[ $ph_holder ]['finished'], 'and their finishing' );
pcle_eq( $report[ $ph_holder ]['access'], 'plan', 'with how they have access' );
pcle_eq( $report[ $ph_enrolled ]['completed'], 0, 'while an enrolled person with none is still there' );

$rest = pcle_authoring_call( $admin, 'GET', "/platform-cle/v1/reports/programs/{$ph_prog}" )->get_data();
$ids  = array_column( $rest['participants'], null, 'id' );
pcle_eq( $ids[ $ph_holder ]['access'], 'plan', 'the report route says so' );
pcle_eq( $ids[ $ph_both ]['access'], 'both', 'for each' );

$csv = pcle_authoring_call( $admin, 'GET', "/platform-cle/v1/reports/programs/{$ph_prog}/csv" )->get_data()['rows'];
pcle_ok( in_array( 'Access', $csv[0], true ), 'the CSV has an Access column' );
$col = array_search( 'Access', $csv[0], true );
$labels = array_column( $csv, $col );
pcle_ok( in_array( 'Plan: TEST Cohort Plan', $labels, true ) && in_array( 'Enrolled', $labels, true ) && in_array( 'Enrolled + Plan: TEST Cohort Plan', $labels, true ), 'carrying each way of having access' );

pcle_eq( pcle_authoring_call( $admin, 'GET', "/platform-cle/v1/reports/programs/{$ph_prog}/participants/{$ph_holder}" )->get_status(), 200, 'an instructor can open a plan holder\'s page' );
pcle_eq( pcle_authoring_call( $admin, 'GET', "/platform-cle/v1/reports/programs/{$ph_prog}/participants/{$ph_lapsed}" )->get_status(), 404, 'but not someone with no access at all' );

pcle_delete_plan( $ph_plan['id'] );
pcle_unenroll_user( $ph_prog, $ph_enrolled );
pcle_unenroll_user( $ph_prog, $ph_both );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
pcle_section( '# Search' );
/* ------------------------------------------------------------------ */
/*
 * Search finds words in what a reader can open, and nothing else: not other
 * programmes, not drafts, not held items. Transcripts are searched too.
 */

$sq_word  = 'zyxwvq' . wp_generate_password( 5, false, false );
$sq_prog  = pcle_make_post( 'pcle_program', "TEST Search Programme {$sq_word}" );
$sq_unit  = pcle_make_post( 'pcle_unit', 'TEST Search Unit', array( '_pcle_program_id' => $sq_prog ) );
$sq_text  = pcle_make_post( 'pcle_module', 'TEST Search Reading', array( '_pcle_unit_id' => $sq_unit ), "Some long text about the {$sq_word} doctrine and more words after it." );
$sq_vid   = pcle_make_post( 'pcle_module', 'TEST Search Video', array( '_pcle_unit_id' => $sq_unit ), 'Watch this.' );
$sq_draft = pcle_make_post( 'pcle_module', "TEST Search Draft {$sq_word}", array( '_pcle_unit_id' => $sq_unit ), 'Draft text.' );
wp_update_post( array( 'ID' => $sq_draft, 'post_status' => 'draft' ) );
$sq_other = pcle_make_post( 'pcle_program', "TEST Search Elsewhere {$sq_word}" );
array_push( $created_posts, $sq_prog, $sq_unit, $sq_text, $sq_vid, $sq_draft, $sq_other );
pcle_set_transcript( $sq_vid, "The spoken words include {$sq_word} near the end." );
pcle_enroll_user( $sq_prog, $student );

$sq = fn( $uid, $q ) => pcle_authoring_call( $uid, 'GET', '/platform-cle/v1/search', array( 'q' => $q ) );
$found = $sq( $student, $sq_word );
pcle_eq( $found->get_status(), 200, 'an enrolled participant can search' );
$got = array_column( $found->get_data()['results'], null, 'id' );
pcle_ok( isset( $got[ $sq_prog ] ), 'it finds a programme by its title' );
pcle_eq( $got[ $sq_prog ]['in'], 'title', 'and says it matched the title' );
pcle_ok( isset( $got[ $sq_text ] ) && 'text' === $got[ $sq_text ]['in'], 'a module by its text' );
pcle_ok( false !== stripos( $got[ $sq_text ]['snippet'], $sq_word ), 'with a snippet around the match' );
pcle_ok( isset( $got[ $sq_vid ] ) && 'transcript' === $got[ $sq_vid ]['in'], 'a video by its transcript' );
pcle_eq( $got[ $sq_text ]['program']['id'], $sq_prog, 'each result says which programme it is in' );
pcle_ok( ! isset( $got[ $sq_other ] ), 'a programme they are not in is not shown' );
pcle_ok( ! isset( $got[ $sq_draft ] ), 'and neither is a draft' );
pcle_eq( array_column( $found->get_data()['results'], 'in' )[0], 'title', 'titles come first' );

pcle_eq( $sq( $outsider, $sq_word )->get_data()['results'], array(), 'someone with no access finds nothing' );
pcle_eq( $sq( 0, $sq_word )->get_status(), 401, 'signing in is required' );
pcle_eq( $sq( $student, 'a' )->get_status(), 400, 'a one-letter search is refused' );
pcle_eq( $sq( $student, 'no-such-phrase-' . wp_generate_password( 8, false, false ) )->get_data()['results'], array(), 'a search with no matches returns none' );
pcle_ok( isset( array_column( $sq( $admin, $sq_word )->get_data()['results'], null, 'id' )[ $sq_other ] ), 'staff can find every published programme' );

// Held content is not searchable until it opens.
update_post_meta( $sq_text, '_pcle_release_probe', 1 );
wp_update_post( array( 'ID' => $sq_text, 'post_status' => 'future', 'post_date' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS * 5 ), 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS * 5 ) ) );
$held = array_column( $sq( $student, $sq_word )->get_data()['results'], null, 'id' );
pcle_ok( ! isset( $held[ $sq_text ] ), 'a module held for a date is not searched' );

pcle_unenroll_user( $sq_prog, $student );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
pcle_section( '# Certificates for the app' );
/* ------------------------------------------------------------------ */
/*
 * The scaffold's safety property, now that the app can fetch it: a participant
 * only ever gets a certificate that can be real. Staff can review drafts.
 */

$ce_prog = pcle_make_post( 'pcle_program', 'TEST Certificate Programme' );
$ce_unit = pcle_make_post( 'pcle_unit', 'TEST Certificate Unit', array( '_pcle_program_id' => $ce_prog ) );
$ce_mod  = pcle_make_post( 'pcle_module', 'TEST Certificate Module', array( '_pcle_unit_id' => $ce_unit ) );
array_push( $created_posts, $ce_prog, $ce_unit, $ce_mod );
pcle_enroll_user( $ce_prog, $student );
$ce_get = fn( $uid, $params = array() ) => pcle_authoring_call( $uid, 'GET', "/platform-cle/v1/certificates/{$ce_prog}", $params );
$ce_saved = get_option( PCLE_ACCREDITATION_OPTION, null );
delete_option( PCLE_ACCREDITATION_OPTION );

pcle_eq( $ce_get( 0 )->get_status(), 401, 'signing in is required' );
pcle_eq( $ce_get( $outsider )->get_status(), 403, 'someone not in the programme is refused' );
pcle_eq( $ce_get( $student )->get_data()['status'], 'not_finished', 'an unfinished programme has no certificate' );
pcle_ok( ! isset( $ce_get( $student )->get_data()['html'] ), 'and none is sent' );

pcle_mark_module_complete( $ce_mod, $student, $admin );
$unissuable = $ce_get( $student )->get_data();
pcle_eq( $unissuable['status'], 'not_issuable', 'finished but with no accreditation on file, a participant is told it is not issued yet' );
pcle_ok( ! isset( $unissuable['html'] ) && ! isset( $unissuable['blockers'] ), 'and gets neither a draft nor the reasons' );

$draft = $ce_get( $admin, array( 'user' => $student ) )->get_data();
pcle_eq( $draft['status'], 'draft', 'staff can review a draft' );
pcle_ok( ! empty( $draft['blockers'] ) && false !== strpos( $draft['html'], 'class="draft-banner"' ), 'with what is missing, and the draft marking on the document' );
pcle_eq( $ce_get( $student, array( 'user' => $admin ) )->get_status(), 403, 'a participant cannot ask for someone else\'s' );

update_option( PCLE_ACCREDITATION_OPTION, array( 'provider_name' => 'TEST Provider', 'provider_numbers' => array( 'KS' => '12345' ), 'signatory_name' => 'A Signer', 'signatory_title' => 'Director' ) );
update_post_meta( $ce_prog, pcle_credit_hours_meta_key( 'ks' ), 1.0 );
$real = $ce_get( $student )->get_data();
pcle_eq( $real['status'], 'available', 'with accreditation and hours, the participant gets it' );
pcle_ok( false !== strpos( $real['html'], 'TEST Provider' ) && false === strpos( $real['html'], 'class="draft-banner"' ), 'as a real document, not a draft' );

if ( null === $ce_saved ) {
	delete_option( PCLE_ACCREDITATION_OPTION );
} else {
	update_option( PCLE_ACCREDITATION_OPTION, $ce_saved );
}
pcle_unenroll_user( $ce_prog, $student );
wp_set_current_user( 0 );

/* ------------------------------------------------------------------ */
pcle_section( '# Email through Resend' );
/* ------------------------------------------------------------------ */
/*
 * Resend is faked: nothing leaves the machine. What matters is what we would
 * send, what happens when it fails, and that nothing changes when unset.
 */

$sent  = array();
$reply = array( 'response' => array( 'code' => 200 ), 'body' => '{"id":"fake"}' );
$fake  = function ( $pre, $args, $url ) use ( &$sent, &$reply ) {
	if ( 0 !== strpos( $url, PCLE_RESEND_ENDPOINT ) ) {
		return $pre;
	}
	$sent[] = array( 'args' => $args, 'body' => json_decode( $args['body'], true ) );
	return $reply;
};
add_filter( 'pre_http_request', $fake, 10, 3 );

$mail_on = fn( $c ) => array_merge( $c, array( 'key' => 're_test_key', 'from' => 'The Armory <no-reply@mail.example.test>', 'reply_to' => '' ) );

// Not set up: WordPress sends as it did, and Resend is not called.
pcle_eq( pcle_mail_config(), null, 'with no key and no sender, Resend is not used' );
wp_mail( 'a@example.test', 'Subject', 'Body' );
pcle_eq( count( $sent ), 0, 'and an email does not touch Resend' );

add_filter( 'pcle_mail_config', $mail_on );

pcle_ok( true === wp_mail( 'Pat Example <pat@example.test>', "Hello\r\nBcc: evil@example.test", 'Plain body', array( 'From: Someone <wordpress@platform.example.test>', 'Reply-To: help@example.test' ) ), 'an email sends and reports success' );
$one = $sent[0]['body'] ?? array();
pcle_eq( $sent[0]['args']['headers']['Authorization'] ?? '', 'Bearer re_test_key', 'with the key as a bearer token' );
pcle_eq( $one['from'] ?? '', 'The Armory <no-reply@mail.example.test>', 'always from the verified sender, not the From WordPress chose' );
pcle_eq( $one['to'] ?? array(), array( 'Pat Example <pat@example.test>' ), 'to the right person, name kept' );
pcle_ok( false === strpos( $one['subject'] ?? '', "\n" ) && 'Hello Bcc: evil@example.test' === $one['subject'], 'a line break in the subject cannot add a header' );
pcle_ok( ! isset( $one['bcc'] ), 'and so adds no hidden recipient' );
pcle_eq( $one['text'] ?? '', 'Plain body', 'plain text goes as text' );
pcle_eq( $one['reply_to'] ?? array(), array( 'help@example.test' ), 'a Reply-To header is kept' );

wp_mail( 'b@example.test', 'HTML', '<p>Hi</p>', array( 'Content-Type: text/html; charset=UTF-8' ) );
pcle_eq( end( $sent )['body']['html'] ?? '', '<p>Hi</p>', 'an HTML email goes as html' );

wp_mail( array( 'c@example.test', 'not-an-address' ), 'Two', 'x' );
pcle_eq( end( $sent )['body']['to'], array( 'c@example.test' ), 'an invalid address is dropped' );
$before = count( $sent );
pcle_eq( wp_mail( 'nope', 'None', 'x' ), false, 'with no valid recipient nothing is sent' );
pcle_eq( count( $sent ), $before, 'and Resend is not called' );

// A refusal is a failure, reported, and not a silent success.
$failed = array();
add_action( 'wp_mail_failed', function ( $e ) use ( &$failed ) { $failed[] = $e; } );
$reply = array( 'response' => array( 'code' => 403 ), 'body' => '{"message":"The domain is not verified."}' );
pcle_eq( wp_mail( 'd@example.test', 'Refused', 'x' ), false, 'when Resend refuses, wp_mail says it failed' );
pcle_eq( $failed[0]->get_error_message() ?? '', 'The domain is not verified.', 'with Resend\'s reason' );
$reply = new WP_Error( 'http_request_failed', 'timeout' );
pcle_eq( wp_mail( 'e@example.test', 'Down', 'x' ), false, 'when Resend cannot be reached, it fails too' );

// A key but no sender is not enough, so nothing is hijacked.
remove_filter( 'pcle_mail_config', $mail_on );
add_filter( 'pcle_mail_config', fn( $c ) => array_merge( $c, array( 'key' => 're_x', 'from' => '' ) ) );
pcle_eq( pcle_mail_config(), null, 'a key with no sender address leaves email as it was' );
remove_all_filters( 'pcle_mail_config' );
remove_filter( 'pre_http_request', $fake, 10 );
remove_all_actions( 'wp_mail_failed' );

/* ------------------------------------------------------------------ */
pcle_section( '# New-account email points at the Armory' );
/* ------------------------------------------------------------------ */

$na_make = function ( $role ) use ( &$created_users ) {
	$uid = wp_insert_user(
		array(
			'user_login' => 'na' . wp_generate_password( 6, false, false ),
			'user_email' => 'test+na' . wp_generate_password( 6, false, false ) . '@example.test',
			'user_pass'  => wp_generate_password( 20 ),
			'role'       => $role,
		)
	);
	$created_users[] = $uid;
	return get_userdata( $uid );
};
$na_base = array( 'to' => 'x@example.test', 'subject' => 'Login Details', 'message' => 'core text', 'headers' => '' );

$na_student = pcle_new_learner_email( $na_base, $na_make( 'pcle_student' ) );
pcle_ok( false !== strpos( $na_student['message'], '/reset-password?' ), 'a student\'s account email links to the Armory' );
pcle_ok( false !== strpos( $na_student['message'], 'where your training is' ), 'in learner wording' );

$na_instructor = pcle_new_learner_email( $na_base, $na_make( 'pcle_instructor' ) );
pcle_ok( false !== strpos( $na_instructor['message'], '/reset-password?' ) && false === strpos( $na_instructor['message'], 'wp-login.php' ), 'an instructor\'s account email links to the Armory, not WordPress' );
pcle_ok( false !== strpos( $na_instructor['message'], 'build and run the training' ), 'in instructor wording' );
pcle_eq( $na_instructor['subject'], 'Your Pen & Sword Armory account', 'with the Armory subject' );

pcle_eq( pcle_new_learner_email( $na_base, $na_make( 'administrator' ) ), $na_base, 'an administrator keeps WordPress\'s own email' );

/* ------------------------------------------------------------------ */
pcle_section( '# PayPal connection test' );
/* ------------------------------------------------------------------ */
/*
 * PayPal is faked. The test must say what is wrong, in PayPal's own terms,
 * and a changed Client ID must not reuse the old app's cached token.
 */

pcle_ok( pcle_paypal_token_key() !== '', 'the token is cached under a key' );
$key_before = pcle_paypal_token_key();

if ( ! defined( 'PCLE_PAYPAL_CLIENT_ID' ) ) {
	define( 'PCLE_PAYPAL_CLIENT_ID', 'client-one' );
	define( 'PCLE_PAYPAL_SECRET', 'secret-one' );
	define( 'PCLE_PAYPAL_WEBHOOK_ID', 'WH-ONE' );
}
$key_one = pcle_paypal_token_key();
pcle_ok( 0 === strpos( $key_one, 'pcle_pp_token_sandbox_' ), 'the cache key names the mode and the credentials' );

$bt_plans = get_option( PCLE_PLANS_OPTION, null );
update_option(
	PCLE_PLANS_OPTION,
	array(
		array( 'id' => 'bt-ok', 'name' => 'BT Good', 'rank' => 95, 'price' => '', 'description' => '', 'features' => array(), 'paypal_plan_id' => 'P-GOODGOOD1' ),
		array( 'id' => 'bt-bad', 'name' => 'BT Missing', 'rank' => 96, 'price' => '', 'description' => '', 'features' => array(), 'paypal_plan_id' => 'P-MISSING01' ),
	)
);

$bt_mode  = 'ok';
$bt_fake  = function ( $pre, $args, $url ) use ( &$bt_mode ) {
	if ( false === strpos( $url, 'api-m.sandbox.paypal.com' ) ) {
		return $pre;
	}
	$json = fn( $code, $data ) => array( 'response' => array( 'code' => $code ), 'body' => wp_json_encode( $data ) );

	if ( 'unreachable' === $bt_mode ) {
		return new WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
	}
	if ( false !== strpos( $url, '/oauth2/token' ) ) {
		return 'badkeys' === $bt_mode ? $json( 401, array( 'error' => 'invalid_client', 'error_description' => 'Client Authentication failed' ) ) : $json( 200, array( 'access_token' => 'tok-' . $bt_mode, 'expires_in' => 3600 ) );
	}
	if ( false !== strpos( $url, '/billing/plans/P-GOODGOOD1' ) ) {
		return $json( 200, array( 'status' => 'ACTIVE' ) );
	}
	if ( false !== strpos( $url, '/billing/plans/' ) ) {
		return $json( 404, array( 'name' => 'RESOURCE_NOT_FOUND' ) );
	}
	if ( false !== strpos( $url, '/notifications/webhooks/' ) ) {
		return $json( 200, array( 'id' => 'WH-ONE', 'url' => rest_url( 'platform-cle/v1/billing/webhook' ) ) );
	}
	return $json( 404, array() );
};
add_filter( 'pre_http_request', $bt_fake, 10, 3 );

$bt_find = fn( $checks, $label ) => current( array_filter( $checks, fn( $c ) => $c['label'] === $label ) ) ?: array( 'ok' => null, 'detail' => '' );

$bt = pcle_paypal_diagnose();
pcle_eq( $bt_find( $bt, 'Credentials' )['ok'], true, 'working credentials are reported as accepted' );
pcle_eq( $bt_find( $bt, 'Plan "BT Good"' )['ok'], true, 'a plan PayPal has and that is active passes' );
$bt_missing = $bt_find( $bt, 'Plan "BT Missing"' );
pcle_eq( $bt_missing['ok'], false, 'a plan PayPal does not know fails' );
pcle_ok( false !== strpos( $bt_missing['detail'], 'different PayPal account' ), 'with the likely reason in plain words' );
pcle_eq( $bt_find( $bt, 'Webhook' )['ok'], true, 'a webhook pointing at this site passes' );
pcle_ok( false === strpos( wp_json_encode( $bt ), 'secret-one' ), 'and no credential appears in the answer' );

// A stale token from before is replaced by a fresh one.
set_transient( pcle_paypal_token_key(), 'stale-old-app-token', 600 );
pcle_paypal_diagnose();
pcle_eq( get_transient( pcle_paypal_token_key() ), 'tok-ok', 'the test replaces a stale cached token' );

$bt_mode = 'badkeys';
$bt      = pcle_paypal_diagnose();
pcle_eq( $bt_find( $bt, 'Credentials' )['ok'], false, 'refused credentials are reported' );
pcle_ok( false !== strpos( $bt_find( $bt, 'Credentials' )['detail'], 'invalid_client' ), 'with PayPal\'s own reason' );
pcle_eq( count( array_filter( $bt, fn( $c ) => 0 === strpos( $c['label'], 'Plan' ) ) ), 0, 'and does not go on to ask about plans' );

$bt_mode = 'unreachable';
$bt      = pcle_paypal_diagnose();
pcle_eq( $bt_find( $bt, 'Reaching PayPal' )['ok'], false, 'a server that cannot connect says so' );
pcle_ok( false !== strpos( $bt_find( $bt, 'Reaching PayPal' )['detail'], 'timed out' ), 'with the connection error' );

$bt_mode = 'ok';
pcle_eq( pcle_authoring_call( $student, 'POST', '/platform-cle/v1/billing/test', array() )->get_status(), 403, 'a participant cannot run it' );
pcle_eq( pcle_authoring_call( $admin, 'POST', '/platform-cle/v1/billing/test', array() )->get_status(), 200, 'an administrator can' );

remove_filter( 'pre_http_request', $bt_fake, 10 );
delete_transient( pcle_paypal_token_key() );
if ( null === $bt_plans ) {
	delete_option( PCLE_PLANS_OPTION );
} else {
	update_option( PCLE_PLANS_OPTION, $bt_plans );
}

/* ------------------------------------------------------------------ */
/* The CLE credit switch                                              */
/* ------------------------------------------------------------------ */
echo "\n# CLE credit switch\n";

$cs_program = wp_insert_post( array( 'post_type' => 'pcle_program', 'post_title' => 'Smoke CLE switch', 'post_status' => 'publish' ) );
$cs_columns = static fn() => count( pcle_get_program_report_csv( $cs_program )[0] );
$cs_blockers = static fn() => implode( ' ', pcle_certificate_blockers( $cs_program ) );

pcle_ok( ! pcle_cle_applies( $cs_program ), 'a new programme carries no CLE credit' );
pcle_eq( pcle_rest_shape_credit_hours( $cs_program ), array(), 'so the API states none' );
pcle_ok( ! str_contains( $cs_blockers(), 'credit hours' ) && ! str_contains( $cs_blockers(), 'bar provider' ), 'its certificate asks for no hours or bar numbers' );
$cs_plain = $cs_columns();

update_post_meta( $cs_program, pcle_credit_hours_meta_key( 'ks' ), 2.0 );
pcle_ok( pcle_cle_applies( $cs_program ), 'hours entered before the switch existed count as on' );

pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/$cs_program", array( 'cle' => false ) );
pcle_ok( ! pcle_cle_applies( $cs_program ) && ! pcle_has_credit_hours( $cs_program ), 'switched off, the hours count for nothing' );
pcle_eq( pcle_get_credit_hours( $cs_program )['ks'], 2.0, 'and are kept' );
pcle_eq( $cs_columns(), $cs_plain, 'the CSV has no credit columns' );

pcle_authoring_call( $admin, 'PATCH', "/platform-cle/v1/authoring/nodes/$cs_program", array( 'cle' => true ) );
pcle_ok( pcle_has_credit_hours( $cs_program ), 'switched on, they are back' );
pcle_ok( $cs_columns() > $cs_plain, 'with the CSV columns' );
wp_delete_post( $cs_program, true );

/* ------------------------------------------------------------------ */
/* The API is never cached                                            */
/* ------------------------------------------------------------------ */
echo "\n# No caching on the API\n";

$nc_header = static function ( $route ) {
	$request  = new WP_REST_Request( 'GET', $route );
	$response = apply_filters( 'rest_post_dispatch', rest_ensure_response( array() ), rest_get_server(), $request );
	return (string) ( $response->get_headers()['Cache-Control'] ?? '' );
};

pcle_ok( str_contains( $nc_header( '/platform-cle/v1/signup-settings' ), 'no-store' ), 'the sign-up setting is not to be stored' );
pcle_ok( str_contains( $nc_header( '/platform-cle/v1/plans' ), 'no-store' ), 'nor are the plans' );
pcle_eq( $nc_header( '/wp/v2/posts' ), '', 'other APIs on the site are left alone' );

/* ------------------------------------------------------------------ */
/* Teardown                                                           */
/* ------------------------------------------------------------------ */
pcle_smoke_teardown();

/* ------------------------------------------------------------------ */
/* Summary                                                            */
/* ------------------------------------------------------------------ */
$pass = $GLOBALS['pcle_t']['pass'];
$fail = $GLOBALS['pcle_t']['fail'];
echo "\n======================\n";
echo "Result: {$pass} passed, {$fail} failed\n";
exit( $fail > 0 ? 1 : 0 );
