<?php
/**
 * Company details from ARES (M9).
 *
 * Threat model rows (spec 23.1): SSRF – only a validated IČO goes into a
 * fixed URL on a fixed host, nothing else from the request reaches the
 * HTTP call; abuse of the site as an ARES proxy – off by default, rate
 * limited per IP; injection – values are plain text, length limited.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Donors;

use DonateCZ\Donors\AresLookup;
use DonateCZ\Http\HttpError;
use DonateCZ\Rest\AresController;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\FakeHttpClient;
use DonateCZ\Tests\Support\WpTestCase;

final class AresLookupTest extends WpTestCase {

	/** IČO with a valid check digit (fictional). */
	private const ICO = '12345679';

	private FakeHttpClient $http;

	/** @var array<string, mixed> */
	private array $cache = array();

	protected function setUp(): void {
		parent::setUp();
		$this->http = new FakeHttpClient();
	}

	private function ares(): AresLookup {
		return new AresLookup(
			$this->http,
			fn( string $key ): mixed => $this->cache[ $key ] ?? false,
			function ( string $key, mixed $value, int $ttl ): void {
				unset( $ttl );
				$this->cache[ $key ] = $value;
			}
		);
	}

	/**
	 * A subject as ARES returns it.
	 *
	 * @param array<string, mixed> $seat Address overrides.
	 * @return array<string, mixed>
	 */
	private static function subject( array $seat = array() ): array {
		return array(
			'ico'           => self::ICO,
			'obchodniJmeno' => 'Spolek Střecha z.s.',
			'dic'           => 'CZ' . self::ICO,
			'sidlo'         => $seat + array(
				'kodStatu'               => 'CZ',
				'nazevObce'              => 'Praha',
				'nazevUlice'             => 'Květná',
				'cisloDomovni'           => 1234,
				'cisloOrientacni'        => 12,
				'cisloOrientacniPismeno' => 'a',
				'psc'                    => 1000,
			),
		);
	}

	public function test_ico_check_digit(): void {
		$this->assertTrue( AresLookup::valid_ico( self::ICO ) );
		$this->assertTrue( AresLookup::valid_ico( '25596641' ) );
		foreach ( array( '12345678', '1234567', '123456789', '1234567a', '../12345', ' 12345679', 12345679, null ) as $bad ) {
			$this->assertFalse( AresLookup::valid_ico( $bad ), (string) json_encode( $bad ) );
		}
	}

	public function test_lookup_parses_name_and_address_and_caches(): void {
		$this->http->reply( self::subject() );
		$expected = array(
			'name'   => 'Spolek Střecha z.s.',
			'street' => 'Květná 1234/12a',
			'city'   => 'Praha',
			'zip'    => '01000',
		);
		$this->assertSame( $expected, $this->ares()->find( self::ICO ) );
		$this->assertSame( $expected, $this->ares()->find( self::ICO ), 'From the cache.' );
		$this->assertCount( 1, $this->http->requests );
		$this->assertSame( 'GET', $this->http->requests[0]['method'] );
		$this->assertSame( AresLookup::BASE_URL . self::ICO, $this->http->requests[0]['url'] );
		$this->assertStringStartsWith( 'https://ares.gov.cz/', AresLookup::BASE_URL );
	}

	public function test_village_without_street_and_foreign_seat(): void {
		$parsed = AresLookup::parse(
			self::subject(
				array(
					'nazevUlice'      => null,
					'nazevObce'       => 'Lhota',
					'nazevCastiObce'  => 'Lhotka',
					'cisloOrientacni' => null,
				)
			)
		);
		$this->assertSame( 'Lhotka 1234', $parsed['street'] ?? '' );

		$foreign = AresLookup::parse( self::subject( array( 'kodStatu' => 'SK' ) ) );
		$this->assertSame( '', $foreign['street'] ?? 'x' );
		$this->assertNull( AresLookup::parse( array( 'obchodniJmeno' => '' ) ) );
	}

	public function test_values_are_plain_text_and_limited(): void {
		$parsed = AresLookup::parse(
			array(
				'obchodniJmeno' => '<script>alert(1)</script>' . str_repeat( 'x', 500 ),
				'sidlo'         => array(
					'nazevObce'              => "Praha\n<b>",
					'cisloDomovni'           => '12; DROP',
					'cisloOrientacniPismeno' => '<',
					'psc'                    => 99999999,
				),
			)
		);
		$this->assertNotNull( $parsed );
		$this->assertStringNotContainsString( '<', implode( '', $parsed ) );
		$this->assertSame( 200, mb_strlen( $parsed['name'] ) );
		$this->assertSame( '', $parsed['zip'] );
	}

	public function test_invalid_ico_never_reaches_the_network(): void {
		$this->assertNull( $this->ares()->find( '12345678' ) );
		$this->assertNull( $this->ares()->find( '@evil.example/1' ) );
		$this->assertSame( array(), $this->http->requests );
	}

	public function test_unknown_and_failing_lookups(): void {
		$this->http->reply( array( 'kod' => 'NENALEZENO' ), 404 );
		$this->assertNull( $this->ares()->find( self::ICO ) );
		$this->assertNull( $this->ares()->find( self::ICO ), 'Cached miss.' );
		$this->assertCount( 1, $this->http->requests );

		$this->cache = array();
		$this->http->reply( array(), 500 );
		$this->expectException( HttpError::class );
		$this->ares()->find( self::ICO );
	}

	private function controller( DonationFlow $f ): AresController {
		return new AresController(
			$f->settings,
			fn(): AresLookup => $this->ares(),
			$f->limiter,
			static fn(): string => 'iphash',
			static fn(): int => DonationFlow::NOW
		);
	}

	private static function request( string $ico ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/ares/' . $ico );
		$request->set_param( 'ico', $ico );
		return $request;
	}

	public function test_endpoint_is_off_by_default_and_rate_limited(): void {
		$f          = new DonationFlow();
		$controller = $this->controller( $f );
		$controller->register_routes();
		$route = \DczWpState::$rest_routes[ \DonateCZ\Rest\RestApi::ROUTE_NAMESPACE . AresController::ROUTE ] ?? null;
		$this->assertIsArray( $route );
		$this->assertSame( array( $controller, 'enabled' ), $route['permission_callback'] );
		$this->assertFalse( $controller->enabled() );

		$f->settings->update( array( 'ares_lookup' => true ) );
		$this->assertTrue( $controller->enabled() );

		$this->http->reply( self::subject() );
		$response = $controller->lookup( self::request( self::ICO ) );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'Spolek Střecha z.s.', ( (array) $response->get_data() )['name'] ?? '' );

		$this->assertSame( 400, $controller->lookup( self::request( '12345678' ) )->get_status() );
		$this->http->fail();
		$this->cache = array();
		$this->assertSame( 502, $controller->lookup( self::request( self::ICO ) )->get_status() );

		for ( $i = 3; $i < AresController::LIMIT; $i++ ) {
			$controller->lookup( self::request( '12345678' ) );
		}
		$this->assertSame( 429, $controller->lookup( self::request( self::ICO ) )->get_status() );
	}
}
