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
 * @package AdvancedRoleManager\Rest
 */

namespace AdvancedRoleManager\Rest;

use AdvancedRoleManager\Core\Database;
use AdvancedRoleManager\Rules\RuleRepository;
use AdvancedRoleManager\Tracking\AttributionResolver;
use AdvancedRoleManager\Tracking\CoreBaselineReference;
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
		// REST calls are NOT in is_admin() context, so they never reach
		// maybe_upgrade()'s guard; this endpoint is exactly the place where a
		// mid-UI, capability-gated, idempotent retry is useful. Cheap when
		// healthy (existence probes only), one repair attempt per request.
		Database::ensure_schema();

		// Self-heal for installs activated before the attribution table was
		// seeded on activation: without this, their Role Origins page stayed
		// permanently empty. Runs at most once per request (the method itself
		// is idempotent) and only fills missing rows — manual overrides and
		// existing attributions are never touched. Permission is already
		// enforced by the route's permission_callback (manage_options).
		AttributionResolver::maybe_populate_empty_table();

		$rows = AttributionResolver::get_all_attributions();

		// null means storage is unavailable (missing table / failed query):
		// a diagnosable 503, deliberately NOT an empty 200 — the SPA renders
		// its error state with a retry action instead of a fake empty list.
		if ( null === $rows ) {
			return new WP_Error(
				'arm_storage_unavailable',
				 __( 'جدول‌های پایگاه داده پلاگین در دسترس نیستند و بازیابی خودکار ناموفق بود. جزئیات در گزینهٔ arm_schema_error و لاگ خطای سرور ثبت شده است؛ دوباره تلاش کنید.', 'advanced-role-manager' ),
				array( 'status' => 503 )
			);
		}

		// WP-6E (H5): keep coverage complete for identities registered after
		// the last reconciliation pass (activation/cron/manual rebuild/empty
		// self-heal all stop at that moment). ADDITIVE ONLY: fills missing
		// rows with the honest layer-3 evidence verdict; existing rows —
		// including manual overrides — are untouched, nothing is deleted,
		// and no lifecycle side effects ride on a GET. Failures are logged
		// and the response still serves the current rows; the next request
		// retries the missing rows naturally (idempotent).
		try {
			$coverage_filled = AttributionResolver::ensure_coverage();
		} catch ( \Throwable $coverage_error ) {
			$coverage_filled = 0;
			error_log(
				'[advanced-role-manager] Origins coverage fill on read FAILED (current rows are still served): '
				. get_class( $coverage_error ) . ': ' . $coverage_error->getMessage()
			);
		}

		if ( $coverage_filled > 0 ) {
			// The fill landed rows in THIS storage: re-read once so the
			// response reflects them. A failed re-read is the same
			// diagnosable 503 contract as above, never a silent partial.
			$rows = AttributionResolver::get_all_attributions();
			if ( null === $rows ) {
				return new WP_Error(
					'arm_storage_unavailable',
					 __( 'جدول‌های پایگاه داده پلاگین در دسترس نیستند و بازیابی خودکار ناموفق بود. جزئیات در گزینهٔ arm_schema_error و لاگ خطای سرور ثبت شده است؛ دوباره تلاش کنید.', 'advanced-role-manager' ),
					array( 'status' => 503 )
				);
			}
		}

		return new WP_REST_Response( $rows, 200 );
	}

	public static function reconcile( WP_REST_Request $request ) {
		// Never announce "reconciled" for storage that is not there.
		if ( ! Database::ensure_schema() ) {
			return new WP_Error(
				'arm_storage_unavailable',
				__( 'بازسازی منشأ ممکن نیست: جدول‌های پایگاه داده پلاگین در دسترس نیستند. جزئیات در گزینهٔ arm_schema_error و لاگ خطای سرور ثبت شده است؛ دوباره تلاش کنید.', 'advanced-role-manager' ),
				array( 'status' => 503 )
			);
		}

		// v1.1.5: before reconciling, allow the conservative baseline
		// self-heal to run (fires ONLY for the stale-flag + completely-empty
		// baseline state, never for a healthy or partially populated one), so
		// the reconciliation below evaluates against real baseline evidence.
		CoreBaselineReference::maybe_recover_baseline();

		AttributionResolver::reconcile_all();
		return new WP_REST_Response( array( 'reconciled' => true ), 200 );
	}

	public static function list_baseline( WP_REST_Request $request ) {
		Database::ensure_schema();

		$rows = CoreBaselineReference::get_all_baseline_entries();

		if ( null === $rows ) {
			return new WP_Error(
				'arm_storage_unavailable',
				__( 'جدول مرجع پایه در دسترس نیست و بازیابی خودکار ناموفق بود. جزئیات در گزینهٔ arm_schema_error و لاگ خطای سرور ثبت شده است؛ دوباره تلاش کنید.', 'advanced-role-manager' ),
				array( 'status' => 503 )
			);
		}

		return new WP_REST_Response( $rows, 200 );
	}

	public static function add_baseline_entry( WP_REST_Request $request ) {
		$item_type = (string) $request->get_param( 'item_type' );
		$item_key  = (string) $request->get_param( 'item_key' );
		$role_key  = $request->get_param( 'role_key' );
		$is_core   = (bool) $request->get_param( 'is_core' );
		$source    = trim( (string) $request->get_param( 'source_label' ) );

		// AF-02: an explicit, RECOGNIZED label is required for any manual
		// assertion of provenance. An empty label cannot stand in for
		// "unknown" (that is exactly the unknown/high corruption), and an
		// unrecognized label is rejected with 400 — never silently stored.
		if ( '' === $source && ! $is_core ) {
			return new WP_Error(
				'arm_invalid_label',
				__( 'برچسب منشأ دستی الزامی است؛ منشأ ناشناخته با اطمینان بالا ثبت نمی‌شود.', 'advanced-role-manager' ),
				array( 'status' => 400 )
			);
		}
		if ( '' !== $source && ! AttributionResolver::is_recognized_source_label( $source ) ) {
			return new WP_Error(
				'arm_invalid_label',
				__( 'برچسب منشأ شناخته‌شده نیست. قالب‌های معتبر: core، manual، manual:یادداشت، plugin:اسلاگ، theme:اسلاگ، mu-plugin، mu-plugin:اسلاگ.', 'advanced-role-manager' ),
				array( 'status' => 400 )
			);
		}

		// AF-11: identifiers are VALIDATED against the documented charset
		// and stored VERBATIM — sanitize_key() rewriting ("EditPosts" ->
		// "editposts") is a silent data-corruption vector and is gone.
		if ( ! in_array( $item_type, array( 'role', 'capability' ), true ) ) {
			return new WP_Error(
				'arm_invalid_identifier',
				__( 'نوع آیتم نامعتبر است؛ فقط role و capability مجاز هستند.', 'advanced-role-manager' ),
				array( 'status' => 400 )
			);
		}

		if ( '' === $item_key || 1 !== preg_match( RuleRepository::IDENTIFIER_PATTERN, $item_key ) ) {
			return new WP_Error(
				'arm_invalid_identifier',
				__( 'شناسهٔ آیتم نامعتبر است؛ فقط حروف لاتین، اعداد، نقطه، زیرخط و خط تیره (تا ۱۹۱ نویسه) مجاز است. شناسه بدون بازنویسی ذخیره می‌شود.', 'advanced-role-manager' ),
				array( 'status' => 400 )
			);
		}

		if ( 'capability' === $item_type ) {
			$role_key = is_string( $role_key ) ? trim( $role_key ) : '';

			if ( '' === $role_key ) {
				return new WP_Error(
					'arm_invalid_identifier',
					__( 'برای قابلیت‌ها، نقش مرتبط الزامی است.', 'advanced-role-manager' ),
					array( 'status' => 400 )
				);
			}
			if ( 1 !== preg_match( RuleRepository::IDENTIFIER_PATTERN, $role_key ) ) {
				return new WP_Error(
					'arm_invalid_identifier',
					__( 'شناسهٔ نقش نامعتبر است؛ فقط حروف لاتین، اعداد، نقطه، زیرخط و خط تیره (تا ۱۹۱ نویسه) مجاز است. شناسه بدون بازنویسی ذخیره می‌شود.', 'advanced-role-manager' ),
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
				__( 'ثبت مورد جدید در مرجع پایه ناموفق بود؛ جزئیات در لاگ خطای سرور ثبت شد.', 'advanced-role-manager' ),
				array( 'status' => 503 )
			);
		}

		return new WP_REST_Response( array( 'id' => $id ), 201 );
	}

	public static function override_baseline_entry( WP_REST_Request $request ) {
		$id      = (int) $request->get_param( 'id' );
		$is_core = (bool) $request->get_param( 'is_core' );
		$source  = trim( (string) $request->get_param( 'source' ) );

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
				__( 'برچسب منشأ شناخته‌شده نیست. قالب‌های معتبر: core، manual، manual:یادداشت، plugin:اسلاگ، theme:اسلاگ، mu-plugin، mu-plugin:اسلاگ.', 'advanced-role-manager' ),
				array( 'status' => 400 )
			);
		}

		$current_user = wp_get_current_user();

		$success = CoreBaselineReference::override_entry(
			$id,
			$is_core,
			$source,
			$current_user ? $current_user->ID : 0
		);

		if ( ! $success ) {
			return new WP_Error( 'arm_override_failed', __( 'بازنویسی baseline ناموفق بود.', 'advanced-role-manager' ), array( 'status' => 500 ) );
		}

		return new WP_REST_Response( array( 'success' => true ), 200 );
	}
}
