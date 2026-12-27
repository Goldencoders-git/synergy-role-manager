<?php
/**
 * Real-WordPress recursion closure harness (SRM-FINAL-CLOSURE-01, Workstream A).
 *
 * Boots an isolated real WordPress installation (single-site or multisite)
 * with the plugin active, creates temporary rules through RuleRepository,
 * and exercises real WordPress capability APIs through map_meta_cap().
 *
 * Usage:
 *   php recursion-closure.php --wp-root=<path> --out=<json-base>
 *
 * The probe filter at priority 1 increments `map_meta_cap` filter calls for
 * every invocation. One capability check normally produces exactly one
 * call. The removed recursive implementation re-entered this filter through
 * is_super_admin() -> WP_User::has_cap('delete_users') -> map_meta_cap()
 * until the PHP stack overflowed; a completed check with one call (or a
 * bounded count for composite core operations) is runtime evidence that the
 * recursion path is gone.
 *
 * Never run against the main site or main database. All mutations are in the
 * disposable isolated site passed via --wp-root, and rules/posts created here
 * are removed in the finally block.
 */

error_reporting( E_ALL & ~E_DEPRECATED & ~E_NOTICE );
ini_set( 'display_errors', '1' );
set_time_limit( 60 );

$args = array();
foreach ( array_slice( $argv, 1 ) as $arg ) {
	if ( preg_match( '/^--([a-z0-9-]+)=(.*)$/i', $arg, $m ) ) {
		$args[ $m[1] ] = $m[2];
	}
}
$wp_root = $args['wp-root'] ?? '';
$out_base = $args['out'] ?? '';
if ( '' === $wp_root || '' === $out_base || ! is_file( rtrim( $wp_root, '/\\' ) . '/wp-load.php' ) ) {
	fwrite( STDERR, "Usage: php recursion-closure.php --wp-root=<isolated-wp-root> --out=<json-base>\n" );
	exit( 2 );
}

$completed = false;
$log_lines = array();
register_shutdown_function(
	function () use ( &$completed, $out_base ) {
		if ( $completed ) {
			return;
		}
		$err = error_get_last();
		$fatal_types = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR );
		if ( $err && in_array( $err['type'], $fatal_types, true ) ) {
			file_put_contents(
				$out_base . '.log',
				"\nFATAL: " . $err['message'] . ' @ ' . $err['file'] . ':' . $err['line'] . "\n",
				FILE_APPEND
			);
		}
	}
);

require rtrim( $wp_root, '/\\' ) . '/wp-load.php';

$checks = array();
$evidence_meta = array();

function srm_log( string $line ): void {
	global $log_lines;
	$log_lines[] = $line;
}

function srm_check( string $name, bool $pass, $expected, $actual, string $detail = '', array $extra = array() ): void {
	global $checks;
	$row = array_merge(
		array(
			'name'     => $name,
			'pass'     => $pass,
			'expected' => $expected,
			'actual'   => $actual,
			'detail'   => $detail,
		),
		$extra
	);
	$checks[] = $row;
	$suffix   = '' !== $detail ? ' | ' . $detail : '';
	srm_log( ( $pass ? 'PASS' : 'FAIL' ) . ' | ' . $name . ' | expected=' . json_encode( $expected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . ' actual=' . json_encode( $actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . $suffix );
}

function srm_probe( callable $fn ): array {
	$GLOBALS['srm_map_probe'] = array(
		'calls' => 0,
		'caps'  => array(),
	);
	$error = null;
	$value = null;
	try {
		$value = $fn();
	} catch ( Throwable $e ) {
		$error = get_class( $e ) . ': ' . $e->getMessage();
	}
	return array(
		'value'  => $value,
		'error'  => $error,
		'calls'  => (int) $GLOBALS['srm_map_probe']['calls'],
		'caps'   => array_values( $GLOBALS['srm_map_probe']['caps'] ),
	);
}

// Priority 1 runs before the plugin's map_meta_cap filter (priority 99).
$GLOBALS['srm_map_probe'] = array(
	'calls' => 0,
	'caps'  => array(),
);
add_filter(
	'map_meta_cap',
	function ( $caps, $cap, $user_id, $args ) {
		$GLOBALS['srm_map_probe']['calls']++;
		$GLOBALS['srm_map_probe']['caps'][] = $cap;
		return $caps;
	},
	1,
	4
);

$rule_ids = array();
$post_ids = array();
$cap_fixtures = array();

function srm_seed_rule( string $name, string $capability, ?string $role_key = null ): array {
	global $rule_ids;
	wp_set_current_user( 1 );
	$result = \SynergyRoleManager\Rules\RuleRepository::create(
		array(
			'rule_name'      => $name,
			'description'    => 'Temporary closure harness rule; removed after run.',
			'role_key'       => $role_key,
			'capability_key' => $capability,
			'target_type'    => 'capability',
			'rule_action'    => 'deny',
			'conditions'     => array(
				array(
					'type'  => 'time',
					'value' => array(
						'start_time' => '00:00',
						'end_time'   => '23:59',
					),
				),
			),
			'match_logic'    => 'AND',
			'is_active'      => true,
			'priority'       => 10,
		)
	);
	if ( ! empty( $result['id'] ) ) {
		$rule_ids[] = (int) $result['id'];
	}
	\SynergyRoleManager\Rules\RuleEngine::invalidate_rules_cache();
	return $result;
}

function srm_user( string $login ): ?WP_User {
	$user = get_user_by( 'login', $login );
	return $user instanceof WP_User ? $user : null;
}

function srm_cap_check( string $name, int $user_id, string $cap, bool $expected, int $expected_calls = 1 ): void {
	$probe = srm_probe(
		function () use ( $user_id, $cap ) {
			return user_can( $user_id, $cap );
		}
	);
	$pass = null === $probe['error']
		&& $probe['value'] === $expected
		&& $probe['calls'] === $expected_calls;
	srm_check(
		$name,
		$pass,
		array( 'can' => $expected, 'map_meta_cap_filter_calls' => $expected_calls ),
		array( 'can' => $probe['value'], 'map_meta_cap_filter_calls' => $probe['calls'], 'error' => $probe['error'] ),
		'user_id=' . $user_id . ' cap=' . $cap . ' caps_seen=' . implode( ',', $probe['caps'] ),
		array( 'user_id' => $user_id, 'cap' => $cap )
	);
}

function srm_current_cap_check( string $name, int $user_id, string $cap, bool $expected, int $expected_calls = 1 ): void {
	wp_set_current_user( $user_id );
	$probe = srm_probe(
		function () use ( $cap ) {
			return current_user_can( $cap );
		}
	);
	$pass = null === $probe['error']
		&& $probe['value'] === $expected
		&& $probe['calls'] === $expected_calls;
	srm_check(
		$name,
		$pass,
		array( 'can' => $expected, 'map_meta_cap_filter_calls' => $expected_calls ),
		array( 'can' => $probe['value'], 'map_meta_cap_filter_calls' => $probe['calls'], 'error' => $probe['error'] ),
		'current_user=' . $user_id . ' cap=' . $cap . ' caps_seen=' . implode( ',', $probe['caps'] ),
		array( 'user_id' => $user_id, 'cap' => $cap )
	);
}

function srm_is_super_admin_check( string $name, int $user_id, bool $expected, int $expected_calls ): void {
	$probe = srm_probe(
		function () use ( $user_id ) {
			return is_super_admin( $user_id );
		}
	);
	$pass = null === $probe['error']
		&& $probe['value'] === $expected
		&& $probe['calls'] === $expected_calls;
	srm_check(
		$name,
		$pass,
		array( 'is_super_admin' => $expected, 'map_meta_cap_filter_calls' => $expected_calls ),
		array( 'is_super_admin' => $probe['value'], 'map_meta_cap_filter_calls' => $probe['calls'], 'error' => $probe['error'] ),
		'core is_super_admin(' . $user_id . ') caps_seen=' . implode( ',', $probe['caps'] ),
		array( 'user_id' => $user_id )
	);
}

function srm_insert_kses_post( string $name, int $user_id, bool $expect_script_kept ): void {
	global $post_ids;
	wp_set_current_user( $user_id );
	$content = 'closure-before<script>window.__srm_closed=1</script>closure-after';
	$probe   = srm_probe(
		function () use ( $user_id, $content ) {
			return wp_insert_post(
				array(
					'post_title'   => 'SRM closure kses probe ' . $user_id,
					'post_content' => $content,
					'post_status'  => 'publish',
					'post_type'    => 'post',
					'post_author'  => $user_id,
				),
				true
			);
		}
	);
	$post_id = is_int( $probe['value'] ) ? $probe['value'] : 0;
	$saved   = $post_id > 0 ? get_post( $post_id ) : null;
	if ( $post_id > 0 ) {
		$post_ids[] = $post_id;
	}
	$saved_content = $saved ? (string) $saved->post_content : '';
	$kept_script   = false !== strpos( $saved_content, '<script>' );
	$bounded_calls = $probe['calls'] > 0 && $probe['calls'] < 50;
	$pass          = null === $probe['error']
		&& $post_id > 0
		&& $kept_script === $expect_script_kept
		&& $bounded_calls;
	srm_check(
		$name,
		$pass,
		array(
			'post_created'                               => true,
			'unfiltered_html_script_kept'                => $expect_script_kept,
			'map_meta_cap_filter_calls_bounded_1_to_49'  => true,
		),
		array(
			'post_created'              => $post_id > 0,
			'unfiltered_html_script_kept' => $kept_script,
			'map_meta_cap_filter_calls' => $probe['calls'],
			'saved_content'             => $saved_content,
			'error'                     => $probe['error'],
		),
		'wp_insert_post user_id=' . $user_id . ' caps_seen=' . implode( ',', $probe['caps'] ),
		array( 'user_id' => $user_id, 'cap' => 'content_save_pre/unfiltered_html' )
	);
}

try {
	$is_multi = is_multisite();
	$site_type = $is_multi ? 'multisite' : 'single';

	$evidence_meta = array(
		'generated_at'   => gmdate( 'c' ),
		'site_type'      => $site_type,
		'wp_root'        => rtrim( $wp_root, '/\\' ),
		'wp_version'     => get_bloginfo( 'version' ),
		'php_version'    => PHP_VERSION,
		'db_name'        => defined( 'DB_NAME' ) ? DB_NAME : null,
		'home_url'       => home_url( '/' ),
		'site_url'       => site_url( '/' ),
		'is_multisite'   => $is_multi,
		'plugin_version' => defined( 'ARM_VERSION' ) ? ARM_VERSION : null,
		'plugin_filter'  => (bool) has_filter( 'map_meta_cap', array( 'SynergyRoleManager\Rules\RuleEngine', 'filter_map_meta_cap' ) ),
		'network_id'     => $is_multi && function_exists( 'get_current_network_id' ) ? get_current_network_id() : null,
		'super_admins'   => $is_multi && function_exists( 'get_super_admins' ) ? array_values( get_super_admins() ) : array(),
		'wp_core_is_super_admin_source' => 'wp-includes/capabilities.php:1177-1198',
	);

	srm_check(
		'bootstrap.' . $site_type . '_real_wordpress_runtime',
		defined( 'ARM_VERSION' ) && (bool) has_filter( 'map_meta_cap', array( 'SynergyRoleManager\Rules\RuleEngine', 'filter_map_meta_cap' ) ) && ( $is_multi === ( 'multisite' === $site_type ) ),
		array( 'plugin_loaded' => true, 'map_meta_cap_filter_registered' => true, 'is_multisite' => $is_multi ),
		array( 'plugin_loaded' => defined( 'ARM_VERSION' ), 'map_meta_cap_filter_registered' => (bool) has_filter( 'map_meta_cap', array( 'SynergyRoleManager\Rules\RuleEngine', 'filter_map_meta_cap' ) ), 'is_multisite' => $is_multi ),
		'WordPress ' . get_bloginfo( 'version' ) . ' PHP ' . PHP_VERSION . ' DB ' . DB_NAME
	);

	// Prepare controlled capability fixtures on the disposable sites.
	// rawsuper: subscriber role + raw delete_users (single-site super-admin semantics) + edit_posts.
	// subscriber/sitesubscriber: ordinary subscriber granted edit_posts so a deny rule is observable.
	if ( ! $is_multi ) {
		foreach ( array( 'rawsuper' => array( 'delete_users', 'edit_posts' ), 'subscriber' => array( 'edit_posts' ) ) as $login => $caps ) {
			$fixture_user = srm_user( $login );
			if ( $fixture_user ) {
				foreach ( $caps as $fixture_cap ) {
					$fixture_user->remove_cap( $fixture_cap );
					$fixture_user->add_cap( $fixture_cap );
					$cap_fixtures[] = array( $fixture_user->ID, $fixture_cap );
				}
				clean_user_cache( $fixture_user->ID );
			}
		}
	} else {
		$fixture_user = srm_user( 'sitesubscriber' );
		if ( $fixture_user ) {
			$fixture_user->remove_cap( 'edit_posts' );
			$fixture_user->add_cap( 'edit_posts' );
			$cap_fixtures[] = array( $fixture_user->ID, 'edit_posts' );
			clean_user_cache( $fixture_user->ID );
		}
	}

	$users = array();
	foreach ( array( 'admin', 'editor', 'author', 'rawsuper', 'subscriber', 'netsuper', 'siteadmin', 'siteeditor', 'sitesubscriber' ) as $login ) {
		$u = srm_user( $login );
		if ( $u ) {
			$users[ $login ] = array(
				'id'          => $u->ID,
				'roles'       => array_values( (array) $u->roles ),
				'allcaps'     => array_keys( array_filter( (array) $u->allcaps ) ),
				'is_super_admin' => is_super_admin( $u->ID ),
			);
		}
	}
	$evidence_meta['users'] = $users;

	$admin_id      = $users['admin']['id'] ?? 0;
	$editor_id     = $users['editor']['id'] ?? 0;
	$author_id     = $users['author']['id'] ?? 0;
	$rawsuper_id   = $users['rawsuper']['id'] ?? 0;
	$subscriber_id = $users['subscriber']['id'] ?? 0;
	$netsuper_id   = $users['netsuper']['id'] ?? 0;
	$siteadmin_id  = $users['siteadmin']['id'] ?? 0;
	$siteeditor_id = $users['siteeditor']['id'] ?? 0;
	$sitesub_id    = $users['sitesubscriber']['id'] ?? 0;

	if ( ! $is_multi ) {
		srm_cap_check( 'single.unfiltered_html.admin.user_can', $admin_id, 'unfiltered_html', true, 1 );
		srm_current_cap_check( 'single.unfiltered_html.admin.current_user_can', $admin_id, 'unfiltered_html', true, 1 );
		srm_cap_check( 'single.unfiltered_html.editor.user_can', $editor_id, 'unfiltered_html', true, 1 );
		srm_cap_check( 'single.unfiltered_html.author.user_can', $author_id, 'unfiltered_html', false, 1 );
		srm_cap_check( 'single.unfiltered_html.raw_delete_users_subscriber.user_can', $rawsuper_id, 'unfiltered_html', false, 1 );
		srm_cap_check( 'single.unfiltered_html.plain_subscriber.user_can', $subscriber_id, 'unfiltered_html', false, 1 );

		srm_cap_check( 'single.delete_users.admin.user_can', $admin_id, 'delete_users', true, 1 );
		srm_cap_check( 'single.delete_users.editor.user_can', $editor_id, 'delete_users', false, 1 );
		srm_cap_check( 'single.delete_users.author.user_can', $author_id, 'delete_users', false, 1 );
		srm_cap_check( 'single.delete_users.raw_delete_users_subscriber.user_can', $rawsuper_id, 'delete_users', true, 1 );
		srm_cap_check( 'single.delete_users.plain_subscriber.user_can', $subscriber_id, 'delete_users', false, 1 );

		srm_is_super_admin_check( 'single.core_is_super_admin.admin', $admin_id, true, 1 );
		srm_is_super_admin_check( 'single.core_is_super_admin.editor', $editor_id, false, 1 );
		srm_is_super_admin_check( 'single.core_is_super_admin.raw_delete_users_subscriber', $rawsuper_id, true, 1 );

		$edit_rule = srm_seed_rule( 'closure single deny edit_posts', 'edit_posts' );
		srm_check(
			'setup.single.rule_created_edit_posts',
			! empty( $edit_rule['id'] ),
			array( 'rule_id_positive' => true ),
			$edit_rule,
			'RuleRepository::create capability=edit_posts action=deny'
		);
		srm_cap_check( 'single.rule_deny_edit_posts.admin_exempt', $admin_id, 'edit_posts', true, 1 );
		srm_cap_check( 'single.rule_deny_edit_posts.editor_denied', $editor_id, 'edit_posts', false, 1 );
		srm_cap_check( 'single.rule_deny_edit_posts.author_denied', $author_id, 'edit_posts', false, 1 );

		srm_cap_check( 'single.rule_deny_edit_posts.raw_delete_users_subscriber_exempt', $rawsuper_id, 'edit_posts', true, 1 );
		srm_cap_check( 'single.rule_deny_edit_posts.plain_subscriber_denied', $subscriber_id, 'edit_posts', false, 1 );

		// Delete rules before the content-save checks so they isolate the KSES path.
		foreach ( $rule_ids as $rid ) {
			\SynergyRoleManager\Rules\RuleRepository::delete( $rid );
		}
		$rule_ids = array();
		\SynergyRoleManager\Rules\RuleEngine::invalidate_rules_cache();

		srm_insert_kses_post( 'single.kses.admin_unfiltered_html_keeps_script', $admin_id, true );
		srm_insert_kses_post( 'single.kses.editor_unfiltered_html_keeps_script', $editor_id, true );
		srm_insert_kses_post( 'single.kses.author_content_save_strips_script', $author_id, false );
	} else {
		srm_check(
			'multi.genuine_network_super_admin_list',
			is_array( $evidence_meta['super_admins'] )
				&& in_array( 'admin', $evidence_meta['super_admins'], true )
				&& in_array( 'netsuper', $evidence_meta['super_admins'], true )
				&& ! in_array( 'siteadmin', $evidence_meta['super_admins'], true )
				&& ! in_array( 'siteeditor', $evidence_meta['super_admins'], true ),
			array( 'contains' => array( 'admin', 'netsuper' ), 'excludes' => array( 'siteadmin', 'siteeditor' ) ),
			$evidence_meta['super_admins'],
			'real wp_sitemeta site_admins on disposable multisite network'
		);
		srm_check(
			'multi.netsuper_is_subscriber_role_not_administrator',
			isset( $users['netsuper'] ) && array( 'subscriber' ) === $users['netsuper']['roles'] && true === $users['netsuper']['is_super_admin'],
			array( 'roles' => array( 'subscriber' ), 'is_super_admin' => true ),
			$users['netsuper'] ?? null,
			'super admin deliberately has no administrator role so the RuleEngine multisite branch is exercised'
		);
		srm_check(
			'multi.siteadmin_is_administrator_but_not_super_admin',
			isset( $users['siteadmin'] ) && in_array( 'administrator', $users['siteadmin']['roles'], true ) && false === $users['siteadmin']['is_super_admin'],
			array( 'role' => 'administrator', 'is_super_admin' => false ),
			$users['siteadmin'] ?? null,
			'ordinary site administrator on the multisite network'
		);

		srm_is_super_admin_check( 'multi.core_is_super_admin.admin', $admin_id, true, 0 );
		srm_is_super_admin_check( 'multi.core_is_super_admin.netsuper', $netsuper_id, true, 0 );
		srm_is_super_admin_check( 'multi.core_is_super_admin.siteadmin', $siteadmin_id, false, 0 );
		srm_is_super_admin_check( 'multi.core_is_super_admin.siteeditor', $siteeditor_id, false, 0 );

		srm_cap_check( 'multi.unfiltered_html.netsuper.user_can', $netsuper_id, 'unfiltered_html', true, 1 );
		srm_current_cap_check( 'multi.unfiltered_html.netsuper.current_user_can', $netsuper_id, 'unfiltered_html', true, 1 );
		srm_cap_check( 'multi.unfiltered_html.admin.user_can', $admin_id, 'unfiltered_html', true, 1 );
		srm_cap_check( 'multi.unfiltered_html.siteadmin_do_not_allow.user_can', $siteadmin_id, 'unfiltered_html', false, 1 );
		srm_cap_check( 'multi.unfiltered_html.siteeditor_do_not_allow.user_can', $siteeditor_id, 'unfiltered_html', false, 1 );

		srm_cap_check( 'multi.delete_users.netsuper_network_cap.user_can', $netsuper_id, 'delete_users', true, 1 );
		srm_cap_check( 'multi.delete_users.admin.user_can', $admin_id, 'delete_users', true, 1 );
		srm_cap_check( 'multi.delete_users.siteadmin_do_not_allow.user_can', $siteadmin_id, 'delete_users', false, 1 );
		srm_cap_check( 'multi.delete_users.siteeditor_do_not_allow.user_can', $siteeditor_id, 'delete_users', false, 1 );

		$edit_rule = srm_seed_rule( 'closure multi deny edit_posts', 'edit_posts' );
		srm_check(
			'setup.multi.rule_created_edit_posts',
			! empty( $edit_rule['id'] ),
			array( 'rule_id_positive' => true ),
			$edit_rule,
			'RuleRepository::create capability=edit_posts action=deny'
		);
		srm_cap_check( 'multi.rule_deny_edit_posts.admin_role_exempt', $admin_id, 'edit_posts', true, 1 );
		srm_cap_check( 'multi.rule_deny_edit_posts.netsuper_network_exempt', $netsuper_id, 'edit_posts', true, 1 );
		srm_cap_check( 'multi.rule_deny_edit_posts.siteadmin_role_exempt', $siteadmin_id, 'edit_posts', true, 1 );
		srm_cap_check( 'multi.rule_deny_edit_posts.siteeditor_denied', $siteeditor_id, 'edit_posts', false, 1 );
		srm_cap_check( 'multi.rule_deny_edit_posts.sitesubscriber_with_cap_denied', $sitesub_id, 'edit_posts', false, 1 );
		srm_current_cap_check( 'multi.rule_deny_edit_posts.netsuper_current_user_exempt', $netsuper_id, 'edit_posts', true, 1 );

		// Delete rules before the content-save checks so they isolate the KSES path.
		foreach ( $rule_ids as $rid ) {
			\SynergyRoleManager\Rules\RuleRepository::delete( $rid );
		}
		$rule_ids = array();
		\SynergyRoleManager\Rules\RuleEngine::invalidate_rules_cache();

		srm_insert_kses_post( 'multi.kses.netsuper_unfiltered_html_keeps_script', $netsuper_id, true );
		srm_insert_kses_post( 'multi.kses.siteeditor_no_unfiltered_html_strips_script', $siteeditor_id, false );
	}
} catch ( Throwable $e ) {
	srm_check(
		'harness.unexpected_exception',
		false,
		'no exception',
		get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine()
	);
} finally {
	try {
		wp_set_current_user( 1 );
		foreach ( $rule_ids as $rid ) {
			\SynergyRoleManager\Rules\RuleRepository::delete( $rid );
		}
		foreach ( $post_ids as $pid ) {
			wp_delete_post( $pid, true );
		}
		foreach ( $cap_fixtures as $fixture ) {
			$fixture_user = get_userdata( $fixture[0] );
			if ( $fixture_user ) {
				$fixture_user->remove_cap( $fixture[1] );
				clean_user_cache( $fixture_user->ID );
			}
		}
		\SynergyRoleManager\Rules\RuleEngine::invalidate_rules_cache();
	} catch ( Throwable $cleanup_error ) {
		srm_check( 'harness.cleanup', false, 'cleanup succeeds', $cleanup_error->getMessage() );
	}
}

$total = count( $checks );
$passed = 0;
foreach ( $checks as $check ) {
	if ( $check['pass'] ) {
		$passed++;
	}
}
$failed = $total - $passed;

$payload = array_merge(
	$evidence_meta,
	array(
		'summary' => array(
			'total'   => $total,
			'passed'  => $passed,
			'failed'  => $failed,
		),
		'checks'  => $checks,
	)
);

if ( ! is_dir( dirname( $out_base ) ) ) {
	mkdir( dirname( $out_base ), 0777, true );
}
file_put_contents( $out_base . '.json', json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n" );
file_put_contents( $out_base . '.log', '$site_type=' . $site_type . ' WP=' . $evidence_meta['wp_version'] . ' PHP=' . PHP_VERSION . ' DB=' . $evidence_meta['db_name'] . "\n" . implode( "\n", $log_lines ) . "\n\nSUMMARY: {$passed}/{$total} passed, {$failed} failed\n" );
$completed = true;

echo "\n{$site_type}: SUMMARY {$passed}/{$total} passed, {$failed} failed\n";
exit( $failed > 0 ? 1 : 0 );
