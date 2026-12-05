<?php
/**
 * Plugin Name:       Donate CZ
 * Plugin URI:        https://github.com/novlib/Donate-cz
 * Description:       Donations for Czech websites: one-time and monthly gifts, Czech payment gateways, QR payments and tax receipts.
 * Version:           1.0.1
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
 * @package DonateCZ
 */

// This file must stay parseable by old PHP versions so that the version
// guard below can show a message instead of a fatal error.

defined( 'ABSPATH' ) || exit;

/*
 * Plugin constants.
 *
 * The "Version:" header above is the single source of truth. DCZ_VERSION must
 * always equal it; bin/check-version.php enforces this in CI and
 * bin/bump-version.php updates both at once.
 */
define( 'DCZ_VERSION', '1.0.1' );
define( 'DCZ_FILE', __FILE__ );
define( 'DCZ_PATH', plugin_dir_path( __FILE__ ) );
define( 'DCZ_URL', plugin_dir_url( __FILE__ ) );
define( 'DCZ_MIN_PHP', '8.1' );
define( 'DCZ_MIN_WP', '6.4' );

if ( version_compare( PHP_VERSION, DCZ_MIN_PHP, '<' ) ) {
	add_action(
		'admin_notices',
		function () {
			echo '<div class="notice notice-error"><p>';
			echo esc_html(
				sprintf(
					/* translators: 1: required PHP version, 2: current PHP version. */
					__( 'Donate CZ requires PHP %1$s or newer. This site runs PHP %2$s. The plugin is inactive.', 'donate-cz' ),
					DCZ_MIN_PHP,
					PHP_VERSION
				)
			);
			echo '</p></div>';
		}
	);
	return;
}

require_once DCZ_PATH . 'includes/Core/Autoloader.php';
\DonateCZ\Core\Autoloader::register( DCZ_PATH . 'includes' );

register_activation_hook( __FILE__, array( \DonateCZ\Core\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \DonateCZ\Core\Deactivator::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( \DonateCZ\Core\Plugin::class, 'boot' ) );
