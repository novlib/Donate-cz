<?php
/**
 * Common header with tab navigation and the script of the new screens.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\AssetUrl;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Campaign;
use DonateCZ\Domain\Mode;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the plugin header with the top tabs on every plugin screen and
 * loads the design system styles there (own look, OPEN-QUESTIONS 157); loads
 * the admin app script only on the screens that are built with it (spec M11,
 * OPEN-QUESTIONS 147).
 */
final class AdminShell {

	public const STYLE  = 'dcz-admin-ui';
	public const SCRIPT = 'dcz-admin-app';

	/**
	 * Built script and its dependency list, relative to the plugin folder.
	 */
	public const APP_FILE   = 'assets/app/admin.js';
	public const ASSET_FILE = 'assets/app/admin.asset.php';

	/**
	 * Screens rendered by the admin app (page slug => screen name).
	 *
	 * @var array<string, string>
	 */
	public const APP_SCREENS = array(
		Admin::MENU_SLUG        => 'dashboard',
		DonationsPage::SLUG     => 'donations',
		SubscriptionsPage::SLUG => 'subscriptions',
		DonorsPage::SLUG        => 'donors',
	);

	/**
	 * Query arguments of detail views, which stay PHP screens (OPEN-QUESTIONS 160).
	 */
	public const DETAIL_ARGS = array( 'donation', 'donor' );

	/**
	 * Pages shown under the sub-tab of another page (OPEN-QUESTIONS 181).
	 */
	public const PARENT_PAGES = array(
		BankPage::SLUG            => GatewaysPage::SLUG,
		AddonsPage::SLUG          => GatewaysPage::SLUG,
		ReceiptTemplatePage::SLUG => SettingsPage::RECEIPTS_SLUG,
	);

	/**
	 * Constructor.
	 *
	 * @param Mode   $mode Payment mode.
	 * @param string $root Plugin folder with a trailing slash.
	 */
	public function __construct( private Mode $mode, private string $root ) {
	}

	/**
	 * Payment mode of the site.
	 */
	public function mode(): Mode {
		return $this->mode;
	}

	/**
	 * Hooks the header and the assets.
	 */
	public function register(): void {
		add_action( 'in_admin_header', array( $this, 'render_header' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
	}

	/**
	 * Marks the plugin screens so the page background follows the design system.
	 *
	 * @param string $classes Space-separated body classes.
	 */
	public function body_class( string $classes ): string {
		return '' === self::current_page() ? $classes : $classes . ' dcz-screen';
	}

	/**
	 * Tabs: key => label, URL, capability and the page slugs that belong to it.
	 *
	 * @return array<string, array{label: string, url: string, cap: string, pages: list<string>, children: array<string, string>}>
	 */
	public static function tabs(): array {
		$page = static fn( string $slug ): string => admin_url( 'admin.php?page=' . $slug );
		return array(
			'dashboard' => array(
				'label'    => __( 'Dashboard', 'donate-cz' ),
				'url'      => $page( Admin::MENU_SLUG ),
				'cap'      => Capabilities::VIEW_DONATIONS,
				'pages'    => array( Admin::MENU_SLUG ),
				'children' => array(),
			),
			'campaigns' => array(
				'label'    => __( 'Campaigns', 'donate-cz' ),
				'url'      => admin_url( 'edit.php?post_type=' . Campaign::POST_TYPE ),
				'cap'      => Capabilities::MANAGE_CAMPAIGNS,
				'pages'    => array(),
				'children' => array(),
			),
			'donations' => array(
				'label'    => __( 'Donations', 'donate-cz' ),
				'url'      => $page( DonationsPage::SLUG ),
				'cap'      => Capabilities::VIEW_DONATIONS,
				'pages'    => array( DonationsPage::SLUG, SubscriptionsPage::SLUG ),
				'children' => array(
					DonationsPage::SLUG     => __( 'One-time donations and payments', 'donate-cz' ),
					SubscriptionsPage::SLUG => __( 'Monthly donations', 'donate-cz' ),
				),
			),
			'donors'    => array(
				'label'    => __( 'Donors', 'donate-cz' ),
				'url'      => $page( DonorsPage::SLUG ),
				'cap'      => Capabilities::VIEW_DONATIONS,
				'pages'    => array( DonorsPage::SLUG ),
				'children' => array(),
			),
			'receipts'  => array(
				'label'    => __( 'Receipts', 'donate-cz' ),
				'url'      => $page( ReceiptsPage::SLUG ),
				'cap'      => Capabilities::VIEW_DONATIONS,
				'pages'    => array( ReceiptsPage::SLUG ),
				'children' => array(),
			),
			'reports'   => array(
				'label'    => __( 'Reports', 'donate-cz' ),
				'url'      => $page( ReportsPage::SLUG ),
				'cap'      => Capabilities::VIEW_REPORTS,
				'pages'    => array( ReportsPage::SLUG ),
				'children' => array(),
			),
			'settings'  => array(
				'label'    => __( 'Settings', 'donate-cz' ),
				'url'      => $page( Admin::SETTINGS_SLUG ),
				'cap'      => Capabilities::MANAGE_SETTINGS,
				'pages'    => array( Admin::SETTINGS_SLUG, GatewaysPage::SLUG, BankPage::SLUG, AddonsPage::SLUG, EmailsPage::SLUG, SettingsPage::RECEIPTS_SLUG, ReceiptTemplatePage::SLUG, AppearancePage::SLUG, CardProtectionPage::SLUG ),
				'children' => array(
					Admin::SETTINGS_SLUG        => __( 'General', 'donate-cz' ),
					GatewaysPage::SLUG          => __( 'Payments', 'donate-cz' ),
					EmailsPage::SLUG            => __( 'E-mails', 'donate-cz' ),
					SettingsPage::RECEIPTS_SLUG => __( 'Receipts', 'donate-cz' ),
					AppearancePage::SLUG        => __( 'Appearance', 'donate-cz' ),
					CardProtectionPage::SLUG    => __( 'Security', 'donate-cz' ),
				),
			),
			'tools'     => array(
				'label'    => __( 'Tools', 'donate-cz' ),
				'url'      => $page( Admin::TOOLS_SLUG ),
				'cap'      => Capabilities::MANAGE_SETTINGS,
				'pages'    => array( Admin::TOOLS_SLUG ),
				'children' => array(),
			),
		);
	}

	/**
	 * The plugin page of the current request: page slug, or "campaigns" for
	 * the campaign list and the campaign editor. Empty on other screens.
	 */
	public static function current_page(): string {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only screen detection.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$type = isset( $_GET['post_type'] ) && is_string( $_GET['post_type'] ) ? sanitize_key( wp_unslash( $_GET['post_type'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		foreach ( self::tabs() as $tab ) {
			if ( '' !== $page && in_array( $page, $tab['pages'], true ) ) {
				return $page;
			}
		}
		$script = isset( $GLOBALS['pagenow'] ) && is_string( $GLOBALS['pagenow'] ) ? $GLOBALS['pagenow'] : '';
		if ( 'post.php' === $script ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen detection.
			$post = isset( $_GET['post'] ) && is_string( $_GET['post'] ) ? get_post( absint( $_GET['post'] ) ) : null;
			$type = null !== $post ? $post->post_type : '';
		}
		return in_array( $script, array( 'edit.php', 'post-new.php', 'post.php' ), true ) && Campaign::POST_TYPE === $type ? 'campaigns' : '';
	}

	/**
	 * Key of the active tab, empty when the screen is not the plugin's.
	 *
	 * @param string $page Current page (see current_page()).
	 */
	public static function active_tab( string $page ): string {
		if ( 'campaigns' === $page ) {
			return 'campaigns';
		}
		foreach ( self::tabs() as $key => $tab ) {
			if ( '' !== $page && in_array( $page, $tab['pages'], true ) ) {
				return $key;
			}
		}
		return '';
	}

	/**
	 * Header with the tabs the user may open.
	 */
	public function render_header(): void {
		$page   = self::current_page();
		$active = self::active_tab( $page );
		if ( '' === $active ) {
			return;
		}
		echo '<div class="dcz-ui dcz-shell"><div class="dcz-shell__top"><p class="dcz-shell__brand"><span class="dcz-shell__logo">' . self::icon( 'heart', 16 ) . '</span>' . esc_html__( 'Donate CZ', 'donate-cz' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG.
		echo '<nav class="dcz-tabs" aria-label="' . esc_attr__( 'Donate CZ sections', 'donate-cz' ) . '"><ul class="dcz-tabs__list">';
		$tabs = self::tabs();
		foreach ( $tabs as $key => $tab ) {
			if ( ! current_user_can( $tab['cap'] ) ) {
				continue;
			}
			$current = $key === $active ? ' aria-current="page"' : '';
			echo '<li><a class="dcz-tabs__tab" href="' . esc_url( $tab['url'] ) . '"' . $current . '>' . esc_html( $tab['label'] ) . '</a></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $current is static.
		}
		echo '</ul></nav>';
		$this->render_mode_badge();
		echo '</div>';
		// Sub-tabs only for users who may open them (a donation manager on Fio – Bank transfer may not).
		if ( array() !== $tabs[ $active ]['children'] && current_user_can( $tabs[ $active ]['cap'] ) ) {
			echo '<nav class="dcz-subtabs" aria-label="' . esc_attr( $tabs[ $active ]['label'] ) . '"><ul class="dcz-subtabs__list">';
			foreach ( $tabs[ $active ]['children'] as $slug => $label ) {
				$current = ( self::PARENT_PAGES[ $page ] ?? $page ) === $slug ? ' aria-current="page"' : '';
				echo '<li><a class="dcz-subtabs__tab" href="' . esc_url( admin_url( 'admin.php?page=' . $slug ) ) . '"' . $current . '>' . esc_html( $label ) . '</a></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $current is static.
			}
			echo '</ul></nav>';
		}
		echo '</div>';
	}

	/**
	 * Payment mode badge in the top-right corner of the header: "Test mode"
	 * with a warning triangle, or "Live mode" with a green dot. For users who
	 * may change it, it links to the payment mode setting (Settings, General,
	 * Organization). The text says it, so it does not rely on the colour.
	 */
	private function render_mode_badge(): void {
		$test  = Mode::Test === $this->mode;
		$badge = $test
			? self::icon( 'warning' ) . esc_html__( 'Test mode', 'donate-cz' )
			: '<span class="dcz-shell__dot" aria-hidden="true"></span>' . esc_html__( 'Live mode', 'donate-cz' );
		$class = $test ? 'dcz-badge dcz-badge--warning dcz-shell__mode' : 'dcz-badge dcz-badge--success dcz-shell__mode dcz-shell__mode--live';
		if ( current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			echo '<a class="' . esc_attr( $class ) . '" href="' . esc_url( admin_url( 'admin.php?page=' . Admin::SETTINGS_SLUG . '#organization' ) ) . '">' . $badge . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG and escaped text.
			return;
		}
		echo '<span class="' . esc_attr( $class ) . '">' . $badge . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG and escaped text.
	}

	/**
	 * Styles on every plugin screen, the app script on its screens.
	 *
	 * @param string $hook_suffix Current screen.
	 */
	public function enqueue( string $hook_suffix ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Screens are detected from the request, like the header.
		$page = self::current_page();
		if ( '' === $page ) {
			return;
		}
		wp_enqueue_style( self::STYLE, AssetUrl::url( 'assets/css/admin-ui.css' ), array(), DCZ_VERSION );

		if ( ! isset( self::APP_SCREENS[ $page ] ) || self::is_detail() || ! $this->app_built() ) {
			return;
		}
		$asset = require $this->root . self::ASSET_FILE;
		$deps  = is_array( $asset ) && isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? array_values( array_map( 'strval', $asset['dependencies'] ) ) : array();
		$ver   = is_array( $asset ) && isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : DCZ_VERSION;
		wp_register_script(
			self::SCRIPT,
			plugins_url( self::APP_FILE, $this->root . 'donate-cz.php' ),
			$deps,
			$ver,
			array( 'in_footer' => true )
		);
		wp_set_script_translations( self::SCRIPT, 'donate-cz', $this->root . 'languages' );
		wp_enqueue_script( self::SCRIPT );
	}

	/**
	 * The request opens a detail (a PHP screen), not a list.
	 */
	public static function is_detail(): bool {
		foreach ( self::DETAIL_ARGS as $arg ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen detection.
			if ( isset( $_GET[ $arg ] ) && is_string( $_GET[ $arg ] ) && '' !== $_GET[ $arg ] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The admin app was built (npm run build:admin; release ZIPs always contain it).
	 */
	public function app_built(): bool {
		return is_file( $this->root . self::APP_FILE ) && is_file( $this->root . self::ASSET_FILE );
	}

	/**
	 * Root element of an app screen, with a message when the script is missing.
	 *
	 * @param string $screen Screen name (see APP_SCREENS).
	 * @param string $title  Screen title (visually hidden heading).
	 */
	public function render_app( string $screen, string $title ): void {
		echo '<div class="wrap dcz-ui dcz-app-wrap"><h1 class="dcz-title">' . esc_html( $title ) . '</h1>';
		if ( ! $this->app_built() ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html__( 'The administration scripts are missing. Install the plugin from a release ZIP, or build them with: npm run build:admin', 'donate-cz' ) . '</p></div>';
		}
		echo '<div id="dcz-admin-app" data-screen="' . esc_attr( $screen ) . '"><noscript><p>' . esc_html__( 'This screen needs JavaScript.', 'donate-cz' ) . '</p></noscript></div></div>';
	}

	/**
	 * Small inline icon (aria-hidden; the label is always next to it).
	 *
	 * @param string $name Icon name.
	 * @param int    $size Size in pixels.
	 */
	public static function icon( string $name, int $size = 14 ): string {
		$paths = array(
			'warning' => '<path d="M12 4l9 16H3z"/><path d="M12 10v4"/><path d="M12 17v.5"/>',
			'heart'   => '<path d="M12 20s-7-4.4-7-10a4 4 0 017-2.6A4 4 0 0119 10c0 5.6-7 10-7 10z"/>',
		);
		return '<svg class="dcz-icon" width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ( $paths[ $name ] ?? '' ) . '</svg>';
	}
}
