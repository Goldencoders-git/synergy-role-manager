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
 * @package SynergyRoleManager\Tests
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
		$src = self::read( 'src/Admin/AdminMenu.php' );

		$this->assertStringNotContainsString(
			'Roles Management',
			$src,
			'the hardcoded English menu label from 1.1.7 must not return'
		);
		// 1.1.15 added license-status notices to this file, so "both menu
		// labels" is asserted against the add_menu_page() call itself rather
		// than against a whole-file count that no longer describes it.
		$start = strpos( $src, 'add_menu_page(' );
		$this->assertNotFalse( $start, 'AdminMenu must still call add_menu_page()' );
		$end   = strpos( $src, ');', (int) $start );
		$this->assertNotFalse( $end, 'add_menu_page() must stay a single terminated call' );
		$menu_block = substr( $src, (int) $start, (int) $end - (int) $start );

		$this->assertSame(
			2,
			substr_count( $menu_block, "__( '" ),
			'both add_menu_page labels must go through __() with the plugin text domain'
		);
		$this->assertSame(
			2,
			substr_count( $menu_block, ", 'synergy-role-manager' )," ),
			'both __() calls must use the plugin text domain'
		);

		// Every translatable string in this file must carry the domain.
		$this->assertSame(
			substr_count( $src, "__( '" ),
			substr_count( $src, ", 'synergy-role-manager' )" ),
			'every __() call in AdminMenu must use the plugin text domain'
		);
	}

	public function testAuthoritativeVersionDeclarationsMatch(): void {
		$plugin = self::read( 'synergy-role-manager.php' );
		$readme = self::read( 'readme.txt' );

		$this->assertStringContainsString( "define( 'ARM_VERSION', '1.1.15' )", $plugin );
		$this->assertMatchesRegularExpression( '/^\s*\*\s*Version:\s+1\.1\.15$/m', $plugin );
		$this->assertMatchesRegularExpression( '/^Stable tag:\s+1\.1\.15$/m', $readme );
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

	/**
	 * Group D (F-06, F-14, F-15, F-17): missing summary joiners, raw
	 * item-type labels and hidden legends, untranslated DataGrid chrome, and
	 * the generic required message for negative retention values.
	 */
	public function testGroupDLocalizationKeysAndConsumers(): void {
		$fa = self::load_locale_flat( 'fa' );
		$en = self::load_locale_flat( 'en' );

		$keys = array(
			'contentAccess.and',
			'contentAccess.or',
			'attribution.itemTypes.role',
			'attribution.itemTypes.capability',
			'settings.retentionMin',
		);
		foreach ( $keys as $key ) {
			$this->assertArrayHasKey( $key, $fa, "fa missing $key" );
			$this->assertArrayHasKey( $key, $en, "en missing $key" );
			$this->assertNotEmpty( $fa[ $key ], "fa value for $key must be non-empty" );
			$this->assertNotEmpty( $en[ $key ], "en value for $key must be non-empty" );
			$this->assertNotSame( $fa[ $key ], $en[ $key ], "$key must be localized per language" );
		}
		$this->assertNotSame( $fa['settings.retentionMin'], $fa['common.required'] );
		$this->assertNotSame( $en['settings.retentionMin'], $en['common.required'] );

		$matrix = self::read( 'assets/src/pages/MatrixPage.js' );
		$this->assertStringContainsString( 'useLanguage', $matrix );
		$this->assertStringContainsString( "@mui/x-data-grid/locales", $matrix );
		$this->assertStringContainsString( 'localeText=', $matrix );
		$this->assertStringContainsString( 'paginationDisplayedRows', $matrix );

		$attrib = self::read( 'assets/src/pages/AttributionPage.js' );
		$this->assertStringContainsString( 'attribution.itemTypes.role', $attrib );
		$this->assertStringContainsString( 'attribution.itemTypes.capability', $attrib );
		$this->assertStringContainsString( 'inputLabel: { shrink: true }', $attrib );
		$this->assertStringNotContainsString( '<MenuItem value="role">role</MenuItem>', $attrib );
		$this->assertStringNotContainsString( '<MenuItem value="capability">capability</MenuItem>', $attrib );
		$this->assertStringContainsString( 'addSourceTouched', $attrib );
		$this->assertStringContainsString( 'overrideSourceTouched', $attrib );

		$settings = self::read( 'assets/src/pages/SettingsPage.js' );
		$this->assertStringContainsString( "settings.retentionMin", $settings );
		$this->assertStringContainsString( 'noValidate', $settings );
		$this->assertStringContainsString( 'validationSchema.isValid(values)', $settings );
	}

	/**
	 * Group E: client-side attribution pagination is localized and the
	 * responsive wrappers are in place for the comparison table, simulator
	 * cards and dashboard labels.
	 */
	public function testGroupELocalizationKeysAndResponsiveConsumers(): void {
		$fa = self::load_locale_flat( 'fa' );
		$en = self::load_locale_flat( 'en' );

		$keys = array(
			'attribution.paginationRowsPerPage',
			'attribution.paginationRange',
			'attribution.paginationFirst',
			'attribution.paginationPrevious',
			'attribution.paginationNext',
			'attribution.paginationLast',
		);
		foreach ( $keys as $key ) {
			$this->assertArrayHasKey( $key, $fa, "fa missing $key" );
			$this->assertArrayHasKey( $key, $en, "en missing $key" );
			$this->assertNotEmpty( $fa[ $key ], "fa value for $key must be non-empty" );
			$this->assertNotEmpty( $en[ $key ], "en value for $key must be non-empty" );
			$this->assertNotSame( $fa[ $key ], $en[ $key ], "$key must be localized per language" );
		}
		foreach ( array( '{{from}}', '{{to}}', '{{total}}' ) as $token ) {
			$this->assertStringContainsString( $token, $fa['attribution.paginationRange'] );
			$this->assertStringContainsString( $token, $en['attribution.paginationRange'] );
		}

		$attrib = self::read( 'assets/src/pages/AttributionPage.js' );
		$this->assertStringContainsString( 'TablePagination', $attrib );
		$this->assertStringContainsString( 'paginationRowsPerPage', $attrib );
		$this->assertStringContainsString( 'paginationRange', $attrib );
		$this->assertStringContainsString( 'getItemAriaLabel', $attrib );
		$this->assertStringContainsString( 'variant="scrollable"', $attrib );
		$this->assertStringContainsString( 'allowScrollButtonsMobile', $attrib );
		$this->assertStringContainsString( 'attribution-resolved-pagination', $attrib );
		$this->assertStringContainsString( 'attribution-baseline-pagination', $attrib );

		$inspector = self::read( 'assets/src/pages/InspectorPage.js' );
		$this->assertStringContainsString( 'ResponsiveTable', $inspector );
		$this->assertStringContainsString( 'inspector-comparison-scroll', $inspector );

		$simulator = self::read( 'assets/src/pages/SimulatorPage.js' );
		$this->assertStringContainsString( 'minWidth: 0', $simulator );
		$this->assertStringContainsString( "boxSizing: 'border-box'", $simulator );
		$this->assertStringContainsString( "overflowWrap: 'anywhere'", $simulator );

		$dashboard = self::read( 'assets/src/pages/DashboardPage.js' );
		$this->assertStringContainsString( 'title={role.display_name}', $dashboard );
		$this->assertStringContainsString( 'distribution-label-', $dashboard );
	}

	/**
	 * Group F (F-05): the User Guide covers every implemented page, including
	 * Role Lifecycle, Access Inspector and Permission Simulator, in both
	 * locales and in navigation order.
	 */
	public function testGroupFGuideCoversAllImplementedPagesInBothLocales(): void {
		$fa  = json_decode( self::read( 'assets/src/i18n/locales/fa/translation.json' ), true );
		$en  = json_decode( self::read( 'assets/src/i18n/locales/en/translation.json' ), true );
		$src = self::read( 'assets/src/pages/UserGuidePage.js' );

		$this->assertIsArray( $fa );
		$this->assertIsArray( $en );
		$this->assertSame(
			array(
				'getting-started',
				'dashboard',
				'matrix',
				'roles',
				'lifecycle',
				'attribution',
				'audit',
				'inspector',
				'simulator',
				'rules',
				'settings',
			),
			array_keys( $fa['guide']['sections'] ),
			'fa guide sections must list every implemented page in navigation order'
		);
		$this->assertSame(
			array_keys( $fa['guide']['sections'] ),
			array_keys( $en['guide']['sections'] ),
			'en and fa guide sections must stay in the same order'
		);

		foreach ( array( 'lifecycle', 'inspector', 'simulator' ) as $section ) {
			foreach ( array( 'fa' => $fa, 'en' => $en ) as $locale => $data ) {
				$entry = $data['guide']['sections'][ $section ];
				foreach ( array( 'title', 'purpose', 'note' ) as $field ) {
					$this->assertNotEmpty( $entry[ $field ], "$locale $section.$field must be non-empty" );
				}
				$this->assertGreaterThanOrEqual( 4, count( $entry['controls'] ), "$locale $section needs controls" );
				$this->assertGreaterThanOrEqual( 3, count( $entry['steps'] ), "$locale $section needs steps" );
				$this->assertSame( array(), $entry['screenshots'], "$locale $section must not reference missing screenshot files" );
			}
			$this->assertNotSame(
				$fa['guide']['sections'][ $section ]['title'],
				$en['guide']['sections'][ $section ]['title'],
				"$section title must be localized"
			);
			$this->assertStringContainsString( "'$section'", $src, "GUIDE_SECTIONS must include $section" );
		}
		$this->assertStringContainsString( "'lifecycle',", $src );
		$this->assertStringContainsString( "'inspector',", $src );
		$this->assertStringContainsString( "'simulator',", $src );
	}

	/**
	 * N-01: the shared Audit pagination uses localized accessible names from
	 * the locale files rather than MUI's English defaults.
	 */
	public function testAuditPaginationAccessibleNamesUseLocalizedKeys(): void {
		$fa = self::load_locale_flat( 'fa' );
		$en = self::load_locale_flat( 'en' );

		$keys = array(
			'common.paginationFirst',
			'common.paginationPrevious',
			'common.paginationNext',
			'common.paginationLast',
			'common.paginationPage',
			'common.paginationPageCurrent',
			'common.paginationNavigation',
		);
		foreach ( $keys as $key ) {
			$this->assertArrayHasKey( $key, $fa, "fa missing $key" );
			$this->assertArrayHasKey( $key, $en, "en missing $key" );
			$this->assertNotEmpty( $fa[ $key ], "fa value for $key must be non-empty" );
			$this->assertNotEmpty( $en[ $key ], "en value for $key must be non-empty" );
			$this->assertNotSame( $fa[ $key ], $en[ $key ], "$key must be localized per language" );
		}
		foreach ( array( 'common.paginationPage', 'common.paginationPageCurrent' ) as $key ) {
			$this->assertStringContainsString( '{{page}}', $fa[ $key ] );
			$this->assertStringContainsString( '{{page}}', $en[ $key ] );
		}

		$audit = self::read( 'assets/src/pages/AuditPage.js' );
		$this->assertStringContainsString( 'getItemAriaLabel', $audit );
		$this->assertStringContainsString( 'common.paginationPrevious', $audit );
		$this->assertStringContainsString( 'common.paginationNext', $audit );
		$this->assertStringContainsString( 'common.paginationPage', $audit );
		$this->assertStringContainsString( 'common.paginationNavigation', $audit );
		$this->assertStringNotContainsString( 'Go to page', $audit );
		$this->assertStringNotContainsString( 'رفتن به صفحه', $audit );
	}
}
