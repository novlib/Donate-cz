<?php
/**
 * Plugin Name:       Donate-cz
 * Plugin URI:        https://github.com/novlib/Donate-cz
 * Description:       Plugin pro příjem darů na českých webových stránkách.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Author:            Libor Novotny
 * Update URI:        https://github.com/novlib/Donate-cz
 * Text Domain:       donate-cz
 * Domain Path:       /languages
 *
 * @package Donate_Cz
 */

defined( 'ABSPATH' ) || exit;

/*
 * Plugin constants.
 */
define( 'DONATE_CZ_VERSION', '0.1.0' );
define( 'DONATE_CZ_FILE', __FILE__ );
define( 'DONATE_CZ_PATH', plugin_dir_path( __FILE__ ) );
define( 'DONATE_CZ_URL', plugin_dir_url( __FILE__ ) );

require_once DONATE_CZ_PATH . 'includes/class-donate-cz.php';
require_once DONATE_CZ_PATH . 'includes/class-donate-cz-updater.php';

register_activation_hook( __FILE__, array( 'Donate_Cz', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Donate_Cz', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'Donate_Cz', 'instance' ) );
