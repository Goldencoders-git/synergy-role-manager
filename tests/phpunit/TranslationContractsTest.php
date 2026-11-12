<?php
/**
 * Translation-contract tests (Batch 1 of the messaging-audit remediation).
 *
 * These tests lock in the i18n invariants introduced in 1.1.8:
 *  - Persian and English locale files parse and stay key-identical;
 *  - every interpolated message uses i18next `{{var}}` syntax — a single
 *    `{var}` token would render literally in the UI (the {applied}/{refused}
 *    defect class shipped in 1.1.7);
 *  - the keys added in 1.1.8 exist in BOTH locales;
 *  - the UI consumers actually use those keys (static source-contract
 *    assertions on the JS/PHP files the audit traced);
 *  - authoritative version declarations stay in sync (1.1.8).
 *
 * All assertions are pure file reads — no database, no network, no runtime.
 *
 * @package AdvancedRoleManager\Tests
 */

namespace ARMTests;

use PHPUnit\Framework\TestCase;

class TranslationContractsTest extends TestCase {

	private static function read( string $relative ): string {
		return (string) file_get_contents( dirname( __DIR__, 2 ) . '/' . $relative );
	}

	private static function load_locale_flat( string $locale ): array {
		$data = json_decode( self::read( 'assets/src/i18n/locales/' . $locale . '/translation.json' ), true );
		if ( ! is_array( $data ) ) {
			self::fail( "$locale/translation.json must be valid JSON" );
		}
		$flat = array();
		$walk = function ( array $arr, string $prefix ) use ( &$flat, &$walk ): void {
			foreach ( $arr as $k => $v ) {
				$key = $prefix === '' ? $k : $prefix . '.' . $k;
				if ( is_array( $v ) ) {
					$walk( $v, $key );
					continue;
				}
				$flat[ $key ] = $v;
			}
		};
		$walk( $data, '' );
		return $flat;
	}

	public function testFaAndEnParseAndStayKeyParity(): void {
		$fa = self::load_locale_flat( 'fa' );
		$en = self::load_locale_flat( 'en' );

		$this->assertGreaterThan( 100, count( $fa ) );
		$this->assertSame(
			array_keys( $fa ),
			array_keys( $en ),
			'fa and en translation files must have identical key sets (same order for a stable diff)'
		);
	}

	public function testNoSingleBraceInterpolationTokensInAnyLocaleValue(): void {
		// A `{var}` token (as opposed to `{{var}}`) renders literally in the UI.
		foreach ( array( 'fa', 'en' ) as $locale ) {
			foreach ( self::load_locale_flat( $locale ) as $key => $value ) {
				if ( ! is_string( $value ) ) {
					continue;
				}
				$violation = array();
				if ( preg_match_all( '/(^|[^{])\{[a-zA-Z_]+\}(?!\})/', $value, $m ) ) {
					$violation = $m[0];
				}
				$this->assertSame( array(), $violation, "$locale has a single-brace token in \"$key\"" );
			}
		}
	}

	public function testMatrixBulkMessagesUseDoubleBraceInterpolation(): void {
		$fa = self::load_locale_flat( 'fa' );
		$en = self::load_locale_flat( 'en' );

		$this->assertStringContainsString( '{{applied}}', $fa['matrix.partialSave'] );
		$this->assertStringContainsString( '{{refused}}', $fa['matrix.partialSave'] );
		$this->assertStringContainsString( '{{skipped}}', $fa['matrix.nothingApplied'] );
		$this->assertStringContainsString( '{{applied}}', $en['matrix.partialSave'] );
		$this->assertStringContainsString( '{{refused}}', $en['matrix.partialSave'] );
		$this->assertStringContainsString( '{{skipped}}', $en['matrix.nothingApplied'] );
	}

	public function testKeysAddedIn1_1_8ExistInBothLocales(): void {
		$fa = self::load_locale_flat( 'fa' );
		$en = self::load_locale_flat( 'en' );

		$keys = array(
			'rules.conditionErrors.metaKeyRequired',
			'audit.actions.update_role_caps',
			'audit.actions.delete_rule',
			'audit.actions.reconcile_item_removed',
			'attribution.manualOverride',
		);
		foreach ( $keys as $key ) {
			$this->assertArrayHasKey( $key, $fa, "fa missing $key" );
			$this->assertArrayHasKey( $key, $en, "en missing $key" );
			$this->assertNotEmpty( $fa[ $key ], "fa value for $key must be non-empty" );
			$this->assertNotEmpty( $en[ $key ], "en value for $key must be non-empty" );
		}
	}

	public function testMatrixPageSuppliesTheInterpolatedVariables(): void {
		$src = self::read( 'assets/src/pages/MatrixPage.js' );

		$this->assertStringContainsString(
			"t('matrix.partialSave', { applied, refused",
			$src,
			'MatrixPage must pass {applied, refused} to matrix.partialSave'
		);
		$this->assertStringContainsString(
			"t('matrix.nothingApplied', { skipped",
			$src,
			'MatrixPage must pass {skipped} to matrix.nothingApplied'
		);
	}

	public function testAttributionPageMapsManualOverrideLayer(): void {
		$src = self::read( 'assets/src/pages/AttributionPage.js' );

		$this->assertStringContainsString(
			"manual_override: 'manualOverride'",
			$src,
			'AttributionPage resolved-by map must translate manual_override instead of leaking the raw token'
		);
	}

	public function testConditionValidatorEmitsTheTranslatedMetaKeyError(): void {
		$src = self::read( 'assets/src/utils/conditionValidation.js' );

		$this->assertStringContainsString(
			'metaKeyRequired',
			$src,
			'conditionValidation must return the metaKeyRequired defect key that the locales now define'
		);
	}

	public function testAuditPageResolvesActionTypesThroughTheAuditActionsMap(): void {
		$src = self::read( 'assets/src/pages/AuditPage.js' );

		$this->assertStringContainsString(
			'`audit.actions.${entry.action_type}`',
			$src,
			'AuditPage must resolve action labels through the audit.actions map'
		);
	}

	public function testAdminMenuUsesTranslatableLabelsWithoutHardcodedEnglish(): void {
		$src = self::read( 'includes/Admin/AdminMenu.php' );

		$this->assertStringNotContainsString(
			'Roles Management',
			$src,
			'the hardcoded English menu label from 1.1.7 must not return'
		);
		$this->assertSame(
			2,
			substr_count( $src, "__( '" ),
			'both add_menu_page labels must go through __() with the plugin text domain'
		);
		$this->assertSame(
			2,
			substr_count( $src, ", 'advanced-role-manager' )," ),
			'both __() calls must use the plugin text domain'
		);
	}

	public function testAuthoritativeVersionDeclarationsMatch(): void {
		$plugin = self::read( 'advanced-role-manager.php' );
		$readme = self::read( 'readme.txt' );

		$this->assertStringContainsString( "define( 'ARM_VERSION', '1.1.13' )", $plugin );
		$this->assertMatchesRegularExpression( '/^\s*\*\s*Version:\s+1\.1\.13$/m', $plugin );
		$this->assertMatchesRegularExpression( '/^Stable tag:\s+1\.1\.13$/m', $readme );
	}

	/**
	 * WP-6H: manual-only origin display and the legacy-Core display labels.
	 * The "Not registered" fallback label is EXACT (owner-specified copy) in
	 * both locales, and the four baseline display states exist everywhere
	 * the BaselineCoreChip component resolves its label from.
	 */
	public function testKeysAndExactLabelsAddedIn1_1_13ExistInBothLocales(): void {
		$fa = self::load_locale_flat( 'fa' );
		$en = self::load_locale_flat( 'en' );

		$keys = array(
			'attribution.originNotRegistered',
			'attribution.baselineCoreCanonical',
			'attribution.baselineCoreLegacyFlag',
			'attribution.baselineCoreFlagUnset',
			'attribution.baselineNonCore',
		);
		foreach ( $keys as $key ) {
			$this->assertArrayHasKey( $key, $fa, "fa missing $key" );
			$this->assertArrayHasKey( $key, $en, "en missing $key" );
			$this->assertNotEmpty( $fa[ $key ], "fa value for $key must be non-empty" );
			$this->assertNotEmpty( $en[ $key ], "en value for $key must be non-empty" );
		}

		$this->assertSame( 'Not registered', $en['attribution.originNotRegistered'] );
		$this->assertSame( 'ثبت نشده', $fa['attribution.originNotRegistered'] );
	}

	/**
	 * WP-6H: the UI must render the "Not registered" label from the shared
	 * component whenever no manual origin was registered, and the Attribution
	 * table must feed that decision from the server-derived origin_is_manual
	 * field (never from the raw source_type).
	 */
	public function testOriginDisplayIsManualOnlyInSharedComponents(): void {
		$chip   = self::read( 'assets/src/components/common/SourceChip.js' );
		$attrib = self::read( 'assets/src/pages/AttributionPage.js' );
		$matrix = self::read( 'assets/src/pages/MatrixPage.js' );

		$this->assertStringContainsString(
			"if (!isManuallyRegistered) {",
			$chip,
			'SourceChip must switch on the manual-registration flag'
		);
		$this->assertStringContainsString(
			"t('attribution.originNotRegistered')",
			$chip,
			'SourceChip must render the localized Not registered label for non-manual rows'
		);
		$this->assertStringContainsString(
			'isManuallyRegistered={Number(row.origin_is_manual) === 1}',
			$attrib,
			'AttributionPage must derive display from the server-derived origin_is_manual field'
		);
		$this->assertStringContainsString(
			'isManuallyRegistered={Number(attr.origin_is_manual) === 1}',
			$matrix,
			'MatrixPage must derive display from the same server-derived field'
		);
		$this->assertStringContainsString(
			"'attribution.baselineCoreLegacyFlag'",
			$attrib,
			'BaselineCoreChip must label non-canonical legacy is_core=1 rows instead of presenting them as Core'
		);
		$this->assertStringContainsString(
			'function BaselineCoreChip',
			$attrib,
			'The legacy-aware baseline display component must exist in AttributionPage'
		);
		$this->assertStringContainsString(
			'<BaselineCoreChip entry={entry} />',
			$attrib,
			'The baseline table must render the derived display chip instead of the raw flag'
		);
	}
}
