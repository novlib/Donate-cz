<?php
/**
 * Pays and Comgate adapters (M5).
 *
 * Threat model rows (spec 23.1): forged or replayed notification (Pays
 * HMAC-MD5, Comgate shop secret plus status query), amount manipulation,
 * notification for the other mode, open redirect from the API response,
 * state change from the return URL, duplicated monthly charges.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Payments;

use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Payments\Gateways\ComgateGateway;
use DonateCZ\Payments\Gateways\PaysGateway;
use DonateCZ\Payments\InvalidNotification;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Payments\PendingPayments;
use DonateCZ\Payments\RenewalScheduler;
use DonateCZ\Payments\StatusUnavailable;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryLock;
use DonateCZ\Tests\Support\WpTestCase;

final class CzechGatewaysTest extends WpTestCase {

	private const TRANS_ID = 'AB12-CD34-EF56';

	private DonationFlow $f;

	protected function setUp(): void {
		parent::setUp();
		$this->f = new DonationFlow();
	}

	/**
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

	/* ---------------------------------------------------------------- Pays */

	/**
	 * Signed confirmation query.
	 *
	 * @param Donation              $donation  Donation.
	 * @param array<string, string> $overrides Field overrides (applied before signing).
	 * @param string                $password  API password.
	 * @return array<string, string>
	 */
	private function pays_fields( Donation $donation, array $overrides = array(), string $password = DonationFlow::PAYS_PASSWORD ): array {
		$fields         = array_merge(
			array(
				'PaymentOrderID'                => '39278646',
				'MerchantOrderNumber'           => $donation->public_id,
				'PaymentOrderStatusID'          => '3',
				'CurrencyID'                    => 'CZK',
				'Amount'                        => (string) $donation->charged_amount()->amount,
				'CurrencyBaseUnits'             => '100',
				'PaymentOrderStatusDescription' => 'Platba kartou byla uspesna',
			),
			$overrides
		);
		$fields['hash'] = PaysGateway::hash( $fields, $password );
		return $fields;
	}

	/**
	 * @param array<string, string> $fields Query fields.
	 */
	private function pays_request( array $fields ): \WP_REST_Request {
		$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/webhook/pays' );
		foreach ( $fields as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return $request;
	}

	/**
	 * @param PaysGateway           $pays   Gateway.
	 * @param array<string, string> $fields Query fields.
	 */
	private function pays_deliver( PaysGateway $pays, array $fields ): string {
		$result = '';
		foreach ( $pays->handle_webhook( $this->pays_request( $fields ) ) as $event ) {
			$result = $this->f->processor->process( $event );
		}
		return $result;
	}

	public function test_pays_hash_follows_the_manual(): void {
		$fields = array(
			'PaymentOrderID'       => '39278646',
			'MerchantOrderNumber'  => 'OBJ20160001',
			'PaymentOrderStatusID' => '3',
			'CurrencyID'           => 'CZK',
			'Amount'               => '34100',
			'CurrencyBaseUnits'    => '100',
		);
		// Data2Hash from the example in the Pays manual; the manual does not give the password (OPEN-QUESTIONS).
		$this->assertSame( hash_hmac( 'md5', '39278646OBJ201600013CZK34100100', 'password' ), PaysGateway::hash( $fields, 'password' ) );
	}

	public function test_pays_payment_url(): void {
		$this->f->with_pays();
		$donation = $this->donate();
		$this->assertNull( $donation->gateway_payment_id );
		$out = $this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$url = (string) ( $out->body['redirect'] ?? '' );
		$this->assertStringStartsWith( PaysGateway::PAYMENT_URL . '?', $url );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
		$this->assertSame( '111111', $query['Merchant'] );
		$this->assertSame( '222222', $query['Shop'] );
		$this->assertSame( 'CZK', $query['Currency'] );
		$this->assertSame( '50000', $query['Amount'] );
		$this->assertSame( 'CS-CZ', $query['Lang'] );
		$this->assertSame( 'jana@example.org', $query['Email'] );
		$this->assertTrue( \DonateCZ\Core\Uuid::is_valid( (string) $query['MerchantOrderNumber'] ) );
		$this->assertStringStartsWith( 'https://example.org/', (string) $query['ReturnURL'] );
		$this->assertArrayNotHasKey( 'hash', $query );
		$this->assertStringNotContainsString( DonationFlow::PAYS_PASSWORD, $url );
	}

	public function test_pays_confirmation_records_the_payment_once(): void {
		$pays     = $this->f->with_pays();
		$donation = $this->donate();
		$fields   = $this->pays_fields( $donation );
		$this->assertSame( PaymentProcessor::PROCESSED, $this->pays_deliver( $pays, $fields ) );
		$paid = $this->reload( $donation );
		$this->assertSame( DonationStatus::Paid, $paid->status );
		$this->assertSame( '39278646', $paid->gateway_payment_id );
		$this->assertSame( PaymentProcessor::DUPLICATE, $this->pays_deliver( $pays, $fields ), 'Pays retries the same confirmation.' );

		$fields['hash'] = strtoupper( $fields['hash'] );
		$this->assertSame( PaymentProcessor::DUPLICATE, $this->pays_deliver( $pays, $fields ), 'The hash is compared case-insensitively.' );
	}

	public function test_pays_forged_confirmations_are_refused(): void {
		$pays     = $this->f->with_pays();
		$donation = $this->donate();

		$tampered           = $this->pays_fields( $donation );
		$tampered['Amount'] = '100';
		$bad_password       = $this->pays_fields( $donation, array(), 'guess' );
		$missing            = $this->pays_fields( $donation );
		unset( $missing['CurrencyBaseUnits'] );
		foreach ( array( $tampered, $bad_password, $missing ) as $fields ) {
			try {
				$pays->handle_webhook( $this->pays_request( $fields ) );
				$this->fail( 'A forged confirmation must be refused.' );
			} catch ( InvalidNotification $e ) {
				$this->assertNotSame( '', $e->getMessage() );
			}
		}
		$this->assertSame( DonationStatus::Pending, $this->reload( $donation )->status );

		// Correctly signed, but not the amount of the donation.
		$this->assertSame( PaymentProcessor::ERROR, $this->pays_deliver( $pays, $this->pays_fields( $donation, array( 'Amount' => '100' ) ) ) );
		$this->assertSame( DonationStatus::Pending, $this->reload( $donation )->status );
	}

	public function test_pays_unrealized_payment_and_return(): void {
		$pays     = $this->f->with_pays();
		$donation = $this->donate();
		$return   = $this->pays_request( $this->pays_fields( $donation ) );
		$result   = $pays->handle_return( $return );
		$this->assertSame( $donation->public_id, $result->donation_public_id );
		$this->assertSame( DonationStatus::Pending, $this->reload( $donation )->status, 'The return never changes the state.' );

		$this->assertSame( PaymentProcessor::PROCESSED, $this->pays_deliver( $pays, $this->pays_fields( $donation, array( 'PaymentOrderStatusID' => '2' ) ) ) );
		$this->assertSame( DonationStatus::Failed, $this->reload( $donation )->status );
		$this->assertTrue(
			$pays->handle_return(
				$this->pays_request(
					array(
						'PaymentOrderStatusID' => '2',
						'MerchantOrderNumber'  => $donation->public_id,
					)
				)
			)->cancelled_by_donor
		);
	}

	public function test_pays_has_no_status_query_refund_or_recurring_api(): void {
		$pays     = $this->f->with_pays();
		$donation = $this->donate();
		$this->assertSame( RenewalMode::Reminder, $pays->renewal_mode() );
		$this->assertFalse( $pays->refund( $donation, null )->success );

		$this->f->store->donations[ $donation->id ]['gateway_payment_id'] = '39278646';
		$this->f->store->donations[ $donation->id ]['created_at']         = gmdate( 'Y-m-d H:i:s', DonationFlow::NOW - 600 );
		try {
			$pays->fetch_status( $donation );
			$this->fail( 'Pays has no status query.' );
		} catch ( StatusUnavailable $e ) {
			$this->assertNotSame( '', $e->getMessage() );
		}
		$before = count( $this->f->log->rows );
		$result = ( new PendingPayments( $this->f->store, $this->f->gateways, $this->f->processor, $this->f->logger, static fn(): int => 24, static fn(): int => DonationFlow::NOW ) )->run();
		$this->assertSame( 0, $result['checked'] );
		$this->assertCount( $before, $this->f->log->rows, 'No warning every few minutes.' );

		$fields = array_column( $pays->settings_fields(), 'description', 'key' );
		$this->assertSame( 'https://example.org/wp-json/donate-cz/v1/webhook/pays', $fields['pays_url_confirm'] );
	}

	/* ------------------------------------------------------------- Comgate */

	/**
	 * Comgate status response.
	 *
	 * @param Donation             $donation  Donation.
	 * @param string               $status    Comgate status.
	 * @param array<string, mixed> $overrides Field overrides.
	 * @return array<string, mixed>
	 */
	private function comgate_status( Donation $donation, string $status = 'PAID', array $overrides = array() ): array {
		return array_merge(
			array(
				'code'    => 0,
				'message' => 'OK',
				'test'    => 'true',
				'price'   => (string) $donation->charged_amount()->amount,
				'curr'    => 'CZK',
				'label'   => 'Donation',
				'refId'   => (string) array_key_last( $this->f->order_numbers->numbers ),
				'method'  => 'CARD_CZ_CSOB_2',
				'email'   => 'jana@example.org',
				'transId' => $donation->gateway_payment_id,
				'status'  => $status,
			),
			$overrides
		);
	}

	/**
	 * @param array<string, mixed> $overrides Input overrides.
	 * @param string               $trans_id  transId Comgate returns.
	 */
	private function comgate_donate( array $overrides = array(), string $trans_id = self::TRANS_ID ): Donation {
		$this->f->http->reply(
			array(
				'code'     => 0,
				'message'  => 'OK',
				'transId'  => $trans_id,
				'redirect' => 'https://payments.comgate.cz/client/instructions/index?id=' . $trans_id,
			),
			201
		);
		return $this->donate( $overrides );
	}

	/**
	 * @param ComgateGateway       $comgate Gateway.
	 * @param array<string, mixed> $data    Push fields.
	 */
	private function comgate_push( ComgateGateway $comgate, array $data ): string {
		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/webhook/comgate' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( (string) wp_json_encode( $data ) );
		$result = '';
		foreach ( $comgate->handle_webhook( $request ) as $event ) {
			$result = $this->f->processor->process( $event );
		}
		return $result;
	}

	public function test_comgate_creates_the_payment(): void {
		$this->f->with_comgate();
		$donation = $this->comgate_donate();
		$this->assertSame( self::TRANS_ID, $donation->gateway_payment_id );

		$request = $this->f->http->requests[0];
		$this->assertSame( 'POST', $request['method'] );
		$this->assertSame( 'https://payments.comgate.cz/v2.0/payment.json', $request['url'] );
		$this->assertSame( 'Basic ' . base64_encode( '123456:' . DonationFlow::COMGATE_SECRET ), $request['headers']['Authorization'] );
		$body = json_decode( $request['body'], true );
		$this->assertIsArray( $body );
		$this->assertTrue( $body['test'] );
		$this->assertSame( 50000, $body['price'] );
		$this->assertSame( 'CZK', $body['curr'] );
		$this->assertSame( 'ALL', $body['method'] );
		$this->assertMatchesRegularExpression( '/^\d{1,10}$/D', $body['refId'] );
		$this->assertSame( $donation->id, $this->f->order_numbers->donation_id( (int) $body['refId'], ComgateGateway::ID ) );
		$this->assertLessThanOrEqual( 16, mb_strlen( $body['label'] ) );
		$this->assertSame( 'Jana Nováková', $body['fullName'] );
		$this->assertSame( 'cs', $body['lang'] );
		$this->assertArrayNotHasKey( 'initRecurring', $body );
		$this->assertStringContainsString( 'donation=' . $donation->public_id, $body['url_paid'] );
		$this->assertStringNotContainsString( DonationFlow::COMGATE_SECRET, $request['body'] );
	}

	public function test_comgate_foreign_redirect_or_error_code_is_refused(): void {
		$this->f->with_comgate();
		$this->f->http->reply(
			array(
				'code'     => 0,
				'transId'  => self::TRANS_ID,
				'redirect' => 'https://evil.example/pay',
			),
			201
		);
		$out = $this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertNotSame( 200, $out->status );

		$this->f->http->reply(
			array(
				'code'    => 1309,
				'message' => 'Nesprávná výše platby',
			),
			400
		);
		$out = $this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertNotSame( 200, $out->status );
	}

	public function test_comgate_push_is_confirmed_by_a_status_query(): void {
		$comgate  = $this->f->with_comgate();
		$donation = $this->comgate_donate();
		$this->f->http->reply( $this->comgate_status( $donation ) );
		$push = array(
			'transId'  => self::TRANS_ID,
			'merchant' => '123456',
			'test'     => 'true',
			'price'    => '50000',
			'curr'     => 'CZK',
			'status'   => 'PAID',
			'secret'   => DonationFlow::COMGATE_SECRET,
		);
		$this->assertSame( PaymentProcessor::PROCESSED, $this->comgate_push( $comgate, $push ) );
		$this->assertSame( DonationStatus::Paid, $this->reload( $donation )->status );
		$status_call = end( $this->f->http->requests );
		$this->assertSame( 'GET', $status_call['method'] );
		$this->assertSame( 'https://payments.comgate.cz/v2.0/payment/transId/AB12-CD34-EF56.json', $status_call['url'] );

		$this->f->http->reply( $this->comgate_status( $donation ) );
		$this->assertSame( PaymentProcessor::DUPLICATE, $this->comgate_push( $comgate, $push ), 'Comgate repeats pushes.' );
	}

	public function test_comgate_forged_pushes_are_refused_without_a_request(): void {
		$comgate  = $this->f->with_comgate();
		$donation = $this->comgate_donate();
		$calls    = count( $this->f->http->requests );
		$base     = array(
			'transId'  => self::TRANS_ID,
			'merchant' => '123456',
			'status'   => 'PAID',
			'secret'   => DonationFlow::COMGATE_SECRET,
		);
		foreach ( array( array( 'secret' => 'guess' ), array( 'merchant' => '999' ), array( 'transId' => '../../refund' ), array( 'secret' => '' ) ) as $change ) {
			try {
				$this->comgate_push( $comgate, array_merge( $base, $change ) );
				$this->fail( 'A forged push must be refused.' );
			} catch ( InvalidNotification $e ) {
				$this->assertNotSame( '', $e->getMessage() );
			}
		}
		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/webhook/comgate' );
		$request->set_body( 'transId=' . self::TRANS_ID );
		try {
			$comgate->handle_webhook( $request );
			$this->fail( 'Non-JSON pushes are refused.' );
		} catch ( InvalidNotification $e ) {
			$this->assertNotSame( '', $e->getMessage() );
		}
		$this->assertCount( $calls, $this->f->http->requests );
		$this->assertSame( DonationStatus::Pending, $this->reload( $donation )->status );
	}

	public function test_comgate_status_of_the_other_mode_or_amount_is_refused(): void {
		$comgate  = $this->f->with_comgate();
		$donation = $this->comgate_donate();

		$this->f->http->reply( $this->comgate_status( $donation, 'PAID', array( 'test' => 'false' ) ) );
		try {
			$comgate->fetch_status( $donation );
			$this->fail( 'A production payment must not pay a test donation.' );
		} catch ( \DonateCZ\Http\HttpError $e ) {
			$this->assertStringContainsString( 'mode', $e->getMessage() );
		}

		$this->f->http->reply( $this->comgate_status( $donation, 'PAID', array( 'price' => '100' ) ) );
		$this->assertSame( PaymentProcessor::ERROR, $this->f->processor->process( $comgate->fetch_status( $donation ) ) );
		$this->assertSame( DonationStatus::Pending, $this->reload( $donation )->status );

		$this->f->http->reply( $this->comgate_status( $donation, 'CANCELLED' ) );
		$this->assertSame( PaymentProcessor::PROCESSED, $this->f->processor->process( $comgate->fetch_status( $donation ) ) );
		$this->assertSame( DonationStatus::Cancelled, $this->reload( $donation )->status );
	}

	public function test_comgate_refund(): void {
		$comgate  = $this->f->with_comgate();
		$donation = $this->comgate_donate();
		$this->f->http->reply( $this->comgate_status( $donation ) );
		$this->f->processor->process( $comgate->fetch_status( $donation ) );
		$paid = $this->reload( $donation );

		$this->f->http->reply(
			array(
				'code'    => 1402,
				'message' => 'částka převyšuje povolenou výšku',
			)
		);
		$this->assertFalse( $comgate->refund( $paid, 1000 )->success );

		$this->f->http->reply(
			array(
				'code'    => 0,
				'message' => 'OK',
			)
		);
		$result = $comgate->refund( $paid, 1000 );
		$this->assertTrue( $result->success );
		$this->assertSame( 1000, $result->refunded_amount );
		$request = end( $this->f->http->requests );
		$this->assertSame( 'https://payments.comgate.cz/v2.0/refund.json', $request['url'] );
		$this->assertSame(
			array(
				'transId' => self::TRANS_ID,
				'amount'  => 1000,
				'test'    => true,
			),
			json_decode( $request['body'], true )
		);
		$this->assertFalse( $comgate->refund( $paid, 999999 )->success, 'More than was paid.' );
	}

	public function test_comgate_monthly_donation_is_charged_by_the_plugin(): void {
		$comgate = $this->f->with_comgate();
		$initial = $this->comgate_donate( array( 'frequency' => 'monthly' ) );
		$body    = json_decode( $this->f->http->requests[0]['body'], true );
		$this->assertIsArray( $body );
		$this->assertTrue( $body['initRecurring'] );
		$sub = $this->f->store->only_subscription();
		$this->assertSame( RenewalMode::GatewayMerchantInitiated, $sub->mode_of_renewal );
		$this->assertSame( self::TRANS_ID, $sub->gateway_subscription_id );

		$this->f->http->reply( $this->comgate_status( $initial ) );
		$this->f->processor->process( $comgate->fetch_status( $initial ) );
		$sub = $this->f->store->only_subscription();
		$this->assertSame( SubscriptionStatus::Active, $sub->status );

		// The month is due: the plugin charges recurring.json.
		$due       = (int) strtotime( (string) $sub->next_payment_at . ' UTC' );
		$scheduler = new RenewalScheduler( $this->f->store, $this->f->gateways, $this->f->processor, $this->f->logger, static fn( string $name ): MemoryLock => new MemoryLock( $name ), static fn(): int => $due + 60 );
		$this->f->http->reply(
			array(
				'code'    => 0,
				'message' => 'OK',
				'transId' => 'ZZ99-YY88-XX77',
			)
		);
		$this->assertSame( 1, $scheduler->run() );
		$charge = end( $this->f->http->requests );
		$this->assertSame( 'https://payments.comgate.cz/v2.0/recurring.json', $charge['url'] );
		$charge_body = json_decode( $charge['body'], true );
		$this->assertIsArray( $charge_body );
		$this->assertSame( self::TRANS_ID, $charge_body['initRecurringId'] );
		$this->assertSame( $sub->amount->amount, $charge_body['price'] );

		$renewal = null;
		foreach ( $this->f->store->subscription_donations( $sub->id ) as $donation ) {
			if ( DonationType::RecurringRenewal === $donation->type ) {
				$renewal = $donation;
			}
		}
		$this->assertNotNull( $renewal );
		$this->assertSame( 'ZZ99-YY88-XX77', $renewal->gateway_payment_id );
		$this->assertSame( DonationStatus::Pending, $renewal->status, 'Recorded only after the status query.' );

		$this->f->http->reply( $this->comgate_status( $renewal ) );
		$this->assertSame( PaymentProcessor::PROCESSED, $this->f->processor->process( $comgate->fetch_status( $renewal ) ) );
		$this->assertSame( DonationStatus::Paid, $this->reload( $renewal )->status );
		$this->assertGreaterThan( $sub->next_payment_at, $this->f->store->only_subscription()->next_payment_at );
	}

	public function test_comgate_live_mode_sends_no_test_flag(): void {
		$this->f = new DonationFlow( Mode::Live );
		$this->f->with_comgate( Mode::Live );
		$this->comgate_donate();
		$body = json_decode( $this->f->http->requests[0]['body'], true );
		$this->assertIsArray( $body );
		$this->assertFalse( $body['test'] );
	}
}
