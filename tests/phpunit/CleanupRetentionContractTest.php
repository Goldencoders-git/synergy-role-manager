<?php
/**
 * AUD-12 — retention cleanup never fabricates a successful run.
 *
 * Cleanup::run() deletes old backtrace_log / snapshots rows. The wpdb
 * DELETE result is now CHECKED: `false` is a storage failure (logged, never
 * presented as "0 rows deleted"), `0` is a legitimate no-op, and a disabled
 * retention window (0 days) issues no DELETE at all. Because the class has
 * no success channel (it is a cron callback), the observable contract is:
 * a failure is announced in the PHP error log and nothing is ever deleted
 * MORE than intended.
 *
 * @package SynergyRoleManager\Tests
 */

namespace ARMTests;

use SynergyRoleManager\Core\Cleanup;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/src/Core/Database.php';
require_once dirname( __DIR__, 2 ) . '/src/Core/Cleanup.php';

class CleanupRetentionContractTest extends TestCase {

	protected function setUp(): void {
		test_reset();
		test_default_existing_tables();
		$GLOBALS['wpdb'] = new ARMTestWPDB();
	}

	/**
	 * Runs Cleanup::run() and returns everything written to the PHP error log.
	 *
	 * error_log() with a message is not a PHP notice, so an error handler
	 * cannot capture it: the log target itself is redirected to a temp file
	 * (same technique as LifecycleReconciliationTest).
	 */
	private function run_cleanup_capturing_log(): string {
		$previous_log = (string) ini_get( 'error_log' );
		$diag_file    = tempnam( sys_get_temp_dir(), 'arm_cleanup' );
		$can_capture  = false !== $diag_file && false !== @ini_set( 'error_log', $diag_file );

		try {
			Cleanup::run();

			return $can_capture ? (string) file_get_contents( $diag_file ) : '';
		} finally {
			if ( $can_capture ) {
				@ini_set( 'error_log', $previous_log );
			}
			if ( false !== $diag_file && is_file( $diag_file ) ) {
				@unlink( $diag_file );
			}
		}
	}

	public function test_failed_backtrace_delete_is_reported_and_never_silent(): void {
		update_option( 'arm_settings', array(
			'backtrace_log_retention_days' => 7,
			'snapshot_retention_days'      => 0,
		) );

		$GLOBALS['arm_test_wpdb_fail_next_delete'] = true;

		$log = $this->run_cleanup_capturing_log();

		$this->assertStringContainsString( 'backtrace_log retention DELETE FAILED', $log );
		$this->assertStringContainsString( 'Modeled retention DELETE failure', $log, 'The diagnostic names the storage error.' );
	}

	public function test_failed_snapshot_delete_is_reported(): void {
		update_option( 'arm_settings', array(
			'backtrace_log_retention_days' => 0,
			'snapshot_retention_days'      => 30,
		) );

		$GLOBALS['arm_test_wpdb_fail_next_delete'] = true;

		$log = $this->run_cleanup_capturing_log();

		$this->assertStringContainsString( 'snapshots retention DELETE FAILED', $log );
	}

	public function test_healthy_run_reports_nothing(): void {
		update_option( 'arm_settings', array(
			'backtrace_log_retention_days' => 7,
			'snapshot_retention_days'      => 30,
		) );

		$this->assertSame( '', $this->run_cleanup_capturing_log(), 'A successful retention run is silent.' );
	}

	/**
	 * 0 rows deleted is a no-op, NOT a failure — the previous truthiness check
	 * treated it as nothing special, and the new check must not over-report.
	 */
	public function test_zero_row_delete_is_not_a_failure(): void {
		update_option( 'arm_settings', array(
			'backtrace_log_retention_days' => 7,
			'snapshot_retention_days'      => 30,
		) );

		$GLOBALS['arm_test_wpdb_delete_result'] = 0;

		$this->assertSame( '', $this->run_cleanup_capturing_log() );
	}

	/**
	 * A disabled window must not even attempt the DELETE.
	 */
	public function test_disabled_retention_issues_no_delete(): void {
		update_option( 'arm_settings', array(
			'backtrace_log_retention_days' => 0,
			'snapshot_retention_days'      => 0,
		) );

		$GLOBALS['arm_test_wpdb_fail_next_delete'] = true;

		$this->assertSame(
			'',
			$this->run_cleanup_capturing_log(),
			'No DELETE runs, so the injected failure is never consumed and nothing can be reported.'
		);
	}

	/**
	 * The cron boundary contains a storage-layer exception: it is logged and
	 * never escapes as a fatal.
	 */
	public function test_thrown_storage_exception_is_contained(): void {
		update_option( 'arm_settings', array(
			'backtrace_log_retention_days' => 7,
			'snapshot_retention_days'      => 30,
		) );

		$GLOBALS['arm_test_wpdb_throw_next'] = true;

		$log = $this->run_cleanup_capturing_log();

		$this->assertStringContainsString( 'Scheduled cleanup FAILED', $log );
		$this->assertStringContainsString( 'nothing was deleted in this run', $log );
	}
}
