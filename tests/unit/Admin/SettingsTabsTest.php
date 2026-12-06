<?php
/**
 * Settings in branches and tabs (OPEN-QUESTIONS 148 and 158).
 *
 * Threat model rows (spec 23.1): CSRF and privilege escalation on saving
 * (nonce and dcz_manage_settings before anything is saved), XSS (escaped
 * tab labels), integrity of the settings (a screen saves only its own keys,
 * so it can neither reset nor overwrite settings of another screen).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Admin;

use DonateCZ\Admin\CardProtectionPage;
use DonateCZ\Admin\GatewaysPage;
use DonateCZ\Admin\SettingsPage;
use DonateCZ\Admin\Tabs;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Core\Settings;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\MethodRouting;
use DonateCZ\Security\CardGuard;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class SettingsTabsTest extends WpTestCase {

	private DonationFlow $f;
	private SettingsPage $page;

	protected function setUp(): void {
		parent::setUp();
		$this->f                = new DonationFlow();
		$this->page             = new SettingsPage( $this->f->settings, $this->f->routing, fn(): GatewayRegistry => $this->f->gateways );
		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
	}

	protected function tearDown(): void {
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		parent::tearDown();
	}

	private function audit(): AuditLog {
		return new AuditLog( new MemoryTableWriter(), static fn(): int => 1, static fn(): string => '' );
	}

	/**
	 * Output of a callback.
	 *
	 * @param callable $render Renderer.
	 */
	private function html( callable $render ): string {
		ob_start();
		$render();
		return (string) ob_get_clean();
	}

	public function test_every_setting_is_in_exactly_one_branch(): void {
		$seen = array();
		foreach ( array( SettingsPage::GENERAL, SettingsPage::PAYMENTS, SettingsPage::RECEIPTS, SettingsPage::SECURITY ) as $branch ) {
			foreach ( $this->page->keys( $branch ) as $key ) {
				$this->assertArrayHasKey( $key, Settings::schema(), $key );
				$this->assertArrayNotHasKey( $key, $seen, $key . ' is in ' . ( $seen[ $key ] ?? '' ) . ' and ' . $branch );
				$seen[ $key ] = $branch;
			}
		}
		$this->assertSame( 'general', $seen['mode'] );
		$this->assertSame( 'payments', $seen['bank_account'] );
		$this->assertSame( 'receipts', $seen['receipts_eligible'] );
		$this->assertSame( 'security', $seen['delete_data_on_uninstall'] );
		$this->assertSame( array( 'organization', 'form', 'advanced' ), array_keys( $this->page->tabs( SettingsPage::GENERAL ) ) );
		$this->assertSame( array( 'methods', 'monthly', 'bank' ), array_keys( $this->page->tabs( SettingsPage::PAYMENTS ) ) );
		$this->assertSame( array( 'abuse', 'privacy' ), array_keys( $this->page->tabs( SettingsPage::SECURITY ) ) );
	}

	public function test_a_branch_saves_only_its_own_keys(): void {
		$this->f->settings->update(
			array(
				'organization_name' => 'Spolek',
				'receipts_eligible' => true,
				'debug'             => true,
			)
		);
		$this->page->save_branch(
			SettingsPage::SECURITY,
			array(
				Settings::OPTION => array(
					'rate_limit_ip'            => '7',
					'delete_data_on_uninstall' => '0',
					'organization_name'        => 'Attacker',
					'receipts_eligible'        => '0',
					'debug'                    => '0',
				),
			)
		);
		$this->assertSame( 7, $this->f->settings->get( 'rate_limit_ip' ) );
		$this->assertSame( 'Spolek', $this->f->settings->get( 'organization_name' ) );
		$this->assertTrue( $this->f->settings->get( 'receipts_eligible' ) );
		$this->assertTrue( $this->f->settings->get( 'debug' ) );
	}

	public function test_a_switched_off_box_is_saved_and_other_boxes_are_kept(): void {
		$this->f->settings->update(
			array(
				'debug'             => true,
				'receipts_eligible' => true,
			)
		);
		// options.php of the General screen: hidden 0 and no receipt keys.
		$this->f->options->set( Settings::OPTION, $this->f->settings->sanitize( array( 'debug' => '0' ) ) );
		$this->f->settings->flush();
		$this->assertFalse( $this->f->settings->get( 'debug' ) );
		$this->assertTrue( $this->f->settings->get( 'receipts_eligible' ), 'A box of another screen is not reset.' );

		$html = $this->html( fn() => $this->page->render_tab( SettingsPage::GENERAL, 'advanced' ) );
		$this->assertStringContainsString( '<input type="hidden" name="dcz_settings[debug]" value="0" /><input type="checkbox" id="dcz_debug" name="dcz_settings[debug]" value="1"', $html );
	}

	public function test_payment_methods_are_saved_only_with_the_payments_branch(): void {
		$before = $this->f->routing->all();
		$this->page->save_branch( SettingsPage::SECURITY, array( MethodRouting::OPTION => array( 'card' => array( 'enabled' => '0' ) ) ) );
		$this->assertSame( $before, $this->f->routing->all() );

		$this->page->save_branch(
			SettingsPage::PAYMENTS,
			array(
				MethodRouting::OPTION => array(
					'card' => array(
						'enabled'     => '1',
						'label'       => 'Kartou',
						'fee_percent' => '1,5',
					),
				),
				Settings::OPTION      => array( 'bank_name' => 'Fio' ),
			)
		);
		$this->assertSame( 'Kartou', $this->f->routing->all()['card']['label'] );
		$this->assertSame( 150, $this->f->routing->all()['card']['fee_bp'] );
		$this->assertSame( 'Fio', $this->f->settings->get( 'bank_name' ) );
	}

	public function test_general_screen_has_tabs_and_receipts_screen_has_none(): void {
		$html = $this->html( fn() => $this->page->render() );
		$this->assertStringContainsString( '<form method="post" action="options.php">', $html );
		$this->assertStringContainsString( 'role="tablist" aria-label="General settings" data-dcz-tablist hidden', $html );
		foreach ( array( 'organization', 'form', 'advanced' ) as $tab ) {
			$this->assertStringContainsString( 'id="dcz-tab-' . $tab . '" role="tabpanel" aria-labelledby="dcz-tab-' . $tab . '-button"', $html );
			$this->assertStringContainsString( 'aria-controls="dcz-tab-' . $tab . '"', $html );
		}
		$this->assertStringContainsString( 'name="dcz_settings[organization_name]"', $html );
		$this->assertStringNotContainsString( 'dcz_settings[receipts_eligible]', $html, 'Receipts have their own screen.' );
		$this->assertStringNotContainsString( MethodRouting::OPTION . '[', $html, 'Methods are saved with Payments.' );
		$this->assertSame( 1, substr_count( $html, 'type="submit"' ), 'One save for all tabs.' );

		$receipts = $this->html( fn() => $this->page->render_receipts() );
		$this->assertStringNotContainsString( 'role="tablist"', $receipts );
		$this->assertStringContainsString( 'name="dcz_settings[receipts_eligible]"', $receipts );

		\DczWpState::$user_caps = array();
		$this->expectException( \DczWpDieException::class );
		$this->page->render_receipts();
	}

	public function test_tab_labels_and_keys_are_escaped(): void {
		$html = $this->html(
			static function (): void {
				Tabs::open(
					'X',
					array(
						'a"b<c' => array(
							'label' => '<img src=x onerror=alert(1)>',
							'badge' => '<b>',
							'tone'  => 'javascript',
						),
					) + array( 'two' => array( 'label' => 'Two' ) )
				);
				Tabs::close();
			}
		);
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringContainsString( 'aria-controls="dcz-tab-a-b-c"', $html );
		$this->assertStringContainsString( 'dcz-badge--neutral', $html );
	}

	public function test_payments_screen_saves_settings_methods_and_keys_in_one_form(): void {
		$this->f->with_stripe();
		$page = new GatewaysPage( $this->f->settings, fn(): GatewayRegistry => $this->f->gateways, $this->audit(), null, $this->page );
		$html = $this->html( fn() => $page->render() );
		$this->assertSame( 1, substr_count( $html, '<form ' ) );
		foreach ( array( 'methods', 'monthly', 'bank', 'gateway-stripe' ) as $tab ) {
			$this->assertStringContainsString( 'id="dcz-tab-' . $tab . '"', $html );
		}
		$this->assertStringContainsString( 'name="dcz_payment_methods[card][enabled]"', $html );
		$this->assertStringContainsString( 'name="dcz_settings[bank_account]"', $html );
		$this->assertStringContainsString( 'dcz-state-dot--ready', $html );
		$this->assertStringContainsString( '<span>Stripe</span><span class="screen-reader-text">(Ready)</span>', $html );

		$_POST = array(
			'dcz_settings' => array(
				'bank_name'         => 'Fio banka',
				'organization_name' => 'Attacker',
			),
			'dcz_secrets'  => array( 'stripe_live_secret_key' => 'sk_' . 'live_newvalue123' ),
		);
		try {
			$page->handle_save();
			$this->fail( 'Missing nonce must stop the request.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		$this->assertSame( '', $this->f->settings->get( 'bank_name' ), 'Nothing saved without the nonce.' );

		$_REQUEST['_wpnonce']   = 'valid-nonce:' . GatewaysPage::ACTION;
		\DczWpState::$user_caps = array();
		try {
			$page->handle_save();
			$this->fail( 'Missing capability must stop the request.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		$this->assertSame( '', $this->f->settings->get( 'bank_name' ), 'Nothing saved without the capability.' );

		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		try {
			$page->handle_save();
			$this->fail( 'Expected a redirect.' );
		} catch ( \DczRedirectException $e ) {
			$this->assertStringContainsString( 'page=' . GatewaysPage::SLUG, $e->getMessage() );
		}
		$this->assertSame( 'Fio banka', $this->f->settings->get( 'bank_name' ) );
		$this->assertSame( '', $this->f->settings->get( 'organization_name' ), 'Keys of other branches are ignored.' );
		$this->assertSame( 'sk_' . 'live_newvalue123', $this->f->settings->get_secret( 'stripe_live_secret_key' ) );
	}

	public function test_security_screen_saves_abuse_card_and_privacy_tabs_together(): void {
		$guard = new CardGuard( $this->f->limiter, $this->f->options, $this->f->settings, static function (): void {}, static fn(): int => DonationFlow::NOW );
		$page  = new CardProtectionPage( $guard, $this->f->settings, $this->audit(), $this->page );
		$html  = $this->html( fn() => $page->render() );
		$this->assertSame( array( 'abuse', 'cards', 'privacy' ), $this->tab_keys( $html ) );
		$this->assertStringContainsString( 'name="dcz_settings[rate_limit_ip]"', $html );
		$this->assertStringContainsString( 'name="card_auto_pause"', $html );
		$this->assertStringContainsString( 'name="dcz_settings[delete_data_on_uninstall]"', $html );

		$page->apply(
			'settings',
			array(
				'card_auto_pause' => '5',
				'dcz_settings'    => array(
					'rate_limit_ip'      => '9',
					'log_retention_days' => '60',
					'bank_name'          => 'Attacker',
				),
			)
		);
		$this->assertSame( 5, $this->f->settings->get( 'card_auto_pause' ) );
		$this->assertSame( 9, $this->f->settings->get( 'rate_limit_ip' ) );
		$this->assertSame( 60, $this->f->settings->get( 'log_retention_days' ) );
		$this->assertSame( '', $this->f->settings->get( 'bank_name' ) );
	}

	/**
	 * Keys of the tabs in the tab list.
	 *
	 * @param string $html Page.
	 * @return list<string>
	 */
	private function tab_keys( string $html ): array {
		preg_match_all( '/aria-controls="dcz-tab-([a-z0-9-]+)"/', $html, $m );
		return $m[1];
	}
}
