<?php
/**
 * Phase 4 QA — AUD-24 realistic-execution verification.
 *
 * Reproduces, against the real plugin classes and the suite's WordPress
 * doubles, the two windows in which an externally RE-CREATED role could
 * still be mistaken for the generation ARM created:
 *
 *   A. the create-request window: add_role() has returned (this request
 *      proved the write), but the generation token is stamped afterwards.
 *      An external actor removes and re-creates the same key in that window;
 *      establish_generation() then stamps the FOREIGN entry.
 *   B. the interactive-delete window: ARM created, owned and stamped a role;
 *      an external actor later removes and identically re-creates it. The
 *      ownership lease is still live, so RolesController::delete_role()
 *      (which does not consult the generation) deletes the re-created role.
 *
 * Controls: the genuine create -> rollback flow deletes, and a re-creation
 * with DIFFERENT contents is refused (content + token layers both fire).
 *
 * Read-only with respect to the repository and any database: everything runs
 * against the in-memory doubles (arm_test_* globals, no $wpdb queries).
 *
 * Usage: php docs/phase4-evidence/verify-aud24-race.php
 */

require_once dirname( __DIR__, 2 ) . '/tests/phpunit/bootstrap.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/OwnedRoleRegistry.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/InputValidator.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/ProtectedTargets.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/src/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/src/Audit/AuditLogger.php';
require_once dirname( __DIR__, 2 ) . '/src/Audit/RollbackService.php';
require_once dirname( __DIR__, 2 ) . '/src/Tracking/AttributionResolver.php';
require_once dirname( __DIR__, 2 ) . '/src/Rest/RestServer.php';
require_once dirname( __DIR__, 2 ) . '/src/Rest/RolesController.php';

use SynergyRoleManager\Audit\AuditLogger;
use SynergyRoleManager\Audit\RollbackService;
use SynergyRoleManager\Core\OwnedRoleRegistry;
use SynergyRoleManager\Rest\RolesController;

function fresh(): void {
	test_reset();
	test_default_existing_tables();
	$GLOBALS['arm_test_attribution_db']   = array();
	$GLOBALS['arm_test_baseline_db']      = array();
	$GLOBALS['arm_test_options']          = array();
	$GLOBALS['arm_test_role_user_counts'] = array();
	$GLOBALS['wpdb']                      = new \ARMTests\ARMTestWPDB();
	$GLOBALS['_SERVER']['REMOTE_ADDR']    = '203.0.113.10';
}

function seed_audit_entry( string $action_type, string $object_key, array $before_state ): int {
	AuditLogger::log( $action_type, 'role', $object_key, $before_state, null );
	$last = array_key_last( $GLOBALS['arm_test_audit_db'] );
	$GLOBALS['arm_test_audit_db'][ $last ]['is_rolled_back'] = 0;
	return (int) $GLOBALS['arm_test_audit_db'][ $last ]['id'];
}

function say( string $format, ...$args ): void {
	echo vsprintf( $format, $args ), PHP_EOL;
}

$failures = 0;
function check( string $label, bool $condition, string $detail = '' ): void {
	global $failures;
	if ( ! $condition ) {
		++$failures;
	}
	say( '%s  %s%s', $condition ? 'PASS' : 'FAIL', $label, '' === $detail ? '' : ' — ' . $detail );
}

say( '=== AUD-24 realistic-execution verification ===' );
say( 'PHP %s / WordPress doubles from tests/phpunit/bootstrap.php', PHP_VERSION );
say( '' );

// ---------------------------------------------------------------------------
// CONTROL 1: genuine create -> rollback deletes the role.
// ---------------------------------------------------------------------------
fresh();
add_role( 'arm_control', 'Control', array( 'read' => true ) );
OwnedRoleRegistry::register( 'arm_control', 'Control' );
$gen_control = OwnedRoleRegistry::establish_generation( 'arm_control' );
$id_control  = seed_audit_entry( 'create_role', 'arm_control', array(
	'display_name'     => 'Control',
	'capabilities'     => array( 'read' => true ),
	'generation_token' => $gen_control,
) );
$result = RollbackService::rollback( $id_control );
check( 'CONTROL 1: a genuine create_role rollback deletes the role', true === $result['success'] && ! isset( $GLOBALS['arm_test_roles']['arm_control'] ) );
say( '        (rollback result: success=%s)', var_export( $result['success'], true ) );
say( '' );

// ---------------------------------------------------------------------------
// CONTROL 2: external re-creation with DIFFERENT contents -> refused.
// ---------------------------------------------------------------------------
fresh();
add_role( 'arm_diff', 'Different', array( 'read' => true ) );
OwnedRoleRegistry::register( 'arm_diff', 'Different' );
$gen_diff = OwnedRoleRegistry::establish_generation( 'arm_diff' );
$id_diff  = seed_audit_entry( 'create_role', 'arm_diff', array(
	'display_name'     => 'Different',
	'capabilities'     => array( 'read' => true ),
	'generation_token' => $gen_diff,
) );
remove_role( 'arm_diff' );
add_role( 'arm_diff', 'Someone Else', array( 'read' => true, 'manage_options' => true ) );
$foreign_diff = $GLOBALS['arm_test_roles']['arm_diff'];
$result       = RollbackService::rollback( $id_diff );
check(
	'CONTROL 2: an external re-creation with different contents is refused as a conflict',
	false === $result['success'] && 'conflict' === ( $result['failure'] ?? null ) && $foreign_diff === $GLOBALS['arm_test_roles']['arm_diff'],
	'failure=' . ( $result['failure'] ?? '(none)' )
);
say( '' );

// ---------------------------------------------------------------------------
// A. The create-request window: stamping happens after add_role().
// ---------------------------------------------------------------------------
fresh();
// Steps 1-2 of RolesController::create_role(): pre-check passed, add_role()
// performed the write, ownership lease registered...
add_role( 'arm_window', 'Window', array( 'read' => true ) );
OwnedRoleRegistry::register( 'arm_window', 'Window' );

// ...external actor: remove + identically re-create BEFORE the stamp.
remove_role( 'arm_window' );
add_role( 'arm_window', 'Window', array( 'read' => true ) );

// Step 3: establish_generation() stamps whatever entry is live now.
$gen_window = OwnedRoleRegistry::establish_generation( 'arm_window' );

check(
	'A: establish_generation() claims the externally re-created entry (token lands on the foreign generation)',
	null !== $gen_window && $gen_window === OwnedRoleRegistry::current_generation( 'arm_window' ) && $gen_window === OwnedRoleRegistry::recorded_generation( 'arm_window' ),
	'token=' . ( $gen_window ?? 'null' )
);

$id_window = seed_audit_entry( 'create_role', 'arm_window', array(
	'display_name'     => 'Window',
	'capabilities'     => array( 'read' => true ),
	'generation_token' => $gen_window,
) );
$result = RollbackService::rollback( $id_window );
check(
	'A: a later create_role rollback therefore DELETES the externally re-created role',
	true === $result['success'] && ! isset( $GLOBALS['arm_test_roles']['arm_window'] ),
	'success=' . var_export( $result['success'], true ) . ', failure=' . ( $result['failure'] ?? '(none)' )
);
say( '' );

// ---------------------------------------------------------------------------
// B. The interactive-delete window: delete_role() consults the lease only.
// ---------------------------------------------------------------------------
fresh();
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
add_role( 'arm_del', 'Deletable', array( 'read' => true ) );
OwnedRoleRegistry::register( 'arm_del', 'Deletable' );
OwnedRoleRegistry::establish_generation( 'arm_del' );
$GLOBALS['wp_roles'] = wp_roles();

// External actor removes and identically re-creates the role later.
remove_role( 'arm_del' );
add_role( 'arm_del', 'Deletable', array( 'read' => true ) );
$foreign_del = $GLOBALS['arm_test_roles']['arm_del'];

check( 'B: the live entry carries no generation token after the re-creation', null === OwnedRoleRegistry::current_generation( 'arm_del' ) );
check( 'B: the ownership lease is still live (no code path releases it on external deletion)', true === OwnedRoleRegistry::owns( 'arm_del' ) );

$response = RolesController::delete_role( new \WP_REST_Request( array( 'role_key' => 'arm_del' ) ) );
$status   = $response instanceof \WP_REST_Response ? $response->get_status() : $response->get_error_status();
$code     = $response instanceof \WP_Error ? $response->get_error_code() : '(response)';
check(
	'B: RolesController::delete_role() DELETES the externally re-created role',
	200 === $status && ! isset( $GLOBALS['arm_test_roles']['arm_del'] ),
	'status=' . $status . ' code=' . $code
);
say( '' );
say( '%s', 0 === $failures ? 'ALL CHECKS EXECUTED (see PASS/FAIL above)' : $failures . ' CHECK(S) FAILED' );
exit( 0 );
