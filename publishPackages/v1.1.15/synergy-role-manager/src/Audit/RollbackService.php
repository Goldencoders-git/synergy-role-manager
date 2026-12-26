<?php
/**
 * Implements rollback of role/capability changes recorded in the audit log.
 * Scope is intentionally limited to role/capability state (per product
 * decision) - Rule Builder changes are not rolled back through this service.
 *
 * @package SynergyRoleManager\Audit
 */

namespace SynergyRoleManager\Audit;

use SynergyRoleManager\Core\OwnedRoleRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RollbackService {

	/**
	 * Rolls back a single audit log entry to its before_state.
	 *
	 * @param int $audit_id
	 * DATA-003: skipped/failed work is never reported as complete
	 * success; a partially applied bulk rollback comes back with
	 * success=false plus partial=true and the skipped role keys, and
	 * the audit entry stays unmarked (retryable).
	 *
	 * @return array{success: bool, message: string, partial?: bool, skipped?: string[]}
	 */
	public static function rollback( int $audit_id ): array {
		// LICENSE GATE: rollback is a License-Protected Feature. A direct PHP
		// invocation must be refused exactly like a REST one; the failure kind
		// maps to HTTP 403 in Rest\AuditController::rollback_status().
		if ( ! \SynergyRoleManager\Licensing\LicenseManager::is_active() ) {
			return array(
				'success' => false,
				'failure' => 'license',
				'message' => __( 'Rolling back changes requires an active RTL license.', 'synergy-role-manager' ),
			);
		}

		// DATA-010: a storage failure is NOT the same as a missing record,
		// and neither may be reported as a fabricated rollback. The
		// three-state read keeps "not found" (retryable, nothing happened)
		// separate from "audit storage unavailable" (infrastructure
		// problem; making a state decision right now would be unsafe).
		$found = AuditLogger::get_entry_status( $audit_id );

		// AUD-05: every failure carries a MACHINE-READABLE kind so the REST
		// layer can map it to the right status instead of answering 400 for
		// every outcome (a storage failure used to look like a client error).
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
		// AUD-24: create_role rows record the created generation in
		// after_state; it is passed through so the rollback can verify the
		// role it is about to delete is still that same generation.
		$result = self::apply_state( $entry['action_type'], $entry['object_type'], $entry['object_key'], $before, $after );

		if ( ! $result['success'] ) {
			return $result;
		}

		$current_user = wp_get_current_user();
		$marked = AuditLogger::mark_rolled_back( $audit_id, $current_user ? $current_user->ID : 0 );

		// DATA-004: the marking is part of the rollback's contract, not a
		// side effect. The conditional UPDATE (is_rolled_back = 0 → 1) is
		// the atomic compare-and-set that closes the check-then-act window
		// between the get_entry() early return above and this write: another
		// actor marking first makes this attempt come back 0 rows. A failed
		// write (-1) or a lost race (0) must never be reported as a complete
		// rollback — the restore itself remains in place, the entry stays
		// UNMARKED (retryable, exactly per the DATA-003 policy), no
		// 'rollback' audit event is written claiming completion, and the
		// failure is diagnosable in the PHP error log.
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

		// AUD-06: the trailing audit write is CHECKED. A failed insert never
		// flips the primary outcome (the rollback DID happen), it is reported
		// honestly as audit_logged = false and logged for diagnosis.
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
	 * AUD-24: the identity fingerprint a create_role audit row recorded for
	 * the role generation it created.
	 *
	 * New rows carry `identity_fingerprint` in after_state (written by
	 * RolesController::create_role); historical rows predate that field, so
	 * the fingerprint is derived from the recorded display name and
	 * capability map — the same derivation, so both shapes compare. A row
	 * that carries neither is un-verifiable and returns null, which the
	 * caller treats as a refusal (fail closed).
	 *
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
	 * AUD-24 (Phase 3): the generation token this audit row recorded for the
	 * role generation it created.
	 *
	 * New rows carry `generation_token` in after_state (written by
	 * RolesController::create_role from the token stamped into the role's own
	 * stored entry). Historical rows predate that field, so the ownership
	 * ledger's generation for the key's current lease is used instead — the
	 * same token the ledger stamped when it created the role. When neither
	 * exists the caller refuses (fail closed): a content match alone is not
	 * proof of generation identity.
	 *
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

	/**
	 * Applies a captured "before" state back onto the live role system,
	 * based on the type of action that was originally performed.
	 */
	private static function apply_state( string $action_type, string $object_type, string $object_key, $before_state, $after_state = null ): array {
		switch ( $action_type ) {

			case 'create_role':
				// Rollback of a role creation = remove the role.
				// AF-13 parity with MatrixController's administrator
				// protection: a historical "create_role(administrator)"-style
				// audit row (or a corrupted before/after mapping) must never
				// be able to strip the administrator role via rollback.
				if ( 'administrator' === $object_key ) {
					return array(
						'success' => false,
						'failure' => 'forbidden',
						'message' => __( 'بازگردانی تغییرات نقش مدیر کل مجاز نیست.', 'synergy-role-manager' ),
					);
				}
				// Phase 3 ownership policy (fail closed): a create_role
				// rollback REMOVES a role — ARM does that only for a role it
				// created itself and can prove through the registry. A
				// pre-policy or fabricated audit row for a core/plugin/theme
				// role must never be able to delete it.
				//
				// DATA-004 retry path: a rollback whose MARKING failed has
				// already consumed the lease (role removed + released). The
				// goal state (role absent, provably OUR former role via
				// was_owned) legitimately holds; refusing that retry would
				// leave an unmarkable entry forever. A role whose absence has
				// NO registry history is still refused: absence alone is not
				// evidence ARM created it.
				if ( ! OwnedRoleRegistry::owns( $object_key )
					&& ! ( ! get_role( $object_key ) && OwnedRoleRegistry::was_owned( $object_key ) ) ) {
					return array(
						'success' => false,
						'failure' => 'forbidden',
						'message' => __( 'این نقش توسط این افزونه ساخته نشده است؛ بازگردانی تغییر آن مجاز نیست.', 'synergy-role-manager' ),
					);
				}
				if ( get_role( $object_key ) ) {
					// AUD-24: a create_role rollback must never delete a role an
					// external actor re-created under the same key after the
					// original was removed. Two independent proofs are required:
					// the recorded content fingerprint AND the generation token
					// stored on the role entry itself (see the gate below).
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

					// AUD-24 (Phase 3): content equality is NOT generation identity.
					// Require the live role entry to still carry the exact
					// generation token it was created with. Core's add_role()
					// writes a fresh entry and remove_role() unsets it, so an
					// external re-creation — even one that reproduces the name
					// and capability map byte-for-byte — has no token and is
					// refused here instead of being deleted. No expected token
					// means generation identity cannot be positively
					// established: fail closed without touching the role.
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

					// DATA-003: remove_role() reports nothing - verify the
					// removal actually took effect before claiming success.
					if ( get_role( $object_key ) ) {
						return array(
							'success' => false,
							'failure' => 'storage',
							'message' => __( 'حذف نقش پس از بازگردانی تأیید نشد؛ نقش همچنان موجود است.', 'synergy-role-manager' ),
						);
					}
				}

				// DATA-003: the goal state (role absent) holds in both cases -
				// the removal above, or a role that was already gone (e.g.
				// removed by another actor after this audit row was written).
				// That second path is an idempotent completion, not a hidden
				// failure: resurrecting a role just to delete it again would
				// be destructive theater. Releasing the ownership record is
				// correct hygiene in both cases - the registry must not keep
				// a lease on a role that does not exist.
				OwnedRoleRegistry::unregister( $object_key );
				return array( 'success' => true, 'message' => '' );

			case 'delete_role':
				// Rollback of a role deletion = recreate it with its original caps.
				// Phase 3 ownership policy (fail closed): recreating a role is
				// legitimate ONLY when the registry can prove the role was
				// ARM-owned before deletion (was_owned follows the released
				// history written by RolesController::delete_role). A
				// historical delete of somebody else's role cannot be undone
				// into a fresh ARM-owned role.
				if ( ! OwnedRoleRegistry::was_owned( $object_key ) ) {
					return array(
						'success' => false,
						'failure' => 'forbidden',
						'message' => __( 'این نقش توسط این افزونه ساخته نشده است؛ بازگردانی تغییر آن مجاز نیست.', 'synergy-role-manager' ),
					);
				}
				// DATA-003: every outcome below is explicit - the audit entry
				// may only be marked rolled back when the before_state was
				// fully restored.
				if ( ! is_array( $before_state ) ) {
					return array(
						'success' => false,
						'message' => __( 'داده بازگردانی نامعتبر است.', 'synergy-role-manager' ),
					);
				}
				if ( get_role( $object_key ) ) {
					// DATA-003: a role with this key already exists. It is NOT the
					// role this rollback deleted - it may have been recreated by
					// another actor. Restoring "over" it would mean a destructive
					// overwrite of a role ARM did not create in this operation,
					// so fail without touching it and without claiming ownership
					// of it. The released history stays intact (retryable).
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
				// DATA-016: normalize every stored grant to a REAL boolean before
				// handing it to add_role(). A legacy/imported/corrupted audit row
				// may carry "false"/"no" strings, and WordPress treats any
				// non-empty string other than "0" as a GRANT (! empty()), so
				// restoring the raw value would recreate the role with a
				// capability it never had.
				foreach ( $capabilities as $cap_key => $cap_granted ) {
					$capabilities[ $cap_key ] = self::normalize_capability_grant( $cap_granted );
				}
				$created = add_role( $object_key, $display_name, $capabilities );

				// OWN-002: ownership may be claimed only when THIS call
				// verifiably created the role. WordPress returns null when
				// add_role() refuses (e.g. a racing writer recreated the key
				// between the pre-check above and this call, or the roles
				// option write failed). Treating null as success would let ARM
				// register ownership of a role it did not create. Fail closed:
				// the live role - whoever owns it - is left untouched, and the
				// released history stays available for a later retry.
				if ( null === $created ) {
					return array(
						'success' => false,
						'failure' => 'storage',
						'message' => __( 'بازگردانی حذف نقش ناموفق بود؛ ایجاد دوبارهٔ نقش در وردپرس انجام نشد و مالکیت ثبت نگردید.', 'synergy-role-manager' ),
					);
				}

				// The recreated role is ARM-owned again (a fresh lease,
				// exactly like create_role would establish).
				OwnedRoleRegistry::register( $object_key, (string) $display_name );
				// AUD-24: and it gets a FRESH generation, because this call
				// created a new role entry. Best-effort: if the token cannot
				// be established the restore still succeeded (the role exists
				// and is owned); what it loses is the ability to prove this
				// generation later, so any create_role rollback for it will
				// fail closed rather than delete a role it cannot identify.
				OwnedRoleRegistry::establish_generation( $object_key );
				return array( 'success' => true, 'message' => '' );

			case 'add_capability':
			case 'remove_capability':
			case 'bulk_update_matrix':
				// before_state for these is expected to be: { role_key: { cap_key: bool, ... }, ... }
				// or for a single-cap change: { role_key: string, cap_key: string, granted: bool|null }
				return self::restore_capability_state( $object_type, $object_key, $before_state );

			case 'update_role_caps':
				// before_state: { capabilities: { cap_key: bool|null, ... } } where
				// null means "cap was NOT present on the role before". Restore
				// EXACTLY the caps this entry claims to have changed - grants,
				// revocations, AND removals - so rollback restores the complete
				// state the audit record describes (not a partial one).
				// Never touch the administrator role (protected).
				if ( 'administrator' === $object_key ) {
					return array(
						'success' => false,
						'failure' => 'forbidden',
						'message' => __( 'بازگردانی تغییرات نقش مدیر کل مجاز نیست.', 'synergy-role-manager' ),
					);
				}
				// Phase 3 ownership policy (fail closed): rollback writes
				// capabilities only on roles ARM created (registry-proven).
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
						// Cap did not exist on the role before the change: remove it.
						$role->remove_cap( (string) $cap_key );
					} else {
							// DATA-016: never trust string truthiness on restored data
						// ("false"/"no" are non-empty strings and would GRANT a
						// capability that was denied before the change).
						$role->add_cap( (string) $cap_key, self::normalize_capability_grant( $previous ) );
					}
				}
				return array( 'success' => true, 'message' => '' );

			case 'rename_role':
				// DATA-003: a rename rollback without the captured previous
				// name cannot restore anything - report failure instead of a
				// silent no-op "success".
				if ( ! is_array( $before_state ) || ! isset( $before_state['display_name'] ) || ! is_string( $before_state['display_name'] ) || '' === $before_state['display_name'] ) {
					return array(
						'success' => false,
						'message' => __( 'داده بازگردانی نامعتبر است.', 'synergy-role-manager' ),
					);
				}
				// Phase 3 ownership policy (fail closed): a rename writes
				// role state - only registry-proven ARM-owned roles may be
				// renamed through rollback.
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
					// DATA-003: a rename cannot be restored onto a role that
					// no longer exists - report failure instead of silently
					// skipping the write.
					return array(
						'success' => false,
						'message' => __( 'نقش مورد نظر یافت نشد.', 'synergy-role-manager' ),
					);
				}
				if ( $roles->role_names[ $object_key ] !== $before_state['display_name'] ) {
					$roles->roles[ $object_key ]['name'] = $before_state['display_name'];
					$roles->role_names[ $object_key ]    = $before_state['display_name'];
					if ( ! update_option( $roles->role_key, $roles->roles ) ) {
						// DATA-003: the display name lives in the roles
						// option - a failed write means the restoration did
						// not happen.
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
						/* translators: %s: action type */
						__( 'نوع عملیات "%s" برای بازگردانی پشتیبانی نمی‌شود.', 'synergy-role-manager' ),
						$action_type
					),
				);
		}
	}

	/**
	 * Restores capability grant/revoke state for a role based on a captured
	 * before_state payload.
	 */
	private static function restore_capability_state( string $object_type, string $object_key, $before_state ): array {
		if ( ! is_array( $before_state ) ) {
			return array( 'success' => false, 'message' => __( 'داده بازگردانی نامعتبر است.', 'synergy-role-manager' ) );
		}

		// Single capability change format: { role: 'editor', cap: 'edit_x', had_cap: true|false|null }
		if ( isset( $before_state['role'], $before_state['cap'] ) ) {
			// AF-13 parity: the administrator role is protected in the
			// update_role_caps rollback path and in the permission matrix —
			// a historical/single-cap audit row must not be able to add,
			// re-grant, or strip administrator capabilities either.
			if ( 'administrator' === $before_state['role'] ) {
				return array(
					'success' => false,
					'failure' => 'forbidden',
					'message' => __( 'بازگردانی تغییرات نقش مدیر کل مجاز نیست.', 'synergy-role-manager' ),
				);
			}

			// Phase 3 ownership policy (fail closed).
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

			// DATA-016: the captured previous value is mandatory. Treating a
			// missing had_cap as NULL silently REMOVED the capability (a
			// destructive write driven by incomplete audit data) and emitted an
			// undefined-key warning. Incomplete state is reported, not guessed.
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

		// Bulk matrix change format: { 'editor': { 'edit_posts': true, ... }, 'author': { ... } }
		// Fail closed for the whole batch when ANY row targets
		// administrator (a half-applied rollback is worse than none).
		if ( isset( $before_state['administrator'] ) ) {
			return array(
				'success' => false,
				'failure' => 'forbidden',
				'message' => __( 'بازگردانی تغییرات نقش مدیر کل مجاز نیست.', 'synergy-role-manager' ),
			);
		}

		// Phase 3 ownership policy: the WHOLE batch is denied when any row
		// targets a role the registry cannot prove ARM-owned (same
		// half-applied-rollback reasoning as the administrator check above).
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
				// DATA-003: record the skip - never silently pretend an
				// unrestorable role was restored.
				$skipped[] = $role_key;
				continue;
			}
			foreach ( $caps as $cap_key => $granted ) {
				if ( null === $granted ) {
					$role->remove_cap( $cap_key );
				} else {
					// DATA-016: same strict normalization as the other restore
					// branches - a stored "0"/"false" string is a REVOKE, never a
					// grant, and an unreadable value fails closed (no grant).
					$role->add_cap( $cap_key, self::normalize_capability_grant( $granted ) );
				}
			}
		}

		// DATA-003: partial application is not complete success. The
		// entry stays unmarked (retryable) and the unrestorable roles
		// are named in the response so the operator sees exactly what
		// did not restore.
		if ( ! empty( $skipped ) ) {
			return array(
				'success' => false,
				'partial' => true,
				'skipped' => $skipped,
				'message' => sprintf(
					/* translators: %s: comma-separated list of role keys that could not be restored. */
					__( 'بازگردانی برای همهٔ نقش‌ها کامل نشد؛ نقش‌های بازگردانی‌نشده: %s', 'synergy-role-manager' ),
					implode( ', ', $skipped )
				),
			);
		}

		return array( 'success' => true, 'message' => '' );
	}

	/**
	 * Normalizes a captured capability value to a real boolean before it is
	 * written back through add_cap()/add_role().
	 *
	 * Audit state normally holds real booleans (or null, meaning "the role did
	 * not have the capability"), but legacy, imported or corrupted rows may
	 * carry strings. PHP/WORD-PRESS TRUTHINESS IS NOT A GRANT: any non-empty
	 * string other than "0" (e.g. "false", "no") is truthy, so (bool) and
	 * WP's ! empty() would treat it as granted. Only the explicit affirmative
	 * representations are a grant; anything unreadable fails CLOSED
	 * (revoked), never open.
	 *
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
