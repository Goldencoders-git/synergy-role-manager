<?php
/**
 * AUD-09 / AUD-19 — canonical composite identity and its migration.
 *
 * The legacy identity was md5( type . '|' . key . '|' . role ). That encoding
 * is AMBIGUOUS: distinct component tuples can produce identical bytes when a
 * component itself contains the delimiter, so two different logical
 * identities could share one hash — and therefore one unique-index slot.
 *
 * Contract asserted here:
 *  - the canonical encoding is injective over component tuples (no
 *    delimiter collisions), and NULL stays distinct from '';
 *  - the digest is a deterministic SHA-256 (64 lowercase hex), produced by
 *    ONE implementation that Database::item_hash() delegates to;
 *  - the migration widens item_hash to CHAR(64), re-hashes every stored row
 *    from its own stored values, keeps every row, keeps the UNIQUE index,
 *    and is idempotent;
 *  - rows that hold the SAME logical identity are a STOP condition: the
 *    migration refuses the pass and leaves every row untouched (no merge,
 *    no preferred winner, no deletion, no index, no version advance).
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Core\Database;
use SynergyRoleManager\Core\Identity;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Core/Identity.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/Database.php';

class IdentityHashContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['arm_test_attribution_db']   = array();
		$GLOBALS['arm_test_baseline_db']      = array();
		$GLOBALS['arm_test_options']          = array();
		$GLOBALS['arm_test_role_user_counts'] = array();
		$GLOBALS['wpdb']                      = new \ARMTests\ARMTestWPDB();
		Database::reset_request_state();
	}

	/** The legacy, ambiguous identity function — kept ONLY to prove the bug. */
	private static function legacy_hash( string $type, string $key, ?string $role ): string {
		return md5( $type . '|' . $key . '|' . ( null === $role ? '' : $role ) );
	}

	private static function attribution_table(): string {
		global $wpdb;
		return $wpdb->prefix . ARM_TABLE_PREFIX . 'source_attribution';
	}

	/** Seeds populated attribution rows and models a pre-migration table. */
	private function seed_legacy_rows( array $rows ): void {
		$GLOBALS['arm_test_attribution_db'] = $rows;
		$GLOBALS['arm_test_table_columns']['source_attribution'] = Database::REQUIRED_COLUMNS['source_attribution'];
		$GLOBALS['arm_test_indexes']['source_attribution']       = array( 'item_hash_unique' => true );
	}

	// ----- 1. The legacy encoding really was ambiguous ----------------------

	public function test_legacy_encoding_was_ambiguous(): void {
		$this->assertSame(
			self::legacy_hash( 'capability', 'a|b', 'c' ),
			self::legacy_hash( 'capability', 'a', 'b|c' ),
			'Precondition: the legacy delimiter encoding collides for keys containing the delimiter.'
		);
	}

	// ----- 2. The canonical encoding is injective ---------------------------

	public function test_canonical_encoding_never_collides_across_components(): void {
		$this->assertNotSame(
			Identity::item_hash( 'capability', 'a|b', 'c' ),
			Identity::item_hash( 'capability', 'a', 'b|c' ),
			'Distinct component tuples must never share an identity hash.'
		);

		// Every delimiter-ish byte is data, never structure.
		$tricky = array( 'a|b', 'a', 'b|c', 'a:b', 'a;b', "a\nb", '', 'ab', 'a|', '|b' );
		$hashes = array();
		foreach ( $tricky as $first ) {
			foreach ( $tricky as $second ) {
				$hashes[] = Identity::item_hash( 'capability', $first, $second );
			}
		}
		$this->assertSame( count( $hashes ), count( array_unique( $hashes ) ), 'No two tuples may collide.' );
	}

	public function test_null_and_empty_role_stay_distinct_identities(): void {
		$this->assertNotSame(
			Identity::item_hash( 'capability', 'read', null ),
			Identity::item_hash( 'capability', 'read', '' ),
			'A role-less identity is not the same identity as an empty-role one.'
		);
	}

	public function test_hash_is_sha256_hex_and_deterministic(): void {
		$hash = Identity::item_hash( 'role', 'editor', null );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $hash );
		$this->assertSame( $hash, Identity::item_hash( 'role', 'editor', null ), 'Deterministic.' );
		$this->assertSame( hash( 'sha256', Identity::encode( array( 'role', 'editor', null ) ) ), $hash );
		$this->assertTrue( Identity::is_canonical_hash( $hash ) );
		$this->assertFalse( Identity::is_canonical_hash( md5( 'role|editor|' ) ), 'A legacy 32-char digest is not canonical.' );
		$this->assertFalse( Identity::is_canonical_hash( '' ) );
		$this->assertFalse( Identity::is_canonical_hash( null ) );
	}

	public function test_database_hash_delegates_to_the_single_identity_implementation(): void {
		$this->assertSame(
			Identity::item_hash( 'capability', 'edit_posts', 'editor' ),
			Database::item_hash( 'capability', 'edit_posts', 'editor' ),
			'There is exactly ONE identity implementation in the plugin.'
		);
		$this->assertSame( 64, strlen( Database::item_hash( 'role', 'editor', null ) ) );
	}

	// ----- 3. Migration of a populated legacy table -------------------------

	public function test_migration_rehashes_every_row_and_preserves_all_rows(): void {
		$this->seed_legacy_rows(
			array(
				array(
					'id'                      => 1,
					'item_type'               => 'role',
					'item_key'                => 'editor',
					'role_key'                => null,
					'item_hash'               => self::legacy_hash( 'role', 'editor', null ),
					'source_type'             => 'core',
					'confidence'              => 'medium',
					'resolved_by_layer'       => 'layer3_baseline',
					'is_manually_overridden'  => 0,
				),
				array(
					'id'                      => 2,
					'item_type'               => 'capability',
					'item_key'                => 'edit_posts',
					'role_key'                => 'editor',
					'item_hash'               => self::legacy_hash( 'capability', 'edit_posts', 'editor' ),
					'source_type'             => 'plugin',
					'confidence'              => 'high',
					'resolved_by_layer'       => 'layer2_backtrace',
					'is_manually_overridden'  => 1,
				),
			)
		);

		$this->assertTrue( Database::create_tables(), 'The migration must leave verified storage.' );

		$rows = array();
		foreach ( (array) $GLOBALS['arm_test_attribution_db'] as $row ) {
			$rows[ (int) $row['id'] ] = $row;
		}

		$this->assertCount( 2, $rows, 'No row may be dropped by the re-hash.' );
		foreach ( $rows as $row ) {
			$this->assertSame(
				Database::item_hash(
					(string) $row['item_type'],
					(string) $row['item_key'],
					( '' !== $row['role_key'] && null !== $row['role_key'] ) ? (string) $row['role_key'] : null
				),
				$row['item_hash'],
				'Every row is re-hashed from its own stored values.'
			);
			$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $row['item_hash'] );
		}

		// Non-identity evidence is untouched.
		$this->assertSame( 'plugin', $rows[2]['source_type'] );
		$this->assertSame( 'layer2_backtrace', $rows[2]['resolved_by_layer'] );
		$this->assertSame( 1, (int) $rows[2]['is_manually_overridden'] );

		$this->assertArrayHasKey(
			'item_hash_unique',
			(array) ( $GLOBALS['arm_test_indexes']['source_attribution'] ?? array() ),
			'The UNIQUE index is present after the migration.'
		);
	}

	public function test_migration_is_idempotent(): void {
		$this->seed_legacy_rows(
			array(
				array(
					'id'                     => 5,
					'item_type'              => 'role',
					'item_key'               => 'editor',
					'role_key'               => null,
					'item_hash'              => '',
					'source_type'            => 'core',
					'confidence'             => 'medium',
					'resolved_by_layer'      => 'layer3_baseline',
					'is_manually_overridden' => 0,
				),
			)
		);

		$this->assertTrue( Database::create_tables() );
		$after_first = $GLOBALS['arm_test_attribution_db'];
		$updates     = count( (array) $GLOBALS['arm_test_updates'] );

		Database::reset_request_state();
		$this->assertTrue( Database::create_tables() );

		$this->assertSame( $after_first, $GLOBALS['arm_test_attribution_db'], 'A second pass changes no row.' );
		$this->assertSame( $updates, count( (array) $GLOBALS['arm_test_updates'] ), 'A second pass issues no hash write.' );
	}

	public function test_duplicate_rows_for_one_identity_stop_the_migration_untouched(): void {
		// F-02A: two rows for the SAME logical identity are a STOP condition.
		// The migration must not collapse, merge or prefer one of them — it
		// refuses the whole pass, leaves every row and value exactly as found,
		// creates no index and (therefore) never advances the schema version.
		$seeded = array(
			array(
				'id'                     => 10,
				'item_type'              => 'role',
				'item_key'               => 'editor',
				'role_key'               => null,
				'item_hash'              => self::legacy_hash( 'role', 'editor', null ),
				'source_type'            => 'unknown',
				'confidence'             => 'low',
				'resolved_by_layer'      => 'layer3_baseline',
				'is_manually_overridden' => 0,
			),
			array(
				'id'                     => 11,
				'item_type'              => 'role',
				'item_key'               => 'editor',
				'role_key'               => null,
				'item_hash'              => self::legacy_hash( 'role', 'editor', null ),
				'source_type'            => 'plugin',
				'confidence'             => 'high',
				'resolved_by_layer'      => 'manual_override',
				'is_manually_overridden' => 1,
			),
		);
		$this->seed_legacy_rows( $seeded );

		// Model the pre-unique-index table so the duplicate state is reachable.
		$GLOBALS['arm_test_indexes']['source_attribution'] = array();
		$before = $GLOBALS['arm_test_attribution_db'];

		$this->assertFalse( Database::create_tables(), 'A duplicate identity must fail the pass, never be "resolved".' );

		$this->assertSame( $before, $GLOBALS['arm_test_attribution_db'], 'No row is deleted, merged, collapsed or re-pointed.' );
		$this->assertCount( 2, $GLOBALS['arm_test_attribution_db'], 'Both duplicate rows survive unchanged.' );
		$this->assertArrayNotHasKey(
			'item_hash_unique',
			(array) ( $GLOBALS['arm_test_indexes']['source_attribution'] ?? array() ),
			'No UNIQUE index is created over data that violates it.'
		);
		$this->assertSame( 0, count( (array) ( $GLOBALS['arm_test_updates'] ?? array() ) ), 'Not a single stored value is written.' );
		$this->assertNotSame( Database::DB_VERSION, get_option( Database::DB_VERSION_OPTION ), 'The stored schema version never advances on a stopped migration.' );

		// The stop is diagnosable after the fact.
		$error = (array) get_option( Database::SCHEMA_ERROR_OPTION );
		$this->assertStringContainsString( 'duplicate_identities_source_attribution', (string) ( $error['context'] ?? '' ) );
	}

	public function test_byte_identical_duplicate_rows_also_stop_the_migration(): void {
		// F-02A item 6: a duplicate is a duplicate even when the two rows are
		// byte-identical in EVERY column — a status/override difference is not
		// what makes it a duplicate, so removing that difference must not make
		// the pass succeed.
		$row = array(
			'id'                     => 20,
			'item_type'              => 'capability',
			'item_key'               => 'edit_posts',
			'role_key'               => 'editor',
			'item_hash'              => self::legacy_hash( 'capability', 'edit_posts', 'editor' ),
			'source_type'            => 'core',
			'confidence'             => 'medium',
			'resolved_by_layer'      => 'layer3_baseline',
			'is_manually_overridden' => 0,
		);
		$twin        = $row;
		$twin['id']  = 21;
		$this->seed_legacy_rows( array( $row, $twin ) );
		$GLOBALS['arm_test_indexes']['source_attribution'] = array();
		$before = $GLOBALS['arm_test_attribution_db'];

		$this->assertFalse( Database::create_tables(), 'Byte-identical duplicates stop the pass too.' );
		$this->assertSame( $before, $GLOBALS['arm_test_attribution_db'], 'Neither copy is touched.' );
		$this->assertSame( 0, count( (array) ( $GLOBALS['arm_test_updates'] ?? array() ) ), 'No derived value is written.' );
	}

	public function test_duplicate_in_one_table_causes_no_partial_mutation_in_the_other(): void {
		// F-02A: the SCAN covers both identity tables before the first
		// mutation. A duplicate discovered in core_baseline must not leave
		// source_attribution already re-hashed.
		$this->seed_legacy_rows(
			array(
				array(
					'id'                     => 30,
					'item_type'              => 'role',
					'item_key'               => 'editor',
					'role_key'               => null,
					'item_hash'              => self::legacy_hash( 'role', 'editor', null ),
					'source_type'            => 'core',
					'confidence'             => 'medium',
					'resolved_by_layer'      => 'layer3_baseline',
					'is_manually_overridden' => 0,
				),
			)
		);

		$baseline_row = array(
			'id'           => 40,
			'item_type'    => 'role',
			'item_key'     => 'shop_manager',
			'role_key'     => null,
			'item_hash'    => self::legacy_hash( 'role', 'shop_manager', null ),
			'is_core'      => 1,
			'captured_at'  => '2026-01-01 00:00:00',
		);
		$baseline_twin          = $baseline_row;
		$baseline_twin['id']    = 41;
		$GLOBALS['arm_test_baseline_db'] = array( $baseline_row, $baseline_twin );
		$GLOBALS['arm_test_indexes']['source_attribution'] = array();

		$before_attribution = $GLOBALS['arm_test_attribution_db'];
		$before_baseline    = $GLOBALS['arm_test_baseline_db'];

		$this->assertFalse( Database::create_tables(), 'A duplicate in either identity table stops the pass.' );

		$this->assertSame( $before_attribution, $GLOBALS['arm_test_attribution_db'], 'The already-scanned table was not partially mutated.' );
		$this->assertSame( $before_baseline, $GLOBALS['arm_test_baseline_db'], 'The duplicate rows are untouched.' );
		$this->assertSame( 0, count( (array) ( $GLOBALS['arm_test_updates'] ?? array() ) ), 'Not one hash was written anywhere.' );
		$this->assertArrayNotHasKey( 'item_hash_unique', (array) ( $GLOBALS['arm_test_indexes']['source_attribution'] ?? array() ) );

		$error = (array) get_option( Database::SCHEMA_ERROR_OPTION );
		$this->assertStringContainsString( 'duplicate_identities_core_baseline', (string) ( $error['context'] ?? '' ) );
	}

	public function test_stored_null_and_empty_role_components_are_not_duplicates(): void {
		// F-02A items 3/4: identity is the exact stored bytes, so a role row
		// stored with role_key = NULL and one stored with role_key = '' are
		// two different identities — not a duplicate pair.
		$this->seed_legacy_rows(
			array(
				array(
					'id'                     => 50,
					'item_type'              => 'capability',
					'item_key'               => 'read',
					'role_key'               => null,
					'item_hash'              => self::legacy_hash( 'capability', 'read', null ),
					'source_type'            => 'core',
					'confidence'             => 'medium',
					'resolved_by_layer'      => 'layer3_baseline',
					'is_manually_overridden' => 0,
				),
				array(
					'id'                     => 51,
					'item_type'              => 'capability',
					'item_key'               => 'read',
					'role_key'               => '',
					'item_hash'              => self::legacy_hash( 'capability', 'read', '' ),
					'source_type'            => 'plugin',
					'confidence'             => 'high',
					'resolved_by_layer'      => 'layer2_backtrace',
					'is_manually_overridden' => 0,
				),
			)
		);

		$this->assertTrue( Database::create_tables(), 'NULL and the empty string are distinct identities, not duplicates.' );

		$rows = array();
		foreach ( (array) $GLOBALS['arm_test_attribution_db'] as $row ) {
			$rows[ (int) $row['id'] ] = $row;
		}
		$this->assertCount( 2, $rows, 'Both rows survive.' );
		$this->assertSame(
			Database::item_hash( 'capability', 'read', null ),
			$rows[50]['item_hash'],
			'The NULL-role row hashes the NULL identity.'
		);
		$this->assertSame(
			Database::item_hash( 'capability', 'read', '' ),
			$rows[51]['item_hash'],
			'The empty-role row keeps its own, different identity hash.'
		);
		$this->assertNotSame( $rows[50]['item_hash'], $rows[51]['item_hash'] );
		$this->assertSame( '', $rows[51]['role_key'], 'The stored empty string is preserved verbatim.' );
	}
}
