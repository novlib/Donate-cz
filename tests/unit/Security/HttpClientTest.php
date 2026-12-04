<?php
/**
 * The only way the plugin calls the network (spec 23.1, SSRF).
 *
 * Threat model rows (spec 23.1): SSRF — https only, no redirects followed,
 * certificates verified, and WordPress's safe request, which refuses
 * private, loopback and link-local addresses (reject_unsafe_urls).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Security;

use DonateCZ\Http\HttpError;
use DonateCZ\Http\WpHttpClient;
use DonateCZ\Tests\Support\WpTestCase;

final class HttpClientTest extends WpTestCase {

	public function test_requests_are_safe_https_without_redirects(): void {
		\DczWpState::$http_response = array(
			'response' => array( 'code' => 201 ),
			'headers'  => array( 'Content-Type' => 'application/json' ),
			'body'     => '{"ok":true}',
		);
		$response                   = ( new WpHttpClient() )->request( 'POST', 'https://api.example.com/v1', array( 'X-A' => 'b' ), 'body', 9 );
		$this->assertSame( 201, $response->status );
		$this->assertSame( '{"ok":true}', $response->body );
		$this->assertSame( 'application/json', $response->headers['content-type'] );

		[ $url, $args, $function ] = \DczWpState::$http[0];
		$this->assertSame( 'wp_safe_remote_request', $function, 'Private and loopback addresses are refused by WordPress.' );
		$this->assertSame( 'https://api.example.com/v1', $url );
		$this->assertSame( 0, $args['redirection'], 'Redirects are never followed blindly.' );
		$this->assertTrue( $args['sslverify'] );
		$this->assertSame( 9, $args['timeout'] );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function unsafe_urls(): array {
		return array(
			'http'      => array( 'http://api.example.com/' ),
			'file'      => array( 'file:///etc/passwd' ),
			'gopher'    => array( 'gopher://127.0.0.1:6379/_FLUSHALL' ),
			'relative'  => array( '/wp-admin/' ),
			'uppercase' => array( 'HTTP://169.254.169.254/latest/meta-data/' ),
			'empty'     => array( '' ),
		);
	}

	/**
	 * @dataProvider unsafe_urls
	 *
	 * @param string $url URL.
	 */
	public function test_non_https_urls_never_reach_the_network( string $url ): void {
		try {
			( new WpHttpClient() )->request( 'GET', $url );
			$this->fail( 'Request was sent.' );
		} catch ( HttpError $e ) {
			$this->assertCount( 0, \DczWpState::$http );
		}
	}

	public function test_transport_errors_do_not_echo_the_url(): void {
		\DczWpState::$http_response = new \WP_Error( 'http_request_failed', 'cURL error for https://user:secret@api.example.com/' );
		try {
			( new WpHttpClient() )->request( 'GET', 'https://user:secret@api.example.com/' );
			$this->fail( 'No error.' );
		} catch ( HttpError $e ) {
			$this->assertStringNotContainsString( 'secret', $e->getMessage() );
			$this->assertStringContainsString( 'http_request_failed', $e->getMessage() );
		}
	}

	public function test_no_other_code_calls_the_network_directly(): void {
		$root  = dirname( __DIR__, 3 ) . '/includes';
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		$found = array();
		// The receipts folder check requests the site's own URL (built from
		// site_url(), never from input) to prove the folder is not public;
		// the safe request would refuse that loopback address.
		$allowed = array( 'ToolsPage.php' );
		foreach ( $files as $file ) {
			if ( in_array( basename( (string) $file ), $allowed, true ) ) {
				continue;
			}
			$source = '';
			foreach ( token_get_all( (string) file_get_contents( (string) $file ) ) as $token ) {
				if ( ! is_array( $token ) || ! in_array( $token[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
					$source .= is_array( $token ) ? $token[1] : $token;
				}
			}
			if ( 1 === preg_match( '/\b(wp_remote_(get|post|head|request)|wp_safe_remote_(get|post|head)|curl_init|fsockopen|stream_socket_client)\s*\(/', $source ) ) {
				$found[] = basename( (string) $file );
			}
			if ( preg_match_all( '/\bwp_safe_remote_request\s*\(/', $source ) > 0 && 'WpHttpClient.php' !== basename( (string) $file ) ) {
				$found[] = basename( (string) $file );
			}
		}
		$this->assertSame( array(), $found, 'All HTTP goes through WpHttpClient.' );
	}
}
