<?php
/**
 * DCZ_ENCRYPTION_KEY help: format in the system status, the generator in
 * the browser (tests/js/keygen.test.js tests the key itself) and the note
 * in Settings, Security.
 *
 * Threat model rows (spec 23.1): disclosure of secrets (the configured key
 * is never shown; the server never makes, receives or stores a new key).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Admin;

use DonateCZ\Admin\EncryptionKeyHelp;
use DonateCZ\Admin\ToolsPage;
use DonateCZ\Tests\Support\WpTestCase;

final class EncryptionKeyHelpTest extends WpTestCase {

	public function test_status_describes_the_format_and_never_shows_the_key(): void {
		[ $status, $text ] = ToolsPage::encryption_key_status( null );
		$this->assertSame( 'warning', $status );
		$this->assertStringContainsString( 'define DCZ_ENCRYPTION_KEY in wp-config.php', $text );
		$this->assertStringContainsString( 'at least 32 characters', $text );
		$this->assertStringContainsString( '64 hexadecimal characters', $text );
		$this->assertStringContainsString( 'openssl rand -hex 32', $text );

		$short             = 'kratky-klic-123';
		[ $status, $text ] = ToolsPage::encryption_key_status( $short );
		$this->assertSame( 'warning', $status );
		$this->assertStringContainsString( 'too short', $text );
		$this->assertStringNotContainsString( $short, $text );

		$good              = str_repeat( 'ab', 32 );
		[ $status, $text ] = ToolsPage::encryption_key_status( $good );
		$this->assertSame( 'ok', $status );
		$this->assertStringNotContainsString( $good, $text );
	}

	public function test_the_server_never_makes_a_key_the_browser_does(): void {
		$html = EncryptionKeyHelp::generator( 'https://example.org/wp-admin/admin.php?page=donate-cz-tools' ) . EncryptionKeyHelp::button();
		$this->assertDoesNotMatchRegularExpression( '/[0-9a-f]{32}/i', $html, 'No key material in the page.' );
		$this->assertStringContainsString( 'id="dcz-key-line" value="" readonly', $html );
		$this->assertStringContainsString( 'crypto.getRandomValues', $html );
		$this->assertMatchesRegularExpression( '/<button[^>]*id="dcz-keygen-button"[^>]*hidden>Generate key</', $html, 'Shown by the script only.' );
		$this->assertStringContainsString( 'data-dcz-keygen-insecure hidden', $html );
		foreach ( array( 'That\'s all, stop editing!', 'password manager', 'its own key', 'Reload System status', 'openssl rand -hex 32' ) as $text ) {
			$this->assertStringContainsString( esc_html( $text ), $html );
		}
		$this->assertStringNotContainsString( 'random_bytes', (string) file_get_contents( dirname( __DIR__, 3 ) . '/includes/Admin/ToolsPage.php' ) );
	}

	public function test_generator_only_for_administrators_while_the_constant_is_missing(): void {
		$this->assertTrue( EncryptionKeyHelp::offer_generator( false, true ) );
		$this->assertFalse( EncryptionKeyHelp::offer_generator( true, true ), 'Key already set.' );
		$this->assertFalse( EncryptionKeyHelp::offer_generator( false, false ), 'Not an administrator.' );
		$this->assertSame( 'manage_options', EncryptionKeyHelp::CAPABILITY );

		$url     = 'https://example.org/wp-admin/admin.php?page=donate-cz-tools';
		$missing = EncryptionKeyHelp::security_section( false, true, $url );
		$this->assertStringContainsString( 'href="' . $url . '#dcz-keygen"', $missing );
		$this->assertStringContainsString( 'DCZ_ENCRYPTION_KEY is not set', $missing );

		$this->assertSame( '', EncryptionKeyHelp::security_section( false, false, $url ), 'Nothing for other users.' );

		foreach ( array( true, false ) as $can_admin ) {
			$set = EncryptionKeyHelp::security_section( true, $can_admin, $url );
			$this->assertStringContainsString( 'DCZ_ENCRYPTION_KEY is set in wp-config.php.', $set );
			$this->assertStringContainsString( 'entering the saved gateway secrets again', $set );
			$this->assertStringNotContainsString( '#dcz-keygen', $set, 'No generator once the key is set.' );
		}
	}
}
