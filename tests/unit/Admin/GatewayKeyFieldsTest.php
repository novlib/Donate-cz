<?php
/**
 * Key fields of gateway add-ons (GP webpay, ČSOB): spec 23.1, private key
 * disclosure. The settings page stores only well-formed PEM keys and shows
 * a fingerprint, never the key.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Admin;

use DonateCZ\Admin\GatewaysPage;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\KeyStore;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Security\RsaKey;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\ReminderGateway;
use DonateCZ\Tests\Support\TestKeys;
use DonateCZ\Tests\Support\WpTestCase;

final class GatewayKeyFieldsTest extends WpTestCase {

	public function test_key_fields_store_keys_and_show_only_the_fingerprint(): void {
		$f = new DonationFlow();
		$f->with_gateway(
			new ReminderGateway(
				array(
					array(
						'key'         => 'reminder_live_private_key',
						'type'        => 'key',
						'label'       => 'Private key',
						'description' => '',
					),
					array(
						'key'         => 'reminder_live_public_key',
						'type'        => 'key',
						'label'       => 'Public key of the gateway',
						'description' => '',
					),
					array(
						'key'         => 'other_live_private_key',
						'type'        => 'key',
						'label'       => 'Key of another gateway',
						'description' => '',
					),
				)
			),
			array( 'card' )
		);
		$keys  = new KeyStore( $f->settings );
		$page  = new GatewaysPage( $f->settings, fn(): GatewayRegistry => $f->gateways, new AuditLog( new MemoryTableWriter(), static fn(): int => 3, static fn(): string => '' ), $keys );
		$other = TestKeys::pair( 'other' );

		$changed = $page->save(
			array(
				'reminder_live_private_key' => $other['private'],
				'reminder_live_public_key'  => 'not a key',
				'other_live_private_key'    => $other['private'],
			),
			array()
		);
		$this->assertSame( array( 'reminder_live_private_key' ), $changed, 'Only own, well-formed keys are stored.' );
		$this->assertSame( RsaKey::normalize( $other['private'] ), $keys->get( 'reminder_live_private_key' ) );
		$this->assertSame( '', $keys->get( 'reminder_live_public_key' ), 'Text that is not PEM is refused.' );
		$this->assertSame( '', $keys->get( 'other_live_private_key' ), 'A gateway may not define secrets of another one.' );

		\DczWpState::$user_caps = array(
			'manage_options'      => true,
			'dcz_manage_settings' => true,
			'dcz_manage_gateways' => true,
		);
		ob_start();
		try {
			$page->render();
		} finally {
			$html = (string) ob_get_clean();
		}
		$this->assertStringContainsString( RsaKey::fingerprint( $other['private'] ), $html );
		$lines = explode( "\n", trim( $other['private'] ) );
		$this->assertStringNotContainsString( $lines[1], $html, 'The key itself is never printed.' );
		$this->assertStringContainsString( 'DCZ_REMINDER_LIVE_PRIVATE_KEY_FILE', $html );
	}
}
