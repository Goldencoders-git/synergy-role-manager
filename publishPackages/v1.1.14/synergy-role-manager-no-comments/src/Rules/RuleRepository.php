<?php
/**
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

	const SUPPORTED_CONDITION_TYPES = array( 'time', 'ip', 'ownership', 'user_meta' );

	const PROTECTED_CAPABILITIES = ProtectedTargets::PROTECTED_CAPABILITIES;

	const IDENTIFIER_PATTERN = InputValidator::IDENTIFIER_PATTERN;

	public static function get_all(): array {
		global $wpdb;
		$table = Database::table( 'rules' );

		$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY priority ASC, id DESC", ARRAY_A );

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
 * @param int $id Rule ID.
 * @return array{status:'found'|'missing'|'error', rule:?array}
 */
	public static function find( int $id ): array {
		global $wpdb;
		$table = Database::table( 'rules' );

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

	public static function create( array $data ): array {
		$validation = self::validate( $data );
		if ( ! $validation['valid'] ) {
			return array( 'error' => $validation['message'] );
		}

		global $wpdb;
		$table = Database::table( 'rules' );
		$now   = gmdate( 'Y-m-d H:i:s' );

		$current_user = wp_get_current_user();

		$inserted = $wpdb->insert(
			$table,
			array(
				'rule_name'       => sanitize_text_field( (string) $data['rule_name'] ),
				'description'     => isset( $data['description'] ) ? sanitize_textarea_field( (string) $data['description'] ) : null,
				'role_key'        => ! empty( $data['role_key'] ) ? (string) $data['role_key'] : null,
				'capability_key'  => (string) $data['capability_key'],
				'conditions_json' => wp_json_encode( $data['conditions'] ),
				'match_logic'     => in_array( strtoupper( (string) ( $data['match_logic'] ?? 'AND' ) ), array( 'AND', 'OR' ), true ) ? strtoupper( (string) ( $data['match_logic'] ?? 'AND' ) ) : 'AND',
				'rule_action'     => in_array( strtolower( (string) ( $data['rule_action'] ?? 'deny' ) ), array( 'allow', 'deny' ), true ) ? strtolower( (string) ( $data['rule_action'] ?? 'deny' ) ) : 'deny',
				'is_active'       => self::normalize_bool( $data['is_active'] ?? true ) ? 1 : 0,
				'priority'        => isset( $data['priority'] ) ? (int) $data['priority'] : 10,
				'created_by'      => $current_user && $current_user->ID ? $current_user->ID : null,
				'created_at'      => $now,
				'updated_at'      => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s' )
		);

		$new_id = false === $inserted ? 0 : (int) $wpdb->insert_id;

		if ( $new_id <= 0 ) {

			return array(
				'error'   => __( 'ذخیره قانون در پایگاه داده ناموفق بود.', 'synergy-role-manager' ),
				'failure' => 'db_write',
			);
		}

		RuleEngine::invalidate_rules_cache();

		return array( 'id' => $new_id );
	}

	public static function update( int $id, array $data ): array {

		$lookup = self::find( $id );
		if ( 'error' === $lookup['status'] ) {
			return array(
				'error'   => __( 'خواندن قانون ممکن نشد؛ جدول قوانین در پایگاه داده در دسترس نیست.', 'synergy-role-manager' ),
				'failure' => 'db_read',
			);
		}

		$existing = 'found' === $lookup['status'] ? $lookup['rule'] : null;
		if ( ! $existing ) {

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

		$updated = $wpdb->update(
			$table,
			array(
				'rule_name'       => sanitize_text_field( (string) $data['rule_name'] ),
				'description'     => isset( $data['description'] ) ? sanitize_textarea_field( (string) $data['description'] ) : null,
				'role_key'        => ! empty( $data['role_key'] ) ? (string) $data['role_key'] : null,
				'capability_key'  => (string) $data['capability_key'],
				'conditions_json' => wp_json_encode( $data['conditions'] ),
				'match_logic'     => in_array( strtoupper( (string) ( $data['match_logic'] ?? 'AND' ) ), array( 'AND', 'OR' ), true ) ? strtoupper( (string) ( $data['match_logic'] ?? 'AND' ) ) : 'AND',
				'rule_action'     => in_array( strtolower( (string) ( $data['rule_action'] ?? 'deny' ) ), array( 'allow', 'deny' ), true ) ? strtolower( (string) ( $data['rule_action'] ?? 'deny' ) ) : 'deny',

				'is_active'       => self::normalize_bool( $data['is_active'] ?? $existing['is_active'] ) ? 1 : 0,

				'priority'        => null !== ( $data['priority'] ?? null ) ? (int) $data['priority'] : (int) ( $existing['priority'] ?? 10 ),
				'updated_at'      => gmdate( 'Y-m-d H:i:s' ),
			),		array( 'id' => $id ),
		array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s' ),
		array( '%d' )
	);

		if ( false === $updated ) {
			return array(
				'error'   => __( 'بروزرسانی قانون در پایگاه داده ناموفق بود.', 'synergy-role-manager' ),
				'failure' => 'db_write',
			);
		}

		RuleEngine::invalidate_rules_cache();

		return array( 'id' => $id );
	}

	public static function delete( int $id ): array {
		global $wpdb;
		$table = Database::table( 'rules' );

		$row_count = $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );

		// RESULT CONTRACT: $wpdb->delete() is false on ERROR and returns the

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

	private static function validate( array $data ): array {
		if ( empty( $data['rule_name'] ) || ! is_string( $data['rule_name'] ) ) {
			return array( 'valid' => false, 'message' => __( 'نام قانون الزامی است.', 'synergy-role-manager' ) );
		}

		if ( empty( $data['capability_key'] ) || ! is_string( $data['capability_key'] ) || ! preg_match( self::IDENTIFIER_PATTERN, $data['capability_key'] ) ) {
			return array(
				'valid'   => false,

				'message' => sprintf( __( 'کلید قابلیت نامعتبر است. فقط حروف، اعداد، نقطه، خط تیره و زیرخط مجاز است (%s).', 'synergy-role-manager' ), 'A-Z a-z 0-9 _ . -' ),
			);
		}

		if ( ProtectedTargets::is_protected_capability( (string) $data['capability_key'] ) ) {
			return array(
				'valid'   => false,

				'message' => sprintf( __( 'قابلیت محافظت‌شده %s نمی‌تواند هدف قانون باشد (جلوگیری از قفل شدن مدیران).', 'synergy-role-manager' ), sanitize_text_field( $data['capability_key'] ) ),
			);
		}

		if ( ! empty( $data['role_key'] ) ) {
			if ( ! is_string( $data['role_key'] ) || ! preg_match( self::IDENTIFIER_PATTERN, $data['role_key'] ) ) {
				return array(
					'valid'   => false,
					'message' => __( 'کلید نقش نامعتبر است.', 'synergy-role-manager' ),
				);
			}

			if ( ProtectedTargets::denies_rule_scope( $data['role_key'] ) ) {
				return array(
					'valid'   => false,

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

		// non-numeric key made `$index + 1` and the int-typed

		foreach ( array_values( $data['conditions'] ) as $index => $condition ) {
			if ( ! is_array( $condition ) ) {
				return array(
					'valid'   => false,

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
 * @param array $condition
 * @param int   $index
 * @return bool|string
 */
	private static function validate_condition( array $condition, int $index ) {
		$which = $index + 1;

		$type = $condition['type'] ?? '';
		if ( ! is_string( $type ) || ! in_array( $type, self::SUPPORTED_CONDITION_TYPES, true ) ) {
			return sprintf(

				__( 'نوع شرط نامعتبر است: %s', 'synergy-role-manager' ),
				esc_html( is_scalar( $type ) ? (string) $type : '' )
			);
		}

		$value = $condition['value'] ?? null;
		if ( ! is_array( $value ) ) {

			return sprintf( __( 'شرط شماره %d فاقد مقدار معتبر است.', 'synergy-role-manager' ), $which );
		}

		switch ( $type ) {
			case 'time':
				$has_start = ! empty( $value['start_time'] );
				$has_end   = ! empty( $value['end_time'] );
				$has_days  = ! empty( $value['days'] );

				if ( ! $has_start && ! $has_end && ! $has_days ) {

					return sprintf( __( 'شرط زمانی شماره %d خالی است؛ حداقل بازه زمانی یا روزهای هفته را مشخص کنید.', 'synergy-role-manager' ), $which );
				}

				if ( $has_start !== $has_end ) {

					return sprintf( __( 'شرط زمانی شماره %d ناقص است؛ هر دو مقدار شروع و پایان الزامی است.', 'synergy-role-manager' ), $which );
				}

				if ( $has_start && ( ! self::is_valid_hhmm( (string) $value['start_time'] ) || ! self::is_valid_hhmm( (string) $value['end_time'] ) ) ) {

					return sprintf( __( 'فرمت زمان در شرط شماره %d نامعتبر است (HH:MM).', 'synergy-role-manager' ), $which );
				}

				if ( $has_days ) {
					if ( ! is_array( $value['days'] ) ) {

						return sprintf( __( 'روزهای هفته در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
					}
					foreach ( $value['days'] as $day ) {
						$day_int = is_numeric( $day ) ? (int) $day : -1;
						if ( $day_int < 0 || $day_int > 6 ) {

							return sprintf( __( 'روزهای هفته در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
						}
					}
				}
				break;

			case 'ip':
				$mode = $value['mode'] ?? 'whitelist';
				if ( ! in_array( $mode, array( 'whitelist', 'blacklist' ), true ) ) {

					return sprintf( __( 'حالت IP در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
				}

				$ips = $value['ips'] ?? array();
				if ( ! is_array( $ips ) || empty( $ips ) ) {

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

					return sprintf( __( 'نوع شیء در شرط شماره %d پشتیبانی نمی‌شود.', 'synergy-role-manager' ), $which );
				}
				break;

			case 'user_meta':
				$meta_key = $value['meta_key'] ?? '';
				if ( ! is_string( $meta_key ) || '' === trim( $meta_key ) ) {

					return sprintf( __( 'کلید متادیتا در شرط شماره %d الزامی است.', 'synergy-role-manager' ), $which );
				}

				$operator = $value['operator'] ?? 'equals';
				if ( ! in_array( $operator, array( 'equals', 'not_equals', 'contains' ), true ) ) {

					return sprintf( __( 'عملگر متادیتا در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
				}

				if ( ! is_scalar( $value['meta_value'] ?? '' ) ) {

					return sprintf( __( 'مقدار متادیتا در شرط شماره %d نامعتبر است.', 'synergy-role-manager' ), $which );
				}
				break;
		}

		return true;
	}

	private static function is_valid_hhmm( string $value ): bool {
		return (bool) preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $value );
	}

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
