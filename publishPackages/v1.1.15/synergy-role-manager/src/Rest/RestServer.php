<?php
/**
 * Registers all REST API routes for Advanced Role Manager under the
 * `synergy-role-manager/v1` namespace. All routes require `manage_options`
 * (ARM_REQUIRED_CAPABILITY), enforced via a shared permission callback.
 *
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
		LifecycleController::register_routes( self::NAMESPACE_V1 );
		InspectorController::register_routes( self::NAMESPACE_V1 );
		SimulatorController::register_routes( self::NAMESPACE_V1 );
	}

	/**
	 * Shared permission callback for every route registered by this plugin.
	 */
	public static function check_permission(): bool {
		return current_user_can( ARM_REQUIRED_CAPABILITY );
	}
}
