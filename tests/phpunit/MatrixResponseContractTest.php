<?php
/**
 * AF-04 regression (Phase 3): the matrix response's attribution map must
 * serialize as a JSON OBJECT even when empty.
 *
 * Root cause fixed: the {}-safe prepared value existed ($attribution_response)
 * but the response array carried the raw $attribution_map — an empty PHP map
 * serializes to the JSON array [] which breaks JavaScript consumers that
 * expect a key→attribution object (same hazard class as the documented $grid
 * handling in the same response).
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use AdvancedRoleManager\Rest\MatrixController;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/includes/Core/IpHelper.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rules/RuleRepository.php';
require_once dirname( __DIR__, 2 ) . '/includes/Audit/AuditLogger.php';
require_once dirname( __DIR__, 2 ) . '/includes/Tracking/AttributionResolver.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/RestServer.php';
require_once dirname( __DIR__, 2 ) . '/includes/Rest/MatrixController.php';

class MatrixResponseContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_attribution_db'] = array();
		$GLOBALS['wpdb']                    = new \ARM_TestWPDB();
		$GLOBALS['_SERVER']['REMOTE_ADDR'] = '203.0.113.10';
	}

	/** Empty attribution map → JSON {} (NOT []), exactly like grid contract. */
	public function test_empty_attribution_serializes_as_json_object(): void {
		$GLOBALS['arm_test_wp_roles']['editor'] = array(
			'name'         => 'Editor',
			'capabilities' => array( 'edit_posts' => true ),
		);

		$response = MatrixController::get_matrix( new \WP_REST_Request() );
		$this->assertSame( 200, $response->get_status() );

		$subject = json_encode( $response->get_data()['attribution'] );

		$this->assertSame( '{}', $subject, 'An empty attribution map must serialize as the JSON object {}.' );
	}

	/** Non-empty attribution map → normal object with entries intact. */
	public function test_non_empty_attribution_serializes_with_entries(): void {
		$GLOBALS['arm_test_wp_roles']['editor'] = array(
			'name'         => 'Editor',
			'capabilities' => array( 'edit_posts' => true ),
		);
		$GLOBALS['arm_test_attribution_db'][]   = array(
			'item_type'              => 'capability',
			'item_key'               => 'edit_posts',
			'role_key'               => 'editor',
			'source_type'            => 'plugin',
			'source_name'            => 'plugin:acme-tools',
			'confidence'             => 'high',
			'is_manually_overridden' => 0,
		);

		$response = MatrixController::get_matrix( new \WP_REST_Request() );

		$decoded = json_decode( json_encode( $response->get_data()['attribution'] ), true );

		$this->assertSame(
			array( 'editor|edit_posts' ),
			array_keys( $decoded ),
			'The non-empty map keeps its composite key.'
		);
		$this->assertSame( 'plugin', $decoded['editor|edit_posts']['source_type'] );
		$this->assertSame( 'plugin:acme-tools', $decoded['editor|edit_posts']['source_name'] );
		$this->assertSame( 'high', $decoded['editor|edit_posts']['confidence'] );
	}

	/** ARM-02: the matrix projection must preserve the manual-origin flag. */
	public function test_manual_origin_is_preserved_in_matrix_response(): void {
		$GLOBALS['arm_test_wp_roles']['editor'] = array(
			'name'         => 'Editor',
			'capabilities' => array( 'edit_posts' => true ),
		);
		$GLOBALS['arm_test_attribution_db'][]   = array(
			'item_type'              => 'capability',
			'item_key'               => 'edit_posts',
			'role_key'               => 'editor',
			'source_type'            => 'plugin',
			'source_name'            => 'plugin:acme-tools',
			'confidence'             => 'high',
			'resolved_by_layer'      => 'manual_override',
			'is_manually_overridden' => 1,
		);

		$response = MatrixController::get_matrix( new \WP_REST_Request() );
		$decoded  = json_decode( json_encode( $response->get_data()['attribution'] ), true );

		$this->assertArrayHasKey(
			'origin_is_manual',
			$decoded['editor|edit_posts'],
			'The matrix response must expose the resolver-derived manual-origin flag.'
		);
		$this->assertSame(
			1,
			(int) $decoded['editor|edit_posts']['origin_is_manual'],
			'A manually registered origin must remain manual in the matrix response.'
		);
	}

	/** ARM-02: non-manual origins must not be reported as manually registered. */
	public function test_non_manual_origin_is_not_reported_as_manual(): void {
		$GLOBALS['arm_test_wp_roles']['editor'] = array(
			'name'         => 'Editor',
			'capabilities' => array( 'edit_posts' => true ),
		);
		$GLOBALS['arm_test_attribution_db'][]   = array(
			'item_type'              => 'capability',
			'item_key'               => 'edit_posts',
			'role_key'               => 'editor',
			'source_type'            => 'plugin',
			'source_name'            => 'plugin:acme-tools',
			'confidence'             => 'high',
			'resolved_by_layer'      => 'layer2_backtrace',
			'is_manually_overridden' => 0,
		);

		$response = MatrixController::get_matrix( new \WP_REST_Request() );
		$decoded  = json_decode( json_encode( $response->get_data()['attribution'] ), true );

		$this->assertArrayHasKey( 'origin_is_manual', $decoded['editor|edit_posts'] );
		$this->assertSame(
			0,
			(int) $decoded['editor|edit_posts']['origin_is_manual'],
			'A non-manual origin must not be reported as manually registered.'
		);
	}
}
