<?php
/**
 * Plugin capabilities and roles.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Custom capabilities (spec 14.1).
 *
 * Administrators get all of them. The "dcz_manager" role manages campaigns,
 * donations and donors but has no access to settings (gateway keys).
 */
final class Capabilities {

	public const MANAGE_CAMPAIGNS = 'dcz_manage_campaigns';
	public const VIEW_DONATIONS   = 'dcz_view_donations';
	public const MANAGE_DONATIONS = 'dcz_manage_donations';
	public const REFUND           = 'dcz_refund';
	public const MANAGE_DONORS    = 'dcz_manage_donors';
	public const MANAGE_SETTINGS  = 'dcz_manage_settings';
	public const EXPORT           = 'dcz_export';
	public const VIEW_REPORTS     = 'dcz_view_reports';

	public const MANAGER_ROLE = 'dcz_manager';

	/**
	 * All plugin capabilities.
	 *
	 * @return list<string>
	 */
	public static function all(): array {
		return array(
			self::MANAGE_CAMPAIGNS,
			self::VIEW_DONATIONS,
			self::MANAGE_DONATIONS,
			self::REFUND,
			self::MANAGE_DONORS,
			self::MANAGE_SETTINGS,
			self::EXPORT,
			self::VIEW_REPORTS,
		);
	}

	/**
	 * Capabilities of the donation manager role.
	 *
	 * @return list<string>
	 */
	public static function manager_caps(): array {
		return array_values( array_diff( self::all(), array( self::MANAGE_SETTINGS ) ) );
	}

	/**
	 * Adds the capabilities to administrators and creates the manager role.
	 *
	 * Idempotent: safe to run on every migration.
	 */
	public static function install(): void {
		$admin = get_role( 'administrator' );
		if ( $admin instanceof \WP_Role ) {
			foreach ( self::all() as $cap ) {
				$admin->add_cap( $cap );
			}
		}

		$caps = array(
			'read'         => true,
			'upload_files' => true,
		);
		foreach ( self::manager_caps() as $cap ) {
			$caps[ $cap ] = true;
		}

		$role = get_role( self::MANAGER_ROLE );
		if ( ! $role instanceof \WP_Role ) {
			add_role( self::MANAGER_ROLE, 'Donation manager', $caps );
			return;
		}
		// Bring an existing role in line: add missing caps, never grant settings.
		foreach ( $caps as $cap => $grant ) {
			$role->add_cap( $cap, $grant );
		}
		$role->remove_cap( self::MANAGE_SETTINGS );
	}

	/**
	 * Removes the role and all plugin capabilities from every role.
	 */
	public static function uninstall(): void {
		remove_role( self::MANAGER_ROLE );
		foreach ( wp_roles()->role_objects as $role ) {
			foreach ( self::all() as $cap ) {
				$role->remove_cap( $cap );
			}
		}
	}

	/**
	 * Translated role name for display (the stored name is untranslated).
	 */
	public static function manager_role_label(): string {
		return __( 'Donation manager', 'donate-cz' );
	}
}
