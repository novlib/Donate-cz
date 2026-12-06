<?php
/**
 * Plugin Name:       Donate CZ
 * Plugin URI:        https://github.com/novlib/Donate-cz
 * Description:       Donations for Czech websites: one-time and monthly gifts, Czech payment gateways, QR payments and tax receipts.
 * Version:           1.0.3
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
 * Another copy of the plugin (e.g. a renamed folder such as _donate-cz)
 * is already loaded: load nothing, refuse activation and tell the
 * administrator, instead of redefining constants and classes.
 */
if ( defined( 'DCZ_VERSION' ) ) {
	$dcz_duplicate = array(
		'loaded'  => defined( 'DCZ_FILE' ) ? (string) constant( 'DCZ_FILE' ) : '',
		'ignored' => __FILE__,
	);
	add_action(
		'admin_notices',
		function () use ( $dcz_duplicate ) {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p>';
			echo esc_html(
				sprintf(
					/* translators: 1: folder of the loaded copy, 2: folder of the ignored copy. */
					__( 'Donate CZ is installed twice. The copy in %1$s is running; the copy in %2$s is not loaded. Deactivate and delete one of them.', 'donate-cz' ),
					basename( dirname( $dcz_duplicate['loaded'] ) ),
					basename( dirname( $dcz_duplicate['ignored'] ) )
				)
			);
			echo '</p></div>';
		}
	);
	register_activation_hook(
		__FILE__,
		function () {
			wp_die(
				esc_html__( 'Another copy of Donate CZ is already active. Deactivate it before activating this one.', 'donate-cz' ),
				esc_html__( 'Plugin not activated', 'donate-cz' ),
				array( 'back_link' => true )
			);
		}
	);
	unset( $dcz_duplicate );
	return;
}

/*
 * Plugin constants.
 *
 * The "Version:" header above is the single source of truth. DCZ_VERSION must
 * always equal it; bin/check-version.php enforces this in CI and
 * bin/bump-version.php updates both at once.
 */
define( 'DCZ_VERSION', '1.0.3' );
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

// Cron intervals on every request, before anything can schedule or list
// events (invalid_schedule otherwise); no container needed.
add_filter( 'cron_schedules', array( \DonateCZ\Core\Cron::class, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval -- 5 to 15 minutes by setting (spec 7.9).

register_activation_hook( __FILE__, array( \DonateCZ\Core\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( \DonateCZ\Core\Deactivator::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( \DonateCZ\Core\Plugin::class, 'boot' ) );
