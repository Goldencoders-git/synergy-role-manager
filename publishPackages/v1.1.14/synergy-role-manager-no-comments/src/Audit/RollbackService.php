<?php
/**
 * @package SynergyRoleManager\Audit
 */

namespace SynergyRoleManager\Audit;

use SynergyRoleManager\Core\OwnedRoleRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RollbackService {

	/**
 * @param int $audit_id
 * @return array{success: bool, message: string, partial?: bool, skipped?: string[]}
 */
	public static function rollback( int $audit_id ): array {

		$found = AuditLogger::get_entry_status( $audit_id );

		if ( 'error' === $found['status'] ) {
			return array(
				'success' => false,
				'failure' => 'storage',
				'message' => __( 'خواندن رکورد لاگ ناموفق بود؛ پیش از تلاش مجدد، وضعیت پایگاه داده را بررسی کنید.', 'synergy-role-manager' ),
			);
		}

		$entry = 'found' === $found['status'] ? $found['entry'] : null;

		if ( ! $entry ) {
			return array( 'success' => false, 'failure' => 'not_found', 'message' => __( 'رکورد لاگ یافت نشد.', 'synergy-role-manager' ) );
		}

		if ( (int) $entry['is_rolled_back'] === 1 ) {
			return array( 'success' => false, 'failure' => 'conflict', 'message' => __( 'این تغییر قبلاً بازگردانی شده است.', 'synergy-role-manager' ) );
		}

		$before = json_decode( $entry['before_state'], true );
		$after  = json_decode( (string) $entry['after_state'], true );

		$result = self::apply_state( $entry['action_type'], $entry['object_type'], $entry['object_key'], $before, $after );

		if ( ! $result['success'] ) {
			return $result;
		}

		$current_user = wp_get_current_user();
		$marked = AuditLogger::mark_rolled_back( $audit_id, $current_user ? $current_user->ID : 0 );

		if ( 1 !== $marked ) {
			error_log(
				sprintf(
					'[synergy-role-manager] RollbackService: audit entry %d was restored but could NOT be marked rolled back (mark result: %d). The entry stays retryable; no rollback event was logged.',
					$audit_id,
					$marked
				)
			);
			return array(
				'success' => false,
				'failure' => 'storage',
				'message' => __( 'بازگردانی اعمال شد اما به‌روزرسانی وضعیت رکورد ناموفق بود؛ رکورد قابل تلاش مجدد باقی مانده است. لطفاً دوباره تلاش کنید.', 'synergy-role-manager' ),
			);
		}

		$rollback_logged = AuditLogger::log(
			'rollback',
			$entry['object_type'],
			$entry['object_key'],
			json_decode( $entry['after_state'], true ),
			$before
		);

		$success = array( 'success' => true, 'message' => __( 'تغییر با موفقیت بازگردانی شد.', 'synergy-role-manager' ) );

		if ( 0 === $rollback_logged ) {
			error_log(
				sprintf(
					'[synergy-role-manager] RollbackService: audit entry %d was rolled back, but recording the rollback event itself failed. The rollback stands; the audit trail for THIS action is incomplete.',
					$audit_id
				)
			);
			$success['audit_logged'] = false;
			$success['audit_warning'] = __( 'بازگردانی انجام شد اما ثبت رویداد بازگردانی در لاگ تغییرات ناموفق بود؛ جزئیات در لاگ خطای سرور ثبت شده است.', 'synergy-role-manager' );
		}

		return $success;
	}

	/**
 * @param mixed $state Decoded after_state or before_state.
 * @return string|null
 */
	private static function expected_create_fingerprint( $state ): ?string {
		if ( ! is_array( $state ) ) {
			return null;
		}

		if ( isset( $state['identity_fingerprint'] ) && is_string( $state['identity_fingerprint'] ) && '' !== $state['identity_fingerprint'] ) {
			return $state['identity_fingerprint'];
		}

		if ( isset( $state['display_name'], $state['capabilities'] ) && is_array( $state['capabilities'] ) ) {
			return OwnedRoleRegistry::role_fingerprint( (string) $state['display_name'], $state['capabilities'] );
		}

		return null;
	}

	/**
 * @param mixed  $state    Decoded after_state or before_state.
 * @param string $role_key Role key.
 * @return string|null
 */
	private static function expected_create_generation( $state, string $role_key ): ?string {
		if ( is_array( $state ) && isset( $state['generation_token'] ) && is_string( $state['generation_token'] ) ) {
			$token = $state['generation_token'];
			if ( 1 === preg_match( OwnedRoleRegistry::GENERATION_PATTERN, $token ) ) {
				return $token;
			}
		}

		return OwnedRoleRegistry::recorded_generation( $role_key );
	}

	private static function apply_state( string $action_type, string $object_type, string $object_key, $before_state, $after_state = null ): array {
		switch ( $action_type ) {

			case 'create_role':

				if ( 'administrator' === $object_key ) {
					return array(
						'success' => false,
						'failure' => 'forbidden',
						'message' => __( 'بازگردانی تغییرات نقش مدیر کل مجاز نیست.', 'synergy-role-manager' ),
					);
				}

				if ( ! OwnedRoleRegistry::owns( $object_key )
					&& ! ( ! get_role( $object_key ) && OwnedRoleRegistry::was_owned( $object_key ) ) ) {
					return array(
						'success' => false,
						'failure' => 'forbidden',
						'message' => __( 'این نقش توسط این افزونه ساخته نشده است؛ بازگردانی تغییر آن مجاز نیست.', 'synergy-role-manager' ),
					);
				}
				if ( get_role( $object_key ) ) {

					$expected = self::expected_create_fingerprint( $after_state ) ?? self::expected_create_fingerprint( $before_state );
					if ( null === $expected ) {
						return array(
							'success' => false,
							'failure' => 'forbidden',
							'message' => __( 'این رکورد اثر انگشت شناسهٔ نقش را ندارد؛ برای جلوگیری از حذف نقشی که این افزونه نساخته، بازگردانی انجام نشد.', 'synergy-role-manager' ),
						);
					}

					$current = OwnedRoleRegistry::current_role_fingerprint( $object_key );
					if ( null === $current || ! hash_equals( $expected, (string) $current['fingerprint'] ) ) {
						return array(
							'success' => false,
							'failure' => 'conflict',
							'message' => __( 'نقش فعلی با نقشی که در این رکورد ثبت شده یکسان نیست (توسط منبع دیگری بازساخته شده است)؛ برای محافظت از آن، بازگردانی انجام نشد.', 'synergy-role-manager' ),
						);
					}

					$expected_generation = self::expected_create_generation( $after_state, $object_key )
						?? self::expected_create_generation( $before_state, $object_key );
					if ( null === $expected_generation ) {
						return array(
							'success' => false,
							'failure' => 'forbidden',
							'message' => __( 'شواهد نسل (generation) این نقش در دسترس نیست؛ برای جلوگیری از حذف نقشی که این افزونه نساخته، بازگردانی انجام نشد.', 'synergy-role-manager' ),
						);
					}

					$live_generation = OwnedRoleRegistry::current_generation( $object_key );
					if ( null === $live_generation || ! hash_equals( $expected_generation, $live_generation ) ) {
						return array(
							'success' => false,
							'failure' => 'conflict',
							'message' => __( 'نقش فعلی همان نسلی نیست که این رکورد ثبت کرده است (حتی با محتوای یکسان، توسط منبع دیگری بازساخته شده است)؛ برای محافظت از آن، بازگردانی انجام نشد.', 'synergy-role-manager' ),
						);
					}

					remove_role( $object_key );

					if ( get_role( $object_key ) ) {
						return array(
							'success' => false,
							'failure' => 'storage',
							'message' => __( 'حذف نقش پس از بازگردانی تأیید نشد؛ نقش همچنان موجود است.', 'synergy-role-manager' ),
						);
					}
				}

				OwnedRoleRegistry::unregister( $object_key );
				return array( 'success' => true, 'message' => '' );

			case 'delete_role':

				if ( ! OwnedRoleRegistry::was_owned( $object_key ) ) {
					return array(
						'success' => false,
						'failure' => 'forbidden',
						'message' => __( 'این نقش توسط این افزونه ساخته نشده است؛ بازگردانی تغییر آن مجاز نیست.', 'synergy-role-manager' ),
					);
				}

				if ( ! is_array( $before_state ) ) {
					return array(
						'success' => false,
						'message' => __( 'داده بازگردانی نامعتبر است.', 'synergy-role-manager' ),
					);
				}
				if ( get_role( $object_key ) ) {

					return array(
						'success' => false,
						'failure' => 'conflict',
						'message' => __( 'بازگردانی حذف نقش ناموفق بود؛ نقشی با همین شناسه هم‌اکنون موجود است و برای جلوگیری از بازنویسی نقش دیگران، دست‌نخورده باقی ماند.', 'synergy-role-manager' ),
					);
				}
				$display_name = $before_state['display_name'] ?? $object_key;
				$capabilities = $before_state['capabilities'] ?? array();
				if ( ! is_array( $capabilities ) ) {
					return array(
						'success' => false,
						'message' => __( 'داده بازگردانی نامعتبر است.', 'synergy-role-manager' ),
					);
				}

				foreach ( $capabilities as $cap_key => $cap_granted ) {
					$capabilities[ $cap_key ] = self::normalize_capability_grant( $cap_granted );
				}
				$created = add_role( $object_key, $display_name, $capabilities );

				if ( null === $created ) {
					return array(
						'success' => false,
						'failure' => 'storage',
						'message' => __( 'بازگردانی حذف نقش ناموفق بود؛ ایجاد دوبارهٔ نقش در وردپرس انجام نشد و مالکیت ثبت نگردید.', 'synergy-role-manager' ),
					);
				}

				OwnedRoleRegistry::register( $object_key, (string) $display_name );

				OwnedRoleRegistry::establish_generation( $object_key );
				return array( 'success' => true, 'message' => '' );

			case 'add_capability':
			case 'remove_capability':
			case 'bulk_update_matrix':

				return self::restore_capability_state( $object_type, $object_key, $before_state );

			case 'update_role_caps':

				if ( 'administrator' === $object_key ) {
					return array(
						'success' => false,
						'failure' => 'forbidden',
						'message' => __( 'بازگردانی تغییرات نقش مدیر کل مجاز نیست.', 'synergy-role-manager' ),
					);
				}

				if ( ! OwnedRoleRegistry::owns( $object_key ) ) {
					return array(
						'success' => false,
						'failure' => 'forbidden',
						'message' => __( 'این نقش توسط این افزونه ساخته نشده است؛ بازگردانی تغییر آن مجاز نیست.', 'synergy-role-manager' ),
					);
				}
				if ( ! is_array( $before_state ) || ! isset( $before_state['capabilities'] ) || ! is_array( $before_state['capabilities'] ) ) {
					return array( 'success' => false, 'message' => __( 'داده بازگردانی نامعتبر است.', 'synergy-role-manager' ) );
				}
				$role = get_role( $object_key );
				if ( ! $role ) {
					return array( 'success' => false, 'message' => __( 'نقش مورد نظر یافت نشد.', 'synergy-role-manager' ) );
				}
				foreach ( $before_state['capabilities'] as $cap_key => $previous ) {
					if ( null === $previous ) {

						$role->remove_cap( (string) $cap_key );
					} else {

						$role->add_cap( (string) $cap_key, self::normalize_capability_grant( $previous ) );
					}
				}
				return array( 'success' => true, 'message' => '' );

			case 'rename_role':

				if ( ! is_array( $before_state ) || ! isset( $before_state['display_name'] ) || ! is_string( $before_state['display_name'] ) || '' === $before_state['display_name'] ) {
					return array(
						'success' => false,
						'message' => __( 'داده بازگردانی نامعتبر است.', 'synergy-role-manager' ),
					);
				}

				if ( ! OwnedRoleRegistry::owns( $object_key ) ) {
					return array(
						'success' => false,
						'failure' => 'forbidden',
						'message' => __( 'این نقش توسط این افزونه ساخته نشده است؛ بازگردانی تغییر آن مجاز نیست.', 'synergy-role-manager' ),
					);
				}
				global $wp_roles;
				$wp_roles = null;
				$roles    = wp_roles();
				if ( ! isset( $roles->roles[ $object_key ] ) ) {

					return array(
						'success' => false,
						'message' => __( 'نقش مورد نظر یافت نشد.', 'synergy-role-manager' ),
					);
				}
				if ( $roles->role_names[ $object_key ] !== $before_state['display_name'] ) {
					$roles->roles[ $object_key ]['name'] = $before_state['display_name'];
					$roles->role_names[ $object_key ]    = $before_state['display_name'];
					if ( ! update_option( $roles->role_key, $roles->roles ) ) {

						return array(
							'success' => false,
							'failure' => 'storage',
							'message' => __( 'ثبت نام نمایشی نقش در پایگاه‌داده ناموفق بود؛ بازگردانی کامل نشد.', 'synergy-role-manager' ),
						);
					}
				}
				return array( 'success' => true, 'message' => '' );

			default:
				return array(
					'success' => false,
					'message' => sprintf(

						__( 'نوع عملیات "%s" برای بازگردانی پشتیبانی نمی‌شود.', 'synergy-role-manager' ),
						$action_type
					),
				);
		}
	}

	private static function restore_capability_state( string $object_type, string $object_key, $before_state ): array {
		if ( ! is_array( $before_state ) ) {
			return array( 'success' => false, 'message' => __( 'داده بازگردانی نامعتبر است.', 'synergy-role-manager' ) );
		}

		if ( isset( $before_state['role'], $before_state['cap'] ) ) {

			if ( 'administrator' === $before_state['role'] ) {
				return array(
					'success' => false,
					'failure' => 'forbidden',
					'message' => __( 'بازگردانی تغییرات نقش مدیر کل مجاز نیست.', 'synergy-role-manager' ),
				);
			}

			if ( ! OwnedRoleRegistry::owns( (string) $before_state['role'] ) ) {
				return array(
					'success' => false,
					'failure' => 'forbidden',
					'message' => __( 'این نقش توسط این افزونه ساخته نشده است؛ بازگردانی تغییر آن مجاز نیست.', 'synergy-role-manager' ),
				);
			}

			$role = get_role( $before_state['role'] );
			if ( ! $role ) {
				return array( 'success' => false, 'message' => __( 'نقش مورد نظر یافت نشد.', 'synergy-role-manager' ) );
			}

			if ( ! array_key_exists( 'had_cap', $before_state ) ) {
				return array( 'success' => false, 'message' => __( 'داده بازگردانی نامعتبر است.', 'synergy-role-manager' ) );
			}

			if ( null === $before_state['had_cap'] ) {
				$role->remove_cap( $before_state['cap'] );
			} else {
				$role->add_cap( $before_state['cap'], self::normalize_capability_grant( $before_state['had_cap'] ) );
			}

			return array( 'success' => true, 'message' => '' );
		}

		if ( isset( $before_state['administrator'] ) ) {
			return array(
				'success' => false,
				'failure' => 'forbidden',
				'message' => __( 'بازگردانی تغییرات نقش مدیر کل مجاز نیست.', 'synergy-role-manager' ),
			);
		}

		foreach ( $before_state as $role_key => $caps ) {
			if ( ! is_string( $role_key ) || '' === $role_key ) {
				continue;
			}
			if ( ! OwnedRoleRegistry::owns( $role_key ) ) {
				return array(
					'success' => false,
					'failure' => 'forbidden',
					'message' => __( 'این نقش توسط این افزونه ساخته نشده است؛ بازگردانی تغییر آن مجاز نیست.', 'synergy-role-manager' ),
				);
			}
		}

		$skipped = array();
		foreach ( $before_state as $role_key => $caps ) {
			$role = get_role( $role_key );
			if ( ! $role || ! is_array( $caps ) ) {

				$skipped[] = $role_key;
				continue;
			}
			foreach ( $caps as $cap_key => $granted ) {
				if ( null === $granted ) {
					$role->remove_cap( $cap_key );
				} else {

					$role->add_cap( $cap_key, self::normalize_capability_grant( $granted ) );
				}
			}
		}

		if ( ! empty( $skipped ) ) {
			return array(
				'success' => false,
				'partial' => true,
				'skipped' => $skipped,
				'message' => sprintf(

					__( 'بازگردانی برای همهٔ نقش‌ها کامل نشد؛ نقش‌های بازگردانی‌نشده: %s', 'synergy-role-manager' ),
					implode( ', ', $skipped )
				),
			);
		}

		return array( 'success' => true, 'message' => '' );
	}

	/**
 * @param mixed $value Stored capability value.
 * @return bool
 */
	private static function normalize_capability_grant( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) || is_float( $value ) ) {
			return 0 !== (int) $value;
		}
		if ( is_string( $value ) ) {
			return in_array( strtolower( trim( $value ) ), array( '1', 'true', 'yes', 'on' ), true );
		}
		return false;
	}
}
