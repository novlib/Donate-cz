<?php
/**
 * GP webpay adapter (HTTP API and WS API), also used for Fio banka.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments\Gateways;

use DonateCZ\Core\KeyStore;
use DonateCZ\Core\Uuid;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Http\HttpClient;
use DonateCZ\Http\HttpError;
use DonateCZ\Http\SoapXml;
use DonateCZ\Payments\Credentials;
use DonateCZ\Payments\GatewayInterface;
use DonateCZ\Payments\InvalidNotification;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\FailureReason;
use DonateCZ\Payments\OrderNumbers;
use DonateCZ\Payments\PaymentContext;
use DonateCZ\Payments\PaymentResult;
use DonateCZ\Payments\RefundResult;
use DonateCZ\Payments\ReturnResult;
use DonateCZ\Security\RsaKey;

defined( 'ABSPATH' ) || exit;

/**
 * Card payments through GP webpay (spec 7.5), for banks that resell it
 * (profile "gpwebpay") and for Fio banka (profile "fio", same interface).
 *
 * Verified against "GP webpay HTTP API" 1.19, "WS API" 1.19, "Správa
 * soukromého klíče a podepisování požadavků" 1.3 and the Fio e-commerce
 * manual on 2026-12-03:
 * - the donor is sent to order.do with MERCHANTNUMBER, OPERATION
 *   (CREATE_ORDER), ORDERNUMBER (numeric, at most 15 digits, unique),
 *   AMOUNT, CURRENCY (203 = CZK), DEPOSITFLAG, URL, DESCRIPTION (ASCII),
 *   MD, EMAIL, LANG (not signed) and DIGEST: SHA-1 RSA PKCS#1 v1.5 of the
 *   values joined by "|" in the documented order, absent fields skipped;
 * - the result comes back only through the donor's browser (GET or POST
 *   to URL) with DIGEST over the received fields and DIGEST1 over the same
 *   plus "|" + MERCHANTNUMBER, signed by GPE. It is only used to find the
 *   donation: the state is always confirmed by the WS API;
 * - WS getPaymentStatus and processRefund (SOAP, messageId unique per
 *   operation), signed like the HTTP API, responses signed by GPE.
 *
 * GP webpay sends no server notifications, so pending payments are checked
 * by the pending-payments task. Monthly donations use reminder e-mails:
 * recurring payments require notifying the cardholder 7 working days ahead
 * of each charge (owner decision M5).
 */
final class GpWebpayGateway implements GatewayInterface {

	public const ID     = 'gpwebpay';
	public const ID_FIO = 'fio';

	public const ORDER_TEST = 'https://test.3dsecure.gpwebpay.com/pgw/order.do';
	public const ORDER_LIVE = 'https://3dsecure.gpwebpay.com/pgw/order.do';
	public const WS_TEST    = 'https://test.3dsecure.gpwebpay.com/pay-ws/v1/PaymentService';
	public const WS_LIVE    = 'https://3dsecure.gpwebpay.com/pay-ws/v1/PaymentService';

	public const NS_V1   = 'http://gpe.cz/pay/pay-ws/proc/v1';
	public const NS_TYPE = 'http://gpe.cz/pay/pay-ws/proc/v1/type';

	/**
	 * Signed request fields in the documented order.
	 */
	public const REQUEST_ORDER = array( 'MERCHANTNUMBER', 'OPERATION', 'ORDERNUMBER', 'AMOUNT', 'CURRENCY', 'DEPOSITFLAG', 'MERORDERNUM', 'URL', 'DESCRIPTION', 'MD', 'USERPARAM1', 'VRCODE', 'FASTPAYID', 'PAYMETHOD', 'PAYMETHODS', 'EMAIL', 'REFERENCENUMBER', 'ADDINFO', 'PANPATTERN', 'TOKEN', 'FASTTOKEN' );

	/**
	 * Signed response fields in the documented order.
	 */
	public const RESPONSE_ORDER = array( 'OPERATION', 'ORDERNUMBER', 'MERORDERNUM', 'MD', 'PRCODE', 'SRCODE', 'RESULTTEXT', 'DETAILS', 'USERPARAM1', 'ADDINFO', 'TOKEN', 'EXPIRY', 'ACSRES', 'ACCODE', 'PANPATTERN', 'DAYTOCAPTURE', 'TOKENREGSTATUS', 'ACRC', 'RRN', 'PAR', 'TRACEID' );

	private const CURRENCIES = array( 'CZK' => '203' );

	/**
	 * Constructor.
	 *
	 * @param HttpClient               $http         HTTP client (WS API).
	 * @param KeyStore                 $keys         Private key and GPE public key.
	 * @param OrderNumbers             $numbers      Numeric order numbers.
	 * @param Mode                     $mode         Site payment mode.
	 * @param \Closure(string): string $secret       Secret reader (Settings::get_secret).
	 * @param \Closure(): int          $clock        Unix time.
	 * @param string                   $profile      self::ID or self::ID_FIO.
	 * @throws \InvalidArgumentException On an unknown profile.
	 */
	public function __construct(
		private HttpClient $http,
		private KeyStore $keys,
		private OrderNumbers $numbers,
		private Mode $mode,
		private \Closure $secret,
		private \Closure $clock,
		private string $profile = self::ID,
	) {
		if ( ! in_array( $profile, array( self::ID, self::ID_FIO ), true ) ) {
			throw new \InvalidArgumentException( 'Unknown GP webpay profile.' );
		}
	}

	/**
	 * Gateway ID.
	 */
	public function id(): string {
		return $this->profile;
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return self::ID_FIO === $this->profile ? 'Fio banka (GP webpay)' : 'GP webpay';
	}

	/**
	 * Features (monthly donations by reminder).
	 *
	 * @return list<string>
	 */
	public function features(): array {
		return array( self::FEATURE_ONE_TIME, self::FEATURE_RECURRING, self::FEATURE_REFUND, self::FEATURE_TEST_MODE );
	}

	/**
	 * Method groups.
	 *
	 * @return list<string>
	 */
	public function methods(): array {
		return array( 'card' );
	}

	/**
	 * Names of the stored secrets and keys of a mode.
	 *
	 * @param Mode $mode Mode.
	 * @return array{merchant: string, provider: string, private_key: string, key_password: string, public_key: string}
	 */
	public function secret_names( Mode $mode ): array {
		$prefix = $this->profile . '_' . $mode->value . '_';
		return array(
			'merchant'     => $prefix . 'merchant_number',
			'provider'     => $prefix . 'provider',
			'private_key'  => $prefix . 'private_key',
			'key_password' => $prefix . 'key_password',
			'public_key'   => $prefix . 'gpe_public_key',
		);
	}

	/**
	 * Credentials of the current mode are complete.
	 */
	public function is_configured(): bool {
		return Credentials::complete( $this->credentials() );
	}

	/**
	 * Merchant number, provider code, private key and the GP webpay public
	 * key of the current mode (the key password is optional).
	 *
	 * @return list<array{key: string, label: string, state: string}>
	 */
	public function credentials(): array {
		$names   = $this->secret_names( $this->mode );
		$fields  = $this->settings_fields();
		$private = $this->key( 'private_key' );
		$public  = $this->key( 'public_key' );
		$is_priv = 'private' === RsaKey::kind( $private );
		$is_pub  = 'public' === RsaKey::kind( $public );
		return array(
			Credentials::item( $fields, $names['merchant'], $this->credential( 'merchant' ), 1 === preg_match( '/^\d{1,10}$/D', $this->credential( 'merchant' ) ) ),
			Credentials::item( $fields, $names['provider'], $this->credential( 'provider' ), 1 === preg_match( '/^\d{4}$/D', $this->credential( 'provider' ) ) ),
			Credentials::item( $fields, $names['private_key'], $private, $is_priv ),
			Credentials::item( $fields, $names['public_key'], $public, $is_pub ),
		);
	}

	/**
	 * Fields for the gateways page.
	 *
	 * @return list<array{key: string, type: string, label: string, description: string}>
	 */
	public function settings_fields(): array {
		$fields = array();
		foreach ( Mode::cases() as $mode ) {
			$names    = $this->secret_names( $mode );
			$is_live  = Mode::Live === $mode;
			$fields[] = array(
				'key'         => $names['merchant'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'Merchant number (live)', 'donate-cz' ) : __( 'Merchant number (test)', 'donate-cz' ),
				'description' => '',
			);
			$fields[] = array(
				'key'         => $names['provider'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'Provider ID (live)', 'donate-cz' ) : __( 'Provider ID (test)', 'donate-cz' ),
				// TODO(donate-cz): OVĚŘIT the provider ID of Fio banka; the WS API list does not name it (OPEN-QUESTIONS).
				'description' => __( 'Four digits from the GP webpay WS API list, for example 0100 (Komerční banka), 0300 (ČSOB), 0880 (Global Payments). Ask your bank if unsure.', 'donate-cz' ),
			);
			$fields[] = array(
				'key'         => $names['private_key'],
				'type'        => 'key',
				'label'       => $is_live ? __( 'Your private key (live)', 'donate-cz' ) : __( 'Your private key (test)', 'donate-cz' ),
				'description' => __( 'The key you generated in the GP webpay portal.', 'donate-cz' ),
			);
			$fields[] = array(
				'key'         => $names['key_password'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'Private key password (live)', 'donate-cz' ) : __( 'Private key password (test)', 'donate-cz' ),
				'description' => '',
			);
			$fields[] = array(
				'key'         => $names['public_key'],
				'type'        => 'key',
				'label'       => $is_live ? __( 'GPE public key (live)', 'donate-cz' ) : __( 'GPE public key (test)', 'donate-cz' ),
				'description' => __( 'The GPE certificate from the GP webpay portal (gpe.signing_prod.cer or gpe.signing_test.cer) in PEM format.', 'donate-cz' ),
			);
		}
		return $fields;
	}

	/**
	 * Monthly donations are paid by hand from a reminder e-mail.
	 */
	public function renewal_mode(): RenewalMode {
		return RenewalMode::Reminder;
	}

	/**
	 * Builds the signed order.do URL.
	 *
	 * @param Donation       $donation Donation.
	 * @param PaymentContext $context  URLs and donor data.
	 */
	public function create_payment( Donation $donation, PaymentContext $context ): PaymentResult {
		if ( ! $this->is_configured() || $donation->mode !== $this->mode ) {
			return PaymentResult::error( 'not_configured', 'GP webpay is not configured for this mode.' );
		}
		$charged  = $donation->charged_amount();
		$currency = self::CURRENCIES[ $charged->currency ] ?? '';
		if ( '' === $currency || strlen( $context->return_url ) > 300 ) {
			return PaymentResult::error( 'gpwebpay_request', 'Currency or return URL not accepted by GP webpay.' );
		}
		try {
			$number = $this->numbers->next( $donation->id, $this->profile, gmdate( 'Y-m-d H:i:s', ( $this->clock )() ) );
		} catch ( \Throwable $e ) {
			return PaymentResult::error( 'order_number', $e->getMessage() );
		}
		$fields = array(
			'MERCHANTNUMBER' => $this->credential( 'merchant' ),
			'OPERATION'      => 'CREATE_ORDER',
			'ORDERNUMBER'    => (string) $number,
			'AMOUNT'         => (string) $charged->amount,
			'CURRENCY'       => $currency,
			'DEPOSITFLAG'    => '1',
			'URL'            => $context->return_url,
			'DESCRIPTION'    => self::ascii( $context->description, 255 ),
			'MD'             => $donation->public_id,
		);
		if ( '' !== $context->email && strlen( $context->email ) <= 255 ) {
			$fields['EMAIL'] = $context->email;
		}
		$digest = RsaKey::sign( self::digest_text( $fields, self::REQUEST_ORDER ), $this->key( 'private_key' ), $this->credential( 'key_password' ), RsaKey::SHA1 );
		if ( null === $digest ) {
			return PaymentResult::error( 'gpwebpay_key', 'The private key cannot sign (wrong key or password).' );
		}
		$fields['DIGEST'] = $digest;
		$fields['LANG']   = 'cs' === $context->language() ? 'cs' : 'en';
		$base             = Mode::Live === $this->mode ? self::ORDER_LIVE : self::ORDER_TEST;
		return PaymentResult::redirect( $base . '?' . http_build_query( $fields, '', '&', PHP_QUERY_RFC3986 ), (string) $number );
	}

	/**
	 * Monthly donations start with an ordinary payment of the first month.
	 *
	 * @param Subscription   $subscription Subscription.
	 * @param Donation       $initial      First payment.
	 * @param PaymentContext $context      URLs and donor data.
	 */
	public function create_subscription( Subscription $subscription, Donation $initial, PaymentContext $context ): PaymentResult {
		unset( $subscription );
		return $this->create_payment( $initial, $context );
	}

	/**
	 * Values joined for a signature: present fields in the given order.
	 *
	 * @param array<string, string> $fields Fields.
	 * @param list<string>          $order  Documented order.
	 */
	public static function digest_text( array $fields, array $order ): string {
		$parts = array();
		foreach ( $order as $name ) {
			if ( array_key_exists( $name, $fields ) ) {
				$parts[] = $fields[ $name ];
			}
		}
		return implode( '|', $parts );
	}

	/**
	 * The donor came back: only a response signed by GPE names the donation
	 * (the state is then confirmed by getPaymentStatus).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request (GET or POST).
	 */
	public function handle_return( \WP_REST_Request $request ): ReturnResult {
		$fields = array();
		foreach ( self::RESPONSE_ORDER as $name ) {
			$value = $request->get_param( $name );
			if ( is_string( $value ) ) {
				if ( strlen( $value ) > 2048 ) {
					return new ReturnResult( '' );
				}
				$fields[ $name ] = $value;
			}
		}
		$digest  = $request->get_param( 'DIGEST' );
		$digest1 = $request->get_param( 'DIGEST1' );
		if ( ! $this->is_configured() || ! is_string( $digest ) || ! is_string( $digest1 ) || ! isset( $fields['ORDERNUMBER'], $fields['PRCODE'] ) ) {
			return new ReturnResult( '' );
		}
		$text   = self::digest_text( $fields, self::RESPONSE_ORDER );
		$public = $this->key( 'public_key' );
		if ( ! RsaKey::verify( $text, $digest, $public, RsaKey::SHA1 ) || ! RsaKey::verify( $text . '|' . $this->credential( 'merchant' ), $digest1, $public, RsaKey::SHA1 ) ) {
			return new ReturnResult( '' );
		}
		$md = $fields['MD'] ?? '';
		return new ReturnResult( Uuid::is_valid( $md ) ? $md : '', '50' === $fields['PRCODE'] );
	}

	/**
	 * GP webpay sends no server notifications.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @throws InvalidNotification Always.
	 */
	public function handle_webhook( \WP_REST_Request $request ): array {
		unset( $request );
		throw new InvalidNotification( 'GP webpay sends no notifications.' );
	}

	/**
	 * State of a payment (WS getPaymentStatus).
	 *
	 * @param Donation $donation Donation.
	 * @throws HttpError When the WS API cannot be reached or answers unexpectedly.
	 */
	public function fetch_status( Donation $donation ): NormalizedEvent {
		$number = (string) $donation->gateway_payment_id;
		if ( 1 !== preg_match( '/^\d{1,15}$/D', $number ) || ! $this->is_configured() || $donation->mode !== $this->mode ) {
			throw new HttpError( 'The donation has no GP webpay payment.' );
		}
		$response = $this->call(
			'getPaymentStatus',
			'paymentStatusRequest',
			array(
				'provider'       => $this->credential( 'provider' ),
				'merchantNumber' => $this->credential( 'merchant' ),
				'paymentNumber'  => $number,
			),
			'paymentStatusResponse'
		);
		$state    = (int) $response['state'];
		$type     = match ( true ) {
			in_array( $state, array( 7, 8 ), true )         => NormalizedEvent::PAYMENT_PAID,
			in_array( $state, array( 6, 13, 14 ), true )    => NormalizedEvent::PAYMENT_FAILED,
			in_array( $state, array( 5, 10, 20, 21 ), true ) => NormalizedEvent::PAYMENT_CANCELLED,
			in_array( $state, array( 1, 2, 3, 4 ), true )   => NormalizedEvent::PAYMENT_PENDING,
			default                                       => NormalizedEvent::UNKNOWN,
		};
		$charged = $donation->charged_amount();
		return new NormalizedEvent(
			gateway: $this->profile,
			event_id: 'status:' . $number . ':' . $state,
			type: $type,
			donation_public_id: $donation->public_id,
			gateway_payment_id: $number,
			// The status carries no amount: AMOUNT was signed by the plugin in the request.
			amount: $charged->amount,
			currency: $charged->currency,
			mode: $this->mode,
			payload_hash: hash( 'sha256', $number . '|' . $state . '|' . $response['status'] . '|' . $response['subStatus'] ),
			failure_reason: FailureReason::for_event( $type, 'gpwebpay', 'state_' . $state . '_' . $response['status'] . '_' . $response['subStatus'] ),
		);
	}

	/**
	 * Refunds (part of) a paid donation (WS processRefund).
	 *
	 * @param Donation $donation      Donation.
	 * @param int|null $amount_halere Amount, null = the remaining amount.
	 */
	public function refund( Donation $donation, ?int $amount_halere ): RefundResult {
		$remaining = $donation->charged_amount()->amount - $donation->refunded_amount;
		$amount    = $amount_halere ?? $remaining;
		$number    = (string) $donation->gateway_payment_id;
		if ( $amount <= 0 || $amount > $remaining || 1 !== preg_match( '/^\d{1,15}$/D', $number ) ) {
			return RefundResult::failed( __( 'The refund amount is not valid.', 'donate-cz' ) );
		}
		if ( ! $this->is_configured() || $donation->mode !== $this->mode ) {
			return RefundResult::failed( __( 'GP webpay is not configured for the mode of this donation.', 'donate-cz' ) );
		}
		try {
			$this->call(
				'processRefund',
				'refundRequest',
				array(
					'provider'       => $this->credential( 'provider' ),
					'merchantNumber' => $this->credential( 'merchant' ),
					'paymentNumber'  => $number,
					'amount'         => (string) $amount,
				),
				'refundRequestResponse'
			);
		} catch ( HttpError $e ) {
			/* translators: %s: technical reason. */
			return RefundResult::failed( sprintf( __( 'GP webpay refused the refund (%s).', 'donate-cz' ), $e->getMessage() ) );
		}
		return RefundResult::ok( $amount, $number );
	}

	/**
	 * Calls the WS API: signs the request, checks the signed response.
	 *
	 * @param string                $operation Operation.
	 * @param string                $request   Request element.
	 * @param array<string, string> $fields    Fields after messageId, in the signed order.
	 * @param string                $response  Response element.
	 * @return array{state: string, status: string, subStatus: string}
	 * @throws HttpError On transport errors, faults or invalid signatures.
	 */
	private function call( string $operation, string $request, array $fields, string $response ): array {
		$message = gmdate( 'YmdHis', ( $this->clock )() ) . bin2hex( random_bytes( 8 ) );
		$fields  = array( 'messageId' => $message ) + $fields;
		$sign    = RsaKey::sign( implode( '|', $fields ), $this->key( 'private_key' ), $this->credential( 'key_password' ), RsaKey::SHA1 );
		if ( null === $sign ) {
			throw new HttpError( 'The private key cannot sign.' );
		}
		$fields['signature'] = $sign;
		$reply               = $this->http->request(
			'POST',
			Mode::Live === $this->mode ? self::WS_LIVE : self::WS_TEST,
			array(
				'Content-Type' => 'text/xml; charset=utf-8',
				'SOAPAction'   => '""',
			),
			SoapXml::envelope( $operation, $request, $fields, self::NS_V1, self::NS_TYPE )
		);
		$document            = SoapXml::parse( $reply->body );
		if ( null === $document ) {
			throw new HttpError( 'GP webpay returned no valid XML (HTTP ' . $reply->status . ').' );
		}
		$fault = SoapXml::value( $document, 'Fault', 'primaryReturnCode' );
		if ( null !== $fault || null !== SoapXml::value( $document, '', 'Fault' ) ) {
			$secondary = (string) SoapXml::value( $document, 'Fault', 'secondaryReturnCode' );
			throw new HttpError( 'PRCODE ' . preg_replace( '/\D/', '', (string) $fault ) . '/' . preg_replace( '/\D/', '', $secondary ) );
		}
		$values = array();
		foreach ( array( 'messageId', 'state', 'status', 'subStatus', 'signature' ) as $name ) {
			$values[ $name ] = SoapXml::value( $document, $response, $name );
		}
		if ( $values['messageId'] !== $message || null === $values['state'] || 1 !== preg_match( '/^\d{1,3}$/D', $values['state'] ) || null === $values['signature'] ) {
			throw new HttpError( 'Unexpected GP webpay response.' );
		}
		$signed = array_filter( array( $values['messageId'], $values['state'], $values['status'], $values['subStatus'] ), static fn( ?string $v ): bool => null !== $v );
		if ( ! RsaKey::verify( implode( '|', $signed ), (string) preg_replace( '/\s+/', '', $values['signature'] ), $this->key( 'public_key' ), RsaKey::SHA1 ) ) {
			throw new HttpError( 'Invalid GP webpay response signature.' );
		}
		return array(
			'state'     => $values['state'],
			'status'    => (string) $values['status'],
			'subStatus' => (string) $values['subStatus'],
		);
	}

	/**
	 * Not used (reminder mode).
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Donation     $renewal      Renewal.
	 */
	public function charge_renewal( Subscription $subscription, Donation $renewal ): PaymentResult {
		unset( $subscription, $renewal );
		return PaymentResult::error( 'gpwebpay_no_recurring', 'Monthly donations use reminders.' );
	}

	/**
	 * Nothing to cancel at GP webpay.
	 *
	 * @param Subscription $subscription Subscription.
	 */
	public function cancel_subscription( Subscription $subscription ): bool {
		unset( $subscription );
		return true;
	}

	/**
	 * The next reminder uses the new amount.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Money        $amount       New amount.
	 */
	public function change_subscription_amount( Subscription $subscription, Money $amount ): bool {
		unset( $subscription, $amount );
		return true;
	}

	/**
	 * Printable ASCII (0x20-0x7E) without "|", at most $max characters.
	 *
	 * @param string $text Text.
	 * @param int    $max  Length.
	 */
	public static function ascii( string $text, int $max ): string {
		$text = function_exists( 'remove_accents' ) ? remove_accents( $text ) : $text;
		$text = (string) preg_replace( '/[^\x20-\x7B\x7D\x7E]/', '', $text );
		return substr( '' !== trim( $text ) ? $text : 'Donation', 0, $max );
	}

	/**
	 * A secret of the current mode.
	 *
	 * @param string $name merchant, provider or key_password.
	 */
	private function credential( string $name ): string {
		$value = ( $this->secret )( $this->secret_names( $this->mode )[ $name ] );
		return 'key_password' === $name ? $value : trim( $value );
	}

	/**
	 * A key of the current mode.
	 *
	 * @param string $name private_key or public_key.
	 */
	private function key( string $name ): string {
		return $this->keys->get( $this->secret_names( $this->mode )[ $name ] );
	}
}
