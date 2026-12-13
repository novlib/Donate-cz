<?php
/**
 * Header with tabs and loading of the admin app.
 *
 * Threat model rows (spec 23.1): privilege escalation (tabs only for screens
 * the user may open; WordPress still checks the capability of each page),
 * XSS (escaped output, no inline CSS).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Admin;

use DonateCZ\Admin\Admin;
use DonateCZ\Admin\AdminShell;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Mode;
use DonateCZ\Tests\Support\WpTestCase;

final class AdminShellTest extends WpTestCase {

	private string $root = '';

	protected function setUp(): void {
		parent::setUp();
		$this->root = sys_get_temp_dir() . '/dcz-shell-' . bin2hex( random_bytes( 4 ) ) . '/';
		mkdir( $this->root . 'assets/app', 0777, true );
	}

	protected function tearDown(): void {
		foreach ( array( 'admin.js', 'admin.asset.php' ) as $file ) {
			if ( is_file( $this->root . 'assets/app/' . $file ) ) {
				unlink( $this->root . 'assets/app/' . $file );
			}
		}
		rmdir( $this->root . 'assets/app' );
		rmdir( $this->root . 'assets' );
		rmdir( $this->root );
		$_GET = array();
		unset( $GLOBALS['pagenow'] );
		parent::tearDown();
	}

	private function build(): void {
		file_put_contents( $this->root . 'assets/app/admin.js', '/* app */' );
		file_put_contents( $this->root . 'assets/app/admin.asset.php', "<?php\nreturn array( 'dependencies' => array( 'react', 'wp-i18n' ), 'version' => 'abc' );\n" );
	}

	private function header( Mode $mode = Mode::Live ): string {
		ob_start();
		( new AdminShell( $mode, $this->root ) )->render_header();
		return (string) ob_get_clean();
	}

	public function test_tabs_follow_capabilities_and_mark_the_current_screen(): void {
		$_GET['page']           = 'donate-cz';
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		$html                   = $this->header();
		foreach ( array( 'Dashboard', 'Donations', 'Donors', 'Receipts' ) as $label ) {
			$this->assertStringContainsString( '>' . $label . '</a>', $html );
		}
		foreach ( array( 'Campaigns', 'Bank transfers', 'Reports', 'Settings', 'Tools' ) as $label ) {
			$this->assertStringNotContainsString( '>' . $label . '</a>', $html, $label . ' needs another capability.' );
		}
		$this->assertStringContainsString( 'page=donate-cz" aria-current="page">Dashboard', $html );
		$this->assertSame( 1, substr_count( $html, 'aria-current' ) );
		$this->assertStringContainsString( '<nav class="dcz-tabs" aria-label="Donate CZ sections">', $html );
		$this->assertStringNotContainsString( 'Test mode', $html );

		$this->assertStringContainsString( 'Test mode', $this->header( Mode::Test ) );
	}

	/**
	 * A tab behind a capability that no role is given is never shown (the
	 * Campaigns tab checked edit_dcz_campaigns before 1.0.3).
	 */
	public function test_every_tab_checks_a_capability_the_plugin_grants(): void {
		foreach ( AdminShell::tabs() as $key => $tab ) {
			$this->assertContains( $tab['cap'], Capabilities::all(), $key );
		}
	}

	public function test_the_dashboard_is_first_in_the_sidebar_menu(): void {
		$campaigns = array( 'Campaigns', 'edit_posts', 'edit.php?post_type=dcz_campaign' );
		$dashboard = array( 'Dashboard', 'dcz_view_donations', Admin::MENU_SLUG );
		$donations = array( 'Donations', 'dcz_view_donations', 'donate-cz-donations' );
		$this->assertSame(
			array( $dashboard, $campaigns, $donations ),
			Admin::dashboard_on_top(
				array(
					5  => $campaigns,
					10 => $dashboard,
					11 => $donations,
				)
			)
		);
		$this->assertSame( array( $campaigns ), Admin::dashboard_on_top( array( $campaigns ) ), 'No dashboard (no capability): order kept.' );
	}

	public function test_donations_tab_has_sub_tabs(): void {
		$_GET['page']           = 'donate-cz-subscriptions';
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		$html                   = $this->header();
		$this->assertStringContainsString( 'page=donate-cz-donations" aria-current="page">Donations', $html );
		$this->assertStringContainsString( 'class="dcz-subtabs"', $html );
		$this->assertStringContainsString( 'page=donate-cz-subscriptions" aria-current="page">Monthly donations', $html );
		$this->assertStringContainsString( '>One-time donations and payments</a>', $html );
	}

	public function test_settings_screens_share_the_settings_tab(): void {
		\DczWpState::$user_caps = array(
			Capabilities::VIEW_DONATIONS  => true,
			Capabilities::MANAGE_SETTINGS => true,
		);
		foreach ( array( 'donate-cz-settings', 'donate-cz-gateways', 'donate-cz-emails', 'donate-cz-appearance', 'donate-cz-protection' ) as $page ) {
			$_GET['page'] = $page;
			$this->assertSame( 'settings', AdminShell::active_tab( AdminShell::current_page() ), $page );
		}
	}

	public function test_campaign_list_and_other_screens(): void {
		\DczWpState::$user_caps = array(
			Capabilities::VIEW_DONATIONS   => true,
			Capabilities::MANAGE_CAMPAIGNS => true,
		);
		$GLOBALS['pagenow']     = 'edit.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates the campaign list screen.
		$_GET                   = array( 'post_type' => 'dcz_campaign' );
		$this->assertStringContainsString( 'post_type=dcz_campaign" aria-current="page">Campaigns', $this->header() );

		foreach ( array( array( 'page' => 'other-plugin' ), array( 'post_type' => 'post' ), array(), array( 'page' => array( 'donate-cz' ) ) ) as $get ) {
			$_GET = $get;
			$this->assertSame( '', $this->header(), (string) wp_json_encode( $get ) );
		}
	}

	public function test_assets_only_on_plugin_screens_and_the_app_only_when_built(): void {
		$shell = new AdminShell( Mode::Live, $this->root );

		$_GET = array( 'page' => 'other-plugin' );
		$shell->enqueue( 'toplevel_page_other' );
		$this->assertSame( array(), \DczWpState::$enqueued );

		$_GET = array( 'page' => 'donate-cz-donations' );
		$shell->enqueue( 'donate-cz_page_donate-cz-donations' );
		$this->assertSame( array( 'style:' . AdminShell::STYLE ), \DczWpState::$enqueued );
		$this->assertSame( array(), \DczWpState::$inline_styles, 'The look does not depend on the admin color scheme (OPEN-QUESTIONS 157).' );

		\DczWpState::$enqueued      = array();
		\DczWpState::$inline_styles = array();
		$_GET                       = array( 'page' => 'donate-cz' );
		$shell->enqueue( 'toplevel_page_donate-cz' );
		$this->assertSame( array( 'style:' . AdminShell::STYLE ), \DczWpState::$enqueued, 'Not built: no script.' );

		$this->build();
		\DczWpState::$enqueued = array();
		$shell->enqueue( 'toplevel_page_donate-cz' );
		$this->assertSame( array( 'style:' . AdminShell::STYLE, 'script:' . AdminShell::SCRIPT ), \DczWpState::$enqueued );
	}

	public function test_lists_load_the_app_but_details_stay_php_screens(): void {
		$this->build();
		$shell = new AdminShell( Mode::Live, $this->root );
		foreach ( array( 'donate-cz-donations', 'donate-cz-subscriptions', 'donate-cz-donors' ) as $page ) {
			\DczWpState::$enqueued = array();
			$_GET                  = array( 'page' => $page );
			$shell->enqueue( 'screen' );
			$this->assertContains( 'script:' . AdminShell::SCRIPT, \DczWpState::$enqueued, $page );
		}
		foreach ( array( array( 'donation' => '5' ), array( 'donor' => '11111111-1111-4111-8111-111111111111' ) ) as $detail ) {
			\DczWpState::$enqueued = array();
			$_GET                  = array( 'page' => isset( $detail['donation'] ) ? 'donate-cz-donations' : 'donate-cz-donors' ) + $detail;
			$shell->enqueue( 'screen' );
			$this->assertSame( array( 'style:' . AdminShell::STYLE ), \DczWpState::$enqueued, (string) wp_json_encode( $detail ) );
		}
	}

	public function test_body_class_only_on_plugin_screens(): void {
		$shell = new AdminShell( Mode::Live, $this->root );
		$_GET  = array( 'page' => 'donate-cz-donations' );
		$this->assertSame( 'folded dcz-screen', $shell->body_class( 'folded' ) );
		$_GET = array( 'page' => 'other-plugin' );
		$this->assertSame( 'folded', $shell->body_class( 'folded' ) );
	}

	public function test_test_mode_badge_follows_the_tabs_and_logo_is_static(): void {
		$_GET['page']           = 'donate-cz';
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		$html                   = $this->header( Mode::Test );
		$this->assertStringContainsString( 'class="dcz-shell__logo"><svg', $html );
		$this->assertStringContainsString( 'dcz-badge--warning dcz-shell__mode', $html );
		$this->assertLessThan( (int) strpos( $html, 'Test mode' ), (int) strpos( $html, '</nav>' ), 'The badge follows the tabs.' );
	}

	/**
	 * The same header (tabs on the left, the badge top-right) on every plugin
	 * screen, the campaign list and editor included.
	 */
	public function test_badge_is_in_the_shared_header_on_every_plugin_screen(): void {
		\DczWpState::$user_caps = array(
			Capabilities::VIEW_DONATIONS   => true,
			Capabilities::MANAGE_DONATIONS => true,
			Capabilities::VIEW_REPORTS     => true,
			Capabilities::MANAGE_SETTINGS  => true,
			Capabilities::MANAGE_CAMPAIGNS => true,
		);
		\DczWpState::add_post( 7, 'dcz_campaign', 'publish' );
		\DczWpState::add_post( 8, 'post', 'publish' );
		$screens = array(
			array( 'admin.php', array( 'page' => 'donate-cz' ), 'dashboard' ),
			array( 'admin.php', array( 'page' => 'donate-cz-donations' ), 'donations' ),
			array( 'admin.php', array( 'page' => 'donate-cz-subscriptions' ), 'donations' ),
			array( 'admin.php', array( 'page' => 'donate-cz-donors' ), 'donors' ),
			array( 'admin.php', array( 'page' => 'donate-cz-bank' ), 'settings' ),
			array( 'admin.php', array( 'page' => 'donate-cz-receipts' ), 'receipts' ),
			array( 'admin.php', array( 'page' => 'donate-cz-reports' ), 'reports' ),
			array( 'admin.php', array( 'page' => 'donate-cz-gateways' ), 'settings' ),
			array( 'admin.php', array( 'page' => 'donate-cz-tools' ), 'tools' ),
			array( 'edit.php', array( 'post_type' => 'dcz_campaign' ), 'campaigns' ),
			array( 'post-new.php', array( 'post_type' => 'dcz_campaign' ), 'campaigns' ),
			array(
				'post.php',
				array(
					'post'   => '7',
					'action' => 'edit',
				),
				'campaigns',
			),
		);
		foreach ( $screens as [ $script, $get, $tab ] ) {
			$GLOBALS['pagenow'] = $script; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Simulates the screen.
			$_GET               = $get;
			$label              = (string) wp_json_encode( $get );
			$this->assertSame( $tab, AdminShell::active_tab( AdminShell::current_page() ), $label );
			$html = $this->header( Mode::Test );
			$this->assertSame( 1, substr_count( $html, 'dcz-shell__mode' ), $label );
			$this->assertStringContainsString( '<a class="dcz-badge dcz-badge--warning dcz-shell__mode" href="https://example.org/wp-admin/admin.php?page=donate-cz-settings#organization">', $html, $label );
			$this->assertLessThan( (int) strpos( $html, 'dcz-shell__mode' ), (int) strpos( $html, '</nav>' ), 'Badge after the tabs: ' . $label );
			$this->assertStringContainsString( '>Test mode</a>', $html, 'Text, not only colour: ' . $label );
			$live = $this->header( Mode::Live );
			$this->assertSame( 1, substr_count( $live, 'class="dcz-badge dcz-badge--success dcz-shell__mode' ), 'One badge in live mode too: ' . $label );
			$this->assertStringContainsString( '<a class="dcz-badge dcz-badge--success dcz-shell__mode dcz-shell__mode--live" href="https://example.org/wp-admin/admin.php?page=donate-cz-settings#organization"><span class="dcz-shell__dot" aria-hidden="true"></span>Live mode</a>', $live, 'Green dot and text: ' . $label );
			$this->assertStringNotContainsString( 'Test mode', $live, $label );
			if ( 'campaigns' === $tab ) {
				$this->assertStringContainsString( 'post_type=dcz_campaign" aria-current="page">Campaigns</a>', $html, 'Campaigns tab highlighted: ' . $label );
			}
		}

		$GLOBALS['pagenow'] = 'post.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Another post type is not a plugin screen.
		foreach ( array( '8', '404' ) as $post ) {
			$_GET = array( 'post' => $post );
			$this->assertSame( '', AdminShell::current_page(), $post );
			$this->assertStringNotContainsString( 'dcz-shell', $this->header( Mode::Test ), $post );
		}
	}

	public function test_badge_is_plain_text_for_users_who_cannot_change_the_mode(): void {
		$_GET['page']           = 'donate-cz';
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		$html                   = $this->header( Mode::Test );
		$this->assertStringContainsString( '<span class="dcz-badge dcz-badge--warning dcz-shell__mode">', $html );
		$this->assertStringNotContainsString( 'donate-cz-settings', $html );
	}

	public function test_app_root_and_missing_build_message(): void {
		$shell = new AdminShell( Mode::Live, $this->root );
		ob_start();
		$shell->render_app( 'dashboard', 'Dashboard <script>' );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<div id="dcz-admin-app" data-screen="dashboard">', $html );
		$this->assertStringContainsString( '<h1 class="dcz-title">Dashboard &lt;script&gt;</h1>', $html );
		$this->assertStringContainsString( 'npm run build:admin', $html );

		$this->build();
		ob_start();
		$shell->render_app( 'dashboard', 'Dashboard' );
		$this->assertStringNotContainsString( 'npm run build:admin', (string) ob_get_clean() );
	}
}
