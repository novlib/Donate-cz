<?php
/**
 * Frontend scripts and styles.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Frontend;

use DonateCZ\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Assets are always registered and enqueued only when a shortcode renders,
 * or on every page when the "load everywhere" setting is on (spec 12.3).
 * No inline script: configuration travels in data attributes, so strict
 * CSP works without nonces.
 */
final class Assets {

	public const HANDLE = 'dcz-frontend';

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( private Settings $settings ) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'register_assets' ), 5 );
		add_action( 'wp_enqueue_scripts', array( $this, 'maybe_enqueue_everywhere' ), 20 );
	}

	/**
	 * Registers the files.
	 */
	public function register_assets(): void {
		wp_register_style( self::HANDLE, plugins_url( 'assets/css/donate-cz.css', DCZ_FILE ), array(), DCZ_VERSION );
		wp_register_script(
			self::HANDLE,
			plugins_url( 'assets/js/donate-cz.js', DCZ_FILE ),
			array(),
			DCZ_VERSION,
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
	}

	/**
	 * Loads the assets on every page when configured.
	 */
	public function maybe_enqueue_everywhere(): void {
		if ( $this->settings->get( 'load_assets_everywhere' ) ) {
			$this->enqueue();
		}
	}

	/**
	 * Enqueues the assets (from a shortcode callback). Styles enqueued after
	 * wp_head are printed in the footer by WordPress.
	 */
	public function enqueue(): void {
		if ( ! wp_style_is( self::HANDLE, 'registered' ) ) {
			$this->register_assets();
		}
		wp_enqueue_style( self::HANDLE );
		wp_enqueue_script( self::HANDLE );
	}
}
