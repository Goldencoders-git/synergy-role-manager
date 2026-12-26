<?php
/**
 * Data access layer for the Rule Builder's `arm_rules` table.
 *
 * Includes the server-side VALIDATION and SAFETY contract for rules:
 *  - strict per-condition-type validation (fail-safe defaults),
 *  - protected-capability guard so deny rules can never lock
 *    administrators out of the site (recovery: define ARM_DISABLE_RULES
 *    as true in wp-config.php, or delete the rule row directly).
 *
 * @package SynergyRoleManager\Rules
 */

namespace SynergyRoleManager\Rules;

use SynergyRoleManager\Core\Database;
use SynergyRoleManager\Core\InputValidator;
use SynergyRoleManager\Core\ProtectedTargets;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RuleRepository {

	/**
	 * Supported condition types.
	 *
	 * v1: time, ip, ownership, user_meta (capability rules).
	 * v1.1.6: role, user_identity, login_state, content_type, content_item,
	 * taxonomy - the conditions the content-access expansion needs. They are
	 * extra types of the SAME flat condition model (AND/OR between them),
	 * not a second rule format.
	 */
	const SUPPORTED_CONDITION_TYPES = array(
		'time',
		'ip',
		'ownership',
		'user_meta',
		'role',
		'user_identity',
		'login_state',
		'content_type',
		'content_item',
		'taxonomy',
	);

	/**
	 * Supported rule targets (v1.1.6). 'capability' is the original and
	 * remains the default for every stored and incoming rule that does not
	 * name a target.
	 */
	const SUPPORTED_TARGET_TYPES = array( 'capability', 'post_type', 'post', 'taxonomy', 'media' );

	/**
	 * Supported actions (v1.1.6). deny/allow keep their original meaning;
	 * redirect and message are restricting actions with extra configuration.
	 */
	const SUPPORTED_ACTIONS = array( 'allow', 'deny', 'redirect', 'message' );

	/**
	 * Capabilities a deny rule may never target: denying any of these would
	 * lock administrators out of the site or the plugin itself. The guard
	 * is enforced server-side (repository validation) so the React UI can
	 * never be the only line of defense.
	 */
	// AUD-23: single definition of the protected-capability policy. This
	// constant used to duplicate Core\ProtectedTargets::PROTECTED_CAPABILITIES
	// verbatim — two lists that could silently diverge, with the rule path
	// honoring one and every other path honoring the other.
	const PROTECTED_CAPABILITIES = ProtectedTargets::PROTECTED_CAPABILITIES;

	/**
	 * Identifier charset accepted for role/capability keys (WordPress role
	 * and capability names: lowercase letters, digits, underscore, dash,
	 * dot; 1-191 chars). Validated EXPLICITLY - we never silently transform
	 * a meaningful identifier into a different one (that was the
	 * sanitize_key() footgun: "EditPosts" silently became "editposts").
	 */
	const IDENTIFIER_PATTERN = InputValidator::IDENTIFIER_PATTERN;

	public static function get_all(): array {
		global $wpdb;
		$table = Database::table( 'rules' );

		// AF-05 (Phase 3): get_results() returns NULL on a real wpdb failure
		// (missing table, SQL error) — an empty result is always an array.
		// The declared non-nullable array contract means null would TypeError
		// on PHP 8, taking down whoever called this (RuleEngine, REST list).
		// A storage failure is never silently reported as "no rules exist":
		// return the empty array the contract promises and surface the error
		// diagnosably.
		// SRM-1115-021: deterministic tie order matches RuleEngine's evaluation
		// contract (priority ASC, then id ASC) instead of breaking ties in
		// descending id order.
		$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY priority ASC, id ASC", ARRAY_A );

		if ( ! is_array( $rows ) ) {
			error_log(
				sprintf(
					'[synergy-role-manager] RuleRepository::get_all(): rules storage read failed (table %s, last_error: %s) — returning an empty rule list.',
					$table,
					(string) ( $wpdb->last_error ?? '' )
				)
			);
			return array();
		}

		return $rows;
	}

	/**
	 * AUD-10: the nullable get() collapsed a STORAGE FAILURE and a genuinely
	 * MISSING rule into the same `null`, so callers answered 404 for a broken
	 * database. This three-state read keeps them distinct; get() remains as a
	 * compatibility wrapper for callers that only need the row.
	 *
	 * @param int $id Rule ID.
	 * @return array{status:'found'|'missing'|'error', rule:?array}
	 */
	public static function find( int $id ): array {
		global $wpdb;
		$table = Database::table( 'rules' );

		// The error slot must describe THIS query (wpdb keeps the previous
		// error text until something overwrites it).
		$wpdb->last_error = '';
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );

		if ( is_array( $row ) ) {
			return array( 'status' => 'found', 'rule' => $row );
		}

		return array(
			'status' => ( isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error ) ? 'error' : 'missing',
			'rule'   => null,
		);
	}

	public static function get( int $id ): ?array {
		$found = self::find( $id );
		return 'found' === $found['status'] ? $found['rule'] : null;
	}

	/**
	 * Creates a new rule. Returns the new rule's ID, or an array with an
	 * 'error' key (translated message) on validation failure.
	 */
	public static function create( array $data ): array {
		$validation = self::validate( $data );
		if ( ! $validation['valid'] ) {
			return array( 'error' => $validation['message'] );
		}

		global $wpdb;
		$table = Database::table( 'rules' );
		$now   = gmdate( 'Y-m-d H:i:s' );

		$current_user = wp_get_current_user();
		$target       = self::normalize_target( $data );

		$inserted = $wpdb->insert(
			$table,
			array(
				'rule_name'       => sanitize_text_field( (string) $data['rule_name'] ),
				'description'     => isset( $data['description'] ) ? sanitize_textarea_field( (string) $data['description'] ) : null,
				'role_key'        => ! empty( $data['role_key'] ) ? (string) $data['role_key'] : null,
				'capability_key'  => $target['capability_key'],
				'target_type'     => $target['target_type'],
				'target_value'    => $target['target_value'],
				'action_config'   => $target['action_config'],
				'conditions_json' => wp_json_encode( $data['conditions'] ),
				'match_logic'     => self::normalize_match_logic( $data['match_logic'] ?? 'AND' ),
				'rule_action'     => $target['rule_action'],
				'is_active'       => self::normalize_bool( $data['is_active'] ?? true ) ? 1 : 0,
				'priority'        => isset( $data['priority'] ) && null !== $data['priority'] ? (int) $data['priority'] : 10,
				'created_by'      => $current_user && $current_user->ID ? $current_user->ID : null,
				'created_at'      => $now,
				'updated_at'      => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s' )
		);

		// PERSISTENCE CONTRACT: a failed insert (false) or a missing/wrong
		// insert ID must never be reported to the caller as a successful
		// create — the REST controller would otherwise respond 201 with a
		// fabricated ID (or 0) for a rule that does not exist.
		$new_id = false === $inserted ? 0 : (int) $wpdb->insert_id;

		if ( $new_id <= 0 ) {
			// The failure kind matters to the REST layer: a database failure
			// is NOT invalid request data and must not surface as a 4xx.
			return array(
				'error'   => __( 'ذخیره قانون در پایگاه داده ناموفق بود.', 'synergy-role-manager' ),
				'failure' => 'db_write',
			);
		}

		RuleEngine::invalidate_rules_cache();

		return array( 'id' => $new_id );
	}

	public static function update( int $id, array $data ): array {
		// AUD-10: distinguish an unreadable storage from a missing row BEFORE
		// deciding this is a 404 — a database failure is not "not found".
		$lookup = self::find( $id );
		if ( 'error' === $lookup['status'] ) {
			return array(
				'error'   => __( 'خواندن قانون ممکن نشد؛ جدول قوانین در پایگاه داده در دسترس نیست.', 'synergy-role-manager' ),
				'failure' => 'db_read',
			);
		}

		$existing = 'found' === $lookup['status'] ? $lookup['rule'] : null;
		if ( ! $existing ) {
			// Distinct failure kind so the REST layer can answer 404 (GET/DELETE
			// use the same contract) instead of mistaking a missing resource
			// for invalid request data.
			return array(
				'error'   => __( 'قانون مورد نظر یافت نشد.', 'synergy-role-manager' ),
				'failure' => 'not_found',
			);
		}

		$validation = self::validate( $data );
		if ( ! $validation['valid'] ) {
			return array( 'error' => $validation['message'] );
		}

		global $wpdb;
		$table = Database::table( 'rules' );

		$target = self::normalize_target( $data );

		$updated = $wpdb->update(
			$table,
			array(
				'rule_name'       => sanitize_text_field( (string) $data['rule_name'] ),
				'description'     => isset( $data['description'] ) ? sanitize_textarea_field( (string) $data['description'] ) : null,
				'role_key'        => ! empty( $data['role_key'] ) ? (string) $data['role_key'] : null,
				'capability_key'  => $target['capability_key'],
				'target_type'     => $target['target_type'],
				'target_value'    => $target['target_value'],
				'action_config'   => $target['action_config'],
				'conditions_json' => wp_json_encode( $data['conditions'] ),
				'match_logic'     => self::normalize_match_logic( $data['match_logic'] ?? 'AND' ),
				'rule_action'     => $target['rule_action'],
				// CRITICAL boolean normalization: REST/database values arrive
				// as true/"1"/1/"0"/0/false - the client's explicit value
				// ALWAYS wins; we never re-derive activity from other fields.
				// (Fixes: editing an inactive rule silently reactivated it.)
				'is_active'       => self::normalize_bool( $data['is_active'] ?? $existing['is_active'] ) ? 1 : 0,
				// DATA-013: an absent priority is NOT reset to the default of
				// 10 — the earlier fallback destroyed the stored priority on
				// every partial update that didn't include the field. The
				// submitted value always wins, but only when it was actually
				// submitted; otherwise the existing priority is kept.
				'priority'        => null !== ( $data['priority'] ?? null ) ? (int) $data['priority'] : (int) ( $existing['priority'] ?? 10 ),
								'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'id' => $id ),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s' ),
			array( '%d' )
		);

		// PERSISTENCE CONTRACT: false = genuine database failure. 0 affected
		// rows is NOT an error here: the record was verified to exist above,
		// so 0 rows only means the submitted values were identical to the
		// stored ones — that is a successful (no-op) update, not a missing
		// record.
		if ( false === $updated ) {
			return array(
				'error'   => __( 'بروزرسانی قانون در پایگاه داده ناموفق بود.', 'synergy-role-manager' ),
				'failure' => 'db_write',
			);
		}

		RuleEngine::invalidate_rules_cache();

		return array( 'id' => $id );
	}

	/**
	 * Deletes a rule. DATA-014: the previous boolean contract collapsed two
	 * very different outcomes — a wpdb ERROR (false) and "0 rows" (the rule
	 * vanished between the controller's existence check and this delete,
	 * exactly the documented race) — into one `false`, so the REST layer
	 * could return a success-shaped 200 { deleted: false } response for a
	 * database failure. The array contract below (same shape as create/update)
	 * lets the controller answer 500 for storage errors and 404 for the race.
	 */
	public static function delete( int $id ): array {
		global $wpdb;
		$table = Database::table( 'rules' );

		$row_count = $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );

		// RESULT CONTRACT: $wpdb->delete() is false on ERROR and returns the
		// number of rows affected on success. 0 rows therefore means the
		// delete did not happen — because the rule was already gone (e.g. a
		// race between the controller's existence check and this delete) —
		// and must NOT be reported as a successful deletion. This keeps the
		// H-1 guarantee intact: a missing rule never produces a successful
		// response or a fabricated deletion audit event, even with no
		// pre-check.
		if ( false === $row_count ) {
			return array(
				'error'   => __( 'حذف قانون از پایگاه داده ناموفق بود.', 'synergy-role-manager' ),
				'failure' => 'db_write',
			);
		}

		if ( 0 === (int) $row_count ) {
			return array(
				'error'   => __( 'قانون مورد نظر یافت نشد.', 'synergy-role-manager' ),
				'failure' => 'not_found',
			);
		}

		RuleEngine::invalidate_rules_cache();

		return array( 'id' => $id );
	}

	/**
	 * Normalizes boolean-like values (true, "1", 1, "0", 0, false, "true",
	 * "false", "yes", "no") into a real boolean. Never uses Boolean("0")-
	 * style truthiness on strings.
	 */
	public static function normalize_bool( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return 0 !== (int) $value;
		}
		if ( is_string( $value ) ) {
			$normalized = strtolower( trim( $value ) );
			return in_array( $normalized, array( '1', 'true', 'yes', 'on', 'active' ), true );
		}
		return false;
	}

	/**
	 * Normalizes match_logic to AND/OR.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function normalize_match_logic( $value ): string {
		$logic = strtoupper( (string) $value );
		return in_array( $logic, array( 'AND', 'OR' ), true ) ? $logic : 'AND';
	}

	/**
	 * Computes the stored target/capability/action columns from validated
	 * input. Never throws: validation ran first.
	 *
	 * @param array $data Validated payload.
	 * @return array{capability_key:?string,target_type:string,target_value:?string,action_config:?string,rule_action:string}
	 */
	private static function normalize_target( array $data ): array {
		$type = strtolower( (string) ( $data['target_type'] ?? 'capability' ) );
		if ( ! in_array( $type, self::SUPPORTED_TARGET_TYPES, true ) ) {
			$type = 'capability';
		}

		$action = strtolower( (string) ( $data['rule_action'] ?? 'deny' ) );
		if ( ! in_array( $action, self::SUPPORTED_ACTIONS, true ) ) {
			$action = 'deny';
		}

		$value = isset( $data['target_value'] ) && is_scalar( $data['target_value'] )
			? trim( (string) $data['target_value'] )
			: '';

		$config = null;
		if ( 'redirect' === $action || 'message' === $action ) {
			$incoming = $data['action_config'] ?? array();
			if ( is_string( $incoming ) ) {
				$incoming = json_decode( $incoming, true );
			}
			$incoming = is_array( $incoming ) ? $incoming : array();

			$config = array();
			if ( 'redirect' === $action ) {
				$config['redirect_url'] = esc_url_raw( trim( (string) ( $incoming['redirect_url'] ?? '' ) ) );
			}
			$message = isset( $incoming['message'] ) && is_scalar( $incoming['message'] )
				? sanitize_textarea_field( (string) $incoming['message'] )
				: '';
			if ( '' !== $message ) {
				$config['message'] = $message;
			}
			$config = wp_json_encode( $config );
		}

		return array(
			'capability_key' => 'capability' === $type
				? (string) ( $data['capability_key'] ?? '' )
				: null,
			'target_type'    => $type,
			'target_value'   => '' === $value ? null : $value,
			'action_config'  => $config,
			'rule_action'    => $action,
		);
	}

	/**
	 * Validates the rule target. Returns true or a translated message.
	 *
	 * @param array $data Payload.
	 * @return bool|string
	 */
	private static function validate_target( array $data ) {
		$type = strtolower( (string) ( $data['target_type'] ?? 'capability' ) );

		if ( ! in_array( $type, self::SUPPORTED_TARGET_TYPES, true ) ) {
			return __( 'نوع هدف قانون نامعتبر است.', 'synergy-role-manager' );
		}

		if ( 'capability' === $type ) {
			return true;
		}

		$value = isset( $data['target_value'] ) && is_scalar( $data['target_value'] )
			? trim( (string) $data['target_value'] )
			: '';

		switch ( $type ) {
			case 'post_type':
				if ( '' === $value || ! preg_match( self::IDENTIFIER_PATTERN, $value ) ) {
					return __( 'نوع محتوا برای هدف قانون لازم است.', 'synergy-role-manager' );
				}
				return true;

			case 'post':
				if ( ! ctype_digit( $value ) || (int) $value <= 0 ) {
					return __( 'شناسه محتوای هدف باید یک عدد مثبت باشد.', 'synergy-role-manager' );
				}
				return true;

			case 'media':
				if ( '' !== $value && ( ! ctype_digit( $value ) || (int) $value <= 0 ) ) {
					return __( 'هدف رسانه باید خالی (همه رسانه‌ها) یا شناسه یک فایل باشد.', 'synergy-role-manager' );
				}
				return true;

			case 'taxonomy':
				$taxonomy = $value;
				if ( false !== strpos( $value, ':' ) ) {
					list( $taxonomy, $term ) = explode( ':', $value, 2 );
					if ( ! ctype_digit( (string) $term ) || (int) $term <= 0 ) {
						return __( 'شناسه اصطلاح در هدف دسته‌بندی نامعتبر است.', 'synergy-role-manager' );
					}
				}
				if ( '' === $taxonomy || ! preg_match( self::IDENTIFIER_PATTERN, $taxonomy ) ) {
					return __( 'نام دسته‌بندی (تاکسونومی) برای هدف قانون لازم است.', 'synergy-role-manager' );
				}
				return true;
		}

		return true;
	}

	/**
	 * Validates the rule action and its configuration.
	 *
	 * @param array $data Payload.
	 * @return bool|string
	 */
	private static function validate_action( array $data ) {
		$action = strtolower( (string) ( $data['rule_action'] ?? 'deny' ) );

		if ( ! in_array( $action, self::SUPPORTED_ACTIONS, true ) ) {
			return __( 'نوع اقدام قانون نامعتبر است.', 'synergy-role-manager' );
		}

		if ( ! in_array( $action, array( 'redirect', 'message' ), true ) ) {
			return true;
		}

		$config = $data['action_config'] ?? array();
		if ( is_string( $config ) ) {
			$config = json_decode( $config, true );
		}
		$config = is_array( $config ) ? $config : array();

		if ( 'redirect' === $action ) {
			$url = esc_url_raw( trim( (string) ( $config['redirect_url'] ?? '' ) ) );
			$parts = wp_parse_url( $url );

			if ( '' === $url || ! is_array( $parts ) ) {
				return __( 'برای اقدام «انتقال»، یک نشانی مقصد معتبر لازم است.', 'synergy-role-manager' );
			}

			$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
			// SRM-1115-022: a protocol-relative URL (`//host/path`) has no
			// scheme and starts with `/`, so the old check accepted it as a
			// local relative path. Relative redirects must start with exactly
			// one leading slash.
			$is_relative = '' === $scheme && 0 === strpos( $url, '/' ) && 0 !== strpos( $url, '//' );
			$is_absolute = in_array( $scheme, array( 'http', 'https' ), true );

			if ( ! $is_relative && ! $is_absolute ) {
				return __( 'نشانی مقصد باید با http، https یا / شروع شود.', 'synergy-role-manager' );
			}
		}

		if ( 'message' === $action ) {
			$message = isset( $config['message'] ) && is_scalar( $config['message'] ) ? trim( (string) $config['message'] ) : '';
			if ( '' === $message ) {
				return __( 'برای اقدام «نمایش پیام»، متن پیام لازم است.', 'synergy-role-manager' );
			}
			if ( strlen( $message ) > 2000 ) {
				return __( 'متن پیام نمی‌تواند بیش از ۲۰۰۰ نویسه باشد.', 'synergy-role-manager' );
			}
		}

		return true;
	}

	/**
	 * Validates the incoming rule payload shape for v1's supported
	 * condition types. Validation is strict and fail-safe: any malformed,
	 * incomplete, or empty condition rejects the whole payload with a
	 * useful (translated) error message rather than being silently stored.
	 */
	private static function validate( array $data ): array {
		if ( empty( $data['rule_name'] ) || ! is_string( $data['rule_name'] ) ) {
			return array( 'valid' => false, 'message' => __( 'نام قانون الزامی است.', 'synergy-role-manager' ) );
		}

		$target_check = self::validate_target( $data );
		if ( true !== $target_check ) {
			return array( 'valid' => false, 'message' => $target_check );
		}

		$action_check = self::validate_action( $data );
		if ( true !== $action_check ) {
			return array( 'valid' => false, 'message' => $action_check );
		}

		$target_type = strtolower( (string) ( $data['target_type'] ?? 'capability' ) );

		// A capability target keeps the original contract: the capability key
		// is required and protected capabilities can never be targeted.
		// A content target (post type / item / taxonomy / media) does not
		// take a capability at all.
		if ( 'capability' === $target_type ) {
			// Identifier validation: reject (don't transform) invalid keys.
			if ( empty( $data['capability_key'] ) || ! is_string( $data['capability_key'] ) || ! preg_match( self::IDENTIFIER_PATTERN, $data['capability_key'] ) ) {
				return array(
					'valid'   => false,
					/* translators: %s: allowed charset */
					'message' => sprintf( __( 'کلید قابلیت نامعتبر است. فقط حروف، اعداد، نقطه، خط تیره و زیرخط مجاز است (%s).', 'synergy-role-manager' ), 'A-Z a-z 0-9 _ . -' ),
				);
			}

			// SAFETY: protected capabilities can never be targeted by a rule
			// (deny rules on these would lock administrators out).
			if ( ProtectedTargets::is_protected_capability( (string) $data['capability_key'] ) ) {
				return array(
					'valid'   => false,
					/* translators: %s: capability name */
					'message' => sprintf( __( 'قابلیت محافظت‌شده %s نمی‌تواند هدف قانون باشد (جلوگیری از قفل شدن مدیران).', 'synergy-role-manager' ), sanitize_text_field( $data['capability_key'] ) ),
				);
			}
		}

		if ( ! empty( $data['role_key'] ) ) {
			if ( ! is_string( $data['role_key'] ) || ! preg_match( self::IDENTIFIER_PATTERN, $data['role_key'] ) ) {
				return array(
					'valid'   => false,
					'message' => __( 'کلید نقش نامعتبر است.', 'synergy-role-manager' ),
				);
			}

			// AUD-15: a rule may never target the administrator role — a deny
			// rule there would lock administrators out and an allow rule would
			// silently narrow their access. The guard is centralized
			// (ProtectedTargets) so every rule write path shares it.
			if ( ProtectedTargets::denies_rule_scope( $data['role_key'] ) ) {
				return array(
					'valid'   => false,
					/* translators: %s: role key */
					'message' => sprintf( __( 'قانون نمی‌تواند نقش %s را هدف بگیرد (جلوگیری از قفل شدن مدیران).', 'synergy-role-manager' ), $data['role_key'] ),
				);
			}

			if ( ! get_role( $data['role_key'] ) ) {
				return array(
					'valid'   => false,
					'message' => __( 'نقش انتخاب‌شده وجود ندارد.', 'synergy-role-manager' ),
				);
			}
		}

		if ( empty( $data['conditions'] ) || ! is_array( $data['conditions'] ) ) {
			return array( 'valid' => false, 'message' => __( 'حداقل یک شرط باید تعریف شود.', 'synergy-role-manager' ) );
		}

		// array_values(): the payload arrives through REST/JSON, but a caller
		// (or a hand-built request) can hand over a MAP instead of a list. A
		// non-numeric key made `$index + 1` and the int-typed
		// validate_condition() argument throw a TypeError, which surfaced as
		// an uncaught HTTP 500 instead of the clean 400 validation error the
		// contract promises for malformed payloads. Conditions carry no key
		// semantics, so validation numbers them by position.
		foreach ( array_values( $data['conditions'] ) as $index => $condition ) {
			if ( ! is_array( $condition ) ) {
				return array(
					'valid'   => false,
					/* translators: %d: condition index */
					'message' => sprintf( __( 'شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $index + 1 ),
				);
			}

			$result = self::validate_condition( $condition, $index );
			if ( true !== $result ) {
				return array( 'valid' => false, 'message' => $result );
			}
		}

		return array( 'valid' => true, 'message' => '' );
	}

	/**
	 * Validates a single condition. Returns true when valid, otherwise a
	 * translated error message.
	 *
	 * @param array $condition
	 * @param int   $index
	 * @return bool|string
	 */
	private static function validate_condition( array $condition, int $index ) {
		$which = $index + 1;

		$type = $condition['type'] ?? '';
		if ( ! is_string( $type ) || ! in_array( $type, self::SUPPORTED_CONDITION_TYPES, true ) ) {
			return sprintf(
				/* translators: %s: condition type */
				__( 'نوع شرط نامعتبر است: %s', 'synergy-role-manager' ),
				esc_html( is_scalar( $type ) ? (string) $type : '' )
			);
		}

		$value = $condition['value'] ?? null;
		if ( ! is_array( $value ) ) {
			/* translators: %d: condition number */
			return sprintf( __( 'شرط شماره %d فاقد مقدار معتبر است.', 'synergy-role-manager' ), $which );
		}

		switch ( $type ) {
			case 'time':
				$has_start = ! empty( $value['start_time'] );
				$has_end   = ! empty( $value['end_time'] );
				$has_days  = ! empty( $value['days'] );

				if ( ! $has_start && ! $has_end && ! $has_days ) {
					/* translators: %d: condition number */
					return sprintf( __( 'شرط زمانی شماره %d خالی است؛ حداقل بازه زمانی یا روزهای هفته را مشخص کنید.', 'synergy-role-manager' ), $which );
				}

				if ( $has_start !== $has_end ) {
					/* translators: %d: condition number */
					return sprintf( __( 'شرط زمانی شماره %d ناقص است؛ هر دو مقدار شروع و پایان الزامی است.', 'synergy-role-manager' ), $which );
				}

				if ( $has_start && ( ! self::is_valid_hhmm( (string) $value['start_time'] ) || ! self::is_valid_hhmm( (string) $value['end_time'] ) ) ) {
					/* translators: %d: condition number */
					return sprintf( __( 'فرمت زمان در شرط شماره %d نامعتبر است (HH:MM).', 'synergy-role-manager' ), $which );
				}

				if ( $has_days ) {
					if ( ! is_array( $value['days'] ) ) {
						/* translators: %d: condition number */
						return sprintf( __( 'روزهای هفته در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
					}
					foreach ( $value['days'] as $day ) {
						$day_int = is_numeric( $day ) ? (int) $day : -1;
						if ( $day_int < 0 || $day_int > 6 ) {
							/* translators: %d: condition number */
							return sprintf( __( 'روزهای هفته در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
						}
					}
				}
				break;

			case 'ip':
				$mode = $value['mode'] ?? 'whitelist';
				if ( ! in_array( $mode, array( 'whitelist', 'blacklist' ), true ) ) {
					/* translators: %d: condition number */
					return sprintf( __( 'حالت IP در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
				}

				$ips = $value['ips'] ?? array();
				if ( ! is_array( $ips ) || empty( $ips ) ) {
					/* translators: %d: condition number */
					return sprintf( __( 'حداقل یک آدرس IP در شرط شماره %d الزامی است.', 'synergy-role-manager' ), $which );
				}

				foreach ( $ips as $ip ) {
					if ( ! is_string( $ip ) || ! self::is_valid_ip_entry( $ip ) ) {
						return sprintf(
							/* translators: %1$d: condition number, %2$s: invalid value */
							__( 'آدرس IP نامعتبر «%2$s» در شرط شماره %1$d.', 'synergy-role-manager' ),
							$which,
							sanitize_text_field( is_scalar( $ip ) ? (string) $ip : '' )
						);
					}
				}
				break;

			case 'ownership':
				$object_type = $value['object_type'] ?? 'post';
				if ( 'post' !== $object_type ) {
					/* translators: %d: condition number */
					return sprintf( __( 'نوع شیء در شرط شماره %d پشتیبانی نمی‌شود.', 'synergy-role-manager' ), $which );
				}
				break;

			case 'role':
				$roles = $value['roles'] ?? array();
				if ( ! is_array( $roles ) || array() === $roles ) {
					/* translators: %d: condition number */
					return sprintf( __( 'شرط نقش شماره %d نیاز به حداقل یک نقش دارد.', 'synergy-role-manager' ), $which );
				}
				foreach ( $roles as $role_key ) {
					if ( ! is_string( $role_key ) || ! preg_match( self::IDENTIFIER_PATTERN, $role_key ) ) {
						/* translators: %d: condition number */
						return sprintf( __( 'نقش در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
					}
				}
				if ( isset( $value['match'] ) && ! in_array( (string) $value['match'], array( 'any', 'all' ), true ) ) {
					/* translators: %d: condition number */
					return sprintf( __( 'حالت تطبیق نقش در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
				}
				break;

			case 'user_identity':
				$ids = $value['user_ids'] ?? array();
				if ( ! is_array( $ids ) || array() === $ids ) {
					/* translators: %d: condition number */
					return sprintf( __( 'شرط کاربر شماره %d نیاز به حداقل یک شناسه کاربر دارد.', 'synergy-role-manager' ), $which );
				}
				foreach ( $ids as $user_id ) {
					if ( ! is_numeric( $user_id ) || (int) $user_id <= 0 ) {
						/* translators: %d: condition number */
						return sprintf( __( 'شناسه کاربر در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
					}
				}
				break;

			case 'login_state':
				$state = $value['state'] ?? '';
				if ( ! in_array( (string) $state, array( 'authenticated', 'anonymous' ), true ) ) {
					/* translators: %d: condition number */
					return sprintf( __( 'وضعیت ورود در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
				}
				break;

			case 'content_type':
				$types = $value['post_types'] ?? array();
				if ( ! is_array( $types ) || array() === $types ) {
					/* translators: %d: condition number */
					return sprintf( __( 'شرط نوع محتوا شماره %d نیاز به حداقل یک نوع محتوا دارد.', 'synergy-role-manager' ), $which );
				}
				foreach ( $types as $post_type ) {
					if ( ! is_string( $post_type ) || ! preg_match( self::IDENTIFIER_PATTERN, $post_type ) ) {
						/* translators: %d: condition number */
						return sprintf( __( 'نوع محتوا در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
					}
				}
				break;

			case 'content_item':
				$ids = $value['post_ids'] ?? array();
				if ( ! is_array( $ids ) || array() === $ids ) {
					/* translators: %d: condition number */
					return sprintf( __( 'شرط محتوای خاص شماره %d نیاز به حداقل یک شناسه دارد.', 'synergy-role-manager' ), $which );
				}
				foreach ( $ids as $post_id ) {
					if ( ! is_numeric( $post_id ) || (int) $post_id <= 0 ) {
						/* translators: %d: condition number */
						return sprintf( __( 'شناسه محتوا در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
					}
				}
				break;

			case 'taxonomy':
				$taxonomy = $value['taxonomy'] ?? '';
				if ( ! is_string( $taxonomy ) || '' === trim( $taxonomy ) || ! preg_match( self::IDENTIFIER_PATTERN, $taxonomy ) ) {
					/* translators: %d: condition number */
					return sprintf( __( 'نام دسته‌بندی در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
				}
				if ( isset( $value['term_ids'] ) ) {
					if ( ! is_array( $value['term_ids'] ) ) {
						/* translators: %d: condition number */
						return sprintf( __( 'شناسه اصطلاح‌ها در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
					}
					foreach ( $value['term_ids'] as $term_id ) {
						if ( ! is_numeric( $term_id ) || (int) $term_id <= 0 ) {
							/* translators: %d: condition number */
							return sprintf( __( 'شناسه اصطلاح در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
						}
					}
				}
				break;

			case 'user_meta':
				$meta_key = $value['meta_key'] ?? '';
				if ( ! is_string( $meta_key ) || '' === trim( $meta_key ) ) {
					/* translators: %d: condition number */
					return sprintf( __( 'کلید متادیتا در شرط شماره %d الزامی است.', 'synergy-role-manager' ), $which );
				}

				$operator = $value['operator'] ?? 'equals';
				if ( ! in_array( $operator, array( 'equals', 'not_equals', 'contains' ), true ) ) {
					/* translators: %d: condition number */
					return sprintf( __( 'عملگر متادیتا در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
				}
				// meta_value MAY be an empty string - that is a legitimate
				// comparison ("meta equals nothing") - so it is not required.
				if ( ! is_scalar( $value['meta_value'] ?? '' ) ) {
					/* translators: %d: condition number */
					return sprintf( __( 'مقدار متادیتا در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
				}
				break;
		}

		return true;
	}

	/**
	 * Strict HH:MM (24h) format check.
	 */
	private static function is_valid_hhmm( string $value ): bool {
		return (bool) preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $value );
	}

	/**
	 * Validates a single IP condition entry: plain IPv4/IPv6 or CIDR
	 * (IPv4 a.b.c.d/n with 0 <= n <= 32, IPv6 x::y/n with 0 <= n <= 128).
	 */
	private static function is_valid_ip_entry( string $entry ): bool {
		$entry = trim( $entry );
		if ( '' === $entry ) {
			return false;
		}

		if ( false === strpos( $entry, '/' ) ) {
			return false !== filter_var( $entry, FILTER_VALIDATE_IP );
		}

		list( $subnet, $bits ) = explode( '/', $entry, 2 );
		if ( ! preg_match( '/^\d+$/', $bits ) ) {
			return false;
		}
		$bits = (int) $bits;

		if ( false !== filter_var( $subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return $bits <= 32;
		}
		if ( false !== filter_var( $subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $bits <= 128;
		}
		return false;
	}
}
