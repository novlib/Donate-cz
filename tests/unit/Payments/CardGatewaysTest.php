<?php
/**
 * GP webpay (and Fio) and ČSOB adapters (M5).
 *
 * Threat model rows (spec 23.1): forged gateway response (RSA signatures
 * checked with the bank key), state change from the return URL (only a
 * status query changes it), XXE in SOAP responses, private key disclosure.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Payments;

use DonateCZ\Admin\GatewaysPage;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\KeyStore;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Http\HttpError;
use DonateCZ\Http\HttpResponse;
use DonateCZ\Http\SoapXml;
use DonateCZ\Payments\GatewayInterface;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\Gateways\CsobGateway;
use DonateCZ\Payments\Gateways\GpWebpayGateway;
use DonateCZ\Payments\PaymentContext;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Security\RsaKey;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryOrderNumbers;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\TestKeys;
use DonateCZ\Tests\Support\WpTestCase;

final class CardGatewaysTest extends WpTestCase {

	private const PAY_ID = '7624c5e60252@HA';

	private DonationFlow $f;
	private string $keys_dir = '';

	protected function setUp(): void {
		parent::setUp();
		$this->f = new DonationFlow();
	}

	protected function tearDown(): void {
		if ( '' !== $this->keys_dir && is_dir( $this->keys_dir ) ) {
			foreach ( (array) glob( $this->keys_dir . '/*' ) as $file ) {
				unlink( (string) $file );
			}
			rmdir( $this->keys_dir );
		}
		parent::tearDown();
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

	private static function merchant_public(): string {
		return TestKeys::pair( 'merchant', 'key pass' )['public'];
	}

	/* ---------------------------------------------------------- GP webpay */

	/**
	 * Configured GP webpay gateway.
	 *
	 * @param string $profile Profile.
	 */
	private function gpwebpay( string $profile = GpWebpayGateway::ID ): GpWebpayGateway {
		$settings = $this->f->settings;
		$gateway  = new GpWebpayGateway(
			$this->f->http,
			new KeyStore( $settings ),
			new MemoryOrderNumbers(),
			Mode::Test,
			static fn( string $name ): string => $settings->get_secret( $name ),
			static fn(): int => DonationFlow::NOW,
			$profile
		);
		$names    = $gateway->secret_names( Mode::Test );
		$settings->set_secret( $names['merchant'], '9999999021' );
		$settings->set_secret( $names['provider'], '0100' );
		$settings->set_secret( $names['private_key'], TestKeys::pair( 'merchant', 'key pass' )['private'] );
		$settings->set_secret( $names['key_password'], 'key pass' );
		$settings->set_secret( $names['public_key'], TestKeys::pair( 'gpe' )['public'] );
		$this->f->gateways->register( $gateway );
		$this->f->routing->save( array( 'card' => array( 'gateway' => $profile ) ) );
		return $gateway;
	}

	/**
	 * Signs as GPE.
	 *
	 * @param string $text Text.
	 */
	private static function gpe_sign( string $text ): string {
		return (string) RsaKey::sign( $text, TestKeys::pair( 'gpe' )['private'], '', RsaKey::SHA1 );
	}

	public function test_gpwebpay_request_and_response_texts_follow_the_documentation(): void {
		$request = array(
			'MERCHANTNUMBER' => '9999999021',
			'OPERATION'      => 'CREATE_ORDER',
			'ORDERNUMBER'    => '157487125803',
			'AMOUNT'         => '100',
			'CURRENCY'       => '203',
			'DEPOSITFLAG'    => '1',
			'MERORDERNUM'    => '155912254545',
			'URL'            => 'https://localhost:443/demoshop/payment/payment.php',
			'MD'             => '59452C6A0381B48B3B164A80E202983F542759CC17AF36DE37B4CDB4B9908EB7',
			'EMAIL'          => 'dholovka@gpe.cz',
			'LANG'           => 'cs',
		);
		$this->assertSame(
			'9999999021|CREATE_ORDER|157487125803|100|203|1|155912254545|https://localhost:443/demoshop/payment/payment.php|59452C6A0381B48B3B164A80E202983F542759CC17AF36DE37B4CDB4B9908EB7|dholovka@gpe.cz',
			GpWebpayGateway::digest_text( $request, GpWebpayGateway::REQUEST_ORDER )
		);

		$response = array(
			'OPERATION'    => 'CREATE_ORDER',
			'ORDERNUMBER'  => '157487125803',
			'MERORDERNUM'  => '155912254545',
			'PRCODE'       => '0',
			'SRCODE'       => '0',
			'RESULTTEXT'   => 'OK',
			'DETAILS'      => '59452c6a0381b48b3b164a80e202983f8e9c5459c948e292465bc638b8be647d',
			'USERPARAM1'   => '2F89879EAF57B52B37E23DFD1D2B1BA6567A13BC2547F16DBB54EF5BE3A743A7',
			'TOKEN'        => 'AA74E7D735D3201A926971BE5A92C8CE14D2E685DC399E4A3E2BE12C64605EC7',
			'EXPIRY'       => '2012',
			'ACSRES'       => 'A',
			'ACCODE'       => '69Z4IV',
			'PANPATTERN'   => '405607******0016',
			'DAYTOCAPTURE' => '04122019',
			'ACRC'         => '00',
			'RRN'          => '000001267633',
		);
		$this->assertSame(
			'CREATE_ORDER|157487125803|155912254545|0|0|OK|59452c6a0381b48b3b164a80e202983f8e9c5459c948e292465bc638b8be647d|2F89879EAF57B52B37E23DFD1D2B1BA6567A13BC2547F16DBB54EF5BE3A743A7|AA74E7D735D3201A926971BE5A92C8CE14D2E685DC399E4A3E2BE12C64605EC7|2012|A|69Z4IV|405607******0016|04122019|00|000001267633',
			GpWebpayGateway::digest_text( $response, GpWebpayGateway::RESPONSE_ORDER )
		);
		$this->assertDoesNotMatchRegularExpression( '/[^\x20-\x7E]|\|/', GpWebpayGateway::ascii( 'Dárek pro Střechu | €', 255 ) );
		$this->assertSame( 'Donation', GpWebpayGateway::ascii( '€€', 255 ) );
	}

	public function test_gpwebpay_order_url_is_signed_by_the_merchant(): void {
		$this->gpwebpay();
		$out = $this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $out->status, (string) wp_json_encode( $out->body ) );
		$url = (string) ( $out->body['redirect'] ?? '' );
		$this->assertStringStartsWith( GpWebpayGateway::ORDER_TEST . '?', $url );
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
		$donation = $this->f->store->only();
		$this->assertSame( (string) $donation->gateway_payment_id, $query['ORDERNUMBER'] );
		$this->assertSame( $donation->public_id, $query['MD'] );
		$this->assertSame( '50000', $query['AMOUNT'] );
		$this->assertSame( '203', $query['CURRENCY'] );
		$this->assertSame( 'cs', $query['LANG'] );
		$digest = (string) $query['DIGEST'];
		unset( $query['DIGEST'] );
		$fields = array();
		foreach ( $query as $key => $value ) {
			$fields[ (string) $key ] = (string) $value;
		}
		$this->assertTrue( RsaKey::verify( GpWebpayGateway::digest_text( $fields, GpWebpayGateway::REQUEST_ORDER ), $digest, self::merchant_public(), RsaKey::SHA1 ) );
	}

	/**
	 * Signed browser return.
	 *
	 * @param Donation              $donation  Donation.
	 * @param array<string, string> $overrides Fields changed after signing.
	 * @param string                $merchant  Merchant number in DIGEST1.
	 */
	private function gp_return( Donation $donation, array $overrides = array(), string $merchant = '9999999021' ): \WP_REST_Request {
		$fields            = array(
			'OPERATION'   => 'CREATE_ORDER',
			'ORDERNUMBER' => (string) $donation->gateway_payment_id,
			'MD'          => $donation->public_id,
			'PRCODE'      => '0',
			'SRCODE'      => '0',
			'RESULTTEXT'  => 'OK',
		);
		$text              = GpWebpayGateway::digest_text( $fields, GpWebpayGateway::RESPONSE_ORDER );
		$fields['DIGEST']  = self::gpe_sign( $text );
		$fields['DIGEST1'] = self::gpe_sign( $text . '|' . $merchant );
		$request           = new \WP_REST_Request( 'POST', '/donate-cz/v1/return/gpwebpay' );
		foreach ( array_merge( $fields, $overrides ) as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return $request;
	}

	/**
	 * Lets the fake WS API answer with a GPE-signed response echoing the messageId.
	 *
	 * @param string      $operation Operation.
	 * @param string      $element   Response element.
	 * @param string      $state     State code.
	 * @param string      $status    Status text.
	 * @param string|null $message   Fixed messageId (a replay), null = echo.
	 * @param bool        $valid     Sign correctly.
	 */
	private function gp_soap( string $operation, string $element, string $state, string $status, ?string $message = null, bool $valid = true ): void {
		$this->f->http->responder = static function ( string $body ) use ( $operation, $element, $state, $status, $message, $valid ): HttpResponse {
			preg_match( '/<type:messageId>([^<]+)</', $body, $m );
			$id        = $message ?? ( $m[1] ?? '' );
			$signature = self::gpe_sign( $valid ? $id . '|' . $state . '|' . $status . '|DETAIL' : 'other' );
			return new HttpResponse(
				200,
				'<?xml version="1.0"?><soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body>'
				. '<ns4:' . $operation . 'Response xmlns:ns4="http://gpe.cz/pay/pay-ws/proc/v1" xmlns:ns3="http://gpe.cz/pay/pay-ws/proc/v1/type"><ns4:' . $element . '>'
				. '<ns3:messageId>' . $id . '</ns3:messageId><ns3:state>' . $state . '</ns3:state><ns3:status>' . $status . '</ns3:status><ns3:subStatus>DETAIL</ns3:subStatus>'
				. '<ns3:signature>' . $signature . '</ns3:signature></ns4:' . $element . '></ns4:' . $operation . 'Response></soapenv:Body></soapenv:Envelope>'
			);
		};
	}

	public function test_gpwebpay_return_names_the_donation_only_when_signed(): void {
		$gateway  = $this->gpwebpay();
		$donation = $this->donate();
		$this->assertSame( $donation->public_id, $gateway->handle_return( $this->gp_return( $donation ) )->donation_public_id );
		$this->assertSame( '', $gateway->handle_return( $this->gp_return( $donation, array( 'PRCODE' => '50' ) ) )->donation_public_id, 'Changed fields break DIGEST.' );
		$this->assertSame( '', $gateway->handle_return( $this->gp_return( $donation, array(), '1111111111' ) )->donation_public_id, 'DIGEST1 binds the merchant.' );
		$this->assertSame( '', $gateway->handle_return( $this->gp_return( $donation, array( 'DIGEST' => 'AAAA' ) ) )->donation_public_id );
		$this->assertSame( DonationStatus::Pending, $this->reload( $donation )->status, 'The return changes no state.' );
	}

	public function test_gpwebpay_state_comes_from_the_signed_ws_status(): void {
		$gateway  = $this->gpwebpay();
		$donation = $this->donate();

		$this->gp_soap( 'getPaymentStatus', 'paymentStatusResponse', '7', 'PAID' );
		$event   = $gateway->fetch_status( $donation );
		$request = end( $this->f->http->requests );
		$this->assertIsArray( $request );
		$this->assertSame( GpWebpayGateway::WS_TEST, $request['url'] );
		$this->assertSame( 1, preg_match( '/<type:messageId>([^<]+)<.*<type:signature>([^<]+)</s', $request['body'], $m ) );
		$this->assertMatchesRegularExpression( '/^[A-Za-z0-9+\/=]{16,256}$/D', $m[1] );
		$this->assertTrue( RsaKey::verify( $m[1] . '|0100|9999999021|' . $donation->gateway_payment_id, $m[2], self::merchant_public(), RsaKey::SHA1 ) );
		$this->assertSame( PaymentProcessor::PROCESSED, $this->f->processor->process( $event ) );
		$this->assertSame( DonationStatus::Paid, $this->reload( $donation )->status );
	}

	public function test_gpwebpay_forged_or_hostile_ws_responses_are_refused(): void {
		$gateway  = $this->gpwebpay();
		$donation = $this->donate();
		$cases    = array(
			'bad signature' => function (): void {
				$this->gp_soap( 'getPaymentStatus', 'paymentStatusResponse', '7', 'PAID', null, false );
			},
			'replayed'      => function (): void {
				$this->gp_soap( 'getPaymentStatus', 'paymentStatusResponse', '7', 'PAID', 'replayedmessage0001' );
			},
			'fault'         => function (): void {
				$this->f->http->responder = static fn(): HttpResponse => new HttpResponse( 500, '<soapenv:Envelope xmlns:soapenv="http://schemas.xmlsoap.org/soap/envelope/"><soapenv:Body><soapenv:Fault><faultcode>soapenv:Server</faultcode><detail><primaryReturnCode>15</primaryReturnCode><secondaryReturnCode>0</secondaryReturnCode></detail></soapenv:Fault></soapenv:Body></soapenv:Envelope>' );
			},
			'xxe'           => function (): void {
				$this->f->http->responder = static fn(): HttpResponse => new HttpResponse( 200, '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><r><state>&x;</state></r>' );
			},
		);
		foreach ( $cases as $name => $prepare ) {
			$prepare();
			try {
				$gateway->fetch_status( $donation );
				$this->fail( 'Case "' . $name . '" must be refused.' );
			} catch ( HttpError $e ) {
				$this->assertNotSame( '', $e->getMessage() );
			}
		}
		$this->assertSame( DonationStatus::Pending, $this->reload( $donation )->status );
	}

	public function test_soap_parser_refuses_entities(): void {
		$this->assertNull( SoapXml::parse( '<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><r>&x;</r>' ) );
		$this->assertNull( SoapXml::parse( '<?xml version="1.0"?><!DOCTYPE lolz [<!ENTITY lol "lol"><!ENTITY lol2 "&lol;&lol;">]><r>&lol2;</r>' ) );
		$this->assertNull( SoapXml::parse( '<r><unclosed></r>' ) );
		$this->assertNull( SoapXml::parse( '<r>' . str_repeat( ' ', SoapXml::MAX_BYTES ) . '</r>' ) );
		$document = SoapXml::parse( '<a xmlns:x="urn:x"><x:b><x:c> 5 </x:c></x:b></a>' );
		$this->assertNotNull( $document );
		$this->assertSame( '5', SoapXml::value( $document, 'b', 'c' ) );
		$this->assertStringContainsString( '<type:x>&lt;y&gt;&amp;</type:x>', SoapXml::envelope( 'op', 'req', array( 'x' => '<y>&' ), 'urn:a', 'urn:b' ) );
	}

	public function test_gpwebpay_refund_and_fio_profile(): void {
		$gateway  = $this->gpwebpay();
		$donation = $this->donate();
		$this->gp_soap( 'getPaymentStatus', 'paymentStatusResponse', '7', 'PAID' );
		$this->f->processor->process( $gateway->fetch_status( $donation ) );
		$paid = $this->reload( $donation );

		$this->gp_soap( 'processRefund', 'refundRequestResponse', '11', 'PARTIAL_PAYMENT' );
		$result = $gateway->refund( $paid, 1000 );
		$this->assertTrue( $result->success, $result->error_message );
		$request = end( $this->f->http->requests );
		$this->assertIsArray( $request );
		$this->assertStringContainsString( '<v1:processRefund>', $request['body'] );
		$this->assertSame( 1, preg_match( '/<type:messageId>([^<]+)<.*<type:signature>([^<]+)</s', $request['body'], $m ) );
		$this->assertTrue( RsaKey::verify( $m[1] . '|0100|9999999021|' . $paid->gateway_payment_id . '|1000', $m[2], self::merchant_public(), RsaKey::SHA1 ) );
		$this->assertFalse( $gateway->refund( $paid, 999999 )->success );

		$fio = $this->gpwebpay( GpWebpayGateway::ID_FIO );
		$this->assertSame( 'fio', $fio->id() );
		$this->assertStringContainsString( 'Fio', $fio->label() );
		$this->assertSame( 'fio_test_private_key', $fio->secret_names( Mode::Test )['private_key'] );
		$this->assertTrue( $fio->is_configured() );
		$this->assertSame( RenewalMode::Reminder, $fio->renewal_mode() );
	}

	public function test_key_fields_store_keys_and_show_only_the_fingerprint(): void {
		$this->gpwebpay();
		$keys  = new KeyStore( $this->f->settings );
		$page  = new GatewaysPage( $this->f->settings, fn(): GatewayRegistry => $this->f->gateways, new AuditLog( new MemoryTableWriter(), static fn(): int => 3, static fn(): string => '' ), $keys );
		$other = TestKeys::pair( 'other' );

		$changed = $page->save(
			array(
				'gpwebpay_live_private_key'    => $other['private'],
				'gpwebpay_live_gpe_public_key' => 'not a key',
			),
			array()
		);
		$this->assertSame( array( 'gpwebpay_live_private_key' ), $changed );
		$this->assertSame( RsaKey::normalize( $other['private'] ), $keys->get( 'gpwebpay_live_private_key' ) );
		$this->assertSame( '', $keys->get( 'gpwebpay_live_gpe_public_key' ), 'Text that is not PEM is refused.' );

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
		$this->assertStringContainsString( 'DCZ_GPWEBPAY_LIVE_PRIVATE_KEY_FILE', $html );
	}

	/* ---------------------------------------------------------------- ČSOB */

	/**
	 * Configured ČSOB gateway with a temporary bank key.
	 *
	 * @param bool $recurring OneClick enabled.
	 */
	private function csob( bool $recurring = false ): CsobGateway {
		if ( '' === $this->keys_dir ) {
			$this->keys_dir = sys_get_temp_dir() . '/dcz-csob-' . bin2hex( random_bytes( 4 ) );
			mkdir( $this->keys_dir );
			file_put_contents( $this->keys_dir . '/csob-test.pub', TestKeys::pair( 'bank' )['public'] );
		}
		$settings = $this->f->settings;
		$names    = CsobGateway::secret_names( Mode::Test );
		$settings->set_secret( $names['merchant'], 'M1MIPS0000' );
		$settings->set_secret( $names['private_key'], TestKeys::pair( 'merchant', 'key pass' )['private'] );
		$settings->set_secret( $names['key_password'], 'key pass' );
		$gateway = new CsobGateway(
			$this->f->http,
			new KeyStore( $settings ),
			new MemoryOrderNumbers(),
			Mode::Test,
			static fn( string $name ): string => $settings->get_secret( $name ),
			static fn(): int => DonationFlow::NOW,
			$recurring,
			$this->keys_dir
		);
		$this->f->gateways->register( $gateway );
		$this->f->routing->save( array( 'card' => array( 'gateway' => CsobGateway::ID ) ) );
		return $gateway;
	}

	/**
	 * Queues a bank response signed by the test bank key.
	 *
	 * @param int                  $payment_status paymentStatus.
	 * @param array<string, mixed> $extra          More fields.
	 * @param bool                 $signed         Sign correctly.
	 */
	private function bank_reply( int $payment_status, array $extra = array(), bool $signed = true ): void {
		$data              = array_merge(
			array(
				'payId'         => self::PAY_ID,
				'dttm'          => '20270115090000',
				'resultCode'    => 0,
				'resultMessage' => 'OK',
				'paymentStatus' => $payment_status,
			),
			$extra
		);
		$data['signature'] = $signed ? (string) RsaKey::sign( CsobGateway::text_to_sign( $data, CsobGateway::RESPONSE_ORDER ), TestKeys::pair( 'bank' )['private'], '', RsaKey::SHA256 ) : 'AAAA';
		$this->f->http->reply( $data );
	}

	public function test_csob_texts_follow_the_documentation(): void {
		$init = array(
			'merchantId'   => 'M1MIPS0000',
			'orderNo'      => '5547',
			'dttm'         => '20220125131559',
			'payOperation' => 'payment',
			'payMethod'    => 'card',
			'totalAmount'  => 123400,
			'currency'     => 'CZK',
			'closePayment' => true,
			'returnUrl'    => 'https://shop.example.com/return',
			'returnMethod' => 'POST',
			'cart'         => array(
				array(
					'name'     => 'Wireless headphones',
					'quantity' => 1,
					'amount'   => 123400,
				),
				array(
					'name'        => 'Shipping',
					'quantity'    => 1,
					'amount'      => 0,
					'description' => 'DPL',
				),
			),
			'merchantData' => 'some-base64-encoded-merchant-data',
			'language'     => 'cs',
		);
		$this->assertSame(
			'M1MIPS0000|5547|20220125131559|payment|card|123400|CZK|true|https://shop.example.com/return|POST|Wireless headphones|1|123400|Shipping|1|0|DPL|some-base64-encoded-merchant-data|cs',
			CsobGateway::text_to_sign( $init, CsobGateway::INIT_ORDER )
		);
		$response = array(
			'payId'         => self::PAY_ID,
			'dttm'          => '20220125131610',
			'resultCode'    => 0,
			'resultMessage' => 'OK',
			'paymentStatus' => 1,
			'signature'     => 'ignored',
		);
		$this->assertSame( '7624c5e60252@HA|20220125131610|0|OK|1', CsobGateway::text_to_sign( $response, CsobGateway::RESPONSE_ORDER ) );
	}

	public function test_csob_payment_init_and_process_url(): void {
		$this->csob();
		$this->bank_reply( 1 );
		$out = $this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $out->status, (string) wp_json_encode( $out->body ) );
		$donation = $this->f->store->only();
		$this->assertSame( self::PAY_ID, $donation->gateway_payment_id );

		$init = $this->f->http->requests[0];
		$this->assertSame( CsobGateway::API_TEST . '/payment/init', $init['url'] );
		$body = json_decode( $init['body'], true );
		$this->assertIsArray( $body );
		$this->assertSame( ( new \DateTimeImmutable( '@' . DonationFlow::NOW ) )->setTimezone( new \DateTimeZone( 'Europe/Prague' ) )->format( 'YmdHis' ), $body['dttm'] );
		$this->assertSame( base64_encode( $donation->public_id ), $body['merchantData'] );
		$this->assertSame( 'GET', $body['returnMethod'] );
		$this->assertLessThanOrEqual( 20, mb_strlen( $body['cart'][0]['name'] ) );
		$signature = $body['signature'];
		unset( $body['signature'] );
		$this->assertTrue( RsaKey::verify( CsobGateway::text_to_sign( $body, CsobGateway::INIT_ORDER ), $signature, self::merchant_public(), RsaKey::SHA256 ) );

		$url = (string) ( $out->body['redirect'] ?? '' );
		$this->assertSame( 1, preg_match( '#^' . preg_quote( CsobGateway::API_TEST, '#' ) . '/payment/process/M1MIPS0000/7624c5e60252%40HA/(\d{14})/([^/]+)$#', $url, $m ) );
		$this->assertTrue( RsaKey::verify( 'M1MIPS0000|' . self::PAY_ID . '|' . $m[1], rawurldecode( $m[2] ), self::merchant_public(), RsaKey::SHA256 ) );
	}

	public function test_csob_unsigned_or_failed_init_is_refused(): void {
		$this->csob();
		$this->bank_reply( 1, array(), false );
		$this->assertNotSame( 200, $this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW )->status );
		$this->f->http->reply(
			array(
				'resultCode'    => 110,
				'resultMessage' => 'Invalid signature',
			),
			400
		);
		$this->assertNotSame( 200, $this->f->service->create( $this->f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW )->status );
	}

	public function test_csob_return_and_status(): void {
		$gateway = $this->csob();
		$this->bank_reply( 1 );
		$donation = $this->donate();

		$fields              = array(
			'payId'         => self::PAY_ID,
			'dttm'          => '20270115090500',
			'resultCode'    => '0',
			'resultMessage' => 'OK',
			'paymentStatus' => '7',
			'authCode'      => '637413',
			'merchantData'  => base64_encode( $donation->public_id ),
		);
		$fields['signature'] = (string) RsaKey::sign( CsobGateway::text_to_sign( $fields, CsobGateway::RESPONSE_ORDER ), TestKeys::pair( 'bank' )['private'], '', RsaKey::SHA256 );
		$request             = new \WP_REST_Request( 'GET', '/donate-cz/v1/return/csob' );
		foreach ( $fields as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$this->assertSame( $donation->public_id, $gateway->handle_return( $request )->donation_public_id );
		$request->set_param( 'paymentStatus', '4' );
		$this->assertSame( '', $gateway->handle_return( $request )->donation_public_id, 'Changed fields break the signature.' );
		$this->assertSame( DonationStatus::Pending, $this->reload( $donation )->status );

		$this->bank_reply( 7, array( 'authCode' => '637413' ) );
		$this->assertSame( PaymentProcessor::PROCESSED, $this->f->processor->process( $gateway->fetch_status( $donation ) ) );
		$this->assertSame( DonationStatus::Paid, $this->reload( $donation )->status );
		$status = end( $this->f->http->requests );
		$this->assertIsArray( $status );
		$this->assertStringStartsWith( CsobGateway::API_TEST . '/payment/status/M1MIPS0000/7624c5e60252%40HA/', $status['url'] );

		$this->bank_reply( 8, array(), false );
		$this->expectException( HttpError::class );
		$gateway->fetch_status( $donation );
	}

	public function test_csob_refund_reverses_unsettled_payments(): void {
		$gateway = $this->csob();
		$this->bank_reply( 1 );
		$donation = $this->donate();
		$this->bank_reply( 4 );
		$this->f->processor->process( $gateway->fetch_status( $donation ) );
		$paid = $this->reload( $donation );
		$this->assertSame( DonationStatus::Paid, $paid->status );

		$this->bank_reply( 4 );
		$this->assertFalse( $gateway->refund( $paid, 1000 )->success, 'Unsettled payments are only reversed in full.' );

		$this->bank_reply( 4 );
		$this->bank_reply( 5 );
		$this->assertTrue( $gateway->refund( $paid, null )->success );
		$reverse = end( $this->f->http->requests );
		$this->assertIsArray( $reverse );
		$this->assertSame( 'PUT', $reverse['method'] );
		$this->assertSame( CsobGateway::API_TEST . '/payment/reverse', $reverse['url'] );

		$this->bank_reply( 8 );
		$this->bank_reply( 9 );
		$this->assertTrue( $gateway->refund( $paid, 1000 )->success );
		$refund = end( $this->f->http->requests );
		$this->assertIsArray( $refund );
		$this->assertSame( CsobGateway::API_TEST . '/payment/refund', $refund['url'] );
		$body = json_decode( $refund['body'], true );
		$this->assertIsArray( $body );
		$this->assertSame( 1000, $body['amount'] );
		$this->assertTrue( RsaKey::verify( 'M1MIPS0000|' . self::PAY_ID . '|' . $body['dttm'] . '|1000', $body['signature'], self::merchant_public(), RsaKey::SHA256 ) );
	}

	public function test_csob_monthly_donations_follow_the_setting(): void {
		$off     = $this->csob();
		$sub     = new Subscription( Money::of( 50000 ) );
		$initial = new Donation( Money::of( 50000 ) );
		$context = new PaymentContext( 'https://example.org/r', 'https://example.org/c', 'https://example.org/n', 'Donation', 'jana@example.org' );
		$this->assertNotContains( GatewayInterface::FEATURE_RECURRING, $off->features() );
		$this->assertTrue( $off->create_subscription( $sub, $initial, $context )->is_error() );
		$this->assertTrue( $off->charge_renewal( $sub, $initial )->is_error() );

		$settings = $this->f->settings;
		$on       = new CsobGateway( $this->f->http, new KeyStore( $settings ), new MemoryOrderNumbers(), Mode::Test, static fn( string $name ): string => $settings->get_secret( $name ), static fn(): int => DonationFlow::NOW, true, $this->keys_dir );
		$this->assertContains( GatewayInterface::FEATURE_RECURRING, $on->features() );
	}
}
