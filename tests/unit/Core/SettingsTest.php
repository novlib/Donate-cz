<?php
/**
 * Settings and the secret store.
 *
 * Threat 23.1 "Secret leakage": secrets are encrypted at rest, masked in
 * the admin, constants win, an empty field never overwrites a secret.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Core;

use DonateCZ\Core\Crypto;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Mode;
use DonateCZ\Tests\Support\ArrayOptionStore;
use DonateCZ\Tests\Support\WpTestCase;

final class SettingsTest extends WpTestCase {

	private ArrayOptionStore $options;

	/** @var array<string, string> */
	private array $constants = array();

	private function settings( ?Crypto $crypto = null ): Settings {
		return new Settings(
			$this->options,
			$crypto ?? new Crypto( 'test-key' ),
			fn( string $name ): ?string => $this->constants[ $name ] ?? null
		);
	}

	protected function setUp(): void {
		parent::setUp();
		$this->options   = new ArrayOptionStore();
		$this->constants = array();
	}

	public function test_defaults(): void {
		$s = $this->settings();
		$this->assertSame( Mode::Test, $s->mode() );
		$this->assertSame( 30, $s->get( 'log_retention_days' ) );
		$this->assertFalse( $s->get( 'delete_data_on_uninstall' ) );
		$this->assertFalse( $s->get( 'paypal_price_override' ), 'PayPal price override is off until verified in the sandbox.' );
		$this->assertSame( 3, $s->get( 'renewal_max_attempts' ) );
		$this->assertSame( 3, $s->get( 'renewal_retry_days' ) );
	}

	public function test_sanitize_drops_unknown_keys_and_whitelists_enums(): void {
		$clean = $this->settings()->sanitize(
			array(
				'mode'              => 'production',
				'is_admin'          => true,
				'contact_email'     => 'not-an-email',
				'organization_name' => '<script>alert(1)</script>Spolek',
			)
		);
		$this->assertArrayNotHasKey( 'is_admin', $clean );
		$this->assertSame( 'test', $clean['mode'] );
		$this->assertSame( '', $clean['contact_email'] );
		$this->assertSame( 'alert(1)Spolek', $clean['organization_name'] );
	}

	public function test_sanitize_clamps_integers_and_validates_ico(): void {
		$s     = $this->settings();
		$clean = $s->sanitize(
			array(
				'log_retention_days'   => '100000',
				'audit_retention_days' => 'abc',
				'organization_ico'     => '12345678',
			)
		);
		$this->assertSame( 365, $clean['log_retention_days'] );
		$this->assertSame( 365, $clean['audit_retention_days'] );
		$this->assertSame( '', $clean['organization_ico'], 'Invalid IČO check digit is refused.' );
		$this->assertSame( '27074358', $s->sanitize( array( 'organization_ico' => '270 74 358' ) )['organization_ico'] );
	}

	public function test_partial_save_keeps_other_values_and_unchecked_boxes_turn_off(): void {
		$s = $this->settings();
		$s->update(
			array(
				'organization_name' => 'Spolek',
				'debug'             => '1',
			)
		);
		$this->assertSame( 'Spolek', $s->get( 'organization_name' ) );
		$this->assertTrue( $s->get( 'debug' ) );

		$clean = $s->sanitize( array( 'mode' => 'live' ), array( 'debug' ) );
		$this->assertSame( 'Spolek', $clean['organization_name'] );
		$this->assertFalse( $clean['debug'] );
		$this->assertSame( 'live', $clean['mode'] );
	}

	public function test_non_scalar_input_is_ignored(): void {
		$clean = $this->settings()->sanitize( array( 'organization_name' => array( 'x' ) ) );
		$this->assertSame( '', $clean['organization_name'] );
		$this->assertSame( Settings::defaults(), $this->settings()->sanitize( 'garbage' ) );
	}

	public function test_ico_validation(): void {
		foreach ( array( '27074358', '00006947', '25596641' ) as $valid ) {
			$this->assertTrue( Settings::is_valid_ico( $valid ), $valid );
		}
		foreach ( array( '27074357', '1234567', '123456789', 'abcdefgh' ) as $invalid ) {
			$this->assertFalse( Settings::is_valid_ico( $invalid ), $invalid );
		}
	}

	public function test_secret_is_encrypted_at_rest(): void {
		$s = $this->settings();
		$this->assertTrue( $s->set_secret( 'stripe_test_secret_key', 'sk_' . 'test_51abcdefghijklmnop' ) );
		$raw = serialize( $this->options->values ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$this->assertStringNotContainsString( 'sk_' . 'test_51abcdefghijklmnop', $raw );
		$this->assertFalse( $this->options->autoload[ Settings::SECRETS_OPTION ], 'Secrets must not be autoloaded.' );
		$this->assertSame( 'sk_' . 'test_51abcdefghijklmnop', $s->get_secret( 'stripe_test_secret_key' ) );
		$this->assertSame( 'database', $s->secret_source( 'stripe_test_secret_key' ) );
	}

	public function test_empty_or_masked_value_never_overwrites(): void {
		$s = $this->settings();
		$s->set_secret( 'api_key', 'original-secret-value-1234' );
		$this->assertFalse( $s->set_secret( 'api_key', '' ) );
		$this->assertFalse( $s->set_secret( 'api_key', '   ' ) );
		$this->assertFalse( $s->set_secret( 'api_key', $s->masked_secret( 'api_key' ) ) );
		$this->assertSame( 'original-secret-value-1234', $s->get_secret( 'api_key' ) );
	}

	public function test_constant_wins_over_database(): void {
		$s = $this->settings();
		$s->set_secret( 'stripe_live_secret_key', 'from-database' );
		$this->constants['DCZ_STRIPE_LIVE_SECRET_KEY'] = 'from-constant';
		$this->assertSame( 'from-constant', $s->get_secret( 'stripe_live_secret_key' ) );
		$this->assertSame( 'constant', $s->secret_source( 'stripe_live_secret_key' ) );
	}

	public function test_mask_reveals_at_most_last_four_characters(): void {
		$this->assertSame( '', Settings::mask( '' ) );
		$this->assertSame( '••••••••', Settings::mask( 'short-secret' ) );
		$masked = Settings::mask( 'sk_' . 'live_abcdefghijklmnopqrstuvwxyz' );
		$this->assertSame( '••••••••wxyz', $masked );
		$this->assertStringNotContainsString( 'sk_live', $masked );
		$this->assertTrue( Settings::is_masked( $masked ) );
	}

	public function test_delete_secret(): void {
		$s = $this->settings();
		$s->set_secret( 'token', 'abc' );
		$s->delete_secret( 'token' );
		$this->assertSame( '', $s->get_secret( 'token' ) );
		$this->assertSame( 'none', $s->secret_source( 'token' ) );
	}

	public function test_invalid_secret_names_are_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->settings()->get_secret( '../wp-config' );
	}

	public function test_changed_key_makes_secrets_unreadable_not_wrong(): void {
		$this->settings( new Crypto( 'old' ) )->set_secret( 'token', 'abc' );
		$s = $this->settings( new Crypto( 'new' ) );
		$this->assertSame( '', $s->get_secret( 'token' ) );
		$this->assertSame( array( 'token' ), $s->unreadable_secrets() );
	}

	public function test_rotation_re_encrypts_with_current_key(): void {
		$this->settings( new Crypto( 'old' ) )->set_secret( 'token', 'abc' );
		$s = $this->settings( new Crypto( 'new', array( 'old' ) ) );
		$this->assertSame( 1, $s->rotate_secrets() );
		$this->assertSame( 'abc', $this->settings( new Crypto( 'new' ) )->get_secret( 'token' ) );
		$this->assertSame( 0, $s->rotate_secrets() );
	}
}
