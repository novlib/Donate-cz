<?php
/**
 * ThePay adapter (M5), implemented from the OpenAPI specification.
 *
 * Threat model rows (spec 23.1): forged notification (a notification only
 * names a payment; the detail loaded from ThePay decides), notification for
 * another project, state change from the return URL, open redirect to a
 * foreign payment page, amount mismatch.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Payments;

use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Http\HttpError;
use DonateCZ\Http\HttpResponse;
use DonateCZ\Payments\Gateways\ThePayGateway;
use DonateCZ\Payments\InvalidNotification;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Payments\RenewalScheduler;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryLock;
use DonateCZ\Tests\Support\WpTestCase;

final class ThePayGatewayTest extends WpTestCase {

	private const MERCHANT = '6cdf1b24-0479-4a64-b076-b0ece482453f';
	private const PROJECT  = '1212';
	private const PASSWORD = 'demo password';
	private const API      = 'https://demo.api.thepay.cz';

	private DonationFlow $f;
	private ThePayGateway $thepay;

	protected function setUp(): void {
		parent::setUp();
		$this->f  = new DonationFlow();
		$settings = $this->f->settings;
		$names    = ThePayGateway::secret_names( Mode::Test );
		$settings->set_secret( $names['merchant'], self::MERCHANT );
		$settings->set_secret( $names['project'], self::PROJECT );
		$settings->set_secret( $names['password'], self::PASSWORD );
		$store        = $this->f->store;
		$this->thepay = new ThePayGateway(
			$this->f->http,
			$this->f->logger,
			Mode::Test,
			static fn( string $name ): string => $settings->get_secret( $name ),
			static fn(): int => DonationFlow::NOW,
			'https://example.org/wp-json/donate-cz/v1/webhook/thepay',
			static function ( string $public_id ) use ( $store ): ?string {
				$donation = $store->find_donation( $public_id );
				return null === $donation || null === $donation->subscription_id ? null : $store->find_subscription_by_id( $donation->subscription_id )?->public_id;
			}
		);
		$this->f->gateways->register( $this->thepay );
		$this->f->routing->save(
			array(
				'card'        => array( 'gateway' => ThePayGateway::ID ),
				'bank_button' => array( 'gateway' => ThePayGateway::ID ),
			)
		);
	}

	/**
	 * Queues the project's payment methods.
	 */
	private function queue_methods(): void {
		$this->f->http->queue[] = new HttpResponse(
			200,
			(string) wp_json_encode(
				array(
					array(
						'code'  => 'card',
						'title' => 'Card Payment',
						'tags'  => array( 'online', 'returnable', 'card', 'recurring_payments' ),
					),
					array(
						'code'  => 'apple_pay',
						'title' => 'Apple Pay',
						'tags'  => array( 'online', 'card' ),
					),
					array(
						'code'  => 'csob',
						'title' => 'ČSOB',
						'tags'  => array( 'online', 'bank_transfer', 'returnable' ),
					),
					array(
						'code'  => 'transfer',
						'title' => 'Bank transfer',
						'tags'  => array( 'bank_transfer' ),
					),
					array(
						'code'  => '../bad code',
						'title' => 'Hostile',
						'tags'  => array( 'card' ),
					),
				)
			)
		);
	}

	/**
	 * Queues a created payment.
	 *
	 * @param int    $status  HTTP status.
	 * @param string $pay_url Payment page.
	 */
	private function queue_created( int $status = 201, string $pay_url = 'https://gate.thepay.cz/12345/pay' ): void {
		$this->f->http->reply(
			array(
				'pay_url'    => $pay_url,
				'detail_url' => 'https://gate.thepay.cz/12345/state',
			),
			$status
		);
	}

	/**
	 * Queues a payment detail.
	 *
	 * @param Donation              $donation Donation.
	 * @param string                $state    ThePay state.
	 * @param array<string, mixed>  $extra    More fields.
	 * @param array<string, string> $headers Response headers.
	 */
	private function queue_detail( Donation $donation, string $state, array $extra = array(), array $headers = array() ): void {
		$this->f->http->queue[] = new HttpResponse(
			200,
			(string) wp_json_encode(
				array_merge(
					array(
						'uid'         => $donation->public_id,
						'project_id'  => 1212,
						'state'       => $state,
						'currency'    => 'CZK',
						'amount'      => $donation->charged_amount()->amount,
						'paid_amount' => 'paid' === $state ? $donation->charged_amount()->amount : 0,
					),
					$extra
				)
			),
			$headers
		);
	}

	/**
	 * Creates a donation through ThePay.
	 *
	 * @param array<string, mixed> $overrides Input overrides.
	 */
	private function donate( array $overrides = array() ): Donation {
		$out = $this->f->service->create( $this->f->input( $overrides ), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $out->status, (string) wp_json_encode( $out->body ) );
		$rows = array_values( $this->f->store->donations );
		$last = end( $rows );
		$this->assertIsArray( $last );
		return Donation::from_row( $last );
	}

	private function reload( Donation $donation ): Donation {
		$fresh = $this->f->store->find_donation( $donation->public_id );
		$this->assertNotNull( $fresh );
		return $fresh;
	}

	/**
	 * ThePay notification (GET).
	 *
	 * @param string $uid     payment_uid.
	 * @param string $project project_id.
	 * @param string $type    Notification type.
	 */
	private function notification( string $uid, string $project = self::PROJECT, string $type = 'state_changed' ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/webhook/thepay' );
		$request->set_param( 'project_id', $project );
		$request->set_param( 'payment_uid', $uid );
		$request->set_param( 'type', $type );
		return $request;
	}

	/**
	 * Processes a notification and returns the results.
	 *
	 * @param \WP_REST_Request $request Notification.
	 * @return list<string>
	 */
	private function deliver( \WP_REST_Request $request ): array {
		$results = array();
		foreach ( $this->thepay->handle_webhook( $request ) as $event ) {
			$results[] = $this->f->processor->process( $event );
		}
		return $results;
	}

	public function test_signature_follows_the_specification_example(): void {
		$this->assertSame( 'Mon, 23 Sep 2019 06:07:08 GMT', ThePayGateway::signature_date( 1569218828 ) );
		$this->assertSame( 'e8e3e040f5772cd70111454fde0639c701cf1ce86929b0a5a9f0a15cb5634138', ThePayGateway::signature( '1', 'password', 'Mon, 23 Sep 2019 06:07:08 GMT' ) );
	}

	public function test_every_request_is_signed(): void {
		$this->queue_methods();
		$this->queue_created();
		$this->donate();
		$this->assertCount( 2, $this->f->http->requests );
		foreach ( $this->f->http->requests as $request ) {
			$date = ThePayGateway::signature_date( DonationFlow::NOW );
			$this->assertSame( $date, $request['headers']['SignatureDate'] );
			$this->assertSame( hash( 'sha256', self::MERCHANT . self::PASSWORD . $date ), $request['headers']['Signature'] );
			$this->assertStringContainsString( '?merchant_id=' . self::MERCHANT, $request['url'] );
			$this->assertStringStartsWith( self::API . '/v1/projects/' . self::PROJECT . '/', $request['url'] );
			$this->assertStringNotContainsString( self::PASSWORD, $request['url'] . $request['body'] );
		}
	}

	public function test_payment_uses_the_public_id_and_methods_loaded_from_thepay(): void {
		$this->queue_methods();
		$this->queue_created();
		$out      = $this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$donation = $this->f->store->only();
		$this->assertSame( 'https://gate.thepay.cz/12345/pay', $out->body['redirect'] ?? null );
		$this->assertSame( $donation->public_id, $donation->gateway_payment_id );

		$this->assertSame( self::API . '/v1/projects/1212/methods?merchant_id=' . self::MERCHANT . '&currency_codes%5B%5D=CZK', $this->f->http->requests[0]['url'] );
		$body = json_decode( $this->f->http->requests[1]['body'], true );
		$this->assertIsArray( $body );
		$this->assertSame( $donation->public_id, $body['uid'] );
		$this->assertSame( '50000', $body['amount'] );
		$this->assertSame( 'CZK', $body['currency_code'] );
		$this->assertSame( 'card', $body['payment_method_code'], 'The first method of the group.' );
		$this->assertTrue( $body['can_customer_change_method'] );
		$this->assertStringStartsWith( 'https://example.org/', $body['notif_url'], 'The notification URL of the payment context.' );
		$this->assertSame( 'Jana', $body['customer']['name'] );
		$this->assertSame( 'Nováková', $body['customer']['surname'] );
		$this->assertSame( 'cs', $body['language_code'] );
		$this->assertArrayNotHasKey( 'subscription', $body );

		// The methods are cached: the next donation asks only for the payment.
		$this->queue_created();
		$this->donate( array( 'method' => 'bank_button' ) );
		$this->assertCount( 3, $this->f->http->requests );
		$next = json_decode( $this->f->http->requests[2]['body'], true );
		$this->assertIsArray( $next );
		$this->assertSame( 'csob', $next['payment_method_code'], 'Online bank transfer, not the offline transfer.' );
		$this->assertSame( array( 'card', 'bank_button' ), $this->thepay->methods() );
		$this->assertSame( array( 'card', 'apple_pay', 'csob', 'transfer' ), array_column( (array) $this->thepay->payment_methods(), 'code' ), 'Invalid codes are dropped.' );
	}

	public function test_unavailable_methods_let_the_donor_choose_at_thepay(): void {
		$this->f->http->reply( array( 'message' => 'Not allowed IP detected' ), 403 );
		$this->queue_created( 200 );
		$this->donate();
		$body = json_decode( $this->f->http->requests[1]['body'], true );
		$this->assertIsArray( $body );
		$this->assertArrayNotHasKey( 'payment_method_code', $body );
		$this->assertNull( $this->thepay->payment_methods(), 'The failure is cached briefly, without another request.' );
		$this->assertCount( 2, $this->f->http->requests );
	}

	public function test_foreign_payment_page_and_refused_creation(): void {
		$this->queue_methods();
		$this->queue_created( 201, 'https://thepay.cz.evil.example/pay' );
		$this->assertNotSame( 200, $this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW )->status );
		$this->queue_created( 201, 'http://gate.thepay.cz/12345/pay' );
		$this->assertNotSame( 200, $this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW )->status );
		$this->f->http->reply( array( 'message' => 'Payment with this UID was already created with different request body data.' ), 409 );
		$this->assertNotSame( 200, $this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW )->status );
	}

	public function test_notification_always_loads_the_payment_detail(): void {
		$this->queue_methods();
		$this->queue_created();
		$donation = $this->donate();
		$before   = count( $this->f->http->requests );

		$this->queue_detail( $donation, 'paid' );
		$this->assertSame( array( PaymentProcessor::PROCESSED ), $this->deliver( $this->notification( $donation->public_id ) ) );
		$this->assertSame( self::API . '/v1/projects/1212/payments/' . $donation->public_id . '?merchant_id=' . self::MERCHANT, $this->f->http->requests[ $before ]['url'] );
		$this->assertSame( 'GET', $this->f->http->requests[ $before ]['method'] );
		$this->assertSame( DonationStatus::Paid, $this->reload( $donation )->status );

		// ThePay repeats notifications.
		$this->queue_detail( $donation, 'paid' );
		$this->assertSame( array( PaymentProcessor::DUPLICATE ), $this->deliver( $this->notification( $donation->public_id ) ) );

		// Bank account details change no state and need no request.
		$count = count( $this->f->http->requests );
		$this->assertSame( array(), $this->deliver( $this->notification( $donation->public_id, self::PROJECT, 'offset_account_obtained' ) ) );
		$this->assertCount( $count, $this->f->http->requests );
	}

	public function test_forged_notifications_change_nothing(): void {
		$this->queue_methods();
		$this->queue_created();
		$donation = $this->donate();
		$count    = count( $this->f->http->requests );

		foreach ( array( $this->notification( $donation->public_id, '9999' ), $this->notification( 'not-a-uid' ) ) as $request ) {
			try {
				$this->thepay->handle_webhook( $request );
				$this->fail( 'Refused before any request.' );
			} catch ( InvalidNotification $e ) {
				$this->assertCount( $count, $this->f->http->requests );
			}
		}

		// The detail says the payment is waiting, whatever the notification claims.
		$this->queue_detail( $donation, 'waiting_for_payment' );
		$this->deliver( $this->notification( $donation->public_id ) );
		$this->assertSame( DonationStatus::Pending, $this->reload( $donation )->status );

		// Unknown payment, another payment, another project, a lower amount.
		$this->f->http->reply( array( 'message' => 'Not found' ), 404 );
		try {
			$this->thepay->handle_webhook( $this->notification( $donation->public_id ) );
			$this->fail( 'Unknown payment.' );
		} catch ( InvalidNotification $e ) {
			$this->assertNotSame( '', $e->getMessage() );
		}
		$this->queue_detail( $donation, 'paid', array( 'uid' => '00000000-0000-4000-8000-000000000000' ) );
		$this->expectExceptionOnce( fn() => $this->thepay->fetch_status( $donation ) );
		$this->queue_detail( $donation, 'paid', array( 'project_id' => 77 ) );
		$this->expectExceptionOnce( fn() => $this->thepay->fetch_status( $donation ) );
		$this->queue_detail( $donation, 'paid', array( 'amount' => 100 ) );
		$this->assertSame( array( PaymentProcessor::ERROR ), $this->deliver( $this->notification( $donation->public_id ) ) );
		$this->assertSame( DonationStatus::Pending, $this->reload( $donation )->status );
	}

	/**
	 * Asserts that a call throws HttpError.
	 *
	 * @param \Closure $call Call.
	 */
	private function expectExceptionOnce( \Closure $call ): void {
		try {
			$call();
			$this->fail( 'HttpError expected.' );
		} catch ( HttpError $e ) {
			$this->assertNotSame( '', $e->getMessage() );
		}
	}

	public function test_return_identifies_the_donation_without_changing_it(): void {
		$this->queue_methods();
		$this->queue_created();
		$donation = $this->donate();
		$request  = new \WP_REST_Request( 'GET', '/donate-cz/v1/return/thepay' );
		$request->set_param( 'payment_uid', $donation->public_id );
		$request->set_param( 'project_id', self::PROJECT );
		$this->assertSame( $donation->public_id, $this->thepay->handle_return( $request )->donation_public_id );
		$request->set_param( 'payment_uid', '<script>' );
		$this->assertSame( '', $this->thepay->handle_return( $request )->donation_public_id );
		$this->assertSame( DonationStatus::Pending, $this->reload( $donation )->status );
	}

	/**
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function states(): array {
		return array(
			'expired'                  => array( 'expired', NormalizedEvent::PAYMENT_EXPIRED ),
			'paid'                     => array( 'paid', NormalizedEvent::PAYMENT_PAID ),
			'partially_refunded'       => array( 'partially_refunded', NormalizedEvent::PAYMENT_PAID ),
			'refunded'                 => array( 'refunded', NormalizedEvent::PAYMENT_REFUNDED ),
			'preauthorized'            => array( 'preauthorized', NormalizedEvent::PAYMENT_PENDING ),
			'preauth_cancelled'        => array( 'preauth_cancelled', NormalizedEvent::PAYMENT_CANCELLED ),
			'preauth_expired'          => array( 'preauth_expired', NormalizedEvent::PAYMENT_CANCELLED ),
			'waiting_for_payment'      => array( 'waiting_for_payment', NormalizedEvent::PAYMENT_PENDING ),
			'waiting_for_confirmation' => array( 'waiting_for_confirmation', NormalizedEvent::PAYMENT_PENDING ),
			'error'                    => array( 'error', NormalizedEvent::PAYMENT_FAILED ),
			'unknown'                  => array( 'something_new', NormalizedEvent::UNKNOWN ),
		);
	}

	/**
	 * @dataProvider states
	 */
	public function test_every_thepay_state_maps_to_an_event( string $state, string $type ): void {
		$this->assertSame( $type, ThePayGateway::event_type( $state ) );
	}

	public function test_state_machine_of_a_donation(): void {
		$expected = array(
			'waiting_for_payment'      => DonationStatus::Pending,
			'waiting_for_confirmation' => DonationStatus::Pending,
			'paid'                     => DonationStatus::Paid,
			'expired'                  => DonationStatus::Abandoned,
			'error'                    => DonationStatus::Failed,
			'preauth_cancelled'        => DonationStatus::Cancelled,
		);
		$this->queue_methods();
		foreach ( $expected as $state => $status ) {
			$this->queue_created();
			$donation = $this->donate( array( 'email' => $state . '@example.org' ) );
			$this->queue_detail( $donation, $state );
			$this->f->processor->process( $this->thepay->fetch_status( $donation ) );
			$this->assertSame( $status, $this->reload( $donation )->status, $state );
		}

		// A paid donation does not fall back to pending or expired.
		$this->queue_created();
		$donation = $this->donate();
		foreach ( array( 'paid', 'waiting_for_payment', 'expired' ) as $state ) {
			$this->queue_detail( $donation, $state );
			$this->f->processor->process( $this->thepay->fetch_status( $donation ) );
		}
		$this->assertSame( DonationStatus::Paid, $this->reload( $donation )->status );
	}

	public function test_refund_checks_the_available_amount(): void {
		$this->queue_methods();
		$this->queue_created();
		$donation = $this->donate();
		$this->queue_detail( $donation, 'paid' );
		$this->f->processor->process( $this->thepay->fetch_status( $donation ) );
		$paid = $this->reload( $donation );
		$path = self::API . '/v1/projects/1212/payments/' . $paid->public_id . '/refund?merchant_id=' . self::MERCHANT;

		$this->f->http->reply(
			array(
				'available_amount' => 50000,
				'currency'         => 'CZK',
				'partial_refunds'  => array(),
			)
		);
		$this->f->http->queue[] = new HttpResponse( 201, '' );
		$result                 = $this->thepay->refund( $paid, 1000 );
		$this->assertTrue( $result->success, $result->error_message );
		$post = end( $this->f->http->requests );
		$this->assertIsArray( $post );
		$this->assertSame( 'POST', $post['method'] );
		$this->assertSame( $path, $post['url'] );
		$body = json_decode( $post['body'], true );
		$this->assertIsArray( $body );
		$this->assertSame( 1000, $body['amount'] );
		$this->assertNotSame( '', $body['reason'] );

		// The method cannot refund automatically.
		$this->f->http->reply(
			array(
				'available_amount' => 0,
				'currency'         => 'CZK',
				'partial_refunds'  => array(),
			)
		);
		$count  = count( $this->f->http->requests );
		$result = $this->thepay->refund( $paid, 1000 );
		$this->assertFalse( $result->success );
		$this->assertStringContainsString( 'ThePay administration', $result->error_message );
		$this->assertCount( $count + 1, $this->f->http->requests, 'No refund request.' );

		$this->assertFalse( $this->thepay->refund( $paid, 999999 )->success );
	}

	public function test_monthly_donation_is_a_regular_subscription_charged_by_the_plugin(): void {
		$this->queue_methods();
		$this->queue_created();
		$initial = $this->donate( array( 'frequency' => 'monthly' ) );
		$body    = json_decode( $this->f->http->requests[1]['body'], true );
		$this->assertIsArray( $body );
		$this->assertSame(
			array(
				'type'   => 'regular',
				'period' => ThePayGateway::PERIOD_DAYS,
			),
			$body['subscription']
		);
		$this->assertSame( 'card', $body['payment_method_code'], 'Only a method tagged recurring_payments.' );
		$this->assertFalse( $body['can_customer_change_method'] );
		$sub = $this->f->store->only_subscription();
		$this->assertSame( RenewalMode::GatewayMerchantInitiated, $sub->mode_of_renewal );
		$this->assertSame( $initial->public_id, $sub->gateway_subscription_id );

		$this->queue_detail( $initial, 'paid' );
		$this->f->processor->process( $this->thepay->fetch_status( $initial ) );
		$sub = $this->f->store->only_subscription();
		$this->assertSame( SubscriptionStatus::Active, $sub->status );

		// The month is due: the v2 endpoint accepts the charge (202).
		$due       = (int) strtotime( (string) $sub->next_payment_at . ' UTC' );
		$scheduler = new RenewalScheduler( $this->f->store, $this->f->gateways, $this->f->processor, $this->f->logger, static fn( string $name ): MemoryLock => new MemoryLock( $name ), static fn(): int => $due + 60 );
		$this->f->http->reply(
			array(
				'state'   => 'waiting_for_confirmation',
				'message' => 'Waiting for confirmation from external system',
				'parent'  => array( 'recurring_payments_available' => true ),
			),
			202
		);
		$this->assertSame( 1, $scheduler->run() );
		$charge = end( $this->f->http->requests );
		$this->assertIsArray( $charge );
		$this->assertSame( self::API . '/v2/projects/1212/payments/' . $initial->public_id . '/subscription/regular?merchant_id=' . self::MERCHANT, $charge['url'] );
		$renewal     = $this->renewal( $sub->id );
		$charge_body = json_decode( $charge['body'], true );
		$this->assertIsArray( $charge_body );
		$this->assertSame( $renewal->public_id, $charge_body['uid'] );
		$this->assertSame( $renewal->public_id, $renewal->gateway_payment_id );
		$this->assertSame( DonationStatus::Pending, $renewal->status, 'Recorded only after the detail.' );

		$this->queue_detail( $renewal, 'paid', array( 'parent' => array( 'recurring_payments_available' => true ) ) );
		$this->assertSame( array( PaymentProcessor::PROCESSED ), $this->deliver( $this->notification( $renewal->public_id ) ) );
		$this->assertSame( DonationStatus::Paid, $this->reload( $renewal )->status );
		$this->assertSame( SubscriptionStatus::Active, $this->f->store->only_subscription()->status );
	}

	public function test_unavailable_parent_ends_the_subscription(): void {
		$this->queue_methods();
		$this->queue_created();
		$initial = $this->donate( array( 'frequency' => 'monthly' ) );
		$this->queue_detail( $initial, 'paid' );
		$this->f->processor->process( $this->thepay->fetch_status( $initial ) );
		$sub = $this->f->store->only_subscription();

		$due       = (int) strtotime( (string) $sub->next_payment_at . ' UTC' );
		$scheduler = new RenewalScheduler( $this->f->store, $this->f->gateways, $this->f->processor, $this->f->logger, static fn( string $name ): MemoryLock => new MemoryLock( $name ), static fn(): int => $due + 60 );
		$this->f->http->reply(
			array(
				'state'   => 'error',
				'message' => 'Card expired',
				'parent'  => array( 'recurring_payments_available' => false ),
			)
		);
		$this->assertSame( 1, $scheduler->run() );
		$renewal = $this->renewal( $sub->id );

		$this->queue_detail( $renewal, 'error', array( 'parent' => array( 'recurring_payments_available' => false ) ) );
		$results = $this->deliver( $this->notification( $renewal->public_id ) );
		$this->assertSame( array( PaymentProcessor::PROCESSED, PaymentProcessor::PROCESSED ), $results );
		$this->assertSame( DonationStatus::Failed, $this->reload( $renewal )->status );
		$this->assertSame( SubscriptionStatus::Cancelled, $this->f->store->only_subscription()->status );
	}

	public function test_charge_refused_by_thepay_fails_the_renewal(): void {
		$this->queue_methods();
		$this->queue_created();
		$initial = $this->donate( array( 'frequency' => 'monthly' ) );
		$this->queue_detail( $initial, 'paid' );
		$this->f->processor->process( $this->thepay->fetch_status( $initial ) );
		$sub = $this->f->store->only_subscription();
		$this->f->http->reply( array( 'message' => 'Not found' ), 404 );
		$this->assertTrue( $this->thepay->charge_renewal( $sub, $this->f->processor->subscriptions()->new_renewal( $sub, '2027-02-01 00:00:00' ) )->is_error() );
		$this->assertNull( $this->thepay->change_subscription_amount( $sub, Money::of( 70000 ) ), 'A new subscription replaces it.' );
	}

	public function test_subscription_needs_a_recurring_method(): void {
		$this->queue_methods();
		$out = $this->f->service->create(
			$this->f->input(
				array(
					'frequency' => 'monthly',
					'method'    => 'bank_button',
				)
			),
			str_repeat( 'a', 64 ),
			'cs_CZ',
			DonationFlow::NOW
		);
		$this->assertNotSame( 200, $out->status, 'No online bank transfer method is tagged recurring_payments.' );
		$this->assertCount( 1, $this->f->http->requests, 'No payment was created.' );
	}

	public function test_deprecated_header_is_logged(): void {
		$this->queue_methods();
		$this->queue_created();
		$donation = $this->donate();
		$this->queue_detail( $donation, 'paid', array(), array( 'deprecated' => 'Use new endpoint version specify in API doc: https://docs.thepay.eu/#tag/Payments' ) );
		$this->thepay->fetch_status( $donation );
		$found = array();
		foreach ( $this->f->log->rows as $rows ) {
			foreach ( $rows as $row ) {
				if ( str_contains( (string) wp_json_encode( $row ), 'deprecated' ) ) {
					$found[] = (string) wp_json_encode( $row );
				}
			}
		}
		$this->assertCount( 1, $found );
		$this->assertStringContainsString( 'docs.thepay.eu', $found[0] );
		$this->assertStringContainsString( '{uid}', $found[0], 'The payment uid is not logged.' );
		$this->assertStringNotContainsString( $donation->public_id, $found[0] );
	}

	/**
	 * The renewal of a subscription.
	 *
	 * @param int $subscription_id Subscription ID.
	 */
	private function renewal( int $subscription_id ): Donation {
		foreach ( $this->f->store->subscription_donations( $subscription_id ) as $donation ) {
			if ( DonationType::RecurringRenewal === $donation->type ) {
				return $donation;
			}
		}
		$this->fail( 'No renewal.' );
	}
}
