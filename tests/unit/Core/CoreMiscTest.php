<?php
/**
 * Requirements, client IP, autoloader, container and uninstall rules.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Core;

use DonateCZ\Core\Autoloader;
use DonateCZ\Core\ClientIp;
use DonateCZ\Core\Container;
use DonateCZ\Core\Requirements;
use DonateCZ\Core\Uninstaller;
use DonateCZ\Tests\Support\ArrayOptionStore;
use DonateCZ\Tests\Support\WpTestCase;

final class CoreMiscTest extends WpTestCase {

	public function test_requirements_pass_on_supported_environment(): void {
		$r = new Requirements( '8.1.0', '6.4', static fn(): bool => true );
		$this->assertSame( array(), $r->errors() );
		$this->assertSame( array(), $r->warnings() );
	}

	public function test_requirements_report_old_versions_and_missing_extensions(): void {
		$r      = new Requirements( '8.0.30', '6.3.2', static fn( string $ext ): bool => 'json' === $ext );
		$errors = implode( "\n", $r->errors() );
		$this->assertStringContainsString( 'PHP 8.1', $errors );
		$this->assertStringContainsString( 'WordPress 6.4', $errors );
		$this->assertStringContainsString( '"openssl"', $errors );
		$this->assertStringContainsString( '"mbstring"', $errors );
		$this->assertStringNotContainsString( '"json"', $errors );
		$this->assertCount( 2, $r->warnings(), 'curl and sodium are warnings only.' );
	}

	public function test_client_ip_trusts_only_remote_addr_by_default(): void {
		$server = array(
			'REMOTE_ADDR'           => '203.0.113.7',
			'HTTP_X_FORWARDED_FOR'  => '1.2.3.4',
			'HTTP_CF_CONNECTING_IP' => '5.6.7.8',
		);
		$this->assertSame( '203.0.113.7', ClientIp::detect( $server ) );
		$this->assertSame( '', ClientIp::detect( array( 'REMOTE_ADDR' => 'not-an-ip' ) ) );
		$this->assertSame( '', ClientIp::detect( array() ) );
	}

	public function test_client_ip_filter_can_select_proxy_header(): void {
		add_filter( 'dcz_client_ip', static fn( string $ip, array $server ): string => (string) $server['HTTP_CF_CONNECTING_IP'], 10, 2 );
		$this->assertSame(
			'5.6.7.8',
			ClientIp::detect(
				array(
					'REMOTE_ADDR'           => '10.0.0.1',
					'HTTP_CF_CONNECTING_IP' => '5.6.7.8',
				)
			)
		);
		\DczWpState::reset();
		add_filter( 'dcz_client_ip', static fn(): string => 'evil<script>' );
		$this->assertSame( '', ClientIp::detect( array( 'REMOTE_ADDR' => '10.0.0.1' ) ), 'Filtered values are still validated.' );
	}

	public function test_ip_hash_is_salted_and_never_contains_the_ip(): void {
		$a = new ClientIp( str_repeat( 'a', 64 ) );
		$b = new ClientIp( str_repeat( 'b', 64 ) );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $a->hash( '203.0.113.7' ) );
		$this->assertNotSame( $a->hash( '203.0.113.7' ), $b->hash( '203.0.113.7' ) );
		$this->assertSame( hash_hmac( 'sha256', '203.0.113.7', str_repeat( 'a', 64 ) ), $a->hash( '203.0.113.7' ) );
		$this->assertSame( '', $a->hash( '' ) );
		$this->assertSame( $a->subnet_hash( '203.0.113.7' ), $a->subnet_hash( '203.0.113.200' ) );
		$this->assertNotSame( $a->subnet_hash( '203.0.113.7' ), $a->subnet_hash( '203.0.114.7' ) );
		$this->assertSame( $a->subnet_hash( '2001:db8::1' ), $a->subnet_hash( '2001:db8::ffff' ) );
	}

	public function test_ip_salt_is_generated_once(): void {
		$options = new ArrayOptionStore();
		$first   = ClientIp::from_options( $options )->hash( '1.1.1.1' );
		$salt    = $options->get( ClientIp::SALT_OPTION );
		$this->assertIsString( $salt );
		$this->assertSame( 64, strlen( $salt ) );
		$this->assertSame( $first, ClientIp::from_options( $options )->hash( '1.1.1.1' ) );
	}

	public function test_autoloader_maps_only_plain_class_names(): void {
		$loader = new Autoloader( '/plugin/includes' );
		$this->assertSame( '/plugin/includes/Core/Plugin.php', $loader->path_for( 'DonateCZ\\Core\\Plugin' ) );
		$this->assertNull( $loader->path_for( 'Other\\Plugin' ) );
		$this->assertNull( $loader->path_for( 'DonateCZ\\..\\..\\wp-config' ) );
		$this->assertNull( $loader->path_for( 'DonateCZ\\Core/../../x' ) );
		$this->assertNull( $loader->path_for( 'DonateCZ\\' ) );
	}

	public function test_container_shares_instances_and_checks_types(): void {
		$c = new Container();
		$c->set( \ArrayObject::class, static fn(): \ArrayObject => new \ArrayObject() );
		$this->assertSame( $c->get( \ArrayObject::class ), $c->get( \ArrayObject::class ) );
		$this->assertTrue( $c->has( \ArrayObject::class ) );

		$c->set( \SplStack::class, static fn(): \ArrayObject => new \ArrayObject() );
		$this->expectException( \LogicException::class );
		$c->get( \SplStack::class );
	}

	public function test_uninstall_keeps_data_unless_explicitly_enabled(): void {
		$this->assertFalse( Uninstaller::should_delete_data( false ) );
		$this->assertFalse( Uninstaller::should_delete_data( array() ) );
		$this->assertFalse( Uninstaller::should_delete_data( array( 'delete_data_on_uninstall' => '1' ) ) );
		$this->assertTrue( Uninstaller::should_delete_data( array( 'delete_data_on_uninstall' => true ) ) );
	}

	public function test_uninstaller_knows_every_option_the_plugin_defines(): void {
		$declared = array();
		$it       = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( dirname( __DIR__, 3 ) . '/includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			/** @var \SplFileInfo $file */
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			preg_match_all( "/const \\w*OPTION\\w* += '(dcz_[a-z0-9_]+)'/", (string) file_get_contents( $file->getPathname() ), $m );
			$declared = array_merge( $declared, $m[1] );
		}
		$this->assertNotEmpty( $declared );
		foreach ( array_unique( $declared ) as $option ) {
			$this->assertContains( $option, Uninstaller::OPTIONS, $option . ' is not removed on uninstall.' );
		}
	}
}
