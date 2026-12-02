<?php
/**
 * Plugin Name:       Donate CZ
 * Plugin URI:        https://github.com/novlib/Donate-cz
 * Description:       Plugin pro příjem darů na českých webových stránkách.
 * Version:           0.1.2
 * Requires at least: 6.4
 * Tested up to:      7.1
 * Requires PHP:      8.1
 * Author:            Libor Novotny
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       donate-cz
 * Domain Path:       /languages
 * Update URI:        https://github.com/novlib/Donate-cz
 *
 * @package Donate_Cz
 */

defined( 'ABSPATH' ) || exit;

/*
 * Plugin constants.
 *
 * The "Version:" header above is the single source of truth. DCZ_VERSION must
 * always equal it; bin/check-version.php enforces this in CI and
 * bin/bump-version.php updates both at once.
 */
define( 'DCZ_VERSION', '0.1.2' );
define( 'DCZ_FILE', __FILE__ );
define( 'DCZ_PATH', plugin_dir_path( __FILE__ ) );
define( 'DCZ_URL', plugin_dir_url( __FILE__ ) );

/*
 * Legacy constant names used by the 0.1.x code base. Kept as aliases until the
 * code is moved to the DonateCZ\ namespace (milestone M1).
 */
define( 'DONATE_CZ_VERSION', DCZ_VERSION );
define( 'DONATE_CZ_FILE', DCZ_FILE );
define( 'DONATE_CZ_PATH', DCZ_PATH );
define( 'DONATE_CZ_URL', DCZ_URL );

require_once DCZ_PATH . 'includes/class-donate-cz.php';
require_once DCZ_PATH . 'includes/class-donate-cz-updater.php';

register_activation_hook( __FILE__, array( 'Donate_Cz', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Donate_Cz', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function (): void {
		Donate_Cz::instance();
	}
);
