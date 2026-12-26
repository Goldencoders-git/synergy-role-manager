<?php
/**
 * Role Lifecycle scheduling and migration contracts.
 *
 * WP-Cron is request-driven: the sweep may run late, and it must run exactly
 * once per configured schedule. These tests pin the scheduling rules that
 * make that safe across repeated plugin loads, upgrades and deactivations.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Core\Database;
use SynergyRoleManager\Core\Deactivator;
use SynergyRoleManager\Lifecycle\RoleLifecycleService;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/Deactivator.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/ProtectedTargets.php';
require_once dirname( __DIR__, 2 ) . '/src/Lifecycle/RoleLifecycleRepository.php';
require_once dirname( __DIR__, 2 ) . '/src/Lifecycle/RoleLifecycleService.php';

class LifecycleSchedulingTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		$GLOBALS['arm_test_user_capabilities'] = array( 'manage_options', 'promote_users' );
		test_set_role( 'editor' );
		test_set_user( 5, array( 'subscriber' ) );
	}

	private function pending( string $hook ): array {
		$pending = (array) ( $GLOBALS['arm_test_cron_events'][ $hook ] ?? array() );
		sort( $pending );
		return $pending;
	}

	// -----------------------------------------------------------------
	// Scheduling
	// -----------------------------------------------------------------

	public function testRepeatedLoadsScheduleExactlyOneHourlyEvent(): void {
		$before = time();

		RoleLifecycleService::init();
		RoleLifecycleService::init();
		RoleLifecycleService::init();

		$pending = $this->pending( RoleLifecycleService::HOOK_SWEEP );

		$this->assertCount( 1, $pending, 'a plugin load must not add a second sweep' );
		$this->assertGreaterThanOrEqual( $before + 300, $pending[0] );
		$this->assertLessThanOrEqual( time() + 300, $pending[0] );
	}

	public function testAnAlreadyScheduledSweepIsNotRescheduled(): void {
		$first = time() + 120;
		$GLOBALS['arm_test_cron_events'][ RoleLifecycleService::HOOK_SWEEP ] = array( $first );

		RoleLifecycleService::init();

		$this->assertSame( array( $first ), $this->pending( RoleLifecycleService::HOOK_SWEEP ) );
	}

	public function testDeactivationClearsEveryPendingSweep(): void {
		$GLOBALS['arm_test_cron_events'][ RoleLifecycleService::HOOK_SWEEP ] = array( time(), time() + 60 );

		Deactivator::deactivate();

		$this->assertSame( array(), $this->pending( RoleLifecycleService::HOOK_SWEEP ), 'a duplicated event must not outlive deactivation' );
		$this->assertTrue( ! empty( $GLOBALS['arm_test_rewrite_flushed'] ) );
	}

	public function testUnscheduleRemovesTheEventSoTheNextInitAddsOneAgain(): void {
		RoleLifecycleService::init();
		RoleLifecycleService::unschedule();

		$this->assertSame( array(), $this->pending( RoleLifecycleService::HOOK_SWEEP ) );

		RoleLifecycleService::init();

		$this->assertCount( 1, $this->pending( RoleLifecycleService::HOOK_SWEEP ) );
	}

	public function testCronCallbackRunsTheSameSweepAsTheManualAction(): void {
		RoleLifecycleService::assign(
			array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 1 )
		);
		$GLOBALS['arm_test_lifecycle_db'][0]['expires_at'] = gmdate( 'Y-m-d H:i:s', time() - 60 );

		$counters = RoleLifecycleService::run_sweep();

		$this->assertSame( 1, $counters['expired'] );
		$this->assertSame( array( 'subscriber' ), RoleLifecycleService::user_roles( 5 ) );
	}

	// -----------------------------------------------------------------
	// Schema / migration
	// -----------------------------------------------------------------

	public function testSchemaVersionIsManagedIndependentlyOfThePluginVersion(): void {
		$this->assertSame( '1.1.6', Database::DB_VERSION );
		$this->assertArrayHasKey( 'role_lifecycles', Database::REQUIRED_COLUMNS );
		$this->assertArrayHasKey( 'role_lifecycle_events', Database::REQUIRED_COLUMNS );
	}

	public function testUpgradeCreatesMissingLifecycleTablesWithoutTouchingUserRoles(): void {
		test_set_existing_tables( array( 'core_baseline', 'snapshots', 'source_attribution', 'backtrace_log', 'audit_log', 'rules' ) );
		update_option( Database::DB_VERSION_OPTION, '1.1.4' );
		$GLOBALS['arm_test_is_admin'] = true;

		Database::maybe_upgrade();

		$this->assertSame( array(), Database::missing_tables(), 'both lifecycle tables exist after the upgrade' );
		$this->assertSame( Database::DB_VERSION, get_option( Database::DB_VERSION_OPTION ) );
		$this->assertSame(
			array( 'subscriber' ),
			$GLOBALS['arm_test_users'][5]['roles'],
			'a schema upgrade must not rewrite user roles'
		);
		$this->assertSame( array(), $this->pending( RoleLifecycleService::HOOK_SWEEP ), 'a schema upgrade alone does not schedule the sweep' );
	}

	public function testRepeatedUpgradeIsIdempotent(): void {
		test_set_existing_tables( array() );
		update_option( Database::DB_VERSION_OPTION, '1.1.4' );
		$GLOBALS['arm_test_is_admin'] = true;

		Database::maybe_upgrade();
		$first = test_dbdelta_journal_count();
		Database::reset_request_state();
		Database::maybe_upgrade();

		$this->assertSame( $first, test_dbdelta_journal_count(), 'a healthy schema does not run dbDelta again' );
		$this->assertSame( array(), $this->pending( RoleLifecycleService::HOOK_SWEEP ), 'the schema layer never schedules the sweep' );
	}
}
