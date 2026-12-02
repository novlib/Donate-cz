<?php
/**
 * Builder and editor preview detection.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * In visual editors the form renders without contacting gateways or
 * submitting data (spec 12.3 point 5).
 */
final class Preview {

	/**
	 * Whether the current request is an editor preview.
	 */
	public static function is_active(): bool {
		$preview = false;

		// Block editor server-side rendering and the customizer.
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST && isset( $_GET['context'] ) && 'edit' === $_GET['context'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only detection.
			$preview = true;
		} elseif ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) {
			$preview = true;
		} elseif ( class_exists( '\Elementor\Plugin' ) && isset( \Elementor\Plugin::$instance ) && is_object( \Elementor\Plugin::$instance ) ) {
			$elementor = \Elementor\Plugin::$instance;
			$preview   = ( isset( $elementor->editor ) && method_exists( $elementor->editor, 'is_edit_mode' ) && $elementor->editor->is_edit_mode() )
				|| ( isset( $elementor->preview ) && method_exists( $elementor->preview, 'is_preview_mode' ) && $elementor->preview->is_preview_mode() );
		}
		if ( ! $preview && function_exists( 'et_core_is_fb_enabled' ) && et_core_is_fb_enabled() ) {
			$preview = true; // Divi visual builder.
		}
		if ( ! $preview && function_exists( 'bricks_is_builder' ) && ( bricks_is_builder() || ( function_exists( 'bricks_is_builder_call' ) && bricks_is_builder_call() ) ) ) {
			$preview = true; // Bricks.
		}

		/**
		 * Filters whether forms render in the safe preview mode.
		 *
		 * @param bool $preview Preview mode.
		 */
		return (bool) apply_filters( 'dcz_is_preview', $preview );
	}
}
