<?php
/**
 * Public REST endpoints.
 *
 * Threat model rows (spec 23.1): privilege escalation (permission_callback
 * on every route), IDOR (status endpoint without personal data), open
 * redirect (return endpoint), DoS (body size, content type), cache safety.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Rest;

use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Core\ClientIp;
use DonateCZ\Domain\Mode;
use DonateCZ\Rest\RestApi;
use DonateCZ\Security\RedirectGuard;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\WpTestCase;

final class RestApiTest extends WpTestCase {

	private DonationFlow $f;
	private RestApi $api;

	/** @var array<string, mixed> */
	private array $server_backup;

	protected function setUp(): void {
		parent::setUp();
		$this->server_backup    = $_SERVER;
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		$this->f                = new DonationFlow();
		$this->api              = new RestApi(
			$this->f->settings,
			$this->f->service,
			$this->f->store,
			$this->f->campaigns,
			new ProgressService( $this->f->store, Mode::Test ),
			$this->f->gateways,
			$this->f->processor,
			$this->f->tokens,
			$this->f->limiter,
			new ClientIp( str_repeat( 'i', 64 ) ),
			static fn(): int => DonationFlow::NOW,
			static fn(): RedirectGuard => new RedirectGuard( array( 'example.org' ) )
		);
	}

	protected function tearDown(): void {
		$_SERVER = $this->server_backup;
		parent::tearDown();
	}

	/**
	 * @param array<string, mixed> $body Body.
	 */
	private function post( array|string $body, string $type = 'application/json' ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/donations' );
		$request->set_header( 'Content-Type', $type );
		$request->set_body( is_string( $body ) ? $body : (string) json_encode( $body ) );
		return $this->api->create_donation( $request );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function data( \WP_REST_Response $response ): array {
		$data = $response->get_data();
		return is_array( $data ) ? $data : array();
	}

	public function test_every_route_has_a_real_permission_callback(): void {
		$this->api->register_routes();
		$this->assertNotEmpty( \DczWpState::$rest_routes );
		foreach ( \DczWpState::$rest_routes as $route => $args ) {
			$this->assertStringStartsWith( RestApi::ROUTE_NAMESPACE, $route );
			$this->assertArrayHasKey( 'permission_callback', $args, $route );
			$this->assertIsCallable( $args['permission_callback'], $route );
			$this->assertNotSame( '__return_true', $args['permission_callback'], $route );
			$this->assertNotContains( $args['methods'], array( 'DELETE', 'PUT', 'PATCH' ), 'No public write routes besides creating a donation.' );
		}
	}

	public function test_session_returns_a_verifiable_token_and_is_rate_limited(): void {
		$data = self::data( $this->api->session() );
		$this->assertNotNull( $this->f->tokens->verify( $data['token'], DonationFlow::NOW ) );
		$this->assertSame( 3, $data['min_seconds'] );

		for ( $i = 1; $i < 60; $i++ ) {
			$this->api->session();
		}
		$this->assertSame( 429, $this->api->session()->get_status() );
	}

	public function test_create_donation_happy_path(): void {
		$response = $this->post( $this->f->input() );
		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( self::data( $response )['ok'] );
		$d = $this->f->store->only();
		$this->assertSame( ( new ClientIp( str_repeat( 'i', 64 ) ) )->hash( '203.0.113.9' ), $d->ip_hash, 'Only the IP hash is stored.' );
	}

	public function test_oversized_body_is_refused_before_parsing(): void {
		$body = $this->f->input( array( 'message' => str_repeat( 'a', RestApi::MAX_BODY ) ) );
		$this->assertSame( 413, $this->post( $body )->get_status() );
		$this->assertSame( array(), $this->f->store->donations );
	}

	public function test_wrong_content_type_and_malformed_json_are_refused(): void {
		$this->assertSame( 415, $this->post( $this->f->input(), 'application/x-www-form-urlencoded' )->get_status() );
		$this->assertSame( 415, $this->post( $this->f->input(), 'text/plain' )->get_status() );
		$this->assertSame( 400, $this->post( '{"token":' )->get_status() );
		$this->assertSame( 400, $this->post( '[1,2,3]' )->get_status() );
		$this->assertSame( 400, $this->post( '"string"' )->get_status() );
		$this->assertSame( 400, $this->post( '{"a":{"b":{"c":{"d":{"e":1}}}}}' )->get_status(), 'Nesting is limited.' );
	}

	public function test_error_responses_do_not_echo_input(): void {
		$response = $this->post( $this->f->input( array( 'email' => '<script>alert(1)</script>' ) ) );
		$this->assertSame( 422, $response->get_status() );
		$this->assertStringNotContainsString( 'script', (string) json_encode( $response->get_data() ) );
	}

	public function test_status_endpoint_reveals_no_personal_data(): void {
		$this->post( $this->f->input() );
		$d       = $this->f->store->only();
		$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/donations/' . $d->public_id . '/status' );
		$request->set_param( 'id', $d->public_id );
		$data = self::data( $this->api->donation_status( $request ) );

		$this->assertSame( array( 'status', 'amount', 'message', 'campaign', 'monthly', 'receipt', 'transfer' ), array_keys( $data ) );
		$this->assertNull( $data['transfer'], 'Bank details only while a transfer is awaited.' );
		$this->assertSame( 'pending', $data['status'] );
		$this->assertStringNotContainsString( 'jana', strtolower( (string) json_encode( $data ) ) );

		$request->set_param( 'id', '00000000-0000-4000-8000-000000000000' );
		$this->assertSame( 404, $this->api->donation_status( $request )->get_status() );
	}

	public function test_route_validation_rejects_non_uuid_ids(): void {
		$routes   = $this->api->routes();
		$validate = $routes['/donations/(?P<id>[0-9a-f-]{36})/status']['args']['id']['validate_callback'];
		$this->assertTrue( $validate( '0b6b7f2c-8a5e-4c1e-9b0a-2f3d4e5f6a7b' ) );
		$this->assertFalse( $validate( '------------------------------------' ) );
		$this->assertFalse( $validate( '1' ) );
	}

	public function test_progress_endpoint_is_cacheable_and_hides_unpublished(): void {
		$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/campaigns/7/progress' );
		$request->set_param( 'id', 7 );
		$response = $this->api->campaign_progress( $request );
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'public, max-age=60', $response->get_headers()['Cache-Control'] );

		$this->f->campaigns->add( 30 )->published = false;
		$request->set_param( 'id', 30 );
		$this->assertSame( 404, $this->api->campaign_progress( $request )->get_status() );
	}

	public function test_return_redirects_only_to_allowed_hosts(): void {
		$campaign = $this->f->campaigns->add( 31, array( 'success_redirect_url' => 'https://evil.example/phish' ) );
		$this->post(
			$this->f->input(
				array(
					'campaign' => 31,
					'redirect' => 'https://evil.example/also',
				)
			)
		);
		$d = $this->f->store->only();

		$location = $this->return_location( 'mock', $d->public_id );
		$this->assertStringStartsWith( 'https://example.org/', $location );
		$this->assertStringNotContainsString( 'evil', $location );
		$this->assertStringContainsString( 'dcz_donation=' . $d->public_id, $location );

		$campaign->settings['success_redirect_url'] = 'https://example.org/dekujeme/';
		$this->assertStringStartsWith( 'https://example.org/dekujeme/?dcz_donation=', $this->return_location( 'mock', $d->public_id ) );
	}

	public function test_form_redirect_attribute_on_own_host_is_used(): void {
		$this->post( $this->f->input( array( 'redirect' => 'https://example.org/diky/' ) ) );
		$d = $this->f->store->only();
		$this->assertStringStartsWith( 'https://example.org/diky/?dcz_donation=', $this->return_location( 'mock', $d->public_id ) );
	}

	public function test_return_does_not_change_state_from_url_parameters(): void {
		$this->post( $this->f->input() );
		$d = $this->f->store->only();

		$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/return/mock' );
		$request->set_param( 'gateway', 'mock' );
		$request->set_param( 'donation', $d->public_id );
		$request->set_param( 'status', 'paid' );
		$request->set_param( 'paid', '1' );
		$this->api->payment_return( $request );
		$this->assertSame( 'pending', $this->f->store->only()->status->value );
	}

	public function test_return_with_unknown_gateway_or_foreign_donation_goes_home(): void {
		$this->post( $this->f->input() );
		$d = $this->f->store->only();
		$this->assertSame( 'https://example.org/', $this->return_location( 'stripe', $d->public_id ) );
		$this->assertSame( 'https://example.org/', $this->return_location( 'mock', 'not-a-uuid' ) );
	}

	public function test_headers_on_plugin_routes_only(): void {
		$request  = new \WP_REST_Request( 'GET', '/donate-cz/v1/session' );
		$response = $this->api->add_headers( new \WP_REST_Response( array() ), null, $request );
		$this->assertInstanceOf( \WP_REST_Response::class, $response );
		$headers = $response->get_headers();
		$this->assertSame( 'no-store, max-age=0', $headers['Cache-Control'] );
		$this->assertSame( 'nosniff', $headers['X-Content-Type-Options'] );

		$other = $this->api->add_headers( new \WP_REST_Response( array() ), null, new \WP_REST_Request( 'GET', '/wp/v2/posts' ) );
		$this->assertInstanceOf( \WP_REST_Response::class, $other );
		$this->assertSame( array(), $other->get_headers() );
	}

	private function return_location( string $gateway, string $public_id ): string {
		$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/return/' . $gateway );
		$request->set_param( 'gateway', $gateway );
		$request->set_param( 'donation', $public_id );
		$response = $this->api->payment_return( $request );
		$this->assertSame( 302, $response->get_status() );
		return $response->get_headers()['Location'];
	}
}
