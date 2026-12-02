<?php
/**
 * Main plugin class.
 *
 * @package Donate_Cz
 */

defined( 'ABSPATH' ) || exit;

/**
 * Bootstraps the plugin and registers its hooks.
 *
 * Future features (admin settings, front-end output, gateways, ...) should
 * live in their own classes under includes/ and be loaded and wired up from
 * this class.
 */
final class Donate_Cz {

	/**
	 * The single instance of the class.
	 *
	 * @var Donate_Cz|null
	 */
	private static $instance = null;

	/**
	 * Returns the single instance of the plugin, creating it on first call.
	 *
	 * @return Donate_Cz
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Registers the plugin hooks.
	 */
	private function __construct() {
		add_action( 'init', array( $this, 'load_textdomain' ) );

		$updater = new Donate_Cz_Updater( DONATE_CZ_FILE );
		$updater->register_hooks();
	}

	/**
	 * Loads the plugin translations from the languages/ directory.
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'donate-cz', false, dirname( plugin_basename( DONATE_CZ_FILE ) ) . '/languages' );
	}

	/**
	 * Runs on plugin activation.
	 *
	 * Nothing to set up yet; reserved for future default options,
	 * database tables, rewrite rules, etc.
	 */
	public static function activate(): void {
	}

	/**
	 * Runs on plugin deactivation.
	 *
	 * Nothing to clean up yet; reserved for clearing scheduled events,
	 * flushing rewrite rules, etc. Permanent data removal belongs in
	 * uninstall.php, not here.
	 */
	public static function deactivate(): void {
	}
}
