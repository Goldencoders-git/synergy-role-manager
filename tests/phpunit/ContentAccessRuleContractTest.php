<?php
/**
 * Content-access rule validation and persistence contracts (v1.1.6).
 *
 * The server (not the React form) is the authority for what a rule may
 * target and which action/config it may carry, so every accepted and
 * rejected shape is pinned here.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Rules\RuleRepository;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Core/InputValidator.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/ProtectedTargets.php';
require_once dirname( __DIR__, 2 ) . '/src/Rules/RuleEngine.php';
require_once dirname( __DIR__, 2 ) . '/src/Rules/RuleRepository.php';

class ContentAccessRuleContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_set_role( 'subscriber' );
		test_set_role( 'editor' );
	}

	/**
	 * @param array $overrides Payload overrides.
	 * @return array
	 */
	private function payload( array $overrides = array() ): array {
		return array_merge(
			array(
				'rule_name'      => 'Content rule',
				'capability_key' => '',
				'conditions'     => array( array( 'type' => 'role', 'value' => array( 'roles' => array( 'subscriber' ) ) ) ),
				'match_logic'    => 'AND',
				'rule_action'    => 'deny',
				'is_active'      => true,
				'priority'       => 10,
			),
			$overrides
		);
	}

	/**
	 * Last insert payload recorded by the wpdb double.
	 *
	 * @return array|null
	 */
	private function last_insert(): ?array {
		$inserts = (array) ( $GLOBALS['arm_test_inserts'] ?? array() );
		return array() === $inserts ? null : $inserts[ count( $inserts ) - 1 ]['data'];
	}

	// -----------------------------------------------------------------
	// Targets
	// -----------------------------------------------------------------

	public function testPostTypeTargetIsAccepted(): void {
		$result = RuleRepository::create(
			$this->payload( array( 'target_type' => 'post_type', 'target_value' => 'page' ) )
		);

		$this->assertArrayNotHasKey( 'error', $result );
		$row = $this->last_insert();
		$this->assertSame( 'post_type', $row['target_type'] );
		$this->assertSame( 'page', $row['target_value'] );
		$this->assertNull( $row['capability_key'] );
	}

	public function testSingleContentTargetIsAccepted(): void {
		$result = RuleRepository::create( $this->payload( array( 'target_type' => 'post', 'target_value' => '42' ) ) );

		$this->assertArrayNotHasKey( 'error', $result );
		$this->assertSame( '42', $this->last_insert()['target_value'] );
	}

	public function testTaxonomyTargetWithTermIsAccepted(): void {
		$result = RuleRepository::create( $this->payload( array( 'target_type' => 'taxonomy', 'target_value' => 'category:5' ) ) );

		$this->assertArrayNotHasKey( 'error', $result );
	}

	public function testMediaTargetAcceptsEmptyOrId(): void {
		$this->assertArrayNotHasKey( 'error', RuleRepository::create( $this->payload( array( 'target_type' => 'media', 'target_value' => '' ) ) ) );
		$this->assertArrayNotHasKey( 'error', RuleRepository::create( $this->payload( array( 'target_type' => 'media', 'target_value' => '88' ) ) ) );
	}

	public function testNonNumericSingleContentTargetIsRejected(): void {
		$result = RuleRepository::create( $this->payload( array( 'target_type' => 'post', 'target_value' => 'about-us' ) ) );

		$this->assertArrayHasKey( 'error', $result );
	}

	public function testMalformedTaxonomyTargetIsRejected(): void {
		$result = RuleRepository::create( $this->payload( array( 'target_type' => 'taxonomy', 'target_value' => 'category:abc' ) ) );

		$this->assertArrayHasKey( 'error', $result );
	}

	public function testUnknownTargetTypeIsRejected(): void {
		$result = RuleRepository::create( $this->payload( array( 'target_type' => 'user', 'target_value' => 'admin' ) ) );

		$this->assertArrayHasKey( 'error', $result );
	}

	public function testCapabilityRuleStillRequiresACapability(): void {
		$result = RuleRepository::create(
			$this->payload( array( 'target_type' => 'capability', 'target_value' => '' ) )
		);

		$this->assertArrayHasKey( 'error', $result );
	}

	public function testProtectedCapabilityIsStillRejected(): void {
		$result = RuleRepository::create(
			$this->payload( array( 'target_type' => 'capability', 'capability_key' => 'manage_options' ) )
		);

		$this->assertArrayHasKey( 'error', $result );
	}

	// -----------------------------------------------------------------
	// Actions
	// -----------------------------------------------------------------

	public function testMessageActionRequiresMessageText(): void {
		$missing = RuleRepository::create(
			$this->payload( array( 'target_type' => 'post_type', 'target_value' => 'page', 'rule_action' => 'message' ) )
		);
		$this->assertArrayHasKey( 'error', $missing );

		$accepted = RuleRepository::create(
			$this->payload(
				array(
					'target_type'   => 'post_type',
					'target_value'  => 'page',
					'rule_action'   => 'message',
					'action_config' => array( 'message' => 'Members only content.' ),
				)
			)
		);
		$this->assertArrayNotHasKey( 'error', $accepted );

		$row    = $this->last_insert();
		$config = json_decode( (string) $row['action_config'], true );
		$this->assertSame( 'Members only content.', $config['message'] );
	}

	public function testRedirectActionRequiresSafeUrl(): void {
		$missing = RuleRepository::create(
			$this->payload( array( 'target_type' => 'post_type', 'target_value' => 'page', 'rule_action' => 'redirect' ) )
		);
		$this->assertArrayHasKey( 'error', $missing );

		$unsafe = RuleRepository::create(
			$this->payload(
				array(
					'target_type'   => 'post_type',
					'target_value'  => 'page',
					'rule_action'   => 'redirect',
					'action_config' => array( 'redirect_url' => 'javascript:alert(1)' ),
				)
			)
		);
		$this->assertArrayHasKey( 'error', $unsafe );

		$accepted = RuleRepository::create(
			$this->payload(
				array(
					'target_type'   => 'post_type',
					'target_value'  => 'page',
					'rule_action'   => 'redirect',
					'action_config' => array( 'redirect_url' => 'https://example.test/members/' ),
				)
			)
		);
		$this->assertArrayNotHasKey( 'error', $accepted );
	}

	/**
	 * SRM-1115-022: protocol-relative URLs must not slip through the
	 * relative-path branch, while a single-slash local path is accepted.
	 */
	public function testRedirectActionRejectsProtocolRelativeUrlAndAcceptsLocalPath(): void {
		$protocol_relative = RuleRepository::create(
			$this->payload(
				array(
					'target_type'   => 'post_type',
					'target_value'  => 'page',
					'rule_action'   => 'redirect',
					'action_config' => array( 'redirect_url' => '//evil.example/path' ),
				)
			)
		);
		$this->assertArrayHasKey( 'error', $protocol_relative, 'Protocol-relative redirect URL must be rejected.' );

		$local = RuleRepository::create(
			$this->payload(
				array(
					'target_type'   => 'post_type',
					'target_value'  => 'page',
					'rule_action'   => 'redirect',
					'action_config' => array( 'redirect_url' => '/members-only/' ),
				)
			)
		);
		$this->assertArrayNotHasKey( 'error', $local, 'Single-slash local paths remain valid redirect targets.' );

		$https = RuleRepository::create(
			$this->payload(
				array(
					'target_type'   => 'post_type',
					'target_value'  => 'page',
					'rule_action'   => 'redirect',
					'action_config' => array( 'redirect_url' => 'https://example.test/members/' ),
				)
			)
		);
		$this->assertArrayNotHasKey( 'error', $https, 'Safe absolute https URLs remain valid.' );
	}

	public function testUnknownActionIsRejected(): void {
		$result = RuleRepository::create(
			$this->payload( array( 'target_type' => 'post_type', 'target_value' => 'page', 'rule_action' => 'obliterate' ) )
		);

		$this->assertArrayHasKey( 'error', $result );
	}

	// -----------------------------------------------------------------
	// Conditions
	// -----------------------------------------------------------------

	public function testRoleConditionRequiresARole(): void {
		$result = RuleRepository::create(
			$this->payload(
				array(
					'target_type'  => 'post_type',
					'target_value' => 'page',
					'conditions'   => array( array( 'type' => 'role', 'value' => array( 'roles' => array() ) ) ),
				)
			)
		);

		$this->assertArrayHasKey( 'error', $result );
	}

	public function testLoginStateConditionValidatesState(): void {
		$bad = RuleRepository::create(
			$this->payload(
				array(
					'target_type'  => 'post_type',
					'target_value' => 'page',
					'conditions'   => array( array( 'type' => 'login_state', 'value' => array( 'state' => 'maybe' ) ) ),
				)
			)
		);
		$this->assertArrayHasKey( 'error', $bad );

		$good = RuleRepository::create(
			$this->payload(
				array(
					'target_type'  => 'post_type',
					'target_value' => 'page',
					'conditions'   => array( array( 'type' => 'login_state', 'value' => array( 'state' => 'anonymous' ) ) ),
				)
			)
		);
		$this->assertArrayNotHasKey( 'error', $good );
	}

	public function testTaxonomyConditionRequiresTaxonomyName(): void {
		$result = RuleRepository::create(
			$this->payload(
				array(
					'target_type'  => 'post_type',
					'target_value' => 'page',
					'conditions'   => array( array( 'type' => 'taxonomy', 'value' => array( 'taxonomy' => '' ) ) ),
				)
			)
		);

		$this->assertArrayHasKey( 'error', $result );
	}

	public function testContentTypeConditionRequiresTypes(): void {
		$result = RuleRepository::create(
			$this->payload(
				array(
					'target_type'  => 'post_type',
					'target_value' => 'page',
					'conditions'   => array( array( 'type' => 'content_type', 'value' => array( 'post_types' => array() ) ) ),
				)
			)
		);

		$this->assertArrayHasKey( 'error', $result );
	}

	// -----------------------------------------------------------------
	// Backward compatibility
	// -----------------------------------------------------------------

	public function testLegacyCapabilityPayloadStillStoresCapabilityTarget(): void {
		$result = RuleRepository::create(
			array(
				'rule_name'      => 'Legacy rule',
				'capability_key' => 'edit_posts',
				'conditions'     => array( array( 'type' => 'time', 'value' => array( 'start_time' => '09:00', 'end_time' => '17:00' ) ) ),
				'match_logic'    => 'AND',
				'rule_action'    => 'deny',
				'is_active'      => true,
			)
		);

		$this->assertArrayNotHasKey( 'error', $result );
		$row = $this->last_insert();
		$this->assertSame( 'capability', $row['target_type'] );
		$this->assertSame( 'edit_posts', $row['capability_key'] );
		$this->assertNull( $row['action_config'] );
	}
}
