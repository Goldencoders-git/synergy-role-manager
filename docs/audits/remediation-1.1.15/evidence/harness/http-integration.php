<?php
/**
 * Real WordPress HTTP integration verification for SRM-1115 remediation.
 * Runs against the isolated WordPress clone on 127.0.0.1:18099 and the
 * disposable database srm_remediation_1115. Never touches the main site/DB.
 */

error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '1');
set_time_limit(0);

$BASE = 'http://127.0.0.1:18099';
$DB   = 'srm_remediation_1115';
$OUT  = __DIR__;

$pdo = new PDO(
	"mysql:host=127.0.0.1;dbname={$DB};charset=utf8mb4",
	'root',
	'',
	array(
		PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
		PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
	)
);

$results     = array();
$requestLog  = array();
$assertLog   = array();

function check( string $name, bool $pass, $detail = null ): bool {
	global $results;
	if ( is_string( $detail ) && strlen( $detail ) > 1500 ) {
		$detail = substr( $detail, 0, 1500 ) . '...[truncated]';
	}
	$results[] = array( 'name' => $name, 'pass' => $pass, 'detail' => $detail );
	$line      = ( $pass ? 'PASS' : 'FAIL' ) . ' | ' . $name;
	if ( null !== $detail ) {
		$line .= ' | ' . ( is_string( $detail ) ? $detail : json_encode( $detail, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
	}
	echo $line . "\n";
	return $pass;
}

function section( string $title ): void {
	global $assertLog;
	$assertLog[] = '';
	$assertLog[] = '===== ' . $title . ' =====';
	echo "\n===== {$title} =====\n";
}

function http( string $method, string $path, array $opts = array() ): array {
	global $BASE, $requestLog;
	$url = preg_match( '#^https?://#i', $path ) ? $path : $BASE . $path;
	$ch  = curl_init( $url );
	$headers = isset( $opts['headers'] ) ? (array) $opts['headers'] : array();

	$actor = $opts['actor'] ?? null;
	if ( $actor ) {
		curl_setopt( $ch, CURLOPT_COOKIEFILE, $actor['jar'] );
		curl_setopt( $ch, CURLOPT_COOKIEJAR, $actor['jar'] );
		if ( ! empty( $opts['nonce'] ) && ! empty( $actor['nonce'] ) ) {
			$headers[] = 'X-WP-Nonce: ' . $actor['nonce'];
		}
	}

	$method = strtoupper( $method );
	if ( array_key_exists( 'json', $opts ) ) {
		$payload   = json_encode( $opts['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$headers[] = 'Content-Type: application/json';
		curl_setopt( $ch, CURLOPT_CUSTOMREQUEST, $method );
		curl_setopt( $ch, CURLOPT_POSTFIELDS, $payload );
	} else {
		if ( 'GET' !== $method ) {
			curl_setopt( $ch, CURLOPT_CUSTOMREQUEST, $method );
		}
		if ( isset( $opts['body'] ) ) {
			curl_setopt( $ch, CURLOPT_POSTFIELDS, $opts['body'] );
		}
	}

	$headers[] = 'Accept: application/json, text/html;q=0.9, */*;q=0.8';
	curl_setopt( $ch, CURLOPT_HTTPHEADER, $headers );
	curl_setopt( $ch, CURLOPT_RETURNTRANSFER, true );
	curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, ! empty( $opts['follow'] ) );
	curl_setopt( $ch, CURLOPT_TIMEOUT, 30 );
	curl_setopt( $ch, CURLOPT_CONNECTTIMEOUT, 5 );
	curl_setopt( $ch, CURLOPT_HEADER, true );

	$raw   = false;
	$err   = '';
	$code  = 0;
	for ( $attempt = 0; $attempt < 3; $attempt++ ) {
		$raw  = curl_exec( $ch );
		$err  = $raw === false ? curl_error( $ch ) : '';
		$code = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
		if ( false !== $raw && $code > 0 ) {
			break;
		}
		if ( $attempt < 2 ) {
			usleep( 300000 );
		}
	}
	$hsize = (int) curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
	curl_close( $ch );

	$head = is_string( $raw ) ? substr( $raw, 0, $hsize ) : '';
	$body = is_string( $raw ) ? substr( $raw, $hsize ) : '';
	$loc  = '';
	if ( preg_match( '/^Location:\s*(.+)$/mi', $head, $m ) ) {
		$loc = trim( $m[1] );
	}

	$json = null;
	if ( '' !== $body ) {
		$decoded = json_decode( $body, true );
		if ( JSON_ERROR_NONE === json_last_error() ) {
			$json = $decoded;
		}
	}

	$requestLog[] = sprintf(
		'%s %s -> %d%s%s',
		$method,
		$url,
		$code,
		'' !== $loc ? ' loc=' . $loc : '',
		'' !== $err ? ' err=' . $err : ''
	);

	return array(
		'status'   => $code,
		'body'     => $body,
		'json'     => $json,
		'location' => $loc,
		'error'    => $err,
		'headers'  => $head,
	);
}

function login_actor( string $name, string $login, string $password ): array {
	global $BASE, $OUT, $requestLog;
	$jar = $OUT . '/cookies-' . $name . '.txt';
	if ( file_exists( $jar ) ) {
		unlink( $jar );
	}

	$ch = curl_init( $BASE . '/wp-login.php' );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_COOKIEJAR      => $jar,
			CURLOPT_COOKIEFILE     => $jar,
			CURLOPT_TIMEOUT        => 30,
		)
	);
	$getBody   = curl_exec( $ch );
	$getStatus = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
	curl_close( $ch );

	$fields = http_build_query(
		array(
			'log'         => $login,
			'pwd'         => $password,
			'wp-submit'   => 'Log In',
			'redirect_to' => $BASE . '/wp-admin/',
			'testcookie'  => '1',
		)
	);

	$ch = curl_init( $BASE . '/wp-login.php' );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_COOKIEJAR      => $jar,
			CURLOPT_COOKIEFILE     => $jar,
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => $fields,
			CURLOPT_TIMEOUT        => 30,
			CURLOPT_HEADER         => true,
		)
	);
	$raw         = curl_exec( $ch );
	$loginStatus = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
	$hsize       = (int) curl_getinfo( $ch, CURLINFO_HEADER_SIZE );
	curl_close( $ch );
	$head = is_string( $raw ) ? substr( $raw, 0, $hsize ) : '';
	$loc  = '';
	if ( preg_match( '/^Location:\s*(.+)$/mi', $head, $m ) ) {
		$loc = trim( $m[1] );
	}

	$ch = curl_init( $BASE . '/wp-admin/admin-ajax.php?action=rest-nonce' );
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_COOKIEFILE     => $jar,
			CURLOPT_COOKIEJAR      => $jar,
			CURLOPT_TIMEOUT        => 30,
		)
	);
	$nonce       = trim( (string) curl_exec( $ch ) );
	$nonceStatus = (int) curl_getinfo( $ch, CURLINFO_HTTP_CODE );
	curl_close( $ch );

	$requestLog[] = sprintf(
		'LOGIN %s: get=%d login=%d loc=%s nonce=%d(%s)',
		$name,
		$getStatus,
		$loginStatus,
		$loc,
		$nonceStatus,
		$nonce
	);

	return array(
		'name'           => $name,
		'jar'            => $jar,
		'nonce'          => $nonce,
		'get_status'     => $getStatus,
		'login_status'   => $loginStatus,
		'login_location' => $loc,
		'nonce_status'   => $nonceStatus,
	);
}

function reset_rules(): void {
	global $pdo;
	$pdo->exec( 'DELETE FROM wp_arm_rules' );
}

function reset_lifecycle(): void {
	global $pdo;
	$pdo->exec( 'DELETE FROM wp_arm_role_lifecycle_events' );
	$pdo->exec( 'DELETE FROM wp_arm_role_lifecycles' );
}

function set_user_caps( int $user_id, array $roles ): void {
	global $pdo;
	$caps = array();
	foreach ( $roles as $role ) {
		$caps[ $role ] = true;
	}
	$st = $pdo->prepare( "UPDATE wp_usermeta SET meta_value = ? WHERE user_id = ? AND meta_key = 'wp_capabilities'" );
	$st->execute( array( serialize( $caps ), $user_id ) );
}

function reset_site_state(): void {
	global $pdo;
	reset_rules();
	reset_lifecycle();
	set_user_caps( 5, array( 'subscriber' ) );
	set_user_caps( 6, array( 'subscriber' ) );
	$st = $pdo->prepare( "UPDATE wp_options SET option_value = ? WHERE option_name = 'arm_settings'" );
	$st->execute(
		array(
			serialize(
				array(
					'backtrace_log_retention_days' => 30,
					'snapshot_retention_days'      => 90,
					'enable_backtrace_tracking'    => true,
				)
			),
		)
	);
	$pdo->exec( "DELETE FROM wp_options WHERE option_name IN ('arm_lifecycle_expiration_behavior','arm_lifecycle_expiring_days')" );
}

function insert_rule_db( array $fields ): int {
	global $pdo;
	$now   = gmdate( 'Y-m-d H:i:s' );
	$row   = array_merge(
		array(
			'rule_name'       => 'DB rule',
			'description'     => '',
			'role_key'        => null,
			'capability_key'  => null,
			'conditions_json' => '[]',
			'match_logic'     => 'AND',
			'rule_action'     => 'deny',
			'is_active'       => 1,
			'priority'        => 10,
			'target_type'     => 'capability',
			'target_value'    => null,
			'action_config'   => null,
			'created_by'      => 1,
			'created_at'      => $now,
			'updated_at'      => $now,
		),
		$fields
	);
	$cols = array_keys( $row );
	$sql  = 'INSERT INTO wp_arm_rules (`' . implode( '`,`', $cols ) . '`) VALUES (' . implode( ',', array_fill( 0, count( $cols ), '?' ) ) . ')';
	$st   = $pdo->prepare( $sql );
	$st->execute( array_values( $row ) );
	return (int) $pdo->lastInsertId();
}

function cap_rule_payload( string $name, string $capability, array $conditions, string $action = 'deny', array $extra = array() ): array {
	return array_merge(
		array(
			'rule_name'      => $name,
			'capability_key' => $capability,
			'conditions'     => $conditions,
			'is_active'      => true,
			'priority'       => 10,
			'rule_action'    => $action,
			'target_type'    => 'capability',
		),
		$extra
	);
}

function content_rule_payload( string $name, string $target_type, string $target_value, array $conditions, string $action = 'deny', ?array $action_config = null, int $priority = 10, string $match_logic = 'AND' ): array {
	$payload = array(
		'rule_name'    => $name,
		'conditions'   => $conditions,
		'is_active'    => true,
		'priority'     => $priority,
		'rule_action'  => $action,
		'target_type'  => $target_type,
		'target_value' => (string) $target_value,
		'match_logic'  => $match_logic,
	);
	if ( null !== $action_config ) {
		$payload['action_config'] = $action_config;
	}
	return $payload;
}

function login_condition( string $state ): array {
	return array( 'type' => 'login_state', 'value' => array( 'state' => $state ) );
}

function always_time_condition(): array {
	return array( 'type' => 'time', 'value' => array( 'days' => array( 0, 1, 2, 3, 4, 5, 6 ) ) );
}

function content_type_condition( array $types ): array {
	return array( 'type' => 'content_type', 'value' => array( 'post_types' => $types ) );
}

function ip_condition( string $mode, array $ips ): array {
	return array( 'type' => 'ip', 'value' => array( 'mode' => $mode, 'ips' => $ips ) );
}

function is_restricted_frontend( array $r ): bool {
	return 403 === $r['status'] && false !== strpos( $r['body'], 'id="arm-restriction"' );
}

function is_restricted_rest( array $r ): bool {
	return 403 === $r['status'] && is_array( $r['json'] ) && 'arm_content_restricted' === ( $r['json']['code'] ?? '' );
}

function check_by_id( array $checks, string $id ): ?array {
	foreach ( $checks as $c ) {
		if ( is_array( $c ) && ( $c['id'] ?? '' ) === $id ) {
			return $c;
		}
	}
	return null;
}

function extract_ids( $json ): array {
	$ids = array();
	if ( is_array( $json ) ) {
		foreach ( $json as $item ) {
			if ( is_array( $item ) && isset( $item['id'] ) ) {
				$ids[] = (int) $item['id'];
			}
		}
	}
	return $ids;
}

// ---------------------------------------------------------------------
// Reference data
// ---------------------------------------------------------------------
$posts   = array();
$postIds = array( 5, 6, 7, 8, 9, 10, 11, 12, 13 );
$in      = implode( ',', $postIds );
foreach ( $pdo->query( "SELECT ID, post_name, post_type, post_title FROM wp_posts WHERE ID IN ({$in})" ) as $row ) {
	$posts[ (int) $row['ID'] ] = $row;
}
$terms = array();
foreach ( $pdo->query( 'SELECT t.term_id, t.slug, t.name, tt.taxonomy FROM wp_terms t JOIN wp_term_taxonomy tt ON tt.term_id = t.term_id' ) as $row ) {
	$terms[ $row['taxonomy'] . ':' . (int) $row['term_id'] ] = $row;
}
$slug = function ( int $id ) use ( $posts ): string {
	return isset( $posts[ $id ] ) ? (string) $posts[ $id ]['post_name'] : '';
};
$title = function ( int $id ) use ( $posts ): string {
	return isset( $posts[ $id ] ) ? (string) $posts[ $id ]['post_title'] : '';
};
$postUrl = function ( int $id ) use ( $slug ): string {
	return '/' . $slug( $id ) . '/';
};
$bookUrl = function ( int $id ) use ( $slug ): string {
	return '/srm-books/' . $slug( $id ) . '/';
};
$catTerms = $terms['category:2'] ?? array( 'slug' => 'srm-cat-a' );
$genreTerm = $terms['srm_genre:5'] ?? array( 'slug' => 'srm-scifi-genre' );
$catArchive = '/category/' . $catTerms['slug'] . '/';
$genreArchive = '/srm-genre/' . $genreTerm['slug'] . '/';

$outFile = $OUT . '/http-results.json';
$logFile = $OUT . '/http-integration.log';
$reqFile = $OUT . '/http-requests.log';

try {
	// ---------------------------------------------------------------------
	// Phase 0: bootstrap / auth
	// ---------------------------------------------------------------------
	section( 'Phase 0: isolated WordPress bootstrap and authentication' );

	$ping = http( 'GET', '/?rest_route=/srm-test/v1/ping' );
	check(
		'bootstrap.ping_ok',
		200 === $ping['status'] && is_array( $ping['json'] ) && true === ( $ping['json']['ok'] ?? null ),
		array( 'status' => $ping['status'], 'json' => $ping['json'] )
	);
	check(
		'bootstrap.isolated_site_facts',
		is_array( $ping['json'] )
			&& 'fa_IR' === ( $ping['json']['locale'] ?? '' )
			&& true === ( $ping['json']['is_rtl'] ?? null )
			&& '/%postname%/' === ( $ping['json']['permalink'] ?? '' )
			&& true === ( $ping['json']['plugin_active'] ?? null )
			&& '127.0.0.1' === ( parse_url( $ping['json']['home'] ?? '', PHP_URL_HOST ) ?: '127.0.0.1' ),
		$ping['json']
	);

	$admin  = login_actor( 'admin', 'admin', 'admin' );
	$sub    = login_actor( 'sub', 'srm_sub', 'SrmPass!srm_sub' );
	$editor = login_actor( 'editor', 'srm_editor', 'SrmPass!srm_editor' );
	$mgr    = login_actor( 'mgr', 'srm_mgr', 'SrmPass!srm_mgr' );

	foreach ( array( $admin, $sub, $editor, $mgr ) as $actor ) {
		check(
			'auth.login_' . $actor['name'],
			200 === $actor['get_status']
				&& 302 === $actor['login_status']
				&& false !== strpos( $actor['login_location'], '/wp-admin' )
				&& 200 === $actor['nonce_status']
				&& 1 === preg_match( '/^[a-f0-9]{10}$/', $actor['nonce'] ),
			array(
				'get'     => $actor['get_status'],
				'login'   => $actor['login_status'],
				'loc'     => $actor['login_location'],
				'nonce'   => $actor['nonce'],
				'nonce_s' => $actor['nonce_status'],
			)
		);
	}

	reset_site_state();

	// ---------------------------------------------------------------------
	// Phase 1: rules CRUD / metadata / contracts
	// ---------------------------------------------------------------------
	section( 'Phase 1: rule metadata, validation, CRUD, ordering, settings, capabilities, attribution, audit' );

	$meta = http( 'GET', '/wp-json/synergy-role-manager/v1/rules/meta', array( 'actor' => $admin, 'nonce' => true ) );
	$metaTypes  = is_array( $meta['json']['condition_types'] ?? null ) ? $meta['json']['condition_types'] : array();
	$metaTypeNames = array_map( fn( $t ) => $t['type'] ?? '', $metaTypes );
	$expectedTypes = array( 'time', 'ip', 'ownership', 'user_meta', 'role', 'user_identity', 'login_state', 'content_type', 'content_item', 'taxonomy' );
	$protected = is_array( $meta['json']['protected_capabilities'] ?? null ) ? $meta['json']['protected_capabilities'] : array();
	check(
		'rules.meta_ok',
		200 === $meta['status']
			&& 10 === count( $metaTypes )
			&& array() === array_values( array_diff( $expectedTypes, $metaTypeNames ) )
			&& array() === array_values( array_diff( $metaTypeNames, $expectedTypes ) )
			&& is_array( $meta['json']['target_types'] ?? null )
			&& 5 === count( $meta['json']['target_types'] ),
		array( 'status' => $meta['status'], 'types' => $metaTypeNames, 'target_types' => $meta['json']['target_types'] ?? null )
	);
	check(
		'rules.meta_protected_capabilities',
		31 === count( $protected )
			&& in_array( 'manage_options', $protected, true )
			&& in_array( 'customize', $protected, true )
			&& ! in_array( 'edit_posts', $protected, true ),
		array( 'count' => count( $protected ), 'list' => $protected )
	);

	$metaSub = http( 'GET', '/wp-json/synergy-role-manager/v1/rules/meta', array( 'actor' => $sub, 'nonce' => true ) );
	check( 'rules.meta_requires_manage_options', 403 === $metaSub['status'], array( 'status' => $metaSub['status'], 'json' => $metaSub['json'] ) );

	foreach ( $protected as $protectedCap ) {
		$r = http(
			'POST',
			'/wp-json/synergy-role-manager/v1/rules',
			array(
				'actor' => $admin,
				'nonce' => true,
				'json'  => cap_rule_payload( 'Protected ' . $protectedCap, $protectedCap, array( login_condition( 'authenticated' ) ) ),
			)
		);
		check(
			'rules.protected_capability_rejected:' . $protectedCap,
			400 === $r['status'],
			array( 'status' => $r['status'], 'code' => $r['json']['code'] ?? null )
		);
	}

	$badRoleAdmin = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array( 'actor' => $admin, 'nonce' => true, 'json' => cap_rule_payload( 'Admin role scope', 'edit_posts', array( login_condition( 'authenticated' ) ), 'deny', array( 'role_key' => 'administrator' ) ) )
	);
	check( 'rules.role_scope_administrator_rejected', 400 === $badRoleAdmin['status'], array( 'status' => $badRoleAdmin['status'], 'code' => $badRoleAdmin['json']['code'] ?? null ) );

	$badRoleMissing = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array( 'actor' => $admin, 'nonce' => true, 'json' => cap_rule_payload( 'Missing role scope', 'edit_posts', array( login_condition( 'authenticated' ) ), 'deny', array( 'role_key' => 'nonexistent_role_xyz' ) ) )
	);
	check( 'rules.role_scope_nonexistent_rejected', 400 === $badRoleMissing['status'], array( 'status' => $badRoleMissing['status'], 'code' => $badRoleMissing['json']['code'] ?? null ) );

	$badTarget = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array( 'actor' => $admin, 'nonce' => true, 'json' => content_rule_payload( 'Malformed post type target', 'post_type', '!!bad!!', array( login_condition( 'anonymous' ) ) ) )
	);
	check( 'rules.malformed_target_rejected', 400 === $badTarget['status'], array( 'status' => $badTarget['status'], 'code' => $badTarget['json']['code'] ?? null ) );

	$badTargetType = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'rule_name' => 'Bad target type', 'capability_key' => 'edit_posts', 'conditions' => array( login_condition( 'authenticated' ) ), 'target_type' => 'bogus_target' ) )
	);
	check( 'rules.malformed_target_type_rejected', 400 === $badTargetType['status'], array( 'status' => $badTargetType['status'], 'code' => $badTargetType['json']['code'] ?? null ) );

	$missingCap = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'rule_name' => 'Missing capability', 'conditions' => array( login_condition( 'authenticated' ) ), 'target_type' => 'capability' ) )
	);
	check( 'rules.capability_target_requires_capability', 400 === $missingCap['status'], array( 'status' => $missingCap['status'], 'code' => $missingCap['json']['code'] ?? null ) );

	// Capability CRUD lifecycle.
	$createdCap = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array( 'actor' => $admin, 'nonce' => true, 'json' => cap_rule_payload( 'CRUD edit_posts', 'edit_posts', array( login_condition( 'authenticated' ) ), 'deny', array( 'priority' => 91 ) ) )
	);
	$capId = is_array( $createdCap['json'] ) ? (int) ( $createdCap['json']['id'] ?? 0 ) : 0;
	check(
		'rules.capability_target_edit_posts_created',
		201 === $createdCap['status'] && $capId > 0 && is_array( $createdCap['json'] ) && 1 === count( $createdCap['json'] ),
		array( 'status' => $createdCap['status'], 'id' => $capId, 'json' => $createdCap['json'] )
	);
	$getCap = http( 'GET', '/wp-json/synergy-role-manager/v1/rules/' . $capId, array( 'actor' => $admin, 'nonce' => true ) );
	check(
		'rules.get_single_ok',
		200 === $getCap['status']
			&& 'edit_posts' === ( $getCap['json']['capability_key'] ?? null )
			&& is_array( $getCap['json']['conditions'] ?? null )
			&& ! isset( $getCap['json']['conditions_json'] ),
		array( 'status' => $getCap['status'], 'json' => $getCap['json'] )
	);
	$del1 = http( 'DELETE', '/wp-json/synergy-role-manager/v1/rules/' . $capId, array( 'actor' => $admin, 'nonce' => true ) );
	check(
		'rules.delete_ok',
		200 === $del1['status'] && true === ( $del1['json']['deleted'] ?? null ),
		array( 'status' => $del1['status'], 'json' => $del1['json'] )
	);
	$del2 = http( 'DELETE', '/wp-json/synergy-role-manager/v1/rules/' . $capId, array( 'actor' => $admin, 'nonce' => true ) );
	check(
		'rules.delete_repeat_404_envelope',
		404 === $del2['status'] && false === ( $del2['json']['deleted'] ?? null ),
		array( 'status' => $del2['status'], 'json' => $del2['json'] )
	);

	// Redirect URL validation (SRM-1115-022).
	$redirectPayload = function ( string $url ) {
		return content_rule_payload(
			'Redirect validation',
			'post',
			'7',
			array( login_condition( 'anonymous' ) ),
			'redirect',
			array( 'redirect_url' => $url )
		);
	};
	$badProtoRel = http( 'POST', '/wp-json/synergy-role-manager/v1/rules', array( 'actor' => $admin, 'nonce' => true, 'json' => $redirectPayload( '//evil.example/path' ) ) );
	check( 'rules.redirect_protocol_relative_rejected', 400 === $badProtoRel['status'], array( 'status' => $badProtoRel['status'], 'code' => $badProtoRel['json']['code'] ?? null ) );
	$badScheme = http( 'POST', '/wp-json/synergy-role-manager/v1/rules', array( 'actor' => $admin, 'nonce' => true, 'json' => $redirectPayload( 'javascript:alert(1)' ) ) );
	check( 'rules.redirect_javascript_scheme_rejected', 400 === $badScheme['status'], array( 'status' => $badScheme['status'], 'code' => $badScheme['json']['code'] ?? null ) );
	$localRedirect = http( 'POST', '/wp-json/synergy-role-manager/v1/rules', array( 'actor' => $admin, 'nonce' => true, 'json' => $redirectPayload( '/local-path' ) ) );
	$localId = is_array( $localRedirect['json'] ) ? (int) ( $localRedirect['json']['id'] ?? 0 ) : 0;
	check( 'rules.redirect_local_path_accepted', 201 === $localRedirect['status'] && $localId > 0, array( 'status' => $localRedirect['status'], 'id' => $localId ) );
	$absRedirect = http( 'POST', '/wp-json/synergy-role-manager/v1/rules', array( 'actor' => $admin, 'nonce' => true, 'json' => $redirectPayload( 'https://example.org/ok' ) ) );
	$absId = is_array( $absRedirect['json'] ) ? (int) ( $absRedirect['json']['id'] ?? 0 ) : 0;
	check( 'rules.redirect_https_accepted', 201 === $absRedirect['status'] && $absId > 0, array( 'status' => $absRedirect['status'], 'id' => $absId ) );
	reset_rules();

	// Deterministic order priority ASC, id ASC.
	$ruleA = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array( 'actor' => $admin, 'nonce' => true, 'json' => cap_rule_payload( 'Order A', 'edit_posts', array( always_time_condition() ), 'deny', array( 'priority' => 20 ) ) )
	);
	$idA = (int) ( $ruleA['json']['id'] ?? 0 );
	$ruleB = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array( 'actor' => $admin, 'nonce' => true, 'json' => cap_rule_payload( 'Order B', 'edit_posts', array( always_time_condition() ), 'deny', array( 'priority' => 5 ) ) )
	);
	$idB = (int) ( $ruleB['json']['id'] ?? 0 );
	$ruleC = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array( 'actor' => $admin, 'nonce' => true, 'json' => cap_rule_payload( 'Order C', 'edit_posts', array( always_time_condition() ), 'deny', array( 'priority' => 20 ) ) )
	);
	$idC = (int) ( $ruleC['json']['id'] ?? 0 );
	$listOrder = http( 'GET', '/wp-json/synergy-role-manager/v1/rules', array( 'actor' => $admin, 'nonce' => true ) );
	$listedIds = extract_ids( $listOrder['json'] );
	check(
		'rules.list_sorted_priority_asc_id_asc',
		200 === $listOrder['status'] && array( $idB, $idA, $idC ) === $listedIds && count( array_unique( array( $idA, $idB, $idC ) ) ) === 3 && $idA > 0 && $idC > $idA,
		array( 'ids' => $listedIds, 'expected' => array( $idB, $idA, $idC ), 'status' => $listOrder['status'] )
	);

	// Capability rule enforcement through real WordPress user_can().
	$ucEditorBefore = http( 'GET', '/?rest_route=/srm-test/v1/user-can&user_id=3&cap=edit_posts' );
	$ucAdminBefore  = http( 'GET', '/?rest_route=/srm-test/v1/user-can&user_id=1&cap=edit_posts' );
	check(
		'rules.user_can_enforcement_non_admin_denied',
		200 === $ucEditorBefore['status'] && false === ( $ucEditorBefore['json']['can'] ?? null ),
		$ucEditorBefore['json']
	);
	check(
		'rules.user_can_administrator_exempt_no_recursion',
		200 === $ucAdminBefore['status'] && true === ( $ucAdminBefore['json']['can'] ?? null ),
		$ucAdminBefore['json']
	);
	reset_rules();
	$ucEditorAfter = http( 'GET', '/?rest_route=/srm-test/v1/user-can&user_id=3&cap=edit_posts' );
	$ucAdminAfter  = http( 'GET', '/?rest_route=/srm-test/v1/user-can&user_id=1&cap=edit_posts' );
	check(
		'rules.user_can_restored_after_delete',
		200 === $ucEditorAfter['status'] && true === ( $ucEditorAfter['json']['can'] ?? null )
			&& 200 === $ucAdminAfter['status'] && true === ( $ucAdminAfter['json']['can'] ?? null ),
		array( 'editor' => $ucEditorAfter['json'], 'admin' => $ucAdminAfter['json'] )
	);

	// Capabilities / attribution / audit / settings.
	$capsBefore = http( 'GET', '/wp-json/synergy-role-manager/v1/capabilities', array( 'actor' => $admin, 'nonce' => true ) );
	$capsShapeOk = 200 === $capsBefore['status'] && is_array( $capsBefore['json'] ) && count( $capsBefore['json'] ) > 0;
	if ( $capsShapeOk ) {
		foreach ( $capsBefore['json'] as $entry ) {
			if ( ! is_array( $entry ) || ! array_key_exists( 'attribution_by_role', $entry ) || ! is_array( $entry['attribution_by_role'] )
				|| ! isset( $entry['capability_key'], $entry['assigned_roles'], $entry['role_count'] ) ) {
				$capsShapeOk = false;
				break;
			}
		}
	}
	check(
		'capabilities.shape_includes_attribution_by_role',
		$capsShapeOk,
		array( 'status' => $capsBefore['status'], 'count' => is_array( $capsBefore['json'] ) ? count( $capsBefore['json'] ) : null )
	);

	$reconcile = http( 'POST', '/wp-json/synergy-role-manager/v1/attribution/reconcile', array( 'actor' => $admin, 'nonce' => true ) );
	check(
		'attribution.reconcile_ok',
		200 === $reconcile['status'] && true === ( $reconcile['json']['reconciled'] ?? null ),
		array( 'status' => $reconcile['status'], 'json' => $reconcile['json'] )
	);
	$attribution = http( 'GET', '/wp-json/synergy-role-manager/v1/attribution', array( 'actor' => $admin, 'nonce' => true ) );
	check(
		'attribution.list_ok',
		200 === $attribution['status'] && is_array( $attribution['json'] ) && count( $attribution['json'] ) > 0,
		array( 'status' => $attribution['status'], 'count' => is_array( $attribution['json'] ) ? count( $attribution['json'] ) : null )
	);
	$baseline = http( 'GET', '/wp-json/synergy-role-manager/v1/attribution/baseline', array( 'actor' => $admin, 'nonce' => true ) );
	check(
		'attribution.baseline_ok',
		200 === $baseline['status'] && is_array( $baseline['json'] ),
		array( 'status' => $baseline['status'], 'count' => is_array( $baseline['json'] ) ? count( $baseline['json'] ) : null )
	);
	$capsAfter = http( 'GET', '/wp-json/synergy-role-manager/v1/capabilities', array( 'actor' => $admin, 'nonce' => true ) );
	$nonEmptyAttribution = 0;
	if ( 200 === $capsAfter['status'] && is_array( $capsAfter['json'] ) ) {
		foreach ( $capsAfter['json'] as $entry ) {
			if ( is_array( $entry ) && ! empty( $entry['attribution_by_role'] ) ) {
				++$nonEmptyAttribution;
			}
		}
	}
	check(
		'capabilities.attribution_by_role_populated',
		200 === $capsAfter['status'] && $nonEmptyAttribution > 0,
		array( 'status' => $capsAfter['status'], 'capabilities_with_attribution' => $nonEmptyAttribution )
	);

	$audit = http( 'GET', '/wp-json/synergy-role-manager/v1/audit', array( 'actor' => $admin, 'nonce' => true ) );
	check(
		'audit.list_ok',
		200 === $audit['status'] && is_array( $audit['json']['items'] ?? null ) && isset( $audit['json']['total'] ),
		array( 'status' => $audit['status'], 'total' => $audit['json']['total'] ?? null, 'items' => count( $audit['json']['items'] ?? array() ) )
	);

	// Settings validation / persistence (SRM-1115-011).
	$settingsGet = http( 'GET', '/wp-json/synergy-role-manager/v1/settings', array( 'actor' => $admin, 'nonce' => true ) );
	check(
		'settings.defaults_get',
		200 === $settingsGet['status']
			&& 30 === ( $settingsGet['json']['backtrace_log_retention_days'] ?? null )
			&& 90 === ( $settingsGet['json']['snapshot_retention_days'] ?? null )
			&& true === ( $settingsGet['json']['enable_backtrace_tracking'] ?? null ),
		array( 'status' => $settingsGet['status'], 'json' => $settingsGet['json'] )
	);
	$settingsBadBool = http( 'PUT', '/wp-json/synergy-role-manager/v1/settings', array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'enable_backtrace_tracking' => 'maybe' ) ) );
	$settingsAfterBadBool = http( 'GET', '/wp-json/synergy-role-manager/v1/settings', array( 'actor' => $admin, 'nonce' => true ) );
	check(
		'settings.invalid_boolean_rejected_unchanged',
		400 === $settingsBadBool['status']
			&& 'arm_invalid_settings' === ( $settingsBadBool['json']['code'] ?? '' )
			&& true === ( $settingsAfterBadBool['json']['enable_backtrace_tracking'] ?? null ),
		array( 'put_status' => $settingsBadBool['status'], 'put' => $settingsBadBool['json'], 'after' => $settingsAfterBadBool['json'] )
	);
	$settingsStringFalse = http( 'PUT', '/wp-json/synergy-role-manager/v1/settings', array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'enable_backtrace_tracking' => 'false' ) ) );
	$settingsAfterStringFalse = http( 'GET', '/wp-json/synergy-role-manager/v1/settings', array( 'actor' => $admin, 'nonce' => true ) );
	check(
		'settings.string_false_persists_false',
		200 === $settingsStringFalse['status'] && false === ( $settingsAfterStringFalse['json']['enable_backtrace_tracking'] ?? null ),
		array( 'put' => $settingsStringFalse['json'], 'after' => $settingsAfterStringFalse['json'] )
	);
	$settingsBadInt = http( 'PUT', '/wp-json/synergy-role-manager/v1/settings', array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'backtrace_log_retention_days' => 'abc' ) ) );
	$settingsAfterBadInt = http( 'GET', '/wp-json/synergy-role-manager/v1/settings', array( 'actor' => $admin, 'nonce' => true ) );
	check(
		'settings.invalid_retention_rejected_unchanged',
		400 === $settingsBadInt['status']
			&& 'arm_invalid_settings' === ( $settingsBadInt['json']['code'] ?? '' )
			&& 30 === ( $settingsAfterBadInt['json']['backtrace_log_retention_days'] ?? null ),
		array( 'put_status' => $settingsBadInt['status'], 'put' => $settingsBadInt['json'], 'after' => $settingsAfterBadInt['json'] )
	);
	$settingsBadRange = http( 'PUT', '/wp-json/synergy-role-manager/v1/settings', array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'snapshot_retention_days' => 999999 ) ) );
	check(
		'settings.out_of_range_rejected',
		400 === $settingsBadRange['status'] && 'arm_invalid_settings' === ( $settingsBadRange['json']['code'] ?? '' ),
		array( 'status' => $settingsBadRange['status'], 'json' => $settingsBadRange['json'] )
	);
	$settingsPut = http(
		'PUT',
		'/wp-json/synergy-role-manager/v1/settings',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'backtrace_log_retention_days' => 45, 'enable_backtrace_tracking' => false ) )
	);
	$settingsAfterPut = http( 'GET', '/wp-json/synergy-role-manager/v1/settings', array( 'actor' => $admin, 'nonce' => true ) );
	check(
		'settings.valid_put_persists',
		200 === $settingsPut['status']
			&& true === ( $settingsPut['json']['changed'] ?? null )
			&& 45 === ( $settingsPut['json']['backtrace_log_retention_days'] ?? null )
			&& false === ( $settingsPut['json']['enable_backtrace_tracking'] ?? null )
			&& 90 === ( $settingsPut['json']['snapshot_retention_days'] ?? null )
			&& 45 === ( $settingsAfterPut['json']['backtrace_log_retention_days'] ?? null )
			&& false === ( $settingsAfterPut['json']['enable_backtrace_tracking'] ?? null ),
		array( 'put' => $settingsPut['json'], 'after' => $settingsAfterPut['json'] )
	);
	$settingsRestore = http(
		'PUT',
		'/wp-json/synergy-role-manager/v1/settings',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'backtrace_log_retention_days' => 30, 'snapshot_retention_days' => 90, 'enable_backtrace_tracking' => true ) )
	);
	$settingsNoop = http( 'PUT', '/wp-json/synergy-role-manager/v1/settings', array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'snapshot_retention_days' => 90 ) ) );
	check(
		'settings.restore_and_noop_flag',
		200 === $settingsRestore['status'] && true === ( $settingsRestore['json']['changed'] ?? null )
			&& 200 === $settingsNoop['status'] && false === ( $settingsNoop['json']['changed'] ?? null ),
		array( 'restore' => $settingsRestore['json'], 'noop' => $settingsNoop['json'] )
	);

	// ---------------------------------------------------------------------
	// Phase 2: content access enforcement
	// ---------------------------------------------------------------------
	section( 'Phase 2: content access enforcement (frontend, REST, listings, comments, feeds, media, inspector)' );

	// 2a. Unknown condition is inconclusive and does not decide (SRM-1115-004).
	reset_rules();
	insert_rule_db(
		array(
			'rule_name'       => 'Unknown condition only',
			'conditions_json' => json_encode( array( array( 'type' => 'future_condition', 'value' => array() ) ) ),
			'target_type'     => 'post',
			'target_value'    => '5',
			'priority'        => 1,
			'rule_action'     => 'deny',
			'is_active'       => 1,
		)
	);
	$u1Anon = http( 'GET', $postUrl( 5 ) );
	check(
		'content.unknown_condition_inconclusive_allows',
		200 === $u1Anon['status'],
		array( 'status' => $u1Anon['status'], 'slug' => $slug( 5 ) )
	);

	$uRule = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array(
			'actor' => $admin,
			'nonce' => true,
			'json'  => content_rule_payload( 'Anon deny post 5', 'post', '5', array( login_condition( 'anonymous' ) ), 'deny', null, 2 ),
		)
	);
	check( 'content.anon_deny_rule_created_after_unknown', 201 === $uRule['status'], array( 'status' => $uRule['status'], 'json' => $uRule['json'] ) );

	$p5AnonFront = http( 'GET', $postUrl( 5 ) );
	check( 'content.anon_deny_frontend_403', is_restricted_frontend( $p5AnonFront ), array( 'status' => $p5AnonFront['status'], 'has_markup' => false !== strpos( $p5AnonFront['body'], 'id="arm-restriction"' ) ) );
	$p5AnonRest = http( 'GET', '/wp-json/wp/v2/posts/5' );
	check(
		'content.anon_deny_rest_single_403',
		is_restricted_rest( $p5AnonRest ) && ! isset( $p5AnonRest['json']['content'] ) && ! isset( $p5AnonRest['json']['title'] ),
		array( 'status' => $p5AnonRest['status'], 'json' => $p5AnonRest['json'] )
	);
	$p5SubFront = http( 'GET', $postUrl( 5 ), array( 'actor' => $sub ) );
	$p5SubRest  = http( 'GET', '/wp-json/wp/v2/posts/5', array( 'actor' => $sub, 'nonce' => true ) );
	check( 'content.subscriber_not_denied_frontend', 200 === $p5SubFront['status'], array( 'status' => $p5SubFront['status'] ) );
	check( 'content.subscriber_not_denied_rest', 200 === $p5SubRest['status'] && (int) ( $p5SubRest['json']['id'] ?? 0 ) === 5, array( 'status' => $p5SubRest['status'] ) );
	$p5AdminFront = http( 'GET', $postUrl( 5 ), array( 'actor' => $admin ) );
	$p5AdminRest  = http( 'GET', '/wp-json/wp/v2/posts/5', array( 'actor' => $admin, 'nonce' => true ) );
	check(
		'content.admin_exempt_frontend_and_rest',
		200 === $p5AdminFront['status'] && 200 === $p5AdminRest['status'] && (int) ( $p5AdminRest['json']['id'] ?? 0 ) === 5,
		array( 'frontend' => $p5AdminFront['status'], 'rest' => $p5AdminRest['status'] )
	);

	// 2b. OR: true OR unknown matches; false OR unknown is inconclusive (continue).
	reset_rules();
	insert_rule_db(
		array(
			'rule_name'       => 'OR anonymous or unknown',
			'conditions_json' => json_encode( array( login_condition( 'anonymous' ), array( 'type' => 'future_condition', 'value' => array() ) ) ),
			'match_logic'     => 'OR',
			'target_type'     => 'post',
			'target_value'    => '6',
			'priority'        => 1,
			'rule_action'     => 'deny',
			'is_active'       => 1,
		)
	);
	$orAnonFront = http( 'GET', $postUrl( 6 ) );
	$orAnonRest  = http( 'GET', '/wp-json/wp/v2/posts/6' );
	$orSubFront  = http( 'GET', $postUrl( 6 ), array( 'actor' => $sub ) );
	$orSubRest   = http( 'GET', '/wp-json/wp/v2/posts/6', array( 'actor' => $sub, 'nonce' => true ) );
	check( 'content.or_true_or_unknown_restricts_anonymous_frontend', is_restricted_frontend( $orAnonFront ), array( 'status' => $orAnonFront['status'] ) );
	check( 'content.or_true_or_unknown_restricts_anonymous_rest', is_restricted_rest( $orAnonRest ), array( 'status' => $orAnonRest['status'], 'json' => $orAnonRest['json'] ) );
	check( 'content.or_false_or_unknown_inconclusive_allows_subscriber_frontend', 200 === $orSubFront['status'], array( 'status' => $orSubFront['status'] ) );
	check( 'content.or_false_or_unknown_inconclusive_allows_subscriber_rest', 200 === $orSubRest['status'] && (int) ( $orSubRest['json']['id'] ?? 0 ) === 6, array( 'status' => $orSubRest['status'] ) );

	// 2c. IP polarity parity (SRM-1115-005).
	reset_rules();
	$ipWhite = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array(
			'actor' => $admin,
			'nonce' => true,
			'json'  => content_rule_payload( 'IP whitelist deny post 5', 'post', '5', array( ip_condition( 'whitelist', array( '203.0.113.0/24' ) ) ), 'deny' ),
		)
	);
	check( 'content.ip_whitelist_rule_created', 201 === $ipWhite['status'], array( 'status' => $ipWhite['status'] ) );
	$ipAnon  = http( 'GET', $postUrl( 5 ) );
	$ipSub   = http( 'GET', $postUrl( 5 ), array( 'actor' => $sub ) );
	$ipAdmin = http( 'GET', $postUrl( 5 ), array( 'actor' => $admin ) );
	check( 'content.ip_whitelist_unlisted_client_restricted_frontend', is_restricted_frontend( $ipAnon ), array( 'status' => $ipAnon['status'] ) );
	check( 'content.ip_whitelist_unlisted_subscriber_restricted_frontend', is_restricted_frontend( $ipSub ), array( 'status' => $ipSub['status'] ) );
	check( 'content.ip_whitelist_admin_exempt', 200 === $ipAdmin['status'], array( 'status' => $ipAdmin['status'] ) );
	$ipSubRest = http( 'GET', '/wp-json/wp/v2/posts/5', array( 'actor' => $sub, 'nonce' => true ) );
	check( 'content.ip_whitelist_unlisted_subscriber_restricted_rest', is_restricted_rest( $ipSubRest ), array( 'status' => $ipSubRest['status'], 'json' => $ipSubRest['json'] ) );

	reset_rules();
	$ipBlack = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array(
			'actor' => $admin,
			'nonce' => true,
			'json'  => content_rule_payload( 'IP blacklist deny post 5', 'post', '5', array( ip_condition( 'blacklist', array( '203.0.113.0/24' ) ) ), 'deny' ),
		)
	);
	$ipBlackAnon = http( 'GET', $postUrl( 5 ) );
	check(
		'content.ip_blacklist_unlisted_client_not_restricted',
		201 === $ipBlack['status'] && 200 === $ipBlackAnon['status'],
		array( 'create' => $ipBlack['status'], 'status' => $ipBlackAnon['status'] )
	);

	// 2d. Single post target + content_type (SRM-1115-006).
	reset_rules();
	$p7Rule = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array(
			'actor' => $admin,
			'nonce' => true,
			'json'  => content_rule_payload( 'Secret post 9', 'post', '9', array( content_type_condition( array( 'post' ) ) ), 'deny' ),
		)
	);
	$p7Id = is_array( $p7Rule['json'] ) ? (int) ( $p7Rule['json']['id'] ?? 0 ) : 0;
	check( 'content.post9_rule_created', 201 === $p7Rule['status'] && $p7Id > 0, array( 'status' => $p7Rule['status'], 'id' => $p7Id ) );

	$p7AnonFront = http( 'GET', $postUrl( 9 ) );
	$p7SubFront  = http( 'GET', $postUrl( 9 ), array( 'actor' => $sub ) );
	$p7AdminFront = http( 'GET', $postUrl( 9 ), array( 'actor' => $admin ) );
	check( 'content.post9_anon_frontend_403', is_restricted_frontend( $p7AnonFront ), array( 'status' => $p7AnonFront['status'] ) );
	check( 'content.post9_subscriber_frontend_403', is_restricted_frontend( $p7SubFront ), array( 'status' => $p7SubFront['status'] ) );
	check( 'content.post9_admin_frontend_200', 200 === $p7AdminFront['status'], array( 'status' => $p7AdminFront['status'] ) );

	$p7AnonSingle = http( 'GET', '/wp-json/wp/v2/posts/9' );
	$p7SubSingle  = http( 'GET', '/wp-json/wp/v2/posts/9', array( 'actor' => $sub, 'nonce' => true ) );
	$p7AdminSingle = http( 'GET', '/wp-json/wp/v2/posts/9', array( 'actor' => $admin, 'nonce' => true ) );
	check( 'content.post9_anon_rest_single_403', is_restricted_rest( $p7AnonSingle ) && ! isset( $p7AnonSingle['json']['content'] ), array( 'status' => $p7AnonSingle['status'], 'json' => $p7AnonSingle['json'] ) );
	check( 'content.post9_subscriber_rest_single_403', is_restricted_rest( $p7SubSingle ), array( 'status' => $p7SubSingle['status'], 'json' => $p7SubSingle['json'] ) );
	check( 'content.post9_admin_rest_single_200', 200 === $p7AdminSingle['status'] && (int) ( $p7AdminSingle['json']['id'] ?? 0 ) === 9, array( 'status' => $p7AdminSingle['status'] ) );

	$p7Rev = http( 'GET', '/wp-json/wp/v2/posts/9/revisions' );
	check( 'content.post9_rest_revisions_403', is_restricted_rest( $p7Rev ), array( 'status' => $p7Rev['status'], 'json' => $p7Rev['json'] ) );

	$blockUrl = '/wp-json/wp/v2/block-renderer/core/paragraph?context=edit&post_id=9&attributes%5Bcontent%5D=Hello';
	$p7BlockAnon = http( 'GET', $blockUrl );
	$p7BlockSub  = http( 'GET', $blockUrl, array( 'actor' => $sub, 'nonce' => true ) );
	check( 'content.block_renderer_anon_403', is_restricted_rest( $p7BlockAnon ), array( 'status' => $p7BlockAnon['status'], 'json' => $p7BlockAnon['json'] ) );
	check( 'content.block_renderer_subscriber_403', is_restricted_rest( $p7BlockSub ), array( 'status' => $p7BlockSub['status'], 'json' => $p7BlockSub['json'] ) );

	$oembedUrl = '/wp-json/oembed/1.0/embed?url=' . rawurlencode( $BASE . $postUrl( 9 ) );
	$p7OembedAnon = http( 'GET', $oembedUrl );
	$p7OembedSub  = http( 'GET', $oembedUrl, array( 'actor' => $sub, 'nonce' => true ) );
	check( 'content.oembed_anon_403', is_restricted_rest( $p7OembedAnon ), array( 'status' => $p7OembedAnon['status'], 'json' => $p7OembedAnon['json'] ) );
	check( 'content.oembed_subscriber_403', is_restricted_rest( $p7OembedSub ), array( 'status' => $p7OembedSub['status'], 'json' => $p7OembedSub['json'] ) );

	$commentsByPostAnon = http( 'GET', '/wp-json/wp/v2/comments?post=9' );
	check( 'content.rest_comments_by_post_403', is_restricted_rest( $commentsByPostAnon ), array( 'status' => $commentsByPostAnon['status'], 'json' => $commentsByPostAnon['json'] ) );
	$comment3Anon = http( 'GET', '/wp-json/wp/v2/comments/3' );
	$comment3Sub  = http( 'GET', '/wp-json/wp/v2/comments/3', array( 'actor' => $sub, 'nonce' => true ) );
	$comment3Admin = http( 'GET', '/wp-json/wp/v2/comments/3', array( 'actor' => $admin, 'nonce' => true ) );
	check( 'content.rest_single_comment_anon_403', is_restricted_rest( $comment3Anon ), array( 'status' => $comment3Anon['status'], 'json' => $comment3Anon['json'] ) );
	check( 'content.rest_single_comment_subscriber_403', is_restricted_rest( $comment3Sub ), array( 'status' => $comment3Sub['status'], 'json' => $comment3Sub['json'] ) );
	check( 'content.rest_single_comment_admin_200', 200 === $comment3Admin['status'] && (int) ( $comment3Admin['json']['id'] ?? 0 ) === 3, array( 'status' => $comment3Admin['status'] ) );

	$commentsAnon  = http( 'GET', '/wp-json/wp/v2/comments?per_page=100' );
	$commentsSub   = http( 'GET', '/wp-json/wp/v2/comments?per_page=100', array( 'actor' => $sub, 'nonce' => true ) );
	$commentsAdmin = http( 'GET', '/wp-json/wp/v2/comments?per_page=100', array( 'actor' => $admin, 'nonce' => true ) );
	$cIdsAnon  = extract_ids( $commentsAnon['json'] );
	$cIdsSub   = extract_ids( $commentsSub['json'] );
	$cIdsAdmin = extract_ids( $commentsAdmin['json'] );
	check(
		'content.rest_comments_collection_hides_restricted_anon',
		200 === $commentsAnon['status'] && in_array( 1, $cIdsAnon, true ) && in_array( 2, $cIdsAnon, true ) && ! in_array( 3, $cIdsAnon, true ),
		array( 'status' => $commentsAnon['status'], 'ids' => $cIdsAnon )
	);
	check(
		'content.rest_comments_collection_hides_restricted_subscriber',
		200 === $commentsSub['status'] && ! in_array( 3, $cIdsSub, true ),
		array( 'status' => $commentsSub['status'], 'ids' => $cIdsSub )
	);
	check(
		'content.rest_comments_collection_admin_includes_all',
		200 === $commentsAdmin['status'] && in_array( 3, $cIdsAdmin, true ),
		array( 'status' => $commentsAdmin['status'], 'ids' => $cIdsAdmin )
	);

	$searchAnon = http( 'GET', '/?s=SRM+Secret+Post+G' );
	$searchSub  = http( 'GET', '/?s=SRM+Secret+Post+G', array( 'actor' => $sub ) );
	$searchAdmin = http( 'GET', '/?s=SRM+Secret+Post+G', array( 'actor' => $admin ) );
	check(
		'content.frontend_search_excludes_restricted_post',
		200 === $searchAnon['status'] && false === strpos( $searchAnon['body'], $postUrl( 9 ) ),
		array( 'status' => $searchAnon['status'], 'contains_permalink' => false !== strpos( $searchAnon['body'], $postUrl( 9 ) ) )
	);
	check(
		'content.frontend_search_excludes_restricted_post_subscriber',
		200 === $searchSub['status'] && false === strpos( $searchSub['body'], $postUrl( 9 ) ),
		array( 'status' => $searchSub['status'] )
	);
	check(
		'content.frontend_search_admin_includes_restricted_post',
		200 === $searchAdmin['status'] && false !== strpos( $searchAdmin['body'], $postUrl( 9 ) ),
		array( 'status' => $searchAdmin['status'], 'contains_permalink' => false !== strpos( $searchAdmin['body'], $postUrl( 9 ) ) )
	);

	$restSearchSub = http( 'GET', '/wp-json/wp/v2/posts?search=SRM+Secret+Post+G&per_page=100', array( 'actor' => $sub, 'nonce' => true ) );
	$restSearchAdmin = http( 'GET', '/wp-json/wp/v2/posts?search=SRM+Secret+Post+G&per_page=100', array( 'actor' => $admin, 'nonce' => true ) );
	$restSearchSubIds = extract_ids( $restSearchSub['json'] );
	$restSearchAdminIds = extract_ids( $restSearchAdmin['json'] );
	check(
		'content.rest_search_excludes_restricted_post_subscriber',
		200 === $restSearchSub['status'] && ! in_array( 9, $restSearchSubIds, true ),
		array( 'status' => $restSearchSub['status'], 'ids' => $restSearchSubIds )
	);
	check(
		'content.rest_search_admin_includes_restricted_post',
		200 === $restSearchAdmin['status'] && in_array( 9, $restSearchAdminIds, true ),
		array( 'status' => $restSearchAdmin['status'], 'ids' => $restSearchAdminIds )
	);

	// 2e. Taxonomy target category:2.
	reset_rules();
	$catRule = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array(
			'actor' => $admin,
			'nonce' => true,
			'json'  => content_rule_payload( 'Category 2 posts', 'taxonomy', 'category:2', array( content_type_condition( array( 'post' ) ) ), 'deny' ),
		)
	);
	$catRuleId = is_array( $catRule['json'] ) ? (int) ( $catRule['json']['id'] ?? 0 ) : 0;
	check( 'content.category_rule_created', 201 === $catRule['status'] && $catRuleId > 0, array( 'status' => $catRule['status'], 'id' => $catRuleId ) );

	$catArchiveAnon = http( 'GET', $catArchive );
	$catArchiveSub  = http( 'GET', $catArchive, array( 'actor' => $sub ) );
	$catQueryAnon   = http( 'GET', '/?cat=2' );
	$catArchiveAdmin = http( 'GET', $catArchive, array( 'actor' => $admin ) );
	check( 'content.category_archive_anon_403', is_restricted_frontend( $catArchiveAnon ), array( 'status' => $catArchiveAnon['status'], 'url' => $catArchive ) );
	check( 'content.category_archive_subscriber_403', is_restricted_frontend( $catArchiveSub ), array( 'status' => $catArchiveSub['status'] ) );
	check( 'content.category_query_anon_403', is_restricted_frontend( $catQueryAnon ), array( 'status' => $catQueryAnon['status'] ) );
	check( 'content.category_archive_admin_200', 200 === $catArchiveAdmin['status'], array( 'status' => $catArchiveAdmin['status'] ) );

	$p8AnonSingular = http( 'GET', '/wp-json/wp/v2/posts/10' );
	$p1AnonSingular = http( 'GET', '/wp-json/wp/v2/posts/5' );
	$p8SubSingular  = http( 'GET', '/wp-json/wp/v2/posts/10', array( 'actor' => $sub, 'nonce' => true ) );
	$p8AdminSingular = http( 'GET', '/wp-json/wp/v2/posts/10', array( 'actor' => $admin, 'nonce' => true ) );
	check( 'content.category_singular_post10_anon_403', is_restricted_rest( $p8AnonSingular ), array( 'status' => $p8AnonSingular['status'], 'json' => $p8AnonSingular['json'] ) );
	check( 'content.category_singular_post5_anon_403', is_restricted_rest( $p1AnonSingular ), array( 'status' => $p1AnonSingular['status'], 'json' => $p1AnonSingular['json'] ) );
	check( 'content.category_singular_post10_subscriber_403', is_restricted_rest( $p8SubSingular ), array( 'status' => $p8SubSingular['status'] ) );
	check( 'content.category_singular_post10_admin_200', 200 === $p8AdminSingular['status'] && (int) ( $p8AdminSingular['json']['id'] ?? 0 ) === 10, array( 'status' => $p8AdminSingular['status'] ) );

	$catListAnon  = http( 'GET', '/wp-json/wp/v2/posts?categories=2&per_page=100' );
	$catListSub   = http( 'GET', '/wp-json/wp/v2/posts?categories=2&per_page=100', array( 'actor' => $sub, 'nonce' => true ) );
	$catListAdmin = http( 'GET', '/wp-json/wp/v2/posts?categories=2&per_page=100', array( 'actor' => $admin, 'nonce' => true ) );
	$catListAnonIds  = extract_ids( $catListAnon['json'] );
	$catListSubIds   = extract_ids( $catListSub['json'] );
	$catListAdminIds = extract_ids( $catListAdmin['json'] );
	check(
		'content.category_rest_listing_excludes_anon',
		200 === $catListAnon['status'] && ! in_array( 5, $catListAnonIds, true ) && ! in_array( 10, $catListAnonIds, true ),
		array( 'status' => $catListAnon['status'], 'ids' => $catListAnonIds )
	);
	check(
		'content.category_rest_listing_excludes_subscriber',
		200 === $catListSub['status'] && ! in_array( 5, $catListSubIds, true ) && ! in_array( 10, $catListSubIds, true ),
		array( 'status' => $catListSub['status'], 'ids' => $catListSubIds )
	);
	check(
		'content.category_rest_listing_admin_includes',
		200 === $catListAdmin['status'] && in_array( 5, $catListAdminIds, true ) && in_array( 10, $catListAdminIds, true ),
		array( 'status' => $catListAdmin['status'], 'ids' => $catListAdminIds )
	);

	$catSearchAnon  = http( 'GET', '/?s=SRM+Cat+A+Post+H' );
	$catSearchAdmin = http( 'GET', '/?s=SRM+Cat+A+Post+H', array( 'actor' => $admin ) );
	check(
		'content.category_search_excludes_anon',
		200 === $catSearchAnon['status'] && false === strpos( $catSearchAnon['body'], $postUrl( 10 ) ),
		array( 'status' => $catSearchAnon['status'] )
	);
	check(
		'content.category_search_admin_includes',
		200 === $catSearchAdmin['status'] && false !== strpos( $catSearchAdmin['body'], $postUrl( 10 ) ),
		array( 'status' => $catSearchAdmin['status'] )
	);

	// 2f. Post type target srm_book.
	reset_rules();
	$bookTypeRule = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array(
			'actor' => $admin,
			'nonce' => true,
			'json'  => content_rule_payload( 'Book post type', 'post_type', 'srm_book', array( content_type_condition( array( 'srm_book' ) ) ), 'deny' ),
		)
	);
	check( 'content.book_post_type_rule_created', 201 === $bookTypeRule['status'], array( 'status' => $bookTypeRule['status'] ) );

	$bookQueryAnon = http( 'GET', '/?post_type=srm_book' );
	$bookFeedQuery = http( 'GET', '/?post_type=srm_book&feed=rss2' );
	$bookArchiveAnon = http( 'GET', '/srm-books/' );
	$bookGenreAnon = http( 'GET', $genreArchive );
	$bookSingularAnon = http( 'GET', $bookUrl( 11 ) );
	$bookSearchAnon = http( 'GET', '/?s=SRM+Book+Secret' );
	$bookAdminArchive = http( 'GET', '/srm-books/', array( 'actor' => $admin ) );
	$bookAdminSearch = http( 'GET', '/?s=SRM+Book+Secret', array( 'actor' => $admin ) );
	check( 'content.book_query_archive_anon_403', is_restricted_frontend( $bookQueryAnon ), array( 'status' => $bookQueryAnon['status'] ) );
	check( 'content.book_query_feed_anon_403', is_restricted_frontend( $bookFeedQuery ), array( 'status' => $bookFeedQuery['status'] ) );
	check( 'content.book_rewrite_archive_anon_403', is_restricted_frontend( $bookArchiveAnon ), array( 'status' => $bookArchiveAnon['status'] ) );
	check( 'content.book_genre_archive_anon_403', is_restricted_frontend( $bookGenreAnon ), array( 'status' => $bookGenreAnon['status'] ) );
	check( 'content.book_singular_anon_403', is_restricted_frontend( $bookSingularAnon ), array( 'status' => $bookSingularAnon['status'] ) );
	check( 'content.book_search_anon_403', is_restricted_frontend( $bookSearchAnon ), array( 'status' => $bookSearchAnon['status'] ) );
	check(
		'content.book_archive_admin_200',
		200 === $bookAdminArchive['status'] && false !== strpos( $bookAdminArchive['body'], $bookUrl( 11 ) ),
		array( 'status' => $bookAdminArchive['status'] )
	);
	check(
		'content.book_search_admin_200_includes',
		200 === $bookAdminSearch['status'] && false !== strpos( $bookAdminSearch['body'], $bookUrl( 11 ) ),
		array( 'status' => $bookAdminSearch['status'], 'contains_permalink' => false !== strpos( $bookAdminSearch['body'], $bookUrl( 11 ) ) )
	);

	$bookRestListAnon  = http( 'GET', '/wp-json/wp/v2/srm_books' );
	$bookRestSingleAnon = http( 'GET', '/wp-json/wp/v2/srm_books/11' );
	$bookRestSubSingle = http( 'GET', '/wp-json/wp/v2/srm_books/11', array( 'actor' => $sub, 'nonce' => true ) );
	$bookRestAdminList = http( 'GET', '/wp-json/wp/v2/srm_books', array( 'actor' => $admin, 'nonce' => true ) );
	$bookRestAdminSingle = http( 'GET', '/wp-json/wp/v2/srm_books/11', array( 'actor' => $admin, 'nonce' => true ) );
	check( 'content.book_rest_collection_anon_403', is_restricted_rest( $bookRestListAnon ), array( 'status' => $bookRestListAnon['status'], 'json' => $bookRestListAnon['json'] ) );
	check( 'content.book_rest_single_anon_403', is_restricted_rest( $bookRestSingleAnon ), array( 'status' => $bookRestSingleAnon['status'], 'json' => $bookRestSingleAnon['json'] ) );
	check( 'content.book_rest_single_subscriber_403', is_restricted_rest( $bookRestSubSingle ), array( 'status' => $bookRestSubSingle['status'] ) );
	check( 'content.book_rest_collection_admin_200', 200 === $bookRestAdminList['status'] && is_array( $bookRestAdminList['json'] ), array( 'status' => $bookRestAdminList['status'] ) );
	check( 'content.book_rest_single_admin_200', 200 === $bookRestAdminSingle['status'] && (int) ( $bookRestAdminSingle['json']['id'] ?? 0 ) === 11, array( 'status' => $bookRestAdminSingle['status'] ) );

	// Taxonomy target srm_genre:5 (book genre).
	reset_rules();
	$genreRule = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array(
			'actor' => $admin,
			'nonce' => true,
			'json'  => content_rule_payload( 'Book genre 5', 'taxonomy', 'srm_genre:5', array( content_type_condition( array( 'srm_book' ) ) ), 'deny' ),
		)
	);
	check( 'content.book_genre_rule_created', 201 === $genreRule['status'], array( 'status' => $genreRule['status'] ) );
	$genreArchiveAnon = http( 'GET', $genreArchive );
	$genreArchiveAdmin = http( 'GET', $genreArchive, array( 'actor' => $admin ) );
	$genreSingleAnon = http( 'GET', $bookUrl( 11 ) );
	$genreRestListAnon = http( 'GET', '/wp-json/wp/v2/srm_books' );
	$genreRestListAdmin = http( 'GET', '/wp-json/wp/v2/srm_books', array( 'actor' => $admin, 'nonce' => true ) );
	$genreRestSingleSub = http( 'GET', '/wp-json/wp/v2/srm_books/11', array( 'actor' => $sub, 'nonce' => true ) );
	$genreSearchAnon = http( 'GET', '/?s=SRM+Book+Secret' );
	$genreSearchAdmin = http( 'GET', '/?s=SRM+Book+Secret', array( 'actor' => $admin ) );
	check( 'content.book_genre_archive_anon_403', is_restricted_frontend( $genreArchiveAnon ), array( 'status' => $genreArchiveAnon['status'], 'url' => $genreArchive ) );
	check( 'content.book_genre_archive_admin_200', 200 === $genreArchiveAdmin['status'], array( 'status' => $genreArchiveAdmin['status'] ) );
	check( 'content.book_genre_singular_anon_403', is_restricted_frontend( $genreSingleAnon ), array( 'status' => $genreSingleAnon['status'] ) );
	check( 'content.book_genre_rest_single_subscriber_403', is_restricted_rest( $genreRestSingleSub ), array( 'status' => $genreRestSingleSub['status'] ) );
	$genreListAnonIds  = extract_ids( $genreRestListAnon['json'] );
	$genreListAdminIds = extract_ids( $genreRestListAdmin['json'] );
	check(
		'content.book_genre_rest_listing_excludes_anon',
		200 === $genreRestListAnon['status'] && ! in_array( 11, $genreListAnonIds, true ) && ! in_array( 12, $genreListAnonIds, true ),
		array( 'status' => $genreRestListAnon['status'], 'ids' => $genreListAnonIds )
	);
	check(
		'content.book_genre_rest_listing_admin_includes',
		200 === $genreRestListAdmin['status'] && in_array( 11, $genreListAdminIds, true ) && in_array( 12, $genreListAdminIds, true ),
		array( 'status' => $genreRestListAdmin['status'], 'ids' => $genreListAdminIds )
	);
	check(
		'content.book_genre_search_excludes_anon',
		200 === $genreSearchAnon['status'] && false === strpos( $genreSearchAnon['body'], $bookUrl( 11 ) ),
		array( 'status' => $genreSearchAnon['status'] )
	);
	check(
		'content.book_genre_search_admin_includes',
		200 === $genreSearchAdmin['status'] && false !== strpos( $genreSearchAdmin['body'], $bookUrl( 11 ) ),
		array( 'status' => $genreSearchAdmin['status'] )
	);

	// 2g. REST search route with post_type post rule.
	reset_rules();
	$postTypeRule = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array(
			'actor' => $admin,
			'nonce' => true,
			'json'  => content_rule_payload( 'Post type post', 'post_type', 'post', array( content_type_condition( array( 'post' ) ) ), 'deny' ),
		)
	);
	check( 'content.post_type_post_rule_created', 201 === $postTypeRule['status'], array( 'status' => $postTypeRule['status'] ) );
	$restSearchRouteSub = http( 'GET', '/wp-json/wp/v2/search?type=post&subtype=post&search=SRM', array( 'actor' => $sub, 'nonce' => true ) );
	$restSearchRouteAdmin = http( 'GET', '/wp-json/wp/v2/search?type=post&subtype=post&search=SRM', array( 'actor' => $admin, 'nonce' => true ) );
	check( 'content.rest_search_route_subscriber_403', is_restricted_rest( $restSearchRouteSub ), array( 'status' => $restSearchRouteSub['status'], 'json' => $restSearchRouteSub['json'] ) );
	check(
		'content.rest_search_route_admin_200',
		200 === $restSearchRouteAdmin['status'] && is_array( $restSearchRouteAdmin['json'] ),
		array( 'status' => $restSearchRouteAdmin['status'], 'count' => is_array( $restSearchRouteAdmin['json'] ) ? count( $restSearchRouteAdmin['json'] ) : null )
	);

	// 2h. Media whole-library target.
	reset_rules();
	$mediaRule = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array(
			'actor' => $admin,
			'nonce' => true,
			'json'  => content_rule_payload( 'Whole media library', 'media', '', array( content_type_condition( array( 'attachment' ) ) ), 'deny' ),
		)
	);
	check( 'content.media_rule_created', 201 === $mediaRule['status'], array( 'status' => $mediaRule['status'], 'json' => $mediaRule['json'] ) );
	$mediaListSub = http( 'GET', '/wp-json/wp/v2/media', array( 'actor' => $sub, 'nonce' => true ) );
	$mediaItemSub = http( 'GET', '/wp-json/wp/v2/media/13', array( 'actor' => $sub, 'nonce' => true ) );
	$mediaListAdmin = http( 'GET', '/wp-json/wp/v2/media', array( 'actor' => $admin, 'nonce' => true ) );
	$mediaItemAdmin = http( 'GET', '/wp-json/wp/v2/media/13', array( 'actor' => $admin, 'nonce' => true ) );
	check( 'content.media_rest_collection_subscriber_403', is_restricted_rest( $mediaListSub ), array( 'status' => $mediaListSub['status'], 'json' => $mediaListSub['json'] ) );
	check( 'content.media_rest_item_subscriber_403', is_restricted_rest( $mediaItemSub ), array( 'status' => $mediaItemSub['status'], 'json' => $mediaItemSub['json'] ) );
	check( 'content.media_rest_collection_admin_200', 200 === $mediaListAdmin['status'] && is_array( $mediaListAdmin['json'] ), array( 'status' => $mediaListAdmin['status'] ) );
	check( 'content.media_rest_item_admin_200', 200 === $mediaItemAdmin['status'] && (int) ( $mediaItemAdmin['json']['id'] ?? 0 ) === 13, array( 'status' => $mediaItemAdmin['status'] ) );

	// 2i. Redirect and message actions.
	reset_rules();
	$redirectRule = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array(
			'actor' => $admin,
			'nonce' => true,
			'json'  => content_rule_payload( 'Redirect page 7', 'post', '7', array( content_type_condition( array( 'page' ) ) ), 'redirect', array( 'redirect_url' => '/local-path' ) ),
		)
	);
	check( 'content.redirect_rule_created', 201 === $redirectRule['status'], array( 'status' => $redirectRule['status'], 'json' => $redirectRule['json'] ) );
	$redirAnon = http( 'GET', $postUrl( 7 ) );
	$redirSub  = http( 'GET', $postUrl( 7 ), array( 'actor' => $sub ) );
	$redirAdmin = http( 'GET', $postUrl( 7 ), array( 'actor' => $admin ) );
	check(
		'content.redirect_rule_anonymous_302_location',
		302 === $redirAnon['status'] && '/local-path' === parse_url( $redirAnon['location'], PHP_URL_PATH ),
		array( 'status' => $redirAnon['status'], 'location' => $redirAnon['location'] )
	);
	check(
		'content.redirect_rule_subscriber_302_location',
		302 === $redirSub['status'] && '/local-path' === parse_url( $redirSub['location'], PHP_URL_PATH ),
		array( 'status' => $redirSub['status'], 'location' => $redirSub['location'] )
	);
	check( 'content.redirect_rule_admin_200', 200 === $redirAdmin['status'], array( 'status' => $redirAdmin['status'] ) );

	reset_rules();
	$messageRule = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array(
			'actor' => $admin,
			'nonce' => true,
			'json'  => content_rule_payload( 'Message page 7', 'post', '7', array( content_type_condition( array( 'page' ) ) ), 'message', array( 'message' => 'SRM Custom Restriction Message' ) ),
		)
	);
	$msgAnon = http( 'GET', $postUrl( 7 ) );
	$msgAdmin = http( 'GET', $postUrl( 7 ), array( 'actor' => $admin ) );
	check(
		'content.message_rule_renders_configured_message',
		201 === $messageRule['status'] && is_restricted_frontend( $msgAnon ) && false !== strpos( $msgAnon['body'], 'SRM Custom Restriction Message' ),
		array( 'create' => $messageRule['status'], 'status' => $msgAnon['status'], 'has_message' => false !== strpos( $msgAnon['body'], 'SRM Custom Restriction Message' ) )
	);
	check( 'content.message_rule_admin_200', 200 === $msgAdmin['status'], array( 'status' => $msgAdmin['status'] ) );

	// 2j. Access Inspector.
	reset_rules();
	$inspRule = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/rules',
		array(
			'actor' => $admin,
			'nonce' => true,
			'json'  => content_rule_payload( 'Inspector post 9', 'post', '9', array( content_type_condition( array( 'post' ) ) ), 'deny' ),
		)
	);
	$inspUrl = $BASE . $postUrl( 9 );
	$inspAdmin = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/access-inspector',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'url' => $inspUrl, 'subject_type' => 'user', 'subject_key' => '1' ) )
	);
	$inspChecksAdmin = is_array( $inspAdmin['json']['checks'] ?? null ) ? $inspAdmin['json']['checks'] : array();
	$contentCheckAdmin = check_by_id( $inspChecksAdmin, 'synergy-content-access' );
	check(
		'inspector.admin_content_check_not_applicable_overall_allowed',
		201 === $inspRule['status']
			&& 200 === $inspAdmin['status']
			&& is_array( $contentCheckAdmin )
			&& 'not_applicable' === ( $contentCheckAdmin['result'] ?? '' )
			&& 'allowed' === ( $inspAdmin['json']['overall'] ?? '' ),
		array(
			'create'   => $inspRule['status'],
			'status'   => $inspAdmin['status'],
			'overall'  => $inspAdmin['json']['overall'] ?? null,
			'check'    => $contentCheckAdmin,
		)
	);
	$inspSub = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/access-inspector',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'url' => $inspUrl, 'subject_type' => 'user', 'subject_key' => '2' ) )
	);
	$inspChecksSub = is_array( $inspSub['json']['checks'] ?? null ) ? $inspSub['json']['checks'] : array();
	$contentCheckSub = check_by_id( $inspChecksSub, 'synergy-content-access' );
	check(
		'inspector.subscriber_content_check_deny_overall_denied',
		200 === $inspSub['status']
			&& is_array( $contentCheckSub )
			&& 'deny' === ( $contentCheckSub['result'] ?? '' )
			&& 'denied' === ( $inspSub['json']['overall'] ?? '' ),
		array(
			'status'  => $inspSub['status'],
			'overall' => $inspSub['json']['overall'] ?? null,
			'check'   => $contentCheckSub,
		)
	);
	$inspCompare = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/access-inspector/compare',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'url' => $inspUrl ) )
	);
	$compareByRole = array();
	if ( is_array( $inspCompare['json'] ) ) {
		foreach ( $inspCompare['json'] as $item ) {
			if ( is_array( $item ) && isset( $item['role_key'] ) ) {
				$compareByRole[ $item['role_key'] ] = $item['overall'] ?? null;
			}
		}
	}
	check(
		'inspector.compare_roles_ok',
		200 === $inspCompare['status']
			&& isset( $compareByRole['administrator'], $compareByRole['subscriber'] )
			&& 'allowed' === $compareByRole['administrator']
			&& 'denied' === $compareByRole['subscriber'],
		array( 'status' => $inspCompare['status'], 'roles' => $compareByRole )
	);

	// ---------------------------------------------------------------------
	// Phase 3: role lifecycle
	// ---------------------------------------------------------------------
	section( 'Phase 3: role lifecycle actor/protected guards, CAS renew/cancel, sweep, settings, pagination' );

	reset_rules();
	reset_lifecycle();
	set_user_caps( 5, array( 'subscriber' ) );
	set_user_caps( 6, array( 'subscriber' ) );

	$usersPage1 = http( 'GET', '/wp-json/synergy-role-manager/v1/lifecycles/users?per_page=10&page=1', array( 'actor' => $admin, 'nonce' => true ) );
	$usersJson  = is_array( $usersPage1['json'] ) ? $usersPage1['json'] : array();
	$expectedPaginationKeys = array( 'items', 'total', 'page', 'per_page', 'pages', 'has_more' );
	$missingKeys = array_values( array_diff( $expectedPaginationKeys, array_keys( $usersJson ) ) );
	$firstItem = is_array( $usersJson['items'][0] ?? null ) ? $usersJson['items'][0] : array();
	check(
		'lifecycle.users_picker_pagination_shape',
		200 === $usersPage1['status']
			&& array() === $missingKeys
			&& 1 === (int) ( $usersJson['page'] ?? 0 )
			&& 10 === (int) ( $usersJson['per_page'] ?? 0 )
			&& (int) ( $usersJson['total'] ?? 0 ) >= 29
			&& (int) ( $usersJson['pages'] ?? 0 ) >= 3
			&& 10 === count( $usersJson['items'] ?? array() )
			&& true === ( $usersJson['has_more'] ?? null ),
		array(
			'status' => $usersPage1['status'],
			'total'  => $usersJson['total'] ?? null,
			'page'   => $usersJson['page'] ?? null,
			'per_page' => $usersJson['per_page'] ?? null,
			'pages'  => $usersJson['pages'] ?? null,
			'has_more' => $usersJson['has_more'] ?? null,
			'first'  => $firstItem,
			'missing_keys' => $missingKeys,
		)
	);
	check(
		'lifecycle.users_picker_item_shape',
		isset( $firstItem['id'], $firstItem['user_login'], $firstItem['display_name'] ),
		$firstItem
	);
	$usersPage3 = http( 'GET', '/wp-json/synergy-role-manager/v1/lifecycles/users?per_page=10&page=3', array( 'actor' => $admin, 'nonce' => true ) );
	$page3 = is_array( $usersPage3['json'] ) ? $usersPage3['json'] : array();
	check(
		'lifecycle.users_picker_last_page',
		200 === $usersPage3['status']
			&& 3 === (int) ( $page3['page'] ?? 0 )
			&& false === ( $page3['has_more'] ?? null )
			&& (int) ( $page3['total'] ?? 0 ) === ( 20 + count( $page3['items'] ?? array() ) )
			&& count( $page3['items'] ?? array() ) > 0,
		array( 'status' => $usersPage3['status'], 'page' => $page3['page'] ?? null, 'total' => $page3['total'] ?? null, 'count' => count( $page3['items'] ?? array() ), 'has_more' => $page3['has_more'] ?? null )
	);
	$usersSearch = http( 'GET', '/wp-json/synergy-role-manager/v1/lifecycles/users?search=srm_target&per_page=100&page=1', array( 'actor' => $admin, 'nonce' => true ) );
	$searchJson  = is_array( $usersSearch['json'] ) ? $usersSearch['json'] : array();
	check(
		'lifecycle.users_picker_search',
		200 === $usersSearch['status']
			&& 25 === (int) ( $searchJson['total'] ?? 0 )
			&& 25 === count( $searchJson['items'] ?? array() )
			&& false === ( $searchJson['has_more'] ?? null )
			&& 1 === (int) ( $searchJson['pages'] ?? 0 ),
		array( 'status' => $usersSearch['status'], 'total' => $searchJson['total'] ?? null, 'count' => count( $searchJson['items'] ?? array() ), 'pages' => $searchJson['pages'] ?? null, 'has_more' => $searchJson['has_more'] ?? null )
	);
	$usersMissing = http( 'GET', '/wp-json/synergy-role-manager/v1/lifecycles/users?search=zzz_no_such_user_zzz', array( 'actor' => $admin, 'nonce' => true ) );
	$missingJson  = is_array( $usersMissing['json'] ) ? $usersMissing['json'] : array();
	check(
		'lifecycle.users_picker_empty_search',
		200 === $usersMissing['status']
			&& 0 === (int) ( $missingJson['total'] ?? -1 )
			&& 0 === count( $missingJson['items'] ?? array() )
			&& 0 === (int) ( $missingJson['pages'] ?? -1 )
			&& false === ( $missingJson['has_more'] ?? null ),
		array( 'status' => $usersMissing['status'], 'json' => $missingJson )
	);
	$usersNonAdmin = http( 'GET', '/wp-json/synergy-role-manager/v1/lifecycles/users', array( 'actor' => $sub, 'nonce' => true ) );
	check( 'lifecycle.users_picker_requires_manage_options', 403 === $usersNonAdmin['status'], array( 'status' => $usersNonAdmin['status'], 'json' => $usersNonAdmin['json'] ) );

	$uc5Before = http( 'GET', '/?rest_route=/srm-test/v1/user-can&user_id=5&cap=edit_posts' );
	check(
		'lifecycle.user5_baseline_without_edit_posts',
		200 === $uc5Before['status'] && false === ( $uc5Before['json']['can'] ?? null ),
		$uc5Before['json']
	);

	$assignByMgr = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/lifecycles',
		array( 'actor' => $mgr, 'nonce' => true, 'json' => array( 'user_id' => 5, 'role_key' => 'author', 'duration_days' => 5 ) )
	);
	check(
		'lifecycle.actor_without_promote_users_forbidden',
		403 === $assignByMgr['status'] && 'arm_lifecycle_forbidden' === ( $assignByMgr['json']['code'] ?? '' ),
		array( 'status' => $assignByMgr['status'], 'json' => $assignByMgr['json'] )
	);

	$assignAdminRole = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/lifecycles',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'user_id' => 5, 'role_key' => 'administrator', 'duration_days' => 5 ) )
	);
	check(
		'lifecycle.assign_protected_role_rejected',
		403 === $assignAdminRole['status'] && 'arm_lifecycle_protected_role' === ( $assignAdminRole['json']['code'] ?? '' ),
		array( 'status' => $assignAdminRole['status'], 'json' => $assignAdminRole['json'] )
	);

	$assignBadExpiry = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/lifecycles',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'user_id' => 5, 'role_key' => 'author', 'duration_days' => 0 ) )
	);
	check(
		'lifecycle.assign_invalid_expiry_rejected',
		400 === $assignBadExpiry['status'] && 'arm_lifecycle_invalid_expiry' === ( $assignBadExpiry['json']['code'] ?? '' ),
		array( 'status' => $assignBadExpiry['status'], 'json' => $assignBadExpiry['json'] )
	);

	$assignAuthor = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/lifecycles',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'user_id' => 5, 'role_key' => 'author', 'duration_days' => 5 ) )
	);
	$lifeId = is_array( $assignAuthor['json'] ) ? (int) ( $assignAuthor['json']['id'] ?? 0 ) : 0;
	check(
		'lifecycle.assign_author_created',
		201 === $assignAuthor['status']
			&& $lifeId > 0
			&& 'author' === ( $assignAuthor['json']['assignment']['role_key'] ?? '' )
			&& (int) ( $assignAuthor['json']['assignment']['user_id'] ?? 0 ) === 5,
		array( 'status' => $assignAuthor['status'], 'json' => $assignAuthor['json'] )
	);
	$uc5After = http( 'GET', '/?rest_route=/srm-test/v1/user-can&user_id=5&cap=edit_posts' );
	check(
		'lifecycle.assign_grants_role',
		200 === $uc5After['status'] && true === ( $uc5After['json']['can'] ?? null ) && in_array( 'author', (array) ( $uc5After['json']['roles'] ?? array() ), true ),
		$uc5After['json']
	);

	$assignDup = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/lifecycles',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'user_id' => 5, 'role_key' => 'author', 'duration_days' => 5 ) )
	);
	check(
		'lifecycle.assign_duplicate_conflict',
		409 === $assignDup['status'] && 'arm_lifecycle_already_assigned' === ( $assignDup['json']['code'] ?? '' ),
		array( 'status' => $assignDup['status'], 'json' => $assignDup['json'] )
	);

	$renew = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/lifecycles/' . $lifeId . '/renew',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'duration_days' => 3 ) )
	);
	$renewExpiry = is_array( $renew['json'] ) ? (string) ( $renew['json']['expires_at'] ?? '' ) : '';
	check(
		'lifecycle.renew_increments_count_and_extends',
		200 === $renew['status']
			&& 1 === (int) ( $renew['json']['assignment']['renewal_count'] ?? -1 )
			&& '' !== $renewExpiry
			&& strtotime( $renewExpiry . ' UTC' ) > strtotime( (string) ( $assignAuthor['json']['expires_at'] ?? '' ) . ' UTC' ),
		array( 'status' => $renew['status'], 'old_expiry' => $assignAuthor['json']['expires_at'] ?? null, 'new_expiry' => $renewExpiry, 'json' => $renew['json'] )
	);

	$events = http( 'GET', '/wp-json/synergy-role-manager/v1/lifecycles/' . $lifeId . '/events', array( 'actor' => $admin, 'nonce' => true ) );
	$eventTypes = array();
	if ( is_array( $events['json'] ) ) {
		foreach ( $events['json'] as $ev ) {
			if ( is_array( $ev ) && isset( $ev['event_type'] ) ) {
				$eventTypes[] = (string) $ev['event_type'];
			}
		}
	}
	check(
		'lifecycle.events_list_assigned_and_renewed',
		200 === $events['status'] && in_array( 'assigned', $eventTypes, true ) && in_array( 'renewed', $eventTypes, true ),
		array( 'status' => $events['status'], 'event_types' => $eventTypes )
	);

	$cancel = http( 'DELETE', '/wp-json/synergy-role-manager/v1/lifecycles/' . $lifeId, array( 'actor' => $admin, 'nonce' => true ) );
	$uc5Cancelled = http( 'GET', '/?rest_route=/srm-test/v1/user-can&user_id=5&cap=edit_posts' );
	check(
		'lifecycle.cancel_removes_managed_role',
		200 === $cancel['status']
			&& true === ( $cancel['json']['role_removed'] ?? null )
			&& 200 === $uc5Cancelled['status']
			&& false === ( $uc5Cancelled['json']['can'] ?? null )
			&& ! in_array( 'author', (array) ( $uc5Cancelled['json']['roles'] ?? array() ), true )
			&& in_array( 'subscriber', (array) ( $uc5Cancelled['json']['roles'] ?? array() ), true ),
		array( 'cancel' => $cancel['json'], 'user' => $uc5Cancelled['json'] )
	);
	$cancelRepeat = http( 'DELETE', '/wp-json/synergy-role-manager/v1/lifecycles/' . $lifeId, array( 'actor' => $admin, 'nonce' => true ) );
	check(
		'lifecycle.cancel_repeat_not_active',
		409 === $cancelRepeat['status'] && 'arm_lifecycle_not_active' === ( $cancelRepeat['json']['code'] ?? '' ),
		array( 'status' => $cancelRepeat['status'], 'json' => $cancelRepeat['json'] )
	);
	$renewCancelled = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/lifecycles/' . $lifeId . '/renew',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'duration_days' => 3 ) )
	);
	check(
		'lifecycle.renew_cancelled_not_active',
		409 === $renewCancelled['status'] && 'arm_lifecycle_not_active' === ( $renewCancelled['json']['code'] ?? '' ),
		array( 'status' => $renewCancelled['status'], 'json' => $renewCancelled['json'] )
	);

	// Preexisting role is kept on cancel.
	$assignSub = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/lifecycles',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'user_id' => 6, 'role_key' => 'subscriber', 'duration_days' => 5 ) )
	);
	$subLifeId = is_array( $assignSub['json'] ) ? (int) ( $assignSub['json']['id'] ?? 0 ) : 0;
	$cancelSub = http( 'DELETE', '/wp-json/synergy-role-manager/v1/lifecycles/' . $subLifeId, array( 'actor' => $admin, 'nonce' => true ) );
	$uc6 = http( 'GET', '/?rest_route=/srm-test/v1/user-can&user_id=6&cap=read' );
	check(
		'lifecycle.cancel_keeps_preexisting_role',
		201 === $assignSub['status']
			&& $subLifeId > 0
			&& 200 === $cancelSub['status']
			&& false === ( $cancelSub['json']['role_removed'] ?? null )
			&& 200 === $uc6['status']
			&& true === ( $uc6['json']['can'] ?? null )
			&& in_array( 'subscriber', (array) ( $uc6['json']['roles'] ?? array() ), true ),
		array( 'assign' => $assignSub['json'], 'cancel' => $cancelSub['json'], 'user6' => $uc6['json'] )
	);

	// Expired assignment sweep + idempotence.
	$assignExp = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/lifecycles',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'user_id' => 5, 'role_key' => 'author', 'duration_days' => 1 ) )
	);
	$expLifeId = is_array( $assignExp['json'] ) ? (int) ( $assignExp['json']['id'] ?? 0 ) : 0;
	$st = $pdo->prepare( "UPDATE wp_arm_role_lifecycles SET expires_at = '2020-01-01 00:00:00' WHERE id = ?" );
	$st->execute( array( $expLifeId ) );
	$sweep1 = http( 'POST', '/wp-json/synergy-role-manager/v1/lifecycles/sweep', array( 'actor' => $admin, 'nonce' => true ) );
	$uc5Expired = http( 'GET', '/?rest_route=/srm-test/v1/user-can&user_id=5&cap=edit_posts' );
	$st = $pdo->prepare( 'SELECT status FROM wp_arm_role_lifecycles WHERE id = ?' );
	$st->execute( array( $expLifeId ) );
	$expStatus = (string) $st->fetchColumn();
	check(
		'lifecycle.sweep_expires_and_removes_role',
		201 === $assignExp['status']
			&& 200 === $sweep1['status']
			&& (int) ( $sweep1['json']['processed'] ?? 0 ) >= 1
			&& (int) ( $sweep1['json']['expired'] ?? 0 ) >= 1
			&& 'expired' === $expStatus
			&& 200 === $uc5Expired['status']
			&& false === ( $uc5Expired['json']['can'] ?? null )
			&& ! in_array( 'author', (array) ( $uc5Expired['json']['roles'] ?? array() ), true ),
		array( 'assign' => $assignExp['json'], 'sweep' => $sweep1['json'], 'status' => $expStatus, 'user' => $uc5Expired['json'] )
	);
	$sweep2 = http( 'POST', '/wp-json/synergy-role-manager/v1/lifecycles/sweep', array( 'actor' => $admin, 'nonce' => true ) );
	$expEvents = http( 'GET', '/wp-json/synergy-role-manager/v1/lifecycles/' . $expLifeId . '/events', array( 'actor' => $admin, 'nonce' => true ) );
	$expiredEventCount = 0;
	if ( is_array( $expEvents['json'] ) ) {
		foreach ( $expEvents['json'] as $ev ) {
			if ( is_array( $ev ) && 'expired' === ( $ev['event_type'] ?? '' ) ) {
				++$expiredEventCount;
			}
		}
	}
	check(
		'lifecycle.sweep_second_run_idempotent',
		200 === $sweep2['status']
			&& 0 === (int) ( $sweep2['json']['expired'] ?? -1 )
			&& 0 === (int) ( $sweep2['json']['processed'] ?? -1 )
			&& 1 === $expiredEventCount,
		array( 'sweep' => $sweep2['json'], 'expired_events' => $expiredEventCount )
	);

	// SQL-inserted protected-role row: renew rejected; cancel never removes administrator.
	$now = gmdate( 'Y-m-d H:i:s' );
	$future = gmdate( 'Y-m-d H:i:s', time() + 86400 * 5 );
	$ins = $pdo->prepare(
		'INSERT INTO wp_arm_role_lifecycles (user_id, role_key, status, expires_at, previous_roles_json, granted_by, granted_at, renewal_count, last_event_at, created_at, updated_at)
		 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
	);
	$ins->execute( array( 1, 'administrator', 'active', $future, '[]', 1, $now, 0, $now, $now, $now ) );
	$protectedLifeId = (int) $pdo->lastInsertId();
	$renewProtected = http(
		'POST',
		'/wp-json/synergy-role-manager/v1/lifecycles/' . $protectedLifeId . '/renew',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'duration_days' => 2 ) )
	);
	check(
		'lifecycle.renew_protected_role_rejected',
		403 === $renewProtected['status'] && 'arm_lifecycle_protected_role' === ( $renewProtected['json']['code'] ?? '' ),
		array( 'status' => $renewProtected['status'], 'json' => $renewProtected['json'] )
	);
	$cancelProtected = http( 'DELETE', '/wp-json/synergy-role-manager/v1/lifecycles/' . $protectedLifeId, array( 'actor' => $admin, 'nonce' => true ) );
	$ucAdminAfter = http( 'GET', '/?rest_route=/srm-test/v1/user-can&user_id=1&cap=manage_options' );
	$protEvents = http( 'GET', '/wp-json/synergy-role-manager/v1/lifecycles/' . $protectedLifeId . '/events', array( 'actor' => $admin, 'nonce' => true ) );
	$protKept = null;
	if ( is_array( $protEvents['json'] ) ) {
		foreach ( $protEvents['json'] as $ev ) {
			if ( is_array( $ev ) && is_array( $ev['detail'] ?? null ) && isset( $ev['detail']['role_kept'] ) ) {
				$protKept = $ev['detail']['role_kept'];
			}
		}
	}
	check(
		'lifecycle.cancel_protected_role_keeps_administrator',
		200 === $cancelProtected['status']
			&& false === ( $cancelProtected['json']['role_removed'] ?? null )
			&& 'protected_role' === $protKept
			&& 200 === $ucAdminAfter['status']
			&& true === ( $ucAdminAfter['json']['can'] ?? null )
			&& in_array( 'administrator', (array) ( $ucAdminAfter['json']['roles'] ?? array() ), true ),
		array( 'cancel' => $cancelProtected['json'], 'role_kept' => $protKept, 'admin' => $ucAdminAfter['json'] )
	);

	// Lifecycle settings validation / partial-write protection.
	$lcSettings = http( 'GET', '/wp-json/synergy-role-manager/v1/lifecycles/settings', array( 'actor' => $admin, 'nonce' => true ) );
	check(
		'lifecycle.settings_defaults',
		200 === $lcSettings['status']
			&& 'remove_role' === ( $lcSettings['json']['behavior'] ?? '' )
			&& 7 === (int) ( $lcSettings['json']['expiring_days'] ?? 0 )
			&& is_array( $lcSettings['json']['behaviors'] ?? null )
			&& in_array( 'remove_role', $lcSettings['json']['behaviors'], true )
			&& in_array( 'restore_previous', $lcSettings['json']['behaviors'], true ),
		array( 'status' => $lcSettings['status'], 'json' => $lcSettings['json'] )
	);
	$lcBadDays = http(
		'PUT',
		'/wp-json/synergy-role-manager/v1/lifecycles/settings',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'behavior' => 'restore_previous', 'expiring_days' => 999 ) )
	);
	$lcAfterBadDays = http( 'GET', '/wp-json/synergy-role-manager/v1/lifecycles/settings', array( 'actor' => $admin, 'nonce' => true ) );
	check(
		'lifecycle.settings_invalid_days_rejected_no_partial_write',
		400 === $lcBadDays['status']
			&& 'arm_lifecycle_invalid_days' === ( $lcBadDays['json']['code'] ?? '' )
			&& 'remove_role' === ( $lcAfterBadDays['json']['behavior'] ?? '' )
			&& 7 === (int) ( $lcAfterBadDays['json']['expiring_days'] ?? 0 ),
		array( 'put' => array( 'status' => $lcBadDays['status'], 'json' => $lcBadDays['json'] ), 'after' => $lcAfterBadDays['json'] )
	);
	$lcBadBehavior = http(
		'PUT',
		'/wp-json/synergy-role-manager/v1/lifecycles/settings',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'behavior' => 'explode', 'expiring_days' => 14 ) )
	);
	$lcAfterBadBehavior = http( 'GET', '/wp-json/synergy-role-manager/v1/lifecycles/settings', array( 'actor' => $admin, 'nonce' => true ) );
	check(
		'lifecycle.settings_invalid_behavior_rejected_no_partial_write',
		400 === $lcBadBehavior['status']
			&& 'arm_lifecycle_invalid_behavior' === ( $lcBadBehavior['json']['code'] ?? '' )
			&& 'remove_role' === ( $lcAfterBadBehavior['json']['behavior'] ?? '' )
			&& 7 === (int) ( $lcAfterBadBehavior['json']['expiring_days'] ?? 0 ),
		array( 'put' => array( 'status' => $lcBadBehavior['status'], 'json' => $lcBadBehavior['json'] ), 'after' => $lcAfterBadBehavior['json'] )
	);
	$lcValid = http(
		'PUT',
		'/wp-json/synergy-role-manager/v1/lifecycles/settings',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'behavior' => 'restore_previous', 'expiring_days' => 14 ) )
	);
	$lcAfterValid = http( 'GET', '/wp-json/synergy-role-manager/v1/lifecycles/settings', array( 'actor' => $admin, 'nonce' => true ) );
	check(
		'lifecycle.settings_valid_put_persists',
		200 === $lcValid['status']
			&& 'restore_previous' === ( $lcValid['json']['behavior'] ?? '' )
			&& 14 === (int) ( $lcValid['json']['expiring_days'] ?? 0 )
			&& 'restore_previous' === ( $lcAfterValid['json']['behavior'] ?? '' )
			&& 14 === (int) ( $lcAfterValid['json']['expiring_days'] ?? 0 ),
		array( 'put' => $lcValid['json'], 'after' => $lcAfterValid['json'] )
	);
	$lcRestore = http(
		'PUT',
		'/wp-json/synergy-role-manager/v1/lifecycles/settings',
		array( 'actor' => $admin, 'nonce' => true, 'json' => array( 'behavior' => 'remove_role', 'expiring_days' => 7 ) )
	);
	check( 'lifecycle.settings_restore_defaults', 200 === $lcRestore['status'] && 'remove_role' === ( $lcRestore['json']['behavior'] ?? '' ), $lcRestore['json'] );

} catch ( Throwable $e ) {
	check( 'harness.unexpected_exception', false, get_class( $e ) . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() );
} finally {
	try {
		reset_site_state();
	} catch ( Throwable $e ) {
		// ignore cleanup errors
	}
}

$total = count( $results );
$pass  = 0;
foreach ( $results as $r ) {
	if ( $r['pass'] ) {
		++$pass;
	}
}
$fail = $total - $pass;

$payload = array(
	'generated_at' => gmdate( 'c' ),
	'target'       => $BASE,
	'database'     => $DB,
	'summary'      => array( 'total' => $total, 'passed' => $pass, 'failed' => $fail ),
	'results'      => $results,
);

file_put_contents( $outFile, json_encode( $payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
file_put_contents( $logFile, implode( PHP_EOL, $assertLog ) . PHP_EOL . PHP_EOL . 'PASS ' . $pass . '/' . $total . ' FAIL ' . $fail . PHP_EOL );
file_put_contents( $reqFile, implode( PHP_EOL, $requestLog ) . PHP_EOL );

echo "\nSUMMARY: {$pass}/{$total} passed, {$fail} failed\n";
exit( $fail > 0 ? 1 : 0 );
