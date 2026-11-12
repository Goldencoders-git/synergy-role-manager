<?php
/**
 * Phase 3: ownership registry contract.
 *
 * Policy enforced here:
 *  - Only ARM's own create-time registration establishes ownership.
 *  - Baseline membership, is_core flags, attribution labels and manual
 *    baseline entries are NEVER ownership evidence (structurally: the
 *    registry reads nothing else — asserted by tests that seed exactly
 *    such misleading data and expect a fail-closed "not owned").
 *  - Corrupted or inconsistent registry state fails closed.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Core\OwnedRoleRegistry;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/OwnedRoleRegistry.php';

class OwnedRoleRegistryTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		$GLOBALS['arm_test_options'] = array();
	}

	/** ARM-created roles are owned with well-formed evidence. */
	public function test_registered_role_is_owned(): void {
		OwnedRoleRegistry::register( 'arm_vendor', 'ARM Vendor Admin' );

		$this->assertTrue( OwnedRoleRegistry::owns( 'arm_vendor' ) );
		$this->assertFalse( OwnedRoleRegistry::owns( '' ), 'An empty key never owns.' );
	}

	/** A role never created by ARM is not owned: the default is CLOSED. */
	public function test_unregistered_role_is_not_owned(): void {
		$this->assertFalse( OwnedRoleRegistry::owns( 'editor' ) );
		$this->assertFalse( OwnedRoleRegistry::owns( 'vendor_admin' ) );
		$this->assertFalse( OwnedRoleRegistry::was_owned( 'vendor_admin' ) );
	}

	/** Baseline/attribution data must never create or imply ownership (policy #2). */
	public function test_baseline_membership_and_labels_are_not_ownership_evidence(): void {
		// Seed the exact misleading shapes: a manual baseline row claiming the
		// role is core, an attribution row with a plugin label, and the role
		// itself registered in WordPress. The registry consults none of them.
		$GLOBALS['arm_test_baseline_db'] = array(
			array(
				'id'                     => '1',
				'item_type'              => 'role',
				'item_key'               => 'vendor_admin',
				'role_key'               => null,
				'is_core'                => '1',
				'is_manually_overridden' => '1',
				'overridden_source'      => '',
				'overridden_by'          => '1',
				'overridden_at'          => '2026-10-18 00:00:00',
				'captured_at'            => '2026-10-18 00:00:00',
			),
		);
		$GLOBALS['arm_test_attribution_db'] = array(
			array(
				'item_type'        => 'role',
				'item_key'         => 'vendor_admin',
				'role_key'         => null,
				'source_type'      => 'plugin',
				'source_name'      => 'plugin:acme-tools',
				'confidence'       => 'high',
				'is_manually_overridden' => 0,
			),
		);
		$GLOBALS['arm_test_wp_roles']['vendor_admin'] = array(
			'name'         => 'vendor_admin',
			'capabilities' => array( 'read' => true ),
		);

		$this->assertFalse(
			OwnedRoleRegistry::owns( 'vendor_admin' ),
			'A manually entered baseline record, an is_core flag, or a guessed origin label is never ownership proof.'
		);
	}

	/** Released keys stay released: history nothing grants a stale owner claim. */
	public function test_unregister_releases_ownership_and_keeps_release_history(): void {
		OwnedRoleRegistry::register( 'arm_vendor', 'ARM Vendor Admin' );
		OwnedRoleRegistry::unregister( 'arm_vendor' );

		$this->assertFalse( OwnedRoleRegistry::owns( 'arm_vendor' ), 'A released key is not currently owned.' );
		$this->assertTrue( OwnedRoleRegistry::was_owned( 'arm_vendor' ), 'The delete-rollback path still recognizes genuine prior ownership.' );
	}

	/** Recreating the same role after deletion re-establishes full ownership. */
	public function test_recreate_after_release_reestablishes_ownership(): void {
		OwnedRoleRegistry::register( 'arm_vendor' );
		OwnedRoleRegistry::unregister( 'arm_vendor' );
		OwnedRoleRegistry::register( 'arm_vendor', 'ARM Vendor Admin' );

		$this->assertTrue( OwnedRoleRegistry::owns( 'arm_vendor' ) );
	}

	/** Corrupted registry option (non-array) fails CLOSED, value preserved. */
	public function test_corrupted_option_fails_closed_and_is_preserved(): void {
		$GLOBALS['arm_test_options'][ OwnedRoleRegistry::OPTION ] = 'corrupted-non-array';

		$this->assertFalse( OwnedRoleRegistry::owns( 'arm_vendor' ) );
		$this->assertFalse( OwnedRoleRegistry::was_owned( 'arm_vendor' ) );
		$this->assertSame(
			'corrupted-non-array',
			$GLOBALS['arm_test_options'][ OwnedRoleRegistry::OPTION ],
			'Corruption is never silently rewritten; the operator inspects it.'
		);
	}

	/** Inconsistent entry (missing/invalid registered_at evidence) fails CLOSED. */
	public function test_malformed_entry_fails_closed(): void {
		$GLOBALS['arm_test_options'][ OwnedRoleRegistry::OPTION ] = array(
			'arm_broken' => array( 'display_name' => 'No timestamps' ),
			'arm_bad_ts' => array( 'registered_at' => 'not-a-date' ),
		);

		$this->assertFalse( OwnedRoleRegistry::owns( 'arm_broken' ) );
		$this->assertFalse( OwnedRoleRegistry::owns( 'arm_bad_ts' ) );
		// The same corruption must not flip the "was owned" question either.
		$this->assertFalse( OwnedRoleRegistry::was_owned( 'arm_broken' ) );
	}

	/** Malformed released entries fail closed too. */
	public function test_malformed_released_entry_fails_closed(): void {
		$GLOBALS['arm_test_options'][ OwnedRoleRegistry::OPTION ] = array(
			'__released' => array(
				'arm_old' => array( 'released_at' => null ),
			),
		);

		$this->assertFalse( OwnedRoleRegistry::was_owned( 'arm_old' ) );
	}

	/** A key present in both the live and released sets is inconsistent → closed. */
	public function test_key_present_in_live_and_released_sets_is_not_owned(): void {
		$GLOBALS['arm_test_options'][ OwnedRoleRegistry::OPTION ] = array(
			'arm_hybrid' => array( 'registered_at' => gmdate( 'Y-m-d H:i:s' ) ),
			'__released' => array(
				'arm_hybrid' => array( 'released_at' => gmdate( 'Y-m-d H:i:s' ) ),
			),
		);

		$this->assertFalse( OwnedRoleRegistry::owns( 'arm_hybrid' ) );
	}
}
