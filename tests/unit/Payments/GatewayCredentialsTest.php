<?php
/**
 * State of gateway credentials in the current mode: the payments tabs, the
 * dashboard alert and the payment flow use one rule (Credentials).
 *
 * Threat model rows (spec 23.1): disclosure of secrets (states and labels
 * only, never a value), misconfiguration (a gateway counts as ready only
 * with every credential of the current mode).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Payments;

use DonateCZ\Admin\GatewaysPage;
use DonateCZ\Admin\SystemAlerts;
use DonateCZ\Banking\TransferInstructions;
use DonateCZ\Banking\VariableSymbols;
use DonateCZ\Core\Crypto;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Mode;
use DonateCZ\Payments\Credentials;
use DonateCZ\Payments\GatewayInterface;
use DonateCZ\Payments\Gateways\ComgateGateway;
use DonateCZ\Payments\Gateways\GoPayGateway;
use DonateCZ\Payments\Gateways\PaysGateway;
use DonateCZ\Payments\Gateways\StripeGateway;
use DonateCZ\Payments\Gateways\TransferGateway;
use DonateCZ\Tests\Support\ArrayOptionStore;
use DonateCZ\Tests\Support\ArrayTokenCache;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\FakeHttpClient;
use DonateCZ\Tests\Support\MemoryOrderNumbers;
use DonateCZ\Tests\Support\WpTestCase;

final class GatewayCredentialsTest extends WpTestCase {

	/** Synthetic keys (split so secret scanners stay quiet). */
	private const TEST_KEY = 'sk_' . 'test_' . 'Synthetic_Key-0001';
	private const LIVE_KEY = 'rk_' . 'live_' . 'SyntheticKey0002';
	private const WEBHOOK  = 'whsec_' . 'SyntheticSigningSecret';

	/**
	 * Constants seen by the settings (name => value).
	 *
	 * @var array<string, string>
	 */
	private array $constants = array();

	private Settings $settings;

	protected function setUp(): void {
		parent::setUp();
		$this->settings = new Settings(
			new ArrayOptionStore(),
			new Crypto( 'test-key', array() ),
			fn( string $name ): ?string => $this->constants[ $name ] ?? null
		);
	}

	private function stripe( Mode $mode ): StripeGateway {
		$settings = $this->settings;
		return new StripeGateway( new FakeHttpClient(), $mode, static fn( string $name ): string => $settings->get_secret( $name ), static fn(): int => DonationFlow::NOW );
	}

	/**
	 * Summary and tooltip of a gateway in the current mode.
	 *
	 * @param GatewayInterface $gateway Gateway.
	 * @return array{0: string, 1: string}
	 */
	private function state( GatewayInterface $gateway ): array {
		$tab = GatewaysPage::status_tab( $gateway->credentials() );
		$this->assertSame( Credentials::READY === $tab['status'], $gateway->is_configured(), 'One rule for the tab and the payment flow.' );
		return array( $tab['status'], $tab['status_title'] );
	}

	public function test_stripe_follows_the_current_mode_with_stored_secrets(): void {
		$this->assertSame( array( 'none', 'Not configured: No details of the current payment mode are set.' ), $this->state( $this->stripe( Mode::Test ) ) );

		$this->settings->set_secret( 'stripe_live_secret_key', self::LIVE_KEY );
		$this->settings->set_secret( 'stripe_live_webhook_secret', self::WEBHOOK );
		$this->assertSame( 'ready', $this->state( $this->stripe( Mode::Live ) )[0] );
		$this->assertSame( 'none', $this->state( $this->stripe( Mode::Test ) )[0], 'Live keys do not make the test mode ready.' );

		$this->settings->set_secret( 'stripe_test_secret_key', self::TEST_KEY );
		[ $status, $title ] = $this->state( $this->stripe( Mode::Test ) );
		$this->assertSame( 'partial', $status );
		$this->assertSame( 'Partly set up: Missing: Test webhook signing secret.', $title );

		$this->settings->set_secret( 'stripe_test_webhook_secret', self::WEBHOOK );
		$this->assertSame( 'ready', $this->state( $this->stripe( Mode::Test ) )[0], 'Keys with "_" and "-" are accepted.' );
	}

	public function test_stripe_names_a_value_in_an_unexpected_format_and_never_shows_it(): void {
		$publishable = 'pk_' . 'test_' . 'SyntheticPublishable';
		$this->settings->set_secret( 'stripe_test_secret_key', $publishable );
		$this->settings->set_secret( 'stripe_test_webhook_secret', self::WEBHOOK );
		[ $status, $title ] = $this->state( $this->stripe( Mode::Test ) );
		$this->assertSame( 'partial', $status );
		$this->assertSame( 'Partly set up: Unexpected format: Test secret key.', $title );
		$this->assertStringNotContainsString( 'Synthetic', $title );

		$this->settings->set_secret( 'stripe_test_secret_key', self::LIVE_KEY );
		$this->assertSame( 'partial', $this->state( $this->stripe( Mode::Test ) )[0], 'A live key in the test field is not ready.' );
	}

	public function test_a_constant_wins_over_the_stored_value(): void {
		$this->settings->set_secret( 'stripe_test_secret_key', 'pk_' . 'test_' . 'SyntheticPublishable' );
		$this->constants['DCZ_STRIPE_TEST_SECRET_KEY']     = self::TEST_KEY;
		$this->constants['DCZ_STRIPE_TEST_WEBHOOK_SECRET'] = self::WEBHOOK;
		$this->assertSame( 'ready', $this->state( $this->stripe( Mode::Test ) )[0] );

		$this->constants = array( 'DCZ_STRIPE_LIVE_SECRET_KEY' => self::LIVE_KEY );
		$this->assertSame( 'partial', $this->state( $this->stripe( Mode::Live ) )[0], 'Constant key, webhook secret missing.' );
	}

	public function test_other_gateways_use_the_same_rule_in_both_modes(): void {
		$settings = $this->settings;
		$secret   = static fn( string $name ): string => $settings->get_secret( $name );
		foreach ( Mode::cases() as $mode ) {
			$m        = $mode->value;
			$gateways = array(
				'gopay'   => array(
					new GoPayGateway( new FakeHttpClient(), new ArrayTokenCache(), $mode, $secret, static fn(): int => DonationFlow::NOW ),
					array(
						"gopay_{$m}_goid"          => '8123456789',
						"gopay_{$m}_client_id"     => 'client',
						"gopay_{$m}_client_secret" => 'secret',
					),
					"gopay_{$m}_goid",
				),
				'comgate' => array(
					new ComgateGateway( new FakeHttpClient(), new MemoryOrderNumbers(), static fn(): ?string => null, $mode, $secret, static fn(): int => DonationFlow::NOW ),
					array(
						"comgate_{$m}_merchant" => '123456',
						"comgate_{$m}_secret"   => 'secret',
					),
					"comgate_{$m}_merchant",
				),
				'pays'    => array(
					new PaysGateway( $mode, $secret, 'https://example.org/return', 'https://example.org/webhook' ),
					array(
						"pays_{$m}_merchant"     => '1',
						"pays_{$m}_shop"         => '2',
						"pays_{$m}_api_password" => 'secret',
					),
					"pays_{$m}_shop",
				),
			);
			foreach ( $gateways as $id => [ $gateway, $values, $numeric ] ) {
				$label = $id . ' ' . $m;
				$this->assertSame( 'none', $this->state( $gateway )[0], $label );
				$names = array_keys( $values );
				$this->settings->set_secret( $names[1], $values[ $names[1] ] );
				$this->assertSame( 'partial', $this->state( $gateway )[0], $label );
				foreach ( $values as $name => $value ) {
					$this->settings->set_secret( $name, $value );
				}
				$this->assertSame( 'ready', $this->state( $gateway )[0], $label );
				$this->settings->set_secret( $numeric, 'abc' );
				$this->assertStringContainsString( 'Unexpected format:', $this->state( $gateway )[1], $label );
			}
		}
	}

	public function test_bank_transfer_is_ready_with_an_account_and_does_not_hide_the_gateway_alert(): void {
		$f        = new DonationFlow();
		$transfer = new TransferGateway( new TransferInstructions( $f->settings, $f->campaigns ), new VariableSymbols( $f->store ) );
		$this->assertSame( 'none', $this->state( $transfer )[0] );

		$f->settings->update( array( 'bank_account' => '19-2000145399/0800' ) );
		$this->assertSame( array( 'ready', 'Ready: All details needed in the current payment mode are set.' ), $this->state( $transfer ) );

		$this->assertFalse( SystemAlerts::has_online_gateway( array( 'transfer' => $transfer ) ), 'A bank account is not a card gateway.' );
		$this->assertFalse( SystemAlerts::has_online_gateway( array( 'mock' => $f->mock ) ) );
		$this->assertTrue( SystemAlerts::has_online_gateway( array( 'stripe' => $this->stripe( Mode::Test ) ) ) );
	}

	public function test_summary_rules(): void {
		$item = static fn( string $state ): array => array(
			'key'   => 'k',
			'label' => 'L',
			'state' => $state,
		);
		$this->assertSame( 'none', Credentials::summary( array() ) );
		$this->assertFalse( Credentials::complete( array() ) );
		$this->assertSame( 'ready', Credentials::summary( array( $item( 'ok' ) ) ) );
		$this->assertSame( 'partial', Credentials::summary( array( $item( 'ok' ), $item( 'missing' ) ) ) );
		$this->assertSame( 'partial', Credentials::summary( array( $item( 'invalid' ) ) ) );
		$this->assertSame( 'none', Credentials::summary( array( $item( 'missing' ) ) ) );
		$this->assertSame( 'missing', Credentials::item( array(), 'x', '   ', true )['state'] );
	}
}
