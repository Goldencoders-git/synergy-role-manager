<?php
/**
 * Role Lifecycle settings contracts.
 *
 * The expiration behavior is the one decision that changes what happens to a
 * user's role at expiry, so it is validated strictly instead of coerced: an
 * unknown value must be refused, never rewritten into a default.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Lifecycle\RoleLifecycleService;
use SynergyRoleManager\Rest\LifecycleController;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Lifecycle/RoleLifecycleRepository.php';
require_once dirname( __DIR__, 2 ) . '/src/Lifecycle/RoleLifecycleService.php';
require_once dirname( __DIR__, 2 ) . '/src/Rest/RestServer.php';
require_once dirname( __DIR__, 2 ) . '/src/Rest/LifecycleController.php';

class LifecycleSettingsTest extends TestCase {

	protected function setUp(): void {
		test_reset();
	}

	public function testDefaultsAreRemoveOnlyAndSevenDays(): void {
		$response = LifecycleController::get_settings();
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'remove_role', $data['behavior'] );
		$this->assertSame( 7, $data['expiring_days'] );
		$this->assertSame(
			array( 'remove_role', 'restore_previous' ),
			$data['behaviors']
		);
	}

	public function testValidSettingsArePersisted(): void {
		$response = LifecycleController::update_settings(
			new \WP_REST_Request( array( 'behavior' => 'restore_previous', 'expiring_days' => 3 ) )
		);

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'restore_previous', get_option( RoleLifecycleService::OPTION_BEHAVIOR ) );
		$this->assertSame( 3, (int) get_option( RoleLifecycleService::OPTION_EXPIRING_DAYS ) );
		$this->assertSame( 'restore_previous', $response->get_data()['behavior'] );
	}

	public function testUnknownBehaviorIsRefusedAndNotCoerced(): void {
		update_option( RoleLifecycleService::OPTION_BEHAVIOR, 'remove_role' );

		$result = LifecycleController::update_settings(
			new \WP_REST_Request( array( 'behavior' => 'delete_everything' ) )
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 400, $result->get_error_status() );
		$this->assertSame( 'remove_role', get_option( RoleLifecycleService::OPTION_BEHAVIOR ) );
	}

	public function testOutOfRangeWarningWindowIsRefused(): void {
		$result = LifecycleController::update_settings(
			new \WP_REST_Request( array( 'expiring_days' => 500 ) )
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 400, $result->get_error_status() );
	}

	/**
	 * SRM-1115-011: an invalid second field must not persist a valid first
	 * field.
	 */
	public function testInvalidDaysLeavesBehaviorUnchanged(): void {
		update_option( RoleLifecycleService::OPTION_BEHAVIOR, RoleLifecycleService::BEHAVIOR_REMOVE );

		$result = LifecycleController::update_settings(
			new \WP_REST_Request(
				array(
					'behavior'      => RoleLifecycleService::BEHAVIOR_RESTORE,
					'expiring_days' => 500,
				)
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 400, $result->get_error_status() );
		$this->assertSame(
			RoleLifecycleService::BEHAVIOR_REMOVE,
			get_option( RoleLifecycleService::OPTION_BEHAVIOR ),
			'the valid behavior field must not be written when validation fails'
		);
	}

	public function testOptionWriteFailureIsReportedAndRolledBack(): void {
		update_option( RoleLifecycleService::OPTION_BEHAVIOR, RoleLifecycleService::BEHAVIOR_REMOVE );
		update_option( RoleLifecycleService::OPTION_EXPIRING_DAYS, 7 );
		$GLOBALS['arm_test_update_option_fail_name'] = RoleLifecycleService::OPTION_EXPIRING_DAYS;

		$result = LifecycleController::update_settings(
			new \WP_REST_Request(
				array(
					'behavior'      => RoleLifecycleService::BEHAVIOR_RESTORE,
					'expiring_days' => 3,
				)
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 500, $result->get_error_status() );
		$this->assertSame(
			RoleLifecycleService::BEHAVIOR_REMOVE,
			get_option( RoleLifecycleService::OPTION_BEHAVIOR ),
			'the successful first write is rolled back'
		);
		$this->assertSame( 7, (int) get_option( RoleLifecycleService::OPTION_EXPIRING_DAYS ) );
	}

	public function testUnchangedSettingsDoNotTriggerSpuriousFailure(): void {
		update_option( RoleLifecycleService::OPTION_BEHAVIOR, RoleLifecycleService::BEHAVIOR_REMOVE );
		update_option( RoleLifecycleService::OPTION_EXPIRING_DAYS, 7 );

		$response = LifecycleController::update_settings(
			new \WP_REST_Request(
				array(
					'behavior'      => RoleLifecycleService::BEHAVIOR_REMOVE,
					'expiring_days' => 7,
				)
			)
		);

		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$this->assertSame( 200, $response->get_status() );
	}
}
