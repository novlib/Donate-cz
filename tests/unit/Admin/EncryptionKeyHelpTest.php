<?php
/**
 * DCZ_ENCRYPTION_KEY help in Tools: format in the system status and a
 * ready line for wp-config.php.
 *
 * Threat model rows (spec 23.1): disclosure of secrets (the configured key
 * is never shown; a generated key is random, not stored and works as key
 * material).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Admin;

use DonateCZ\Admin\ToolsPage;
use DonateCZ\Core\Crypto;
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

	public function test_generated_line_is_valid_php_with_a_64_hex_key(): void {
		$line = ToolsPage::wp_config_line( random_bytes( 32 ) );
		$this->assertMatchesRegularExpression( "/^define\\( 'DCZ_ENCRYPTION_KEY', '[0-9a-f]{64}' \\);$/", $line );
		$this->assertNotSame( $line, ToolsPage::wp_config_line( random_bytes( 32 ) ), 'A new key each time.' );

		preg_match( "/'([0-9a-f]{64})'/", $line, $m );
		$crypto = new Crypto( $m[1] . '|salt' );
		$this->assertSame( 'tajné', $crypto->decrypt( $crypto->encrypt( 'tajné' ) ), 'Works as key material.' );
	}
}
