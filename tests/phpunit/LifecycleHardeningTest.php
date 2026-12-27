<?php
/**
 * SRM-1115-009 / SRM-1115-010 regression coverage.
 *
 * Locks in the lifecycle hardening contracts:
 *  - protected roles (administrator) can never be assigned, expired, or
 *    cancelled out of a user's role set, and actors need promote_users;
 *  - failed grants leave no orphan row; failed role removals fail loudly and
 *    release the claim for retry; renew/cancel use compare-and-set updates;
 *  - the sweep claim re-checks expiry at claim time;
 *  - user search is paginated with an honest total.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Lifecycle\RoleLifecycleRepository;
use SynergyRoleManager\Lifecycle\RoleLifecycleService;
use SynergyRoleManager\Rest\LifecycleController;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Core/ProtectedTargets.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/InputValidator.php';
require_once dirname( __DIR__, 2 ) . '/src/Lifecycle/RoleLifecycleRepository.php';
require_once dirname( __DIR__, 2 ) . '/src/Lifecycle/RoleLifecycleService.php';
require_once dirname( __DIR__, 2 ) . '/src/Rest/RestServer.php';
require_once dirname( __DIR__, 2 ) . '/src/Rest/LifecycleController.php';

class LifecycleHardeningTest extends TestCase {

	protected function setUp(): void {
		test_reset();

		$GLOBALS['arm_test_user_capabilities'] = array( 'manage_options', 'promote_users' );

		foreach ( array( 'subscriber', 'editor', 'shop_manager', 'author', 'administrator' ) as $role ) {
			test_set_role( $role );
		}

		test_set_user( 5, array( 'subscriber' ) );
		test_set_user( 6, array( 'subscriber', 'shop_manager' ) );
	}

	private function expire_now( int $id ): void {
		foreach ( $GLOBALS['arm_test_lifecycle_db'] as $i => $row ) {
			if ( (int) $row['id'] === $id ) {
				$GLOBALS['arm_test_lifecycle_db'][ $i ]['expires_at'] = gmdate( 'Y-m-d H:i:s', time() - 60 );
			}
		}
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
	// SRM-1115-009: protected roles + actor capability
	// -----------------------------------------------------------------

	public function testProtectedAdministratorRoleCannotBeAssigned(): void {
		$result = RoleLifecycleService::assign(
			array( 'user_id' => 5, 'role_key' => 'administrator', 'duration_days' => 10 )
		);

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'protected_role', $result['error'] );
		$this->assertSame( array(), $GLOBALS['arm_test_lifecycle_db'], 'no assignment row may be created' );
		$this->assertSame( array( 'subscriber' ), RoleLifecycleService::user_roles( 5 ) );
	}

	public function testAssignRenewCancelRequirePromoteUsersCapability(): void {
		$created = RoleLifecycleService::assign(
			array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 10 )
		);
		$this->assertTrue( $created['success'] );
		$id = (int) $created['id'];

		// Actor keeps manage_options (the route gate) but loses promote_users.
		$GLOBALS['arm_test_user_capabilities'] = array( 'manage_options' );

		$assign = RoleLifecycleService::assign(
			array( 'user_id' => 5, 'role_key' => 'author', 'duration_days' => 5 )
		);
		$this->assertFalse( $assign['success'] );
		$this->assertSame( 'forbidden', $assign['error'] );
		$this->assertCount( 1, $GLOBALS['arm_test_lifecycle_db'], 'rejected assign writes nothing' );

		$renew = RoleLifecycleService::renew( $id, array( 'duration_days' => 5 ) );
		$this->assertFalse( $renew['success'] );
		$this->assertSame( 'forbidden', $renew['error'] );

		$cancel = RoleLifecycleService::cancel( $id );
		$this->assertFalse( $cancel['success'] );
		$this->assertSame( 'forbidden', $cancel['error'] );
		$this->assertSame( 'active', $this->row( $id )['status'] );
		$this->assertContains( 'editor', RoleLifecycleService::user_roles( 5 ) );
	}

	public function testLegacyAdministratorAssignmentIsNeverRemovedByCancel(): void {
		test_set_user( 5, array( 'subscriber', 'administrator' ) );

		$created = RoleLifecycleRepository::create(
			array(
				'user_id'        => 5,
				'role_key'       => 'administrator',
				'expires_at'     => gmdate( 'Y-m-d H:i:s', time() + 10 * DAY_IN_SECONDS ),
				'previous_roles' => array( 'subscriber' ),
				'granted_by'     => 1,
			)
		);
		$id = (int) $created['id'];

		$result = RoleLifecycleService::cancel( $id );

		$this->assertTrue( $result['success'] );
		$this->assertFalse( $result['role_removed'] );
		$this->assertSame( 'protected_role', $result['role_kept'] );
		$this->assertSame( array( 'subscriber', 'administrator' ), RoleLifecycleService::user_roles( 5 ), 'administrator must survive cancellation' );
		$this->assertSame( 'cancelled', $this->row( $id )['status'] );

		$events = RoleLifecycleService::events( $id );
		$last   = $events[ count( $events ) - 1 ];
		$this->assertSame( 'cancelled', $last['event_type'] );
		$this->assertSame( 'protected_role', $last['detail']['role_kept'] );
		$this->assertFalse( $last['detail']['role_removed'] );
	}

	public function testLegacyAdministratorAssignmentIsNeverRemovedByExpiration(): void {
		test_set_user( 5, array( 'subscriber', 'administrator' ) );

		$created = RoleLifecycleRepository::create(
			array(
				'user_id'        => 5,
				'role_key'       => 'administrator',
				'expires_at'     => gmdate( 'Y-m-d H:i:s', time() - 60 ),
				'previous_roles' => array( 'subscriber' ),
				'granted_by'     => 1,
			)
		);
		$id = (int) $created['id'];

		$counters = RoleLifecycleService::process_expired();

		$this->assertSame( 1, $counters['expired'] );
		$this->assertSame( 0, $counters['failed'] );
		$this->assertSame( array( 'subscriber', 'administrator' ), RoleLifecycleService::user_roles( 5 ), 'expiration must never strip administrator' );
		$this->assertSame( 'expired', $this->row( $id )['status'] );

		$events = RoleLifecycleService::events( $id );
		$last   = $events[ count( $events ) - 1 ];
		$this->assertSame( 'expired', $last['event_type'] );
		$this->assertSame( 'protected_role', $last['detail']['role_kept'] );
		$this->assertFalse( $last['detail']['role_removed'] );
	}

	public function testLegacyAdministratorAssignmentCannotBeRenewed(): void {
		$created = RoleLifecycleRepository::create(
			array(
				'user_id'        => 5,
				'role_key'       => 'administrator',
				'expires_at'     => gmdate( 'Y-m-d H:i:s', time() + 10 * DAY_IN_SECONDS ),
				'previous_roles' => array( 'subscriber' ),
				'granted_by'     => 1,
			)
		);

		$result = RoleLifecycleService::renew( (int) $created['id'], array( 'duration_days' => 5 ) );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'protected_role', $result['error'] );
	}

	// -----------------------------------------------------------------
	// SRM-1115-010: atomicity / failure recovery
	// -----------------------------------------------------------------

	public function testFailedGrantCleansUpTheOrphanAssignmentRow(): void {
		$GLOBALS['arm_test_user_add_role_fail'] = true;

		$result = RoleLifecycleService::assign(
			array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 10 )
		);

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'user_update_failed', $result['error'] );
		$this->assertSame( array(), $GLOBALS['arm_test_lifecycle_db'], 'a failed grant must not leave an active orphan row' );
		$this->assertSame( array( 'subscriber' ), RoleLifecycleService::user_roles( 5 ) );

		// Retrying after the storage recovers is not blocked by 'already_assigned'.
		$GLOBALS['arm_test_user_add_role_fail'] = false;
		$retry = RoleLifecycleService::assign(
			array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 10 )
		);
		$this->assertTrue( $retry['success'] );
		$this->assertCount( 1, $GLOBALS['arm_test_lifecycle_db'] );
	}

	public function testCancelRoleRemovalFailureIsReportedAndRetryable(): void {
		$created = RoleLifecycleService::assign(
			array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 10 )
		);
		$id = (int) $created['id'];

		$GLOBALS['arm_test_user_remove_role_fail'] = true;
		$result = RoleLifecycleService::cancel( $id );

		$this->assertFalse( $result['success'], 'a failed role removal is never reported as success' );
		$this->assertSame( 'role_remove_failed', $result['error'] );
		$this->assertSame( 'active', $this->row( $id )['status'], 'the assignment is released for retry' );
		$this->assertContains( 'editor', RoleLifecycleService::user_roles( 5 ) );

		$events = RoleLifecycleService::events( $id );
		$last   = $events[ count( $events ) - 1 ];
		$this->assertSame( 'cancel_failed', $last['event_type'] );
		$this->assertSame( 'role_remove_failed', $last['detail']['failure'] );

		$GLOBALS['arm_test_user_remove_role_fail'] = false;
		$retry = RoleLifecycleService::cancel( $id );

		$this->assertTrue( $retry['success'] );
		$this->assertTrue( $retry['role_removed'] );
		$this->assertSame( 'cancelled', $this->row( $id )['status'] );
		$this->assertNotContains( 'editor', RoleLifecycleService::user_roles( 5 ) );
	}

	public function testExpirationRoleRemovalFailureReleasesClaimAndRetries(): void {
		$created = RoleLifecycleService::assign(
			array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 1 )
		);
		$id = (int) $created['id'];
		$this->expire_now( $id );

		$GLOBALS['arm_test_user_remove_role_fail'] = true;
		$counters = RoleLifecycleService::process_expired();

		$this->assertSame( 1, $counters['processed'] );
		$this->assertSame( 1, $counters['failed'] );
		$this->assertSame( 0, $counters['expired'] );
		$this->assertSame( 'active', $this->row( $id )['status'], 'a failed removal must release the claim' );
		$this->assertContains( 'editor', RoleLifecycleService::user_roles( 5 ) );

		$events = RoleLifecycleService::events( $id );
		$last   = $events[ count( $events ) - 1 ];
		$this->assertSame( 'expiration_failed', $last['event_type'] );
		$this->assertSame( 'role_remove_failed', $last['detail']['failure'] );

		$GLOBALS['arm_test_user_remove_role_fail'] = false;
		$retry = RoleLifecycleService::process_expired();

		$this->assertSame( 1, $retry['expired'] );
		$this->assertSame( 0, $retry['failed'] );
		$this->assertSame( 'expired', $this->row( $id )['status'] );
		$this->assertNotContains( 'editor', RoleLifecycleService::user_roles( 5 ) );
	}

	public function testRestoreFailureReleasesClaimAndRetries(): void {
		update_option( RoleLifecycleService::OPTION_BEHAVIOR, RoleLifecycleService::BEHAVIOR_RESTORE );

		$created = RoleLifecycleService::assign(
			array( 'user_id' => 6, 'role_key' => 'editor', 'duration_days' => 1 )
		);
		$id = (int) $created['id'];
		$this->expire_now( $id );

		$GLOBALS['arm_test_user_set_role_fail'] = true;
		$counters = RoleLifecycleService::process_expired();

		$this->assertSame( 1, $counters['failed'] );
		$this->assertSame( 0, $counters['restored'] );
		$this->assertSame( 'active', $this->row( $id )['status'] );
		$this->assertContains( 'editor', RoleLifecycleService::user_roles( 6 ) );

		$events = RoleLifecycleService::events( $id );
		$last   = $events[ count( $events ) - 1 ];
		$this->assertSame( 'expiration_failed', $last['event_type'] );
		$this->assertSame( 'restore_failed', $last['detail']['failure'] );

		$GLOBALS['arm_test_user_set_role_fail'] = false;
		$retry = RoleLifecycleService::process_expired();

		$this->assertSame( 1, $retry['restored'] );
		$this->assertSame( array( 'subscriber', 'shop_manager' ), RoleLifecycleService::user_roles( 6 ) );
	}

	public function testClaimRechecksExpiryAgainstTheSweepClock(): void {
		$future = RoleLifecycleService::assign(
			array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 10 )
		);
		$future_id = (int) $future['id'];

		$this->assertSame(
			0,
			RoleLifecycleRepository::claim( $future_id, gmdate( 'Y-m-d H:i:s' ) ),
			'an unexpired row cannot be claimed even if it was somehow selected'
		);
		$this->assertSame( 'active', $this->row( $future_id )['status'] );

		$due = RoleLifecycleService::assign(
			array( 'user_id' => 6, 'role_key' => 'author', 'duration_days' => 1 )
		);
		$due_id = (int) $due['id'];
		$this->expire_now( $due_id );

		$this->assertSame( 1, RoleLifecycleRepository::claim( $due_id, gmdate( 'Y-m-d H:i:s' ) ) );
		$this->assertSame( 'expired', $this->row( $due_id )['status'] );
	}

	public function testRenewalBetweenDueSelectionAndClaimBlocksTheStaleExpiration(): void {
		$created = RoleLifecycleService::assign(
			array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 1 )
		);
		$id = (int) $created['id'];
		$this->expire_now( $id );

		$now = gmdate( 'Y-m-d H:i:s' );
		$due = RoleLifecycleRepository::due( $now );
		$this->assertCount( 1, $due, 'precondition: row is due at selection' );

		// Renewal lands before the sweep claims the selected row.
		$renewal = RoleLifecycleService::renew( $id, array( 'duration_days' => 2 ) );
		$this->assertTrue( $renewal['success'] );

		$this->assertSame( 0, RoleLifecycleRepository::claim( $id, $now ), 'the claim re-checks expiry and loses to the renewal' );
		$this->assertSame( 'active', $this->row( $id )['status'] );
		$this->assertContains( 'editor', RoleLifecycleService::user_roles( 5 ) );
	}

	public function testRenewConflictDoesNotOverwriteOrRecordAnEvent(): void {
		$created = RoleLifecycleService::assign(
			array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 10 )
		);
		$id       = (int) $created['id'];
		$expires  = $this->row( $id )['expires_at'];
		$events   = count( RoleLifecycleService::events( $id ) );

		$GLOBALS['arm_test_wpdb_update_result'] = 0;
		$result = RoleLifecycleService::renew( $id, array( 'duration_days' => 5 ) );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'conflict', $result['error'] );
		$this->assertSame( $expires, $this->row( $id )['expires_at'], 'a lost compare-and-set writes nothing' );
		$this->assertSame( 0, (int) $this->row( $id )['renewal_count'] );
		$this->assertCount( $events, RoleLifecycleService::events( $id ) );
	}

	public function testCompareAndSetUpdatesPassAlignedFormatsForEveryColumn(): void {
		$created = RoleLifecycleService::assign(
			array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 10 )
		);
		$id = (int) $created['id'];

		$GLOBALS['arm_test_updates'] = array();
		$renew = RoleLifecycleService::renew( $id, array( 'duration_days' => 5 ) );
		$this->assertTrue( $renew['success'] );

		$updates = array_values(
			array_filter(
				$GLOBALS['arm_test_updates'],
				static function ( $update ): bool {
					return false !== strpos( (string) ( $update['table'] ?? '' ), 'arm_role_lifecycles' );
				}
			)
		);
		$this->assertCount( 1, $updates, 'renew performs one compare-and-set update' );
		$update = $updates[0];
		$this->assertSame(
			array( 'id', 'status', 'expires_at', 'renewal_count' ),
			array_keys( $update['where'] )
		);
		$this->assertSame(
			array( '%d', '%s', '%s', '%d' ),
			array_values( $update['where_format'] ),
			'string conditions must keep %s so active/expires_at are not coerced'
		);
		$this->assertCount(
			count( $update['data'] ),
			$update['format'],
			'the data format list is aligned positionally with every updated column'
		);

		$GLOBALS['arm_test_updates'] = array();
		$cancel = RoleLifecycleService::cancel( $id );
		$this->assertTrue( $cancel['success'] );

		$cancels = array_values(
			array_filter(
				$GLOBALS['arm_test_updates'],
				static function ( $item ): bool {
					return false !== strpos( (string) ( $item['table'] ?? '' ), 'arm_role_lifecycles' );
				}
			)
		);
		$this->assertCount( 1, $cancels, 'cancel performs one compare-and-set update' );
		$this->assertSame( array( 'id', 'status' ), array_keys( $cancels[0]['where'] ) );
		$this->assertSame( array( '%d', '%s' ), array_values( $cancels[0]['where_format'] ) );
	}

	public function testRenewStorageFailureIsReported(): void {
		$created = RoleLifecycleService::assign(
			array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 10 )
		);
		$id      = (int) $created['id'];
		$expires = $this->row( $id )['expires_at'];

		$GLOBALS['arm_test_wpdb_update_result'] = false;
		$result = RoleLifecycleService::renew( $id, array( 'duration_days' => 5 ) );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'db_write', $result['error'] );
		$this->assertSame( $expires, $this->row( $id )['expires_at'] );
	}

	public function testCancelConflictDoesNotRemoveTheRole(): void {
		$created = RoleLifecycleService::assign(
			array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 10 )
		);
		$id = (int) $created['id'];

		$GLOBALS['arm_test_wpdb_update_result'] = 0;
		$result = RoleLifecycleService::cancel( $id );

		$this->assertFalse( $result['success'] );
		$this->assertSame( 'conflict', $result['error'] );
		$this->assertSame( 'active', $this->row( $id )['status'] );
		$this->assertContains( 'editor', RoleLifecycleService::user_roles( 5 ) );
	}

	public function testClaimStorageFailureCountsAsFailedAndRetries(): void {
		$created = RoleLifecycleService::assign(
			array( 'user_id' => 5, 'role_key' => 'editor', 'duration_days' => 1 )
		);
		$id = (int) $created['id'];
		$this->expire_now( $id );

		$GLOBALS['arm_test_wpdb_update_result'] = false;
		$first = RoleLifecycleService::process_expired();

		$this->assertSame( 1, $first['failed'] );
		$this->assertSame( 0, $first['expired'] );
		$this->assertSame( 'active', $this->row( $id )['status'] );
		$this->assertContains( 'editor', RoleLifecycleService::user_roles( 5 ) );

		$retry = RoleLifecycleService::process_expired();
		$this->assertSame( 1, $retry['expired'] );
		$this->assertSame( 'expired', $this->row( $id )['status'] );
	}

	// -----------------------------------------------------------------
	// SRM-1115-010: paginated user search
	// -----------------------------------------------------------------

	public function testUserSearchIsPaginatedWithHonestTotal(): void {
		for ( $i = 100; $i < 125; $i++ ) {
			test_set_user( $i, array( 'subscriber' ) );
		}

		$page1 = RoleLifecycleService::search_users_page( '', 1, 10 );
		$this->assertCount( 10, $page1['items'] );
		$this->assertSame( 27, $page1['total'] );
		$this->assertSame( 3, $page1['pages'] );
		$this->assertTrue( $page1['has_more'] );

		$page3 = RoleLifecycleService::search_users_page( '', 3, 10 );
		$this->assertCount( 7, $page3['items'] );
		$this->assertFalse( $page3['has_more'] );

		$this->assertGreaterThan( 20, count( RoleLifecycleService::search_users( '', 50 ) ), 'default search is no longer capped at 20' );

		$filtered = RoleLifecycleService::search_users_page( 'user10', 1, 5 );
		$this->assertSame( 10, $filtered['total'] );
		$this->assertCount( 5, $filtered['items'] );
		$this->assertTrue( $filtered['has_more'] );

		$response = LifecycleController::list_users(
			new \WP_REST_Request( array( 'search' => '', 'page' => 2, 'per_page' => 5 ) )
		);
		$data = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 2, $data['page'] );
		$this->assertSame( 5, $data['per_page'] );
		$this->assertSame( 27, $data['total'] );
		$this->assertCount( 5, $data['items'] );
		$this->assertTrue( $data['has_more'] );
	}
}
