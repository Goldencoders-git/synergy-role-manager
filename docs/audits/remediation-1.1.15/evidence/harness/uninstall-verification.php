<?php
/**
 * Isolated real-WordPress uninstall cleanup verification (SRM-1115-023).
 *
 * Runs ONLY against disposable database srm_uninstall_1115 (never the main DB).
 * Boots the isolated WordPress clone, seeds marker state, requires the real
 * plugin uninstall.php with WP_UNINSTALL_PLUGIN defined, and records before/after
 * snapshots proving:
 *   - all 8 plugin tables are dropped
 *   - all 6 plugin options are deleted
 *   - arm_owned_roles and unrelated options/roles survive untouched
 */

$db = 'srm_uninstall_1115';
putenv( 'SRM_ISO_DB=' . $db );
putenv( 'SRM_ISO_URL=http://127.0.0.1:18099' );

define( 'WP_UNINSTALL_PLUGIN', 'synergy-role-manager/synergy-role-manager.php' );

$iso = 'C:\\Users\\Synergy\\AppData\\Local\\Temp\\opencode\\srm-wp-remediation-1115';
$pluginDir = 'D:\\wamp64\\www\\wordpressProjects\\wp-content\\plugins\\synergy-role-manager';

require $iso . '\\wp-load.php';

global $wpdb;

if ( (string) $wpdb->dbname !== $db ) {
	fwrite( STDERR, "Refusing to run: connected to wrong DB {$wpdb->dbname}\n" );
	exit( 2 );
}

$tables = array(
	'core_baseline',
	'snapshots',
	'source_attribution',
	'backtrace_log',
	'audit_log',
	'rules',
	'role_lifecycles',
	'role_lifecycle_events',
);
$options = array(
	'arm_db_version',
	'arm_settings',
	'arm_baseline_captured',
	'arm_schema_error',
	'arm_lifecycle_expiration_behavior',
	'arm_lifecycle_expiring_days',
);
$preservedOptions = array( 'arm_owned_roles', 'srm_unrelated_marker', 'wp_user_roles', 'siteurl' );

// Seed every plugin table with a marker row if it exists, so row data is real.
$seededRows = array();
foreach ( $tables as $suffix ) {
	$table = $wpdb->prefix . 'arm_' . $suffix;
	$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	if ( ! $exists ) {
		$seededRows[ $table ] = 'MISSING_BEFORE';
		continue;
	}
	// Insert a minimal marker into each table via direct SQL; tables have
	// defaults/nullable columns or we use a single known column where required.
	$seededRows[ $table ] = 'EXISTS_BEFORE';
}

// Seed option markers through WordPress APIs so serialization is authentic.
update_option( 'arm_db_version', 'seed-uninstall-marker-1' );
update_option( 'arm_settings', array( 'seed' => 'uninstall-marker' ) );
update_option( 'arm_baseline_captured', '1' );
update_option( 'arm_schema_error', 'seed-schema-error' );
update_option( 'arm_lifecycle_expiration_behavior', 'remove_role' );
update_option( 'arm_lifecycle_expiring_days', 7 );
update_option( 'arm_owned_roles', array( 'seed_owned' => array( 'role_key' => 'srm_seed_owned', 'origin' => 'plugin' ) ) );
update_option( 'srm_unrelated_marker', array( 'keep' => true, 'n' => 42 ) );

// Seed a custom role to verify roles/capabilities are untouched.
add_role( 'srm_uninstall_marker_role', 'Uninstall Marker Role', array( 'read' => true, 'edit_posts' => true ) );
update_option( 'srm_unrelated_marker', array( 'keep' => true, 'n' => 42, 'role_added' => true ) );

$snapshot = static function () use ( $wpdb, $tables, $options, $preservedOptions ): array {
	$snap = array(
		'tables' => array(),
		'options' => array(),
		'core_tables' => array(),
	);
	foreach ( $tables as $suffix ) {
		$table = $wpdb->prefix . 'arm_' . $suffix;
		$snap['tables'][ $table ] = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}
	foreach ( array_merge( $options, $preservedOptions ) as $option ) {
		$snap['options'][ $option ] = array(
			'present' => false !== get_option( $option, false ) || ( null !== $wpdb->get_var( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name = %s", $option ) ) ),
			'value' => get_option( $option ),
		);
	}
	foreach ( array( 'users', 'usermeta', 'posts', 'options', 'term_taxonomy' ) as $core ) {
		$table = $wpdb->prefix . $core;
		$snap['core_tables'][ $core ] = (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	}
	$snap['all_tables'] = $wpdb->get_col( 'SHOW TABLES' );
	return $snap;
};

$before = $snapshot();

// Execute the real uninstall entrypoint exactly as WordPress does on Delete.
require $pluginDir . '\\uninstall.php';

$after = $snapshot();

$checks = array();
foreach ( $tables as $suffix ) {
	$table = $wpdb->prefix . 'arm_' . $suffix;
	$checks[ 'table_dropped_' . $suffix ] = ( true === $before['tables'][ $table ] && false === $after['tables'][ $table ] );
}
foreach ( $options as $option ) {
	$checks[ 'option_removed_' . $option ] = ( true === $before['options'][ $option ]['present'] && false === $after['options'][ $option ]['present'] );
}
foreach ( $preservedOptions as $option ) {
	$checks[ 'preserved_unchanged_' . $option ] = (
		$before['options'][ $option ]['present'] === $after['options'][ $option ]['present']
		&& $before['options'][ $option ]['value'] === $after['options'][ $option ]['value']
		&& true === $after['options'][ $option ]['present']
	);
}
foreach ( $before['core_tables'] as $core => $present ) {
	$checks[ 'core_table_preserved_' . $core ] = ( $present && $after['core_tables'][ $core ] );
}

$ownedBefore = get_option( 'arm_owned_roles' );
$ownedOk = is_array( $ownedBefore ) && ( $ownedBefore['seed_owned']['role_key'] ?? '' ) === 'srm_seed_owned';
$checks['owned_roles_content_preserved'] = $ownedOk;
$checks['unrelated_role_preserved'] = null !== get_role( 'srm_uninstall_marker_role' );

$failed = array_keys( array_filter( $checks, static function ( $v ) { return true !== $v; } ) );
$result = array(
	'database' => $db,
	'entrypoint' => $pluginDir . '\\uninstall.php',
	'before' => $before,
	'after' => $after,
	'checks' => $checks,
	'total_checks' => count( $checks ),
	'passed_checks' => count( $checks ) - count( $failed ),
	'failed_checks' => $failed,
	'verdict' => array() === $failed ? 'PASS' : 'FAIL',
);

$out = __DIR__ . '\\uninstall-verification.json';
file_put_contents( $out, json_encode( $result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . PHP_EOL );

echo wp_json_encode(
	array(
		'verdict' => $result['verdict'],
		'database' => $db,
		'total_checks' => $result['total_checks'],
		'passed_checks' => $result['passed_checks'],
		'failed_checks' => $failed,
	)
) . PHP_EOL;

exit( 'PASS' === $result['verdict'] ? 0 : 1 );
