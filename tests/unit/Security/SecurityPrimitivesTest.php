<?php
/**
 * Session tokens, rate limiter, redirect guard, UUIDs.
 *
 * Threat model rows (spec 23.1): card testing (rate limits), open redirect,
 * IDOR (unguessable public IDs).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Security;

use DonateCZ\Core\ClientIp;
use DonateCZ\Core\Uuid;
use DonateCZ\Security\RateLimiter;
use DonateCZ\Security\RedirectGuard;
use DonateCZ\Security\SessionToken;
use DonateCZ\Tests\Support\MemoryCounterStore;
use DonateCZ\Tests\Support\WpTestCase;

final class SecurityPrimitivesTest extends WpTestCase {

	private const NOW = 1_800_000_000;

	private function tokens(): SessionToken {
		return new SessionToken( str_repeat( 'k', 32 ) );
	}

	public function test_token_round_trip(): void {
		$token  = $this->tokens()->issue( self::NOW );
		$result = $this->tokens()->verify( $token, self::NOW + 10 );
		$this->assertNotNull( $result );
		$this->assertSame( self::NOW, $result['issued_at'] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $result['device'] );
	}

	public function test_tokens_are_unique(): void {
		$this->assertNotSame( $this->tokens()->issue( self::NOW ), $this->tokens()->issue( self::NOW ) );
	}

	public function test_expired_future_and_tampered_tokens_are_rejected(): void {
		$tokens = $this->tokens();
		$token  = $tokens->issue( self::NOW );
		$this->assertNull( $tokens->verify( $token, self::NOW + SessionToken::TTL + 1 ), 'Expired.' );
		$this->assertNull( $tokens->verify( $tokens->issue( self::NOW + 3600 ), self::NOW ), 'Issued in the future.' );

		$parts    = explode( '.', $token );
		$parts[1] = (string) ( self::NOW + 100 ); // Pretend it was issued later (beats the fill-time check).
		$this->assertNull( $tokens->verify( implode( '.', $parts ), self::NOW + 200 ), 'Changed timestamp.' );

		$this->assertNull( ( new SessionToken( str_repeat( 'z', 32 ) ) )->verify( $token, self::NOW ), 'Other key.' );
		foreach ( array( null, 1, array( $token ), '', 'v1.1.2.3', $token . 'a', strtoupper( $token ), "{$token}\n" ) as $bad ) {
			$this->assertNull( $tokens->verify( $bad, self::NOW ) );
		}
	}

	public function test_short_key_is_refused(): void {
		$this->expectException( \InvalidArgumentException::class );
		new SessionToken( 'short' );
	}

	public function test_rate_limiter_blocks_after_limit_and_resets_with_window(): void {
		$limiter = new RateLimiter( new MemoryCounterStore(), 'salt' );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertTrue( $limiter->hit( 'donation:email', 'a@example.org', 3, 600, self::NOW + $i ) );
		}
		$this->assertFalse( $limiter->hit( 'donation:email', 'a@example.org', 3, 600, self::NOW + 5 ) );
		$this->assertFalse( $limiter->hit( 'donation:email', 'A@EXAMPLE.ORG', 3, 600, self::NOW + 6 ), 'Case-insensitive.' );
		$this->assertTrue( $limiter->exceeded( 'donation:email', 'a@example.org', 3, 600, self::NOW + 7 ) );
		$this->assertTrue( $limiter->hit( 'donation:email', 'b@example.org', 3, 600, self::NOW + 7 ), 'Other identifier.' );
		$this->assertTrue( $limiter->hit( 'donation:ip', 'a@example.org', 3, 600, self::NOW + 7 ), 'Other bucket.' );

		$next_window = ( intdiv( self::NOW, 600 ) + 1 ) * 600;
		$this->assertTrue( $limiter->hit( 'donation:email', 'a@example.org', 3, 600, $next_window ) );
	}

	public function test_rate_limiter_stores_no_plain_identifiers(): void {
		$store   = new MemoryCounterStore();
		$limiter = new RateLimiter( $store, 'salt' );
		$limiter->hit( 'donation:email', 'jana@example.org', 3, 600, self::NOW );
		$key = (string) array_key_first( $store->rows );
		$this->assertMatchesRegularExpression( '/^[0-9a-f]{64}$/', $key );
		$this->assertStringNotContainsString( 'jana', $key );
	}

	public function test_rate_limiter_prunes_expired_rows(): void {
		$store   = new MemoryCounterStore();
		$limiter = new RateLimiter( $store, 'salt' );
		$limiter->hit( 'b', 'x', 1, 60, self::NOW );
		$this->assertSame( 1, $limiter->prune( self::NOW + 3600 ) );
		$this->assertSame( array(), $store->rows );
	}

	/**
	 * @return array<string, array{string, bool}>
	 */
	public static function redirect_cases(): array {
		return array(
			'own host'            => array( 'https://example.org/dekujeme/', true ),
			'own host, http'      => array( 'http://example.org/?a=1', true ),
			'allowed host'        => array( 'https://pay.example.net/x', true ),
			'foreign host'        => array( 'https://evil.example/', false ),
			'subdomain trick'     => array( 'https://example.org.evil.example/', false ),
			'userinfo trick'      => array( 'https://example.org@evil.example/', false ),
			'protocol relative'   => array( '//evil.example/', false ),
			'javascript'          => array( 'javascript:alert(1)//example.org', false ),
			'data'                => array( 'data:text/html,hi', false ),
			'backslash'           => array( 'https://example.org\\@evil.example/', false ),
			'control character'   => array( "https://example.org/\nLocation: https://evil.example/", false ),
			'relative path'       => array( '/dekujeme/', false ),
			'empty'               => array( '', false ),
			'upper-case own host' => array( 'HTTPS://EXAMPLE.ORG/', true ),
		);
	}

	/**
	 * @dataProvider redirect_cases
	 */
	public function test_redirect_guard( string $url, bool $allowed ): void {
		$guard = new RedirectGuard( array( 'example.org', 'pay.example.net' ) );
		$this->assertSame( $allowed, $guard->is_allowed( $url ) );
		$this->assertSame( $allowed ? $url : 'https://example.org/', $guard->validate( $url, 'https://example.org/' ) );
	}

	public function test_redirect_guard_from_wordpress_uses_allowed_hosts_filter(): void {
		add_filter( 'allowed_redirect_hosts', static fn( array $hosts ): array => array_merge( $hosts, array( 'Partner.Example' ) ) );
		$guard = RedirectGuard::from_wordpress();
		$this->assertTrue( $guard->is_allowed( 'https://example.org/' ) );
		$this->assertTrue( $guard->is_allowed( 'https://partner.example/' ) );
		$this->assertFalse( $guard->is_allowed( 'https://evil.example/' ) );
	}

	public function test_forwarding_headers_are_ignored_unless_trusted(): void {
		$server = array(
			'REMOTE_ADDR'           => '10.0.0.5',
			'HTTP_CF_CONNECTING_IP' => '198.51.100.7',
			'HTTP_X_FORWARDED_FOR'  => '1.2.3.4, 203.0.113.50',
		);
		$this->assertSame( '10.0.0.5', ClientIp::detect( $server ), 'Default: REMOTE_ADDR only.' );
		$this->assertSame( '198.51.100.7', ClientIp::detect( $server, 'cf' ) );
		$this->assertSame( '203.0.113.50', ClientIp::detect( $server, 'xff' ), 'Right-most entry (added by the proxy).' );

		$server['HTTP_CF_CONNECTING_IP'] = 'not-an-ip';
		$server['HTTP_X_FORWARDED_FOR']  = '203.0.113.50, <script>';
		$this->assertSame( '10.0.0.5', ClientIp::detect( $server, 'cf' ), 'Invalid header falls back.' );
		$this->assertSame( '10.0.0.5', ClientIp::detect( $server, 'xff' ) );
		$this->assertSame( '10.0.0.5', ClientIp::detect( $server, 'unknown' ) );
	}

	public function test_uuid_v4(): void {
		$seen = array();
		for ( $i = 0; $i < 200; $i++ ) {
			$uuid = Uuid::v4();
			$this->assertTrue( Uuid::is_valid( $uuid ), $uuid );
			$seen[ $uuid ] = true;
		}
		$this->assertCount( 200, $seen );
		foreach ( array( '1', 'ABCDEF00-0000-4000-8000-000000000000', '00000000-0000-1000-8000-000000000000', null, 42 ) as $bad ) {
			$this->assertFalse( Uuid::is_valid( $bad ) );
		}
	}
}
