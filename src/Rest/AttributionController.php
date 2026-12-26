<?php
/**
 * REST endpoints for the Source Attribution feature: shows the resolved
 * origin (core / plugin / theme / manual / unknown) of every role and
 * capability, plus the manual baseline-override panel.
 *
 * GET  /attribution                 - full resolved attribution table
 * POST /attribution/reconcile       - force re-run of the reconciliation pass
 * GET  /attribution/baseline        - raw baseline table (for the override panel)
 * POST /attribution/baseline/{id}/override - manually override one baseline entry
 * POST /attribution/baseline        - manually add a new baseline entry
 *
 * @package SynergyRoleManager\Rest
 */

namespace SynergyRoleManager\Rest;

use SynergyRoleManager\Core\Database;
use SynergyRoleManager\Core\InputValidator;
use SynergyRoleManager\Licensing\LicenseManager;
use SynergyRoleManager\Rules\RuleRepository;
use SynergyRoleManager\Tracking\AttributionResolver;
use SynergyRoleManager\Tracking\CoreBaselineReference;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class AttributionController {

	public static function register_routes( string $namespace ): void {
		register_rest_route(
			$namespace,
			'/attribution',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'list_attribution' ),
				'permission_callback' => array( RestServer::class, 'check_permission' ),
			)
		);

		register_rest_route(
			$namespace,
			'/attribution/reconcile',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'reconcile' ),
				'permission_callback' => array( RestServer::class, 'check_permission' ),
			)
		);

		register_rest_route(
			$namespace,
			'/attribution/baseline',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( __CLASS__, 'list_baseline' ),
					'permission_callback' => array( RestServer::class, 'check_permission' ),
				),
				array(
					'methods'             => 'POST',
					'callback'            => array( __CLASS__, 'add_baseline_entry' ),
					'permission_callback' => array( RestServer::class, 'check_permission' ),
				),
			)
		);

		register_rest_route(
			$namespace,
			'/attribution/baseline/(?P<id>\d+)/override',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'override_baseline_entry' ),
				'permission_callback' => array( RestServer::class, 'check_permission' ),
				'args'                => array(
					'is_core' => array( 'required' => true, 'type' => 'boolean' ),
					'source'  => array( 'required' => true, 'type' => 'string' ),
				),
			)
		);
	}

	public static function list_attribution( WP_REST_Request $request ) {
		if ( ! LicenseManager::is_active() ) {
			return new WP_Error(
				'arm_license_required',
				__( 'This feature requires an active RTL license.', 'synergy-role-manager' ),
				array( 'status' => 403 )
			);
		}

		// AUD-18: a GET is READ-ONLY. This handler used to call
		// Database::ensure_schema(), AttributionResolver::maybe_populate_empty_table()
		// and AttributionResolver::ensure_coverage() — three writers behind a
		// read endpoint (schema repair, seeding, coverage fill). A retried or
		// prefetched GET could mutate persistent state and race other
		// requests, and a read-only capability holder could trigger writes.
		// The population/repair work now belongs to the explicit
		// POST /attribution/reconcile action and to activation/cron, which
		// remain the only writers. This handler performs no writes at all:
		// storage that is genuinely unavailable is reported below.
		$rows = AttributionResolver::get_all_attributions();

		// null means storage is unavailable (missing table / failed query):
		// a diagnosable 503, deliberately NOT an empty 200 — the SPA renders
		// its error state with a retry action instead of a fake empty list.
		if ( null === $rows ) {
			return new WP_Error(
				'arm_storage_unavailable',
				 __( 'جدول‌های پایگاه داده پلاگین در دسترس نیستند و بازیابی خودکار ناموفق بود. جزئیات در گزینهٔ arm_schema_error و لاگ خطای سرور ثبت شده است؛ دوباره تلاش کنید.', 'synergy-role-manager' ),
				array( 'status' => 503 )
			);
		}

		return new WP_REST_Response( $rows, 200 );
	}

	public static function reconcile( WP_REST_Request $request ) {
		if ( ! LicenseManager::is_active() ) {
			return new WP_Error(
				'arm_license_required',
				__( 'This feature requires an active RTL license.', 'synergy-role-manager' ),
				array( 'status' => 403 )
			);
		}

		// Never announce "reconciled" for storage that is not there.
		if ( ! Database::ensure_schema() ) {
			return new WP_Error(
				'arm_storage_unavailable',
				__( 'بازسازی منشأ ممکن نیست: جدول‌های پایگاه داده پلاگین در دسترس نیستند. جزئیات در گزینهٔ arm_schema_error و لاگ خطای سرور ثبت شده است؛ دوباره تلاش کنید.', 'synergy-role-manager' ),
				array( 'status' => 503 )
			);
		}

		// v1.1.5: before reconciling, allow the conservative baseline
		// self-heal to run (fires ONLY for the stale-flag + completely-empty
		// baseline state, never for a healthy or partially populated one), so
		// the reconciliation below evaluates against real baseline evidence.
		CoreBaselineReference::maybe_recover_baseline();

		// AUD-18: the population/coverage work that used to ride on the GET
		// now happens HERE — on the explicit, capability-gated write action.
		AttributionResolver::maybe_populate_empty_table();
		AttributionResolver::ensure_coverage();
		AttributionResolver::reconcile_all();
		return new WP_REST_Response( array( 'reconciled' => true ), 200 );
	}

	public static function list_baseline( WP_REST_Request $request ) {
		if ( ! LicenseManager::is_active() ) {
			return new WP_Error(
				'arm_license_required',
				__( 'This feature requires an active RTL license.', 'synergy-role-manager' ),
				array( 'status' => 403 )
			);
		}

		// AUD-18: no ensure_schema() here — a GET must not repair storage.
		// An unavailable table is reported truthfully (null → 503) instead.
		$rows = CoreBaselineReference::get_all_baseline_entries();

		if ( null === $rows ) {
			return new WP_Error(
				'arm_storage_unavailable',
				__( 'جدول مرجع پایه در دسترس نیست و بازیابی خودکار ناموفق بود. جزئیات در گزینهٔ arm_schema_error و لاگ خطای سرور ثبت شده است؛ دوباره تلاش کنید.', 'synergy-role-manager' ),
				array( 'status' => 503 )
			);
		}

		return new WP_REST_Response( $rows, 200 );
	}

	public static function add_baseline_entry( WP_REST_Request $request ) {
		if ( ! LicenseManager::is_active() ) {
			return new WP_Error(
				'arm_license_required',
				__( 'This feature requires an active RTL license.', 'synergy-role-manager' ),
				array( 'status' => 403 )
			);
		}

		$item_type = $request->get_param( 'item_type' );
		$item_key  = $request->get_param( 'item_key' );
		$role_key  = $request->get_param( 'role_key' );

		// AUD-03: is_core is a BOOLEAN, validated strictly. `(bool) "false"`
		// used to record a manual entry as CORE — the opposite of what the
		// administrator submitted. Unsubmitted defaults to false (the honest
		// non-core assertion), invalid representations are rejected.
		$raw_is_core = $request->get_param( 'is_core' );
		$is_core     = null === $raw_is_core ? false : InputValidator::boolean( $raw_is_core );
		if ( null === $is_core ) {
			return new WP_Error(
				'arm_invalid_boolean',
				__( 'مقدار is_core باید بولین معتبر باشد (true/false یا 1/0).', 'synergy-role-manager' ),
				array( 'status' => 400, 'field' => 'is_core' )
			);
		}

		$source = is_string( $request->get_param( 'source_label' ) ) ? trim( (string) $request->get_param( 'source_label' ) ) : '';

		// AUD-03: asserting a CORE origin with an empty label defaults the
		// provenance to the bare literal 'core' — the administrator's own
		// assertion, identical to the override endpoint. An EMPTY label can
		// never be stored (that was the 'unknown' + 'high' corruption).
		if ( '' === $source && $is_core ) {
			$source = 'core';
		}

		// AF-02 / AUD-03: a RECOGNIZED label is required for EVERY manual
		// assertion of provenance, including a core one. An empty label can
		// no longer stand in for "unknown", and an unrecognized label is
		// rejected with 400 — never silently stored.
		if ( '' === $source ) {
			return new WP_Error(
				'arm_invalid_label',
				__( 'برچسب منشأ دستی الزامی است؛ منشأ ناشناخته با اطمینان بالا ثبت نمی‌شود.', 'synergy-role-manager' ),
				array( 'status' => 400 )
			);
		}
		if ( '' !== $source && ! AttributionResolver::is_recognized_source_label( $source ) ) {
			return new WP_Error(
				'arm_invalid_label',
				__( 'برچسب منشأ شناخته‌شده نیست. قالب‌های معتبر: core، manual، manual:یادداشت، plugin:اسلاگ، theme:اسلاگ، mu-plugin، mu-plugin:اسلاگ.', 'synergy-role-manager' ),
				array( 'status' => 400 )
			);
		}

		// AF-11: identifiers are VALIDATED against the documented charset
		// and stored VERBATIM — sanitize_key() rewriting ("EditPosts" ->
		// "editposts") is a silent data-corruption vector and is gone.
		if ( ! in_array( $item_type, array( 'role', 'capability' ), true ) ) {
			return new WP_Error(
				'arm_invalid_identifier',
				__( 'نوع آیتم نامعتبر است؛ فقط role و capability مجاز هستند.', 'synergy-role-manager' ),
				array( 'status' => 400 )
			);
		}

		if ( '' === $item_key || 1 !== preg_match( RuleRepository::IDENTIFIER_PATTERN, $item_key ) ) {
			return new WP_Error(
				'arm_invalid_identifier',
				__( 'شناسهٔ آیتم نامعتبر است؛ فقط حروف لاتین، اعداد، نقطه، زیرخط و خط تیره (تا ۱۹۱ نویسه) مجاز است. شناسه بدون بازنویسی ذخیره می‌شود.', 'synergy-role-manager' ),
				array( 'status' => 400 )
			);
		}

		if ( 'capability' === $item_type ) {
			$role_key = is_string( $role_key ) ? trim( $role_key ) : '';

			if ( '' === $role_key ) {
				return new WP_Error(
					'arm_invalid_identifier',
					__( 'برای قابلیت‌ها، نقش مرتبط الزامی است.', 'synergy-role-manager' ),
					array( 'status' => 400 )
				);
			}
			if ( 1 !== preg_match( RuleRepository::IDENTIFIER_PATTERN, $role_key ) ) {
				return new WP_Error(
					'arm_invalid_identifier',
					__( 'شناسهٔ نقش نامعتبر است؛ فقط حروف لاتین، اعداد، نقطه، زیرخط و خط تیره (تا ۱۹۱ نویسه) مجاز است. شناسه بدون بازنویسی ذخیره می‌شود.', 'synergy-role-manager' ),
					array( 'status' => 400 )
				);
			}
		} else {
			$role_key = null;
		}

		$current_user = wp_get_current_user();

		$id = CoreBaselineReference::add_manual_entry(
			$item_type,
			$item_key,
			$role_key,
			$is_core,
			$source,
			$current_user ? $current_user->ID : 0
		);

		// AF-01: a failed insert must not be announced as 201 success.
		if ( $id <= 0 ) {
			return new WP_Error(
				'arm_baseline_add_failed',
				__( 'ثبت مورد جدید در مرجع پایه ناموفق بود؛ جزئیات در لاگ خطای سرور ثبت شد.', 'synergy-role-manager' ),
				array( 'status' => 503 )
			);
		}

		return new WP_REST_Response( array( 'id' => $id ), 201 );
	}

	public static function override_baseline_entry( WP_REST_Request $request ) {
		if ( ! LicenseManager::is_active() ) {
			return new WP_Error(
				'arm_license_required',
				__( 'This feature requires an active RTL license.', 'synergy-role-manager' ),
				array( 'status' => 403 )
			);
		}

		$id = (int) $request->get_param( 'id' );

		// AUD-03: strict boolean for the override assertion as well.
		$raw_is_core = $request->get_param( 'is_core' );
		$is_core     = null === $raw_is_core ? false : InputValidator::boolean( $raw_is_core );
		if ( null === $is_core ) {
			return new WP_Error(
				'arm_invalid_boolean',
				__( 'مقدار is_core باید بولین معتبر باشد (true/false یا 1/0).', 'synergy-role-manager' ),
				array( 'status' => 400, 'field' => 'is_core' )
			);
		}

		$source = is_string( $request->get_param( 'source' ) ) ? trim( (string) $request->get_param( 'source' ) ) : '';

		// AF-02: asserting a CORE origin with an empty label defaults the
		// provenance to the bare literal 'core' (the admin's own assertion).
		// Everything else must be a recognized label; invalid labels are
		// rejected BEFORE any write, so nothing can ever again be stored as
		// 'unknown' + 'high' through this endpoint. Historical rows are not
		// rewritten by this change — only new/differing submissions are
		// validated.
		if ( '' === $source && $is_core ) {
			$source = 'core';
		}
		if ( ! AttributionResolver::is_recognized_source_label( $source ) ) {
			return new WP_Error(
				'arm_invalid_label',
				__( 'برچسب منشأ شناخته‌شده نیست. قالب‌های معتبر: core، manual، manual:یادداشت، plugin:اسلاگ، theme:اسلاگ، mu-plugin، mu-plugin:اسلاگ.', 'synergy-role-manager' ),
				array( 'status' => 400 )
			);
		}

		$current_user = wp_get_current_user();

		// AUD-16: a missing override target is a MISSING RESOURCE (404), not an
		// internal failure (500). The two are probed separately so a genuine
		// record that simply is not there can never be reported as a server
		// error, and a real storage failure can never be reported as 404.
		$existing_entry = CoreBaselineReference::get_baseline_entry( $id );
		if ( 'missing' === $existing_entry['status'] ) {
			return new WP_Error( 'arm_baseline_not_found', __( 'مورد مرجع پایه یافت نشد.', 'synergy-role-manager' ), array( 'status' => 404 ) );
		}
		if ( 'error' === $existing_entry['status'] ) {
			return new WP_Error(
				'arm_storage_unavailable',
				__( 'خواندن مرجع پایه ممکن نشد؛ جدول مربوطه در پایگاه داده در دسترس نیست.', 'synergy-role-manager' ),
				array( 'status' => 503 )
			);
		}

		$success = CoreBaselineReference::override_entry(
			$id,
			$is_core,
			$source,
			$current_user ? $current_user->ID : 0
		);

		if ( ! $success ) {
			return new WP_Error( 'arm_override_failed', __( 'بازنویسی baseline ناموفق بود.', 'synergy-role-manager' ), array( 'status' => 500 ) );
		}

		return new WP_REST_Response( array( 'success' => true ), 200 );
	}
}
