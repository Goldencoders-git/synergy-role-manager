<?php
/**
 * Role Lifecycle Management.
 *
 * A time-limited role assignment is NOT a rule condition. The Rule Builder
 * answers "when is this rule active"; this service answers "how long does this
 * user keep this role".
 *
 * Design decisions (each one is deliberate):
 *
 *  - Expiration is processed by WP-Cron (`arm_role_lifecycle_sweep`, hourly)
 *    AND by a manual sweep. WP-Cron is not a real clock: it runs when the
 *    site receives a request and WP-Cron processes the due events. A role
 *    therefore stays assigned until the NEXT sweep that runs after its
 *    expiration time - typically within one hour, longer on a site with no
 *    traffic. This is never reported as exact-time removal. What IS exact
 *    is the decision: the assignment is due at its stored (UTC) time, so a
 *    late sweep removes the role because it is already expired, not because
 *    the sweep happened.
 *  - Duplicate execution is prevented in the database: an expiry is applied
 *    only by the worker whose conditional UPDATE ('active' -> 'expired')
 *    changes exactly one row. A MySQL advisory lock additionally keeps two
 *    concurrent sweeps from scanning and mutating the same batch.
 	 *  - Expiration removes ONLY the managed role, and only when this
	 *    assignment is the reason the user holds it. A role the user already
	 *    held before the assignment, or a role another live assignment is
	 *    still responsible for, is kept.
 *  - The alternative "restore previous roles" behavior is opt-in and refuses
 *    to run when somebody changed the user's roles after the grant; it then
 *    falls back to removing only the managed role and records why.
 *  - All stored times are UTC. Input dates are interpreted in the site
 *    timezone (Settings > General) and converted once, at write time.
 *
 * @package SynergyRoleManager\Lifecycle
 */

namespace SynergyRoleManager\Lifecycle;

use SynergyRoleManager\Core\ProtectedTargets;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RoleLifecycleService {

	/** Cron hook that applies expired assignments. */
	const HOOK_SWEEP = 'arm_role_lifecycle_sweep';

	/** Option: what happens to the role when an assignment expires. */
	const OPTION_BEHAVIOR = 'arm_lifecycle_expiration_behavior';

	/** Option: how many days before expiry an assignment is "expiring". */
	const OPTION_EXPIRING_DAYS = 'arm_lifecycle_expiring_days';

	/** Behavior value: remove only the managed role (default). */
	const BEHAVIOR_REMOVE = 'remove_role';

	/** Behavior value: restore the role set captured at grant time. */
	const BEHAVIOR_RESTORE = 'restore_previous';

	/** Advisory lock name for the sweep. */
	const LOCK_NAME = 'arm_role_lifecycle_sweep';

	/** Safety cap per sweep. */
	const SWEEP_BATCH = 200;

	/**
	 * Registers the cron handler and makes sure the event exists.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( self::HOOK_SWEEP, array( __CLASS__, 'run_sweep' ) );

		if ( ! wp_next_scheduled( self::HOOK_SWEEP ) ) {
			// First run shortly after activation, then hourly. Hourly is
			// frequent enough that an expiration is applied within an hour
			// without depending on front-end traffic.
			wp_schedule_event( time() + 300, 'hourly', self::HOOK_SWEEP );
		}
	}

	/**
	 * Removes the scheduled sweep (deactivation).
	 *
	 * @return void
	 */
	public static function unschedule(): void {
		if ( function_exists( 'wp_unschedule_hook' ) ) {
			wp_unschedule_hook( self::HOOK_SWEEP );
		}
	}

	/**
	 * Cron callback.
	 *
	 * @return array Sweep counters.
	 */
	public static function run_sweep(): array {
		return self::process_expired();
	}

	// -----------------------------------------------------------------
	// Settings
	// -----------------------------------------------------------------

	/**
	 * @return string Configured expiration behavior.
	 */
	public static function behavior(): string {
		$value = (string) get_option( self::OPTION_BEHAVIOR, self::BEHAVIOR_REMOVE );
		return in_array( $value, array( self::BEHAVIOR_REMOVE, self::BEHAVIOR_RESTORE ), true )
			? $value
			: self::BEHAVIOR_REMOVE;
	}

	/**
	 * @return int Days before expiry that count as "expiring".
	 */
	public static function expiring_days(): int {
		$value = (int) get_option( self::OPTION_EXPIRING_DAYS, 7 );
		return max( 0, min( 90, $value ) );
	}

	// -----------------------------------------------------------------
	// Assign / renew / cancel
	// -----------------------------------------------------------------

	/**
	 * Creates a time-limited assignment.
	 *
	 * The assignable role set is every registered role EXCEPT the protected
	 * administrator role (`ProtectedTargets::ADMIN_ROLE`): lifecycle flows
	 * may never grant (or later expire/cancel) administrator access. The
	 * acting user must also hold `promote_users`.
	 *
	 * @param array $data user_id, role_key, duration_days OR expires_at.
	 * @return array{success:bool,error?:string,id?:int,expires_at?:string}
	 */
	public static function assign( array $data ): array {
		$user_id  = isset( $data['user_id'] ) ? (int) $data['user_id'] : 0;
		$role_key = isset( $data['role_key'] ) ? (string) $data['role_key'] : '';

		$user = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user ) {
			return array( 'success' => false, 'error' => 'invalid_user' );
		}

		if ( ! self::is_valid_role_key( $role_key ) || ! get_role( $role_key ) ) {
			return array( 'success' => false, 'error' => 'invalid_role' );
		}

		if ( ProtectedTargets::is_protected_role( $role_key ) ) {
			return array( 'success' => false, 'error' => 'protected_role' );
		}

		if ( ! self::actor_can_promote() ) {
			return array( 'success' => false, 'error' => 'forbidden' );
		}

		$expires_at = self::resolve_expiry( $data );
		if ( null === $expires_at ) {
			return array( 'success' => false, 'error' => 'invalid_expiry' );
		}

		if ( RoleLifecycleRepository::has_active( $user_id, $role_key ) ) {
			return array( 'success' => false, 'error' => 'already_assigned' );
		}

		$previous_roles = self::user_roles( $user_id );

		$created = RoleLifecycleRepository::create(
			array(
				'user_id'        => $user_id,
				'role_key'       => $role_key,
				'expires_at'     => $expires_at,
				'previous_roles' => $previous_roles,
				'granted_by'     => get_current_user_id(),
			)
		);

		if ( isset( $created['error'] ) ) {
			return array( 'success' => false, 'error' => 'db_write' );
		}

		// The role is granted only after the assignment row exists: an
		// unwritten assignment would grant access with nothing to expire it.
		if ( ! self::add_role( $user_id, $role_key ) ) {
			// SRM-1115-010: compensating cleanup — a failed grant must not
			// leave an active orphan row (it would later try to expire a role
			// that was never granted and block a retry as already_assigned).
			$cleaned = RoleLifecycleRepository::delete( (int) $created['id'] );
			if ( ! $cleaned ) {
				// Last-resort compensating transition: mark the orphan
				// cancelled so the sweep never processes it. Log the failed
				// physical delete for the operator.
				$marked = RoleLifecycleRepository::update_where(
					(int) $created['id'],
					array(
						'status'        => 'cancelled',
						'last_event_at' => gmdate( 'Y-m-d H:i:s' ),
					),
					array( 'status' => 'active' )
				);
				if ( false === $marked || 0 === $marked ) {
					error_log( 'ARM lifecycle: failed to clean up assignment row ' . (int) $created['id'] . ' after a failed role grant.' );
				}
			}

			return array( 'success' => false, 'error' => 'user_update_failed' );
		}

		RoleLifecycleRepository::add_event(
			array(
				'lifecycle_id' => (int) $created['id'],
				'user_id'      => $user_id,
				'role_key'     => $role_key,
				'event_type'   => 'assigned',
				'detail'       => wp_json_encode(
					array(
						'expires_at'     => $expires_at,
						'previous_roles' => $previous_roles,
					)
				),
				'actor_id'     => get_current_user_id(),
			)
		);

		return array(
			'success'    => true,
			'id'         => (int) $created['id'],
			'expires_at' => $expires_at,
		);
	}

	/**
	 * Extends an existing assignment.
	 *
	 * The new expiry is computed from the current expiry when it is still in
	 * the future (an early renewal extends the original term), and from now
	 * when it has already passed (a late renewal gives a fresh term).
	 *
	 * @param int   $id         Assignment ID.
	 * @param array $data       duration_days OR expires_at.
	 * @return array{success:bool,error?:string,expires_at?:string}
	 */
	public static function renew( int $id, array $data ): array {
		if ( ! self::actor_can_promote() ) {
			return array( 'success' => false, 'error' => 'forbidden' );
		}

		$row = RoleLifecycleRepository::find( $id );
		if ( ! $row ) {
			return array( 'success' => false, 'error' => 'not_found' );
		}

		if ( ProtectedTargets::is_protected_role( (string) $row['role_key'] ) ) {
			return array( 'success' => false, 'error' => 'protected_role' );
		}

		if ( 'active' !== (string) $row['status'] ) {
			return array( 'success' => false, 'error' => 'not_active' );
		}

		$base = max( time(), (int) strtotime( (string) $row['expires_at'] . ' UTC' ) );
		$expires_at = self::resolve_expiry( $data, $base );
		if ( null === $expires_at ) {
			return array( 'success' => false, 'error' => 'invalid_expiry' );
		}

		// SRM-1115-010: compare-and-set on the row state that was read. A
		// concurrent renew/cancel/expire changes status, expires_at or
		// renewal_count and makes this update affect zero rows (conflict),
		// instead of silently clobbering the other transition.
		$written = RoleLifecycleRepository::update_where(
			$id,
			array(
				'expires_at'    => $expires_at,
				'renewal_count' => (int) $row['renewal_count'] + 1,
				'last_event_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array(
				'status'        => 'active',
				'expires_at'    => (string) $row['expires_at'],
				'renewal_count' => (int) ( $row['renewal_count'] ?? 0 ),
			)
		);

		if ( false === $written ) {
			return array( 'success' => false, 'error' => 'db_write' );
		}

		if ( 0 === $written ) {
			$fresh = RoleLifecycleRepository::find( $id );
			if ( ! $fresh || 'active' !== (string) $fresh['status'] ) {
				return array( 'success' => false, 'error' => 'not_active' );
			}

			return array( 'success' => false, 'error' => 'conflict' );
		}

		RoleLifecycleRepository::add_event(
			array(
				'lifecycle_id' => $id,
				'user_id'      => (int) $row['user_id'],
				'role_key'     => (string) $row['role_key'],
				'event_type'   => 'renewed',
				'detail'       => wp_json_encode(
					array(
						'from' => (string) $row['expires_at'],
						'to'   => $expires_at,
					)
				),
				'actor_id'     => get_current_user_id(),
			)
		);

		return array( 'success' => true, 'expires_at' => $expires_at );
	}

	/**
	 * Cancels an assignment and removes the managed role, unless the user
	 * already held it or another live assignment covers it.
	 *
	 * @param int $id Assignment ID.
	 * @return array{success:bool,error?:string}
	 */
	public static function cancel( int $id ): array {
		if ( ! self::actor_can_promote() ) {
			return array( 'success' => false, 'error' => 'forbidden' );
		}

		$row = RoleLifecycleRepository::find( $id );
		if ( ! $row ) {
			return array( 'success' => false, 'error' => 'not_found' );
		}

		if ( 'active' !== (string) $row['status'] ) {
			return array( 'success' => false, 'error' => 'not_active' );
		}

		// SRM-1115-010: atomic active -> cancelled transition. Only the worker
		// that wins this conditional update may touch the user's roles.
		$written = RoleLifecycleRepository::update_where(
			$id,
			array(
				'status'        => 'cancelled',
				'last_event_at' => gmdate( 'Y-m-d H:i:s' ),
			),
			array( 'status' => 'active' )
		);

		if ( false === $written ) {
			return array( 'success' => false, 'error' => 'db_write' );
		}

		if ( 0 === $written ) {
			$fresh = RoleLifecycleRepository::find( $id );
			if ( ! $fresh || 'active' !== (string) $fresh['status'] ) {
				return array( 'success' => false, 'error' => 'not_active' );
			}

			return array( 'success' => false, 'error' => 'conflict' );
		}

		// Cancellation is an explicit administrator decision, so it removes
		// only the managed role - exactly like the default expiration
		// behavior - and never rewrites unrelated roles. The same two guards
		// as expiration apply: the user may have held the role independently,
		// or another live assignment may still cover it. Protected roles are
		// never removed (SRM-1115-009).
		$keep = self::keep_reason(
			$id,
			(int) $row['user_id'],
			(string) $row['role_key'],
			self::decode_roles( (string) ( $row['previous_roles_json'] ?? '' ) )
		);

		if ( null !== $keep ) {
			RoleLifecycleRepository::add_event(
				array(
					'lifecycle_id' => $id,
					'user_id'      => (int) $row['user_id'],
					'role_key'     => (string) $row['role_key'],
					'event_type'   => 'cancelled',
					'detail'       => wp_json_encode(
						array( 'role_kept' => $keep, 'role_removed' => false )
					),
					'actor_id'     => get_current_user_id(),
				)
			);

			return array( 'success' => true, 'role_removed' => false, 'role_kept' => $keep );
		}

		$removed = self::remove_role( (int) $row['user_id'], (string) $row['role_key'] );

		if ( ! $removed ) {
			// SRM-1115-010: a failed role removal is never reported as
			// success. Release the row back to active so the administrator
			// can retry the cancel against the still-granted role.
			$reverted = RoleLifecycleRepository::update_where(
				$id,
				array(
					'status'        => 'active',
					'last_event_at' => gmdate( 'Y-m-d H:i:s' ),
				),
				array( 'status' => 'cancelled' )
			);

			RoleLifecycleRepository::add_event(
				array(
					'lifecycle_id' => $id,
					'user_id'      => (int) $row['user_id'],
					'role_key'     => (string) $row['role_key'],
					'event_type'   => 'cancel_failed',
					'detail'       => wp_json_encode(
						array(
							'failure'    => 'role_remove_failed',
							'role_kept'  => true,
							'reverted'   => false !== $reverted && 0 !== $reverted,
						)
					),
					'actor_id'     => get_current_user_id(),
				)
			);

			if ( false === $reverted || 0 === $reverted ) {
				error_log( 'ARM lifecycle: role removal failed and assignment ' . $id . ' could not be released back to active.' );
			}

			return array( 'success' => false, 'error' => 'role_remove_failed', 'role_removed' => false );
		}

		RoleLifecycleRepository::add_event(
			array(
				'lifecycle_id' => $id,
				'user_id'      => (int) $row['user_id'],
				'role_key'     => (string) $row['role_key'],
				'event_type'   => 'cancelled',
				'detail'       => wp_json_encode( array( 'role_removed' => true ) ),
				'actor_id'     => get_current_user_id(),
			)
		);

		return array( 'success' => true, 'role_removed' => true, 'role_kept' => null );
	}

	// -----------------------------------------------------------------
	// Expiration processing
	// -----------------------------------------------------------------

	/**
	 * Applies every expired assignment that is due.
	 *
	 * Runs from WP-Cron (hourly) or from the manual sweep. WP-Cron is
	 * request-driven, so the run can be late; lateness changes WHEN the role
	 * is removed, never WHETHER it is due. Each processed row records one
	 * event, so a second run (or a manual run after a cron run) changes
	 * nothing and adds nothing.
	 *
	 * @param int|null $now Timestamp override (tests); null = now.
	 * @return array{processed:int,expired:int,restored:int,skipped:int,failed:int,locked:bool}
	 */
	public static function process_expired( ?int $now = null ): array {
		$counters = array(
			'processed' => 0,
			'expired'   => 0,
			'restored'  => 0,
			'skipped'   => 0,
			'failed'    => 0,
			'locked'    => false,
		);

		if ( ! self::acquire_lock() ) {
			$counters['locked'] = true;
			return $counters;
		}

		try {
			$now_utc = gmdate( 'Y-m-d H:i:s', null === $now ? time() : $now );
			$due     = RoleLifecycleRepository::due( $now_utc, self::SWEEP_BATCH );

			foreach ( $due as $row ) {
				++$counters['processed'];

				$id = (int) $row['id'];

				// Duplicate-execution + expiry guard: the claim re-checks
				// `status = 'active' AND expires_at <= $now_utc`, so a renewal
				// or cancel between due() and claim() loses this claim, and a
				// storage error is reported as failed rather than skipped.
				$claim = RoleLifecycleRepository::claim( $id, $now_utc );
				if ( false === $claim ) {
					++$counters['failed'];
					continue;
				}
				if ( 1 !== $claim ) {
					++$counters['skipped'];
					continue;
				}

				$outcome = self::apply_expiration( $row );

				if ( 'restored' === $outcome ) {
					++$counters['restored'];
				} elseif ( 'failed' === $outcome ) {
					++$counters['failed'];
					// Give the assignment back so the next sweep retries it.
					if ( ! RoleLifecycleRepository::release_claim( $id ) ) {
						error_log( 'ARM lifecycle: failed to release claim for assignment ' . $id . ' after an expiration failure.' );
					}
				} else {
					++$counters['expired'];
				}
			}
		} finally {
			self::release_lock();
		}

		return $counters;
	}

	/**
	 * Applies the configured expiration behavior to one claimed row.
	 *
	 * @param array $row Assignment row.
	 * @return string 'expired' | 'restored' | 'failed'
	 */
	private static function apply_expiration( array $row ): string {
		$id       = (int) $row['id'];
		$user_id  = (int) $row['user_id'];
		$role_key = (string) $row['role_key'];

		if ( ! get_userdata( $user_id ) ) {
			self::record_expiry_event( $id, $user_id, $role_key, 'expired', 'user_missing' );
			return 'expired';
		}

		$current  = self::user_roles( $user_id );
		$previous = self::decode_roles( (string) ( $row['previous_roles_json'] ?? '' ) );
		$behavior = self::behavior();

		// Two cases where this expiry must NOT remove the role: the user
		// already held it before the assignment, or another live assignment
		// is still responsible for it. Both are recorded, never silent.
		$keep = self::keep_reason( $id, $user_id, $role_key, $previous );

		if ( null !== $keep ) {
			self::record_expiry_event(
				$id,
				$user_id,
				$role_key,
				'expired',
				wp_json_encode(
					array(
						'behavior'            => $behavior,
						'role_kept'           => $keep,
						'role_removed'        => false,
						'unrelated_preserved' => true,
					)
				)
			);
			return 'expired';
		}

		if ( self::BEHAVIOR_RESTORE === $behavior && array() !== $previous ) {
			$expected = $previous;
			if ( ! in_array( $role_key, $expected, true ) ) {
				$expected[] = $role_key;
			}

			$current_sorted  = $current;
			$expected_sorted = $expected;
			sort( $current_sorted );
			sort( $expected_sorted );

			if ( $current_sorted === $expected_sorted ) {
				if ( ! self::set_roles( $user_id, $previous ) ) {
					self::record_failure_event( $id, $user_id, $role_key, 'restore_failed' );
					return 'failed';
				}

				self::record_expiry_event(
					$id,
					$user_id,
					$role_key,
					'restored',
					wp_json_encode( array( 'restored_roles' => $previous ) )
				);
				return 'restored';
			}

			// Somebody changed the role set after the grant. Restoring would
			// overwrite that legitimate change, so only the managed role is
			// removed and the reason is recorded.
			$removed = self::remove_role( $user_id, $role_key );
			if ( ! $removed ) {
				self::record_failure_event(
					$id,
					$user_id,
					$role_key,
					'role_remove_failed',
					array( 'restore_skipped' => 'roles_changed_since_assignment' )
				);
				return 'failed';
			}

			self::record_expiry_event(
				$id,
				$user_id,
				$role_key,
				'expired',
				wp_json_encode(
					array(
						'behavior'             => $behavior,
						'restore_skipped'      => 'roles_changed_since_assignment',
						'role_removed'         => true,
						'unrelated_preserved'  => true,
					)
				)
			);
			return 'expired';
		}

		$removed = self::remove_role( $user_id, $role_key );
		if ( ! $removed ) {
			// SRM-1115-010: never mark an assignment expired (and consume its
			// claim) while the managed role could not be removed. Release the
			// claim so the next sweep retries.
			self::record_failure_event( $id, $user_id, $role_key, 'role_remove_failed' );
			return 'failed';
		}

		self::record_expiry_event(
			$id,
			$user_id,
			$role_key,
			'expired',
			wp_json_encode(
				array(
					'behavior'            => $behavior,
					'role_removed'        => true,
					'unrelated_preserved' => true,
				)
			)
		);

		return 'expired';
	}

	/**
	 * Records a failed expiration attempt (the row is released back to
	 * active for retry; this event preserves the failure evidence).
	 *
	 * @param int    $id       Assignment ID.
	 * @param int    $user_id  User ID.
	 * @param string $role_key Role key.
	 * @param string $reason   Failure reason.
	 * @param array  $extra    Extra detail.
	 * @return void
	 */
	private static function record_failure_event( int $id, int $user_id, string $role_key, string $reason, array $extra = array() ): void {
		RoleLifecycleRepository::add_event(
			array(
				'lifecycle_id' => $id,
				'user_id'      => $user_id,
				'role_key'     => $role_key,
				'event_type'   => 'expiration_failed',
				'detail'       => wp_json_encode( array_merge( array( 'failure' => $reason ), $extra ) ),
				'actor_id'     => 0,
			)
		);
	}

	/**
	 * Why this assignment may not remove the role at all (null = it may).
	 *
	 * Checked BEFORE any behavior runs, because a restore would also drop a
	 * role that is not this assignment's to remove.
	 *
	 * @param int    $id       Assignment being expired.
	 * @param int    $user_id  User ID.
	 * @param string $role_key Role key.
	 * @param array  $previous Role set captured at grant time.
	 * @return string|null 'preexisting_role' | 'overlapping_active_assignment' | null
	 */
	private static function keep_reason( int $id, int $user_id, string $role_key, array $previous ): ?string {
		if ( ProtectedTargets::is_protected_role( $role_key ) ) {
			return 'protected_role';
		}

		if ( in_array( $role_key, $previous, true ) ) {
			return 'preexisting_role';
		}

		if ( RoleLifecycleRepository::has_other_active( $user_id, $role_key, $id ) ) {
			return 'overlapping_active_assignment';
		}

		return null;
	}

	/**
	 * @param int    $id       Assignment ID.
	 * @param int    $user_id  User ID.
	 * @param string $role_key Role key.
	 * @param string $type     Event type.
	 * @param string $detail   Detail payload.
	 * @return void
	 */
	private static function record_expiry_event( int $id, int $user_id, string $role_key, string $type, string $detail ): void {
		RoleLifecycleRepository::add_event(
			array(
				'lifecycle_id' => $id,
				'user_id'      => $user_id,
				'role_key'     => $role_key,
				'event_type'   => $type,
				'detail'       => $detail,
				'actor_id'     => 0,
			)
		);
	}

	// -----------------------------------------------------------------
	// Reading
	// -----------------------------------------------------------------

	/**
	 * Assignment list with a derived, human-readable status.
	 *
	 * @param array $args Optional filters.
	 * @return array<int,array>
	 */
	public static function list_assignments( array $args = array() ): array {
		$rows = RoleLifecycleRepository::all( $args );

		$out = array();
		foreach ( $rows as $row ) {
			$out[] = self::present( $row );
		}

		return $out;
	}

	/**
	 * Normalizes a stored row for the API and the UI.
	 *
	 * @param array      $row Assignment row.
	 * @param int|null   $now Timestamp override.
	 * @return array
	 */
	public static function present( array $row, ?int $now = null ): array {
		$now      = null === $now ? time() : $now;
		$expires  = (int) strtotime( (string) $row['expires_at'] . ' UTC' );
		$user     = get_userdata( (int) $row['user_id'] );
		$role     = get_role( (string) $row['role_key'] );
		$status   = self::status_of( $row, $now );
		$days     = $expires > $now ? (int) ceil( ( $expires - $now ) / DAY_IN_SECONDS ) : 0;

		return array(
			'id'            => (int) $row['id'],
			'user_id'       => (int) $row['user_id'],
			'user_login'    => $user ? (string) $user->user_login : '',
			'display_name'  => $user && isset( $user->display_name ) ? (string) $user->display_name : (string) ( $row['user_id'] ),
			'role_key'      => (string) $row['role_key'],
			'role_name'     => $role ? (string) $role->name : (string) $row['role_key'],
			'status'        => $status,
			'expires_at'    => (string) $row['expires_at'],
			'expires_local' => self::to_local( (string) $row['expires_at'] ),
			'days_left'     => $days,
			'renewal_count' => (int) ( $row['renewal_count'] ?? 0 ),
			'granted_at'    => (string) ( $row['granted_at'] ?? '' ),
			'granted_by'    => (int) ( $row['granted_by'] ?? 0 ),
			'previous_roles' => self::decode_roles( (string) ( $row['previous_roles_json'] ?? '' ) ),
		);
	}

	/**
	 * Derived status: cancelled > expired > expiring > active.
	 *
	 * @param array    $row Assignment row.
	 * @param int|null $now Timestamp override.
	 * @return string
	 */
	public static function status_of( array $row, ?int $now = null ): string {
		$now = null === $now ? time() : $now;

		if ( 'cancelled' === (string) $row['status'] ) {
			return 'cancelled';
		}

		$expires = (int) strtotime( (string) $row['expires_at'] . ' UTC' );

		if ( $expires <= $now ) {
			return 'expired';
		}

		$window = self::expiring_days() * DAY_IN_SECONDS;
		if ( $window > 0 && $expires <= $now + $window ) {
			return 'expiring';
		}

		return 'active';
	}

	/**
	 * Event history for one assignment, oldest first.
	 *
	 * @param int $id Assignment ID.
	 * @return array<int,array>
	 */
	public static function events( int $id ): array {
		$events = array();

		foreach ( RoleLifecycleRepository::events( $id ) as $row ) {
			$detail = json_decode( (string) ( $row['detail'] ?? '' ), true );

			$events[] = array(
				'id'         => (int) $row['id'],
				'event_type' => (string) $row['event_type'],
				'created_at' => (string) $row['created_at'],
				'detail'     => is_array( $detail ) ? $detail : (string) ( $row['detail'] ?? '' ),
				'actor_id'   => (int) ( $row['actor_id'] ?? 0 ),
			);
		}

		return $events;
	}

	/**
	 * Users available for the assignment picker.
	 *
	 * @param string $search       Optional login/display-name search.
	 * @param int    $limit        Maximum rows.
	 * @param int    $offset       Row offset (pagination).
	 * @return array<int,array>
	 */
	public static function search_users( string $search = '', int $limit = 50, int $offset = 0 ): array {
		return self::query_users( $search, $limit, $offset )['items'];
	}

	/**
	 * Paginated user picker search.
	 *
	 * SRM-1115-010: the picker previously requested a fixed 20 rows and the
	 * frontend presented them as the complete user list. This returns the
	 * page plus the total so the UI can search and paginate past 20 users.
	 *
	 * @param string $search   Login/display-name/email search.
	 * @param int    $page     1-based page number.
	 * @param int    $per_page Rows per page (1..100).
	 * @return array{items:array<int,array>,total:int,page:int,per_page:int,pages:int,has_more:bool}
	 */
	public static function search_users_page( string $search = '', int $page = 1, int $per_page = 50 ): array {
		$page     = max( 1, $page );
		$per_page = max( 1, min( 100, $per_page ) );
		$offset   = ( $page - 1 ) * $per_page;
		$result   = self::query_users( $search, $per_page, $offset );
		$total    = $result['total'];

		return array(
			'items'    => $result['items'],
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
			'pages'    => $total > 0 ? (int) ceil( $total / $per_page ) : 0,
			'has_more' => ( $offset + count( $result['items'] ) ) < $total,
		);
	}

	/**
	 * @param string $search Search text.
	 * @param int    $limit  Row limit.
	 * @param int    $offset Row offset.
	 * @return array{items:array<int,array>,total:int}
	 */
	private static function query_users( string $search, int $limit, int $offset ): array {
		$limit  = max( 1, min( 100, $limit ) );
		$offset = max( 0, $offset );

		$query = new \WP_User_Query(
			array(
				'search'         => '' !== $search ? '*' . $search . '*' : '',
				'search_columns' => array( 'user_login', 'user_email', 'display_name' ),
				'number'         => $limit,
				'offset'         => $offset,
				'count_total'    => true,
				'orderby'        => 'display_name',
				'order'          => 'ASC',
				'fields'         => array( 'ID', 'user_login', 'display_name' ),
			)
		);

		$out = array();
		foreach ( (array) $query->get_results() as $user ) {
			$out[] = array(
				'id'           => (int) $user->ID,
				'user_login'   => (string) $user->user_login,
				'display_name' => (string) $user->display_name,
			);
		}

		$total = method_exists( $query, 'get_total' ) ? (int) $query->get_total() : count( $out );

		return array(
			'items' => $out,
			'total' => max( $total, $offset + count( $out ) ),
		);
	}

	// -----------------------------------------------------------------
	// Helpers
	// -----------------------------------------------------------------

	/**
	 * Resolves a submitted duration/date into a UTC 'Y-m-d H:i:s' value.
	 *
	 * @param array    $data duration_days OR expires_at.
	 * @param int|null $base Base timestamp for duration_days (default now).
	 * @return string|null Null when the input is invalid or in the past.
	 */
	public static function resolve_expiry( array $data, ?int $base = null ): ?string {
		$base = null === $base ? time() : $base;

		if ( isset( $data['duration_days'] ) && '' !== $data['duration_days'] && null !== $data['duration_days'] ) {
			$raw = $data['duration_days'];

			// Strict contract (F-16): only whole numbers 1..3650 are accepted.
			// A previous `(int)` cast silently truncated fractions, booleans
			// and strings such as "10abc" into a valid-looking duration.
			if ( is_int( $raw ) ) {
				$days = $raw;
			} elseif ( is_string( $raw ) && 1 === preg_match( '/^\d{1,4}$/', trim( $raw ) ) ) {
				$days = (int) trim( $raw );
			} else {
				return null;
			}

			if ( $days < 1 || $days > 3650 ) {
				return null;
			}
			return gmdate( 'Y-m-d H:i:s', $base + $days * DAY_IN_SECONDS );
		}

		if ( isset( $data['expires_at'] ) && is_string( $data['expires_at'] ) && '' !== trim( $data['expires_at'] ) ) {
			$utc = self::local_to_utc( trim( $data['expires_at'] ) );
			if ( null === $utc ) {
				return null;
			}
			if ( (int) strtotime( $utc . ' UTC' ) <= $base ) {
				return null;
			}
			return $utc;
		}

		return null;
	}

	/**
	 * Converts a site-local date/time string to UTC.
	 *
	 * Accepted inputs: 'Y-m-d' (ends at 23:59:59 local time), 'Y-m-d H:i',
	 * 'Y-m-d H:i:s', 'Y-m-d\TH:i' and 'Y-m-d\TH:i:s'.
	 *
	 * @param string $input Local date/time.
	 * @return string|null UTC 'Y-m-d H:i:s', or null when unparseable.
	 */
	public static function local_to_utc( string $input ): ?string {
		$timezone = function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );

		$formats = array( 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d\TH:i:s', 'Y-m-d\TH:i', 'Y-m-d' );

		foreach ( $formats as $format ) {
			$date = \DateTimeImmutable::createFromFormat( '!' . $format, $input, $timezone );

			if ( ! $date instanceof \DateTimeImmutable || $date->format( $format ) !== $input ) {
				continue;
			}

			if ( 'Y-m-d' === $format ) {
				// "Until this date" includes the whole local day.
				$date = $date->setTime( 23, 59, 59 );
			}

			return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
		}

		return null;
	}

	/**
	 * Converts a stored UTC value to a display string in the site timezone.
	 *
	 * @param string $utc UTC 'Y-m-d H:i:s'.
	 * @return string
	 */
	public static function to_local( string $utc ): string {
		$timezone = function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
		$date     = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $utc, new \DateTimeZone( 'UTC' ) );

		if ( ! $date instanceof \DateTimeImmutable ) {
			return $utc;
		}

		return $date->setTimezone( $timezone )->format( 'Y-m-d H:i' );
	}

	/**
	 * @param string $role_key Candidate role key.
	 * @return bool
	 */
	private static function is_valid_role_key( string $role_key ): bool {
		return '' !== $role_key
			&& strlen( $role_key ) <= 191
			&& (bool) preg_match( '/^[A-Za-z0-9_.\-]+$/', $role_key );
	}

	/**
	 * Whether the acting user may grant/revoke roles through this service.
	 *
	 * The REST routes additionally require `manage_options`; this boundary
	 * check enforces WordPress's role-promotion capability even if the
	 * service is called from another entry point.
	 *
	 * @return bool
	 */
	private static function actor_can_promote(): bool {
		return function_exists( 'current_user_can' ) && current_user_can( 'promote_users' );
	}

	/**
	 * @param string $json Stored roles JSON.
	 * @return array<int,string>
	 */
	private static function decode_roles( string $json ): array {
		$decoded = json_decode( $json, true );

		if ( ! is_array( $decoded ) ) {
			return array();
		}

		return array_values( array_filter( array_map( 'strval', $decoded ), 'strlen' ) );
	}

	/**
	 * Current roles of a user, as a list.
	 *
	 * @param int $user_id User ID.
	 * @return array<int,string>
	 */
	public static function user_roles( int $user_id ): array {
		$user = get_userdata( $user_id );
		return $user ? array_values( array_map( 'strval', (array) $user->roles ) ) : array();
	}

	/**
	 * Adds one role and keeps every other role.
	 *
	 * @param int    $user_id  User ID.
	 * @param string $role_key Role key.
	 * @return bool
	 */
	private static function add_role( int $user_id, string $role_key ): bool {
		if ( ProtectedTargets::is_protected_role( $role_key ) ) {
			return false;
		}

		if ( in_array( $role_key, self::user_roles( $user_id ), true ) ) {
			return true; // Already holds it: the assignment still applies.
		}

		$user = new \WP_User( $user_id );
		if ( ! method_exists( $user, 'add_role' ) ) {
			return false;
		}

		$user->add_role( $role_key );

		return in_array( $role_key, self::user_roles( $user_id ), true );
	}

	/**
	 * Removes exactly one role and never touches the others.
	 *
	 * @param int    $user_id  User ID.
	 * @param string $role_key Role key.
	 * @return bool True when the role is no longer assigned.
	 */
	private static function remove_role( int $user_id, string $role_key ): bool {
		if ( ProtectedTargets::is_protected_role( $role_key ) ) {
			return false;
		}

		if ( ! in_array( $role_key, self::user_roles( $user_id ), true ) ) {
			return true;
		}

		$user = new \WP_User( $user_id );
		if ( ! method_exists( $user, 'remove_role' ) ) {
			return false;
		}

		$user->remove_role( $role_key );

		return ! in_array( $role_key, self::user_roles( $user_id ), true );
	}

	/**
	 * Replaces the user's role set with exactly these roles.
	 *
	 * @param int   $user_id User ID.
	 * @param array $roles   Role keys.
	 * @return bool
	 */
	private static function set_roles( int $user_id, array $roles ): bool {
		$roles = array_values( array_unique( array_map( 'strval', $roles ) ) );
		$user  = new \WP_User( $user_id );

		if ( ! method_exists( $user, 'set_role' ) ) {
			return false;
		}

		if ( array() === $roles ) {
			$user->set_role( '' );
		} else {
			$user->set_role( $roles[0] );
			foreach ( array_slice( $roles, 1 ) as $role ) {
				$user->add_role( $role );
			}
		}

		$current = self::user_roles( $user_id );
		sort( $current );
		$expected = $roles;
		sort( $expected );

		return $current === $expected;
	}

	/**
	 * @return bool True when this process holds the sweep lock.
	 */
	private static function acquire_lock(): bool {
		global $wpdb;

		$result = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 5)', self::LOCK_NAME ) );

		return null !== $result && '1' === (string) $result;
	}

	/**
	 * @return void
	 */
	private static function release_lock(): void {
		global $wpdb;

		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::LOCK_NAME ) );
	}
}
