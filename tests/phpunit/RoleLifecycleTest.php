<?php
/**
 * Role Lifecycle Management contracts (v1.1.5).
 *
 * These tests pin the properties that make time-limited roles safe:
 * only the managed role is touched, duplicate processing is impossible,
 * renewals extend rather than replace, and restores never overwrite a later
 * administrator change.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Lifecycle\RoleLifecycleRepository;
use SynergyRoleManager\Lifecycle\RoleLifecycleService;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Core/ProtectedTargets.php';
require_once dirname( __DIR__, 2 ) . '/src/Lifecycle/RoleLifecycleRepository.php';
require_once dirname( __DIR__, 2 ) . '/src/Lifecycle/RoleLifecycleService.php';

class RoleLifecycleTest extends TestCase {

	protected function setUp(): void {
		test_reset();

		// SRM-1115-009: the acting user must hold promote_users.
		$GLOBALS['arm_test_user_capabilities'] = array( 'manage_options', 'promote_users' );

		test_set_role( 'subscriber' );
		test_set_role( 'editor' );
		test_set_role( 'shop_manager' );
		test_set_role( 'author' );

		test_set_user( 5, array( 'subscriber' ) );
		test_set_user( 6, array( 'subscriber', 'shop_manager' ) );
	}

	/**
	 * Forces the stored expiry of an assignment into the past, modeling the
	 * passage of time without sleeping.
	 */
	private function expire_now( int $id ): void {
		$GLOBALS['arm_test_lifecycle_db'] = array_map(
			static function ( $row ) use ( $id ) {
				if ( (int) $row['id'] === $id ) {
					$row['expires_at'] = gmdate( 'Y-m-d H:i:s', time() - 60 );
				}
				return $row;
			},
			$GLOBALS['arm_test_lifecycle_db']
		);
	}

	private function row( int $id ): array {
		foreach ( $GLOBALS['arm_test_lifecycle_db'] as $row ) {
			if ( (int) $row['id'] === $id ) {
				return $row;
			}
		}
		$this->fail( 'assignment ' . $id . ' not found' );
	}

	// -----------------------------------------------------------------
	// Assignment
	// -----------------------------------------------------------------

	public function testAssignmentPersistsGrantsTheRoleAndRecordsAnEvent(): void {
		$before = time();

		$result = RoleLifecycleService::assign(
			array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 10 )
		);

		$this->assertTrue( $result['success'] );

		$row = $this->row( (int) $result['id'] );

		$this->assertSame( 5, (int) $row['user_id'] );
		$this->assertSame( 'editor', $row['role_key'] );
		$this->assertSame( 'active', $row['status'] );
		$this->assertSame(
			gmdate( 'Y-m-d H:i:s', $before + 10 * DAY_IN_SECONDS ),
			$row['expires_at'],
			'expiration is stored in UTC'
		);
		$this->assertSame( array( 'subscriber' ), json_decode( $row['previous_roles_json'], true ) );

		$this->assertSame(
			array( 'subscriber', 'editor' ),
			RoleLifecycleService::user_roles( 5 ),
			'the role is granted and the existing role is kept'
		);

		$events = RoleLifecycleService::events( (int) $result['id'] );
		$this->assertSame( 'assigned', $events[0]['event_type'] );
		$this->assertSame( 10, RoleLifecycleService::list_assignments()[0]['days_left'] );
	}

	public function testInvalidInputsAreRejected(): void {
		$this->assertSame(
			'invalid_user',
			RoleLifecycleService::assign( array( 'user_id' => 404, 'role_key' => 'editor', 'duration_days' => 1 ) )['error']
		);
		$this->assertSame(
			'invalid_role',
			RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'does_not_exist', 'duration_days' => 1 ) )['error']
		);
		$this->assertSame(
			'invalid_expiry',
			RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 0 ) )['error']
		);
		$this->assertSame(
			'invalid_expiry',
			RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'expires_at' => '2000-01-01' ) )['error'],
			'a past date is not a valid expiration'
		);
		$this->assertSame(
			'invalid_expiry',
			RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'expires_at' => 'not-a-date' ) )['error']
		);
	}


	public function testDurationMustBeAWholeNumberWithinRange(): void {
		$invalid_values = array( 0, -1, 3651, 1.5, '1.5', '10abc', 'abc', '', true, false, array( 1 ) );

		foreach ( $invalid_values as $invalid ) {
			$this->assertNull(
				RoleLifecycleService::resolve_expiry( array( 'duration_days' => $invalid ), 1700000000 ),
				'duration_days must reject ' . var_export( $invalid, true )
			);
		}

		$this->assertSame(
			'invalid_expiry',
			RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 0 ) )['error']
		);
		$this->assertSame(
			'invalid_expiry',
			RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => -5 ) )['error']
		);
		$this->assertSame(
			'invalid_expiry',
			RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 3651 ) )['error']
		);
		$this->assertSame(
			'invalid_expiry',
			RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => '1.5' ) )['error']
		);

		// Integer strings at both inclusive boundaries remain valid.
		$this->assertNotNull( RoleLifecycleService::resolve_expiry( array( 'duration_days' => '1' ), 1700000000 ) );
		$this->assertNotNull( RoleLifecycleService::resolve_expiry( array( 'duration_days' => '3650' ), 1700000000 ) );
		$this->assertNotNull( RoleLifecycleService::resolve_expiry( array( 'duration_days' => 1 ), 1700000000 ) );
		$this->assertNotNull( RoleLifecycleService::resolve_expiry( array( 'duration_days' => 3650 ), 1700000000 ) );

		$created = RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => '10' ) );
		$this->assertTrue( $created['success'] );
		$renewed = RoleLifecycleService::renew( (int) $created['id'], array( 'duration_days' => 0 ) );
		$this->assertSame( 'invalid_expiry', $renewed['error'] );
	}

	public function testASecondLiveAssignmentForTheSameRoleIsRefused(): void {
		RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 10 ) );

		$again = RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 10 ) );

		$this->assertFalse( $again['success'] );
		$this->assertSame( 'already_assigned', $again['error'] );
	}

	// -----------------------------------------------------------------
	// Status
	// -----------------------------------------------------------------

	public function testStatusIsDerivedFromTheStoredExpiry(): void {
		$now = time();

		$make = static function ( string $expires, string $status = 'active' ) {
			return array( 'id' => 1, 'status' => $status, 'expires_at' => $expires, 'user_id' => 5, 'role_key' => 'editor' );
		};

		$this->assertSame(
			'active',
			RoleLifecycleService::status_of( $make( gmdate( 'Y-m-d H:i:s', $now + 30 * DAY_IN_SECONDS ) ), $now )
		);
		$this->assertSame(
			'expiring',
			RoleLifecycleService::status_of( $make( gmdate( 'Y-m-d H:i:s', $now + 2 * DAY_IN_SECONDS ) ), $now )
		);
		$this->assertSame(
			'expired',
			RoleLifecycleService::status_of( $make( gmdate( 'Y-m-d H:i:s', $now - 1 ) ), $now )
		);
		$this->assertSame(
			'expired',
			RoleLifecycleService::status_of( $make( gmdate( 'Y-m-d H:i:s', $now ) ), $now ),
			'the expiration instant itself is expired'
		);
		$this->assertSame(
			'cancelled',
			RoleLifecycleService::status_of( $make( gmdate( 'Y-m-d H:i:s', $now + DAY_IN_SECONDS ), 'cancelled' ), $now )
		);
	}

	// -----------------------------------------------------------------
	// Expiration
	// -----------------------------------------------------------------

	public function testExpirationRemovesOnlyTheManagedRoleAndRecordsIt(): void {
		$created = RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 1 ) );
		$this->expire_now( (int) $created['id'] );

		$counters = RoleLifecycleService::process_expired();

		$this->assertSame( 1, $counters['processed'] );
		$this->assertSame( 1, $counters['expired'] );
		$this->assertSame( 'expired', $this->row( (int) $created['id'] )['status'] );
		$this->assertSame( array( 'subscriber' ), RoleLifecycleService::user_roles( 5 ) );

		$events = RoleLifecycleService::events( (int) $created['id'] );
		$this->assertSame( 'assigned', $events[0]['event_type'] );
		$this->assertSame( 'expired', $events[ count( $events ) - 1 ]['event_type'] );
	}

	public function testExpirationPreservesUnrelatedRolesAndLaterAdminChanges(): void {
		$created = RoleLifecycleService::assign( array( 'user_id' => 6, 'role_key' => 'editor', 'duration_days' => 1 ) );

		// An administrator grants another role AFTER the assignment.
		$user = new \WP_User( 6 );
		$user->add_role( 'author' );

		$this->expire_now( (int) $created['id'] );
		RoleLifecycleService::process_expired();

		$this->assertSame(
			array( 'subscriber', 'shop_manager', 'author' ),
			RoleLifecycleService::user_roles( 6 ),
			'only the managed role is removed; every other role survives'
		);
	}

	public function testDuplicateProcessingIsPrevented(): void {
		$created = RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 1 ) );
		$this->expire_now( (int) $created['id'] );

		$first  = RoleLifecycleService::process_expired();
		$second = RoleLifecycleService::process_expired();

		$this->assertSame( 1, $first['expired'] );
		$this->assertSame( 0, $second['processed'], 'an already-expired row is never processed twice' );

		// A concurrent worker that lost the conditional claim skips the row.
		$GLOBALS['arm_test_lifecycle_db'][0]['status']                            = 'active';
		$GLOBALS['arm_test_wpdb_update_result']                                   = 0;

		$third = RoleLifecycleService::process_expired();
		$this->assertSame( 1, $third['skipped'], 'a lost claim is skipped, not applied twice' );
	}

	public function testSweepIsSkippedWhileAnotherSweepHoldsTheLock(): void {
		RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 1 ) );
		$GLOBALS['arm_test_migration_lock_busy'] = true;

		$counters = RoleLifecycleService::process_expired();

		$this->assertTrue( $counters['locked'], 'a busy lock reports the skip instead of double-processing' );
		$this->assertSame( 0, $counters['processed'] );
	}

	public function testRestoreBehaviorRestoresThePreviousRoleSet(): void {
		update_option( RoleLifecycleService::OPTION_BEHAVIOR, RoleLifecycleService::BEHAVIOR_RESTORE );

		$created = RoleLifecycleService::assign( array( 'user_id' => 6, 'role_key' => 'editor', 'duration_days' => 1 ) );
		$this->expire_now( (int) $created['id'] );

		$counters = RoleLifecycleService::process_expired();

		$this->assertSame( 1, $counters['restored'] );
		$this->assertSame( array( 'subscriber', 'shop_manager' ), RoleLifecycleService::user_roles( 6 ) );

		$events = RoleLifecycleService::events( (int) $created['id'] );
		$this->assertSame( 'restored', $events[ count( $events ) - 1 ]['event_type'] );
	}

	public function testRestoreIsSkippedWhenRolesChangedAfterTheAssignment(): void {
		update_option( RoleLifecycleService::OPTION_BEHAVIOR, RoleLifecycleService::BEHAVIOR_RESTORE );

		$created = RoleLifecycleService::assign( array( 'user_id' => 6, 'role_key' => 'editor', 'duration_days' => 1 ) );
		$user    = new \WP_User( 6 );
		$user->add_role( 'author' );

		$this->expire_now( (int) $created['id'] );
		RoleLifecycleService::process_expired();

		$this->assertSame(
			array( 'subscriber', 'shop_manager', 'author' ),
			RoleLifecycleService::user_roles( 6 ),
			'a later legitimate change is never overwritten by a restore'
		);

		$events  = RoleLifecycleService::events( (int) $created['id'] );
		$detail  = $events[ count( $events ) - 1 ]['detail'];
		$this->assertSame( 'expired', $events[ count( $events ) - 1 ]['event_type'] );
		$this->assertSame( 'roles_changed_since_assignment', $detail['restore_skipped'] );
	}

	// -----------------------------------------------------------------
	// Renewal / cancellation
	// -----------------------------------------------------------------

	public function testRenewalExtendsTheCurrentTermAndRecordsIt(): void {
		$created = RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 10 ) );
		$id      = (int) $created['id'];
		$before  = $this->row( $id )['expires_at'];

		$renewed = RoleLifecycleService::renew( $id, array( 'duration_days' => 5 ) );

		$this->assertTrue( $renewed['success'] );
		$this->assertSame(
			gmdate( 'Y-m-d H:i:s', (int) strtotime( $before . ' UTC' ) + 5 * DAY_IN_SECONDS ),
			$this->row( $id )['expires_at'],
			'an early renewal extends the original term'
		);
		$this->assertSame( 1, (int) $this->row( $id )['renewal_count'] );

		$events = RoleLifecycleService::events( $id );
		$this->assertSame( 'renewed', $events[ count( $events ) - 1 ]['event_type'] );
	}

	public function testRenewalOfAnOverdueAssignmentStartsFromNow(): void {
		$created = RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 1 ) );
		$id      = (int) $created['id'];
		$this->expire_now( $id );

		$renewed = RoleLifecycleService::renew( $id, array( 'duration_days' => 2 ) );

		$this->assertTrue( $renewed['success'] );
		$this->assertGreaterThan( time(), (int) strtotime( $renewed['expires_at'] . ' UTC' ) );
	}

	public function testCancelRemovesTheRoleAndIsNotRepeatable(): void {
		$created = RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 10 ) );
		$id      = (int) $created['id'];

		$this->assertTrue( RoleLifecycleService::cancel( $id )['success'] );
		$this->assertSame( array( 'subscriber' ), RoleLifecycleService::user_roles( 5 ) );
		$this->assertSame( 'cancelled', $this->row( $id )['status'] );

		$again = RoleLifecycleService::cancel( $id );
		$this->assertFalse( $again['success'] );
		$this->assertSame( 'not_active', $again['error'] );
	}

	public function testACancelledAssignmentIsNeverProcessedByTheSweep(): void {
		$created = RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 1 ) );
		$id      = (int) $created['id'];

		RoleLifecycleService::cancel( $id );
		$this->expire_now( $id );
		$events_before = count( RoleLifecycleService::events( $id ) );

		$counters = RoleLifecycleService::process_expired();

		$this->assertSame( 0, $counters['processed'] );
		$this->assertSame( 'cancelled', $this->row( $id )['status'] );
		$this->assertSame( $events_before, count( RoleLifecycleService::events( $id ) ) );
		$this->assertSame( array( 'subscriber' ), RoleLifecycleService::user_roles( 5 ) );
	}

	public function testRenewOnAMissingAssignmentIsNotFound(): void {
		$result = RoleLifecycleService::renew( 999, array( 'duration_days' => 1 ) );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'not_found', $result['error'] );
	}

	// -----------------------------------------------------------------
	// Timezone / boundaries
	// -----------------------------------------------------------------

	public function testLocalDatesAreConvertedUsingTheSiteTimezone(): void {
		test_set_timezone( 'Asia/Tehran' );

		$this->assertSame(
			'2026-12-31 20:29:59',
			RoleLifecycleService::local_to_utc( '2026-12-31' ),
			'a date means "until the end of that local day"'
		);
		$this->assertSame(
			'2026-12-31 06:30:00',
			RoleLifecycleService::local_to_utc( '2026-12-31 10:00' )
		);
		$this->assertNull( RoleLifecycleService::local_to_utc( '31/12/2026' ) );
	}

	public function testExpiryInputUsesTheSelectedDateAsUtcStorage(): void {
		test_set_timezone( 'UTC' );

		$result = RoleLifecycleService::assign(
			array( 'user_id' => 5, 'role_key' => 'editor', 'expires_at' => gmdate( 'Y-m-d', time() + 3 * DAY_IN_SECONDS ) )
		);

		$this->assertTrue( $result['success'] );
		$this->assertSame( gmdate( 'Y-m-d', time() + 3 * DAY_IN_SECONDS ) . ' 23:59:59', $result['expires_at'] );
	}

	// -----------------------------------------------------------------
	// Roles the assignment does not own
	// -----------------------------------------------------------------

	public function testARoleTheUserAlreadyHeldIsNotRemovedAtExpiry(): void {
		test_set_user( 6, array( 'subscriber', 'shop_manager', 'editor' ) );

		$created = RoleLifecycleService::assign( array( 'user_id' => 6, 'role_key' => 'editor', 'duration_days' => 1 ) );
		$this->expire_now( (int) $created['id'] );

		$counters = RoleLifecycleService::process_expired();

		$this->assertSame( 1, $counters['expired'] );
		$this->assertSame(
			array( 'subscriber', 'shop_manager', 'editor' ),
			RoleLifecycleService::user_roles( 6 ),
			'a role held before the assignment is not the assignment\'s to remove'
		);

		$events = RoleLifecycleService::events( (int) $created['id'] );
		$detail = $events[ count( $events ) - 1 ]['detail'];
		$this->assertSame( 'preexisting_role', $detail['role_kept'] );
		$this->assertFalse( $detail['role_removed'] );
	}

	public function testCancellingAnAssignmentDoesNotRemoveAPreexistingRole(): void {
		test_set_user( 6, array( 'subscriber', 'shop_manager', 'editor' ) );

		$created = RoleLifecycleService::assign( array( 'user_id' => 6, 'role_key' => 'editor', 'duration_days' => 10 ) );
		$result  = RoleLifecycleService::cancel( (int) $created['id'] );

		$this->assertTrue( $result['success'] );
		$this->assertFalse( $result['role_removed'] );
		$this->assertSame( 'preexisting_role', $result['role_kept'] );
		$this->assertSame( array( 'subscriber', 'shop_manager', 'editor' ), RoleLifecycleService::user_roles( 6 ) );
	}

	public function testOneExpiryDoesNotInvalidateAnotherLiveAssignmentForTheSameRole(): void {
		// Models a race that produced two live rows for the same user/role.
		$first  = RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 1 ) );
		$second = RoleLifecycleRepository::create(
			array(
				'user_id'        => 5,
				'role_key'       => 'editor',
				'expires_at'     => gmdate( 'Y-m-d H:i:s', time() + 5 * DAY_IN_SECONDS ),
				'previous_roles' => array( 'subscriber' ),
				'granted_by'     => 1,
			)
		);

		$this->expire_now( (int) $first['id'] );
		RoleLifecycleService::process_expired();

		$this->assertContains( 'editor', RoleLifecycleService::user_roles( 5 ), 'the second assignment is still valid and keeps the role' );
		$this->assertSame( 'active', $this->row( (int) $second['id'] )['status'] );

		$events = RoleLifecycleService::events( (int) $first['id'] );
		$this->assertSame( 'overlapping_active_assignment', $events[ count( $events ) - 1 ]['detail']['role_kept'] );

		// When the last live assignment ends, the role is removed once.
		$this->expire_now( (int) $second['id'] );
		RoleLifecycleService::process_expired();

		$this->assertSame( array( 'subscriber' ), RoleLifecycleService::user_roles( 5 ) );
	}

	// -----------------------------------------------------------------
	// Idempotency and delayed execution
	// -----------------------------------------------------------------

	public function testRepeatedSweepsAddNoEventsAndChangeNoRoleTwice(): void {
		$created = RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 1 ) );
		$id      = (int) $created['id'];
		$this->expire_now( $id );

		RoleLifecycleService::process_expired();
		$after_first = count( RoleLifecycleService::events( $id ) );

		$second = RoleLifecycleService::process_expired();
		$third  = RoleLifecycleService::process_expired();

		$this->assertSame( 0, $second['processed'] );
		$this->assertSame( 0, $third['processed'] );
		$this->assertSame( $after_first, count( RoleLifecycleService::events( $id ) ), 'no duplicate expiry events' );
		$this->assertSame( 'expired', $this->row( $id )['status'] );
	}

	public function testALateSweepStillExpiresAnOverdueAssignmentExactlyOnce(): void {
		$created = RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 1 ) );
		$id      = (int) $created['id'];

		// The role became due three days ago; WP-Cron only runs now.
		$due = gmdate( 'Y-m-d H:i:s', time() - 3 * DAY_IN_SECONDS );
		$GLOBALS['arm_test_lifecycle_db'][0]['expires_at'] = $due;

		$counters = RoleLifecycleService::process_expired( time() + 2 * HOUR_IN_SECONDS );

		$this->assertSame( 1, $counters['expired'] );
		$this->assertSame( array( 'subscriber' ), RoleLifecycleService::user_roles( 5 ) );
		$this->assertSame( $due, $this->row( $id )['expires_at'], 'a late run never rewrites the stored due time' );

		$again = RoleLifecycleService::process_expired( time() + 3 * HOUR_IN_SECONDS );
		$this->assertSame( 0, $again['processed'] );
	}

	public function testRenewingAnOverdueAssignmentPreventsTheSweepFromRemovingIt(): void {
		$created = RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 1 ) );
		$id      = (int) $created['id'];
		$this->expire_now( $id );

		$this->assertTrue( RoleLifecycleService::renew( $id, array( 'duration_days' => 2 ) )['success'] );
		$counters = RoleLifecycleService::process_expired();

		$this->assertSame( 0, $counters['processed'] );
		$this->assertContains( 'editor', RoleLifecycleService::user_roles( 5 ) );
	}

	public function testExpiredAssignmentCannotBeRenewedAfterTheSweep(): void {
		$created = RoleLifecycleService::assign( array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 1 ) );
		$id      = (int) $created['id'];
		$this->expire_now( $id );
		RoleLifecycleService::process_expired();

		$result = RoleLifecycleService::renew( $id, array( 'duration_days' => 2 ) );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'not_active', $result['error'] );
	}

	// -----------------------------------------------------------------
	// Daylight saving
	// -----------------------------------------------------------------

	public function testDateOnlyExpiryIsConvertedAcrossBothDaylightSavingChanges(): void {
		test_set_timezone( 'Europe/Berlin' );

		$this->assertSame(
			'2026-03-29 21:59:59',
			RoleLifecycleService::local_to_utc( '2026-03-29' ),
			'the day of the spring change ends at 23:59:59 local (UTC+2)'
		);
		$this->assertSame(
			'2026-10-25 22:59:59',
			RoleLifecycleService::local_to_utc( '2026-10-25' ),
			'the day of the autumn change ends at 23:59:59 local (UTC+1)'
		);
		$this->assertSame(
			'2026-03-28 23:30:00',
			RoleLifecycleService::local_to_utc( '2026-03-29 00:30' )
		);
	}

	public function testANonexistentLocalTimeIsRejectedInsteadOfShifted(): void {
		test_set_timezone( 'Europe/Berlin' );

		$this->assertNull(
			RoleLifecycleService::local_to_utc( '2026-03-29 02:30' ),
			'02:30 does not exist on the spring-forward day'
		);
	}

	public function testStoredUtcTimeIsDisplayedAcrossTheDaylightSavingBoundary(): void {
		test_set_timezone( 'Europe/Berlin' );

		$this->assertSame( '2026-03-29 01:30', RoleLifecycleService::to_local( '2026-03-29 00:30:00' ) );
		$this->assertSame( '2026-03-29 22:30', RoleLifecycleService::to_local( '2026-03-29 20:30:00' ) );
	}
}
