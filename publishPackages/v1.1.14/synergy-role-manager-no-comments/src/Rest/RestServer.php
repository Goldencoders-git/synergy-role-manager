<?php
/**
 * @package SynergyRoleManager\Rest
 */

namespace SynergyRoleManager\Rest;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class RestServer {

	const NAMESPACE_V1 = 'synergy-role-manager/v1';

	public static function register_routes(): void {
		RolesController::register_routes( self::NAMESPACE_V1 );
		CapabilitiesController::register_routes( self::NAMESPACE_V1 );
		MatrixController::register_routes( self::NAMESPACE_V1 );
		AttributionController::register_routes( self::NAMESPACE_V1 );
		AuditController::register_routes( self::NAMESPACE_V1 );
		RulesController::register_routes( self::NAMESPACE_V1 );
		SettingsController::register_routes( self::NAMESPACE_V1 );
	}

	public static function check_permission(): bool {
		return current_user_can( ARM_REQUIRED_CAPABILITY );
	}
}
