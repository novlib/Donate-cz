<?php
/**
 * "Create pages" notice.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\Capabilities;
use DonateCZ\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin never creates pages on its own (OPEN-QUESTIONS 127). While the
 * thank-you or portal page is not set, administrators see a notice with a
 * "Create pages" button; it creates only the missing pages, with their
 * shortcodes, and selects them in the settings. The notice can be hidden.
 */
final class PageSetup {

	public const ACTION  = 'dcz_create_pages';
	public const DISMISS = 'dcz_dismiss_pages';
	public const OPTION  = 'dcz_pages_notice_dismissed';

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
		add_action( 'admin_notices', array( $this, 'notice' ) );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_create' ) );
		add_action( 'admin_post_' . self::DISMISS, array( $this, 'handle_dismiss' ) );
	}

	/**
	 * Pages to create: setting key => [title, content].
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function pages(): array {
		return array(
			'thank_you_page' => array( __( 'Thank you for your donation', 'donate-cz' ), '<!-- wp:shortcode -->[donate_thankyou]<!-- /wp:shortcode -->' ),
			'portal_page'    => array( __( 'Donor portal', 'donate-cz' ), '<!-- wp:shortcode -->[donate_portal]<!-- /wp:shortcode -->' ),
		);
	}

	/**
	 * Settings keys whose page is not set or no longer exists.
	 *
	 * @return list<string>
	 */
	public function missing(): array {
		$out = array();
		foreach ( array_keys( self::pages() ) as $key ) {
			$id   = (int) $this->settings->get( $key );
			$post = $id > 0 ? get_post( $id ) : null;
			if ( ! $post instanceof \WP_Post || 'page' !== $post->post_type || 'trash' === $post->post_status ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * Whether the current user may create the pages and change the settings.
	 */
	private static function allowed(): bool {
		return current_user_can( Capabilities::MANAGE_SETTINGS ) && current_user_can( 'publish_pages' );
	}

	/**
	 * The notice.
	 */
	public function notice(): void {
		if ( ! self::allowed() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only, a fixed value.
		if ( isset( $_GET['dcz_pages'] ) && 'created' === $_GET['dcz_pages'] ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'The pages were created and selected in the settings.', 'donate-cz' ) . '</p></div>';
		}
		if ( get_option( self::OPTION ) || array() === $this->missing() ) {
			return;
		}
		echo '<div class="notice notice-info dcz-pages-notice"><p>'
			. esc_html__( 'Donate CZ needs a thank-you page and a donor portal page. Create them now? The pages get the right shortcodes and are selected in the settings; you can edit them later.', 'donate-cz' )
			. '</p><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><p>'
			. '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<button type="submit" class="button button-primary">' . esc_html__( 'Create pages', 'donate-cz' ) . '</button> '
			. '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS ), self::DISMISS ) ) . '">' . esc_html__( 'Do not show again', 'donate-cz' ) . '</a>'
			. '</p></form></div>';
	}

	/**
	 * Creates the missing pages.
	 *
	 * @return array<string, int> Setting key => new page ID.
	 */
	public function create(): array {
		$created = array();
		$pages   = self::pages();
		foreach ( $this->missing() as $key ) {
			$id = wp_insert_post(
				array(
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => $pages[ $key ][0],
					'post_content' => $pages[ $key ][1],
				),
				true
			);
			if ( is_int( $id ) ) {
				$created[ $key ] = $id;
			}
		}
		if ( array() !== $created ) {
			$this->settings->update( $created );
		}
		return $created;
	}

	/**
	 * The "Create pages" button.
	 */
	public function handle_create(): void {
		check_admin_referer( self::ACTION );
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$created = $this->create();
		wp_safe_redirect( add_query_arg( 'dcz_pages', array() === $created ? 'none' : 'created', admin_url( 'admin.php?page=' . Admin::SETTINGS_SLUG ) ) );
		exit;
	}

	/**
	 * "Do not show again".
	 */
	public function handle_dismiss(): void {
		check_admin_referer( self::DISMISS );
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		update_option( self::OPTION, 1, false );
		wp_safe_redirect( wp_get_referer() ? wp_get_referer() : admin_url() );
		exit;
	}
}
