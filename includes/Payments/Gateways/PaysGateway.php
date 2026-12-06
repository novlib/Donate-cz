<?php
/**
 * Pays adapter.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments\Gateways;

use DonateCZ\Core\LazyUrl;
use DonateCZ\Core\Uuid;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Payments\Credentials;
use DonateCZ\Payments\GatewayInterface;
use DonateCZ\Payments\InvalidNotification;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\FailureReason;
use DonateCZ\Payments\PaymentContext;
use DonateCZ\Payments\PaymentResult;
use DonateCZ\Payments\RefundResult;
use DonateCZ\Payments\ReturnResult;
use DonateCZ\Rest\Param;
use DonateCZ\Payments\StatusUnavailable;

defined( 'ABSPATH' ) || exit;

/**
 * Card and bank payments through Pays (spec 7.5).
 *
 * Verified against the Pays integration manual (version 1.7, 2022-10-01):
 * the donor is sent by GET to https://www.pays.cz/paymentorder with
 * Merchant, Shop, Currency, Amount (haléře), MerchantOrderNumber (any
 * string up to 100 characters), Email, Lang and ReturnURL (must be on the
 * shop domain). The only trusted result is the background confirmation:
 * HTTPS GET with PaymentOrderID, MerchantOrderNumber, PaymentOrderStatusID
 * (1 waiting for an offline payment, 2 not realized, 3 paid), CurrencyID,
 * Amount, CurrencyBaseUnits, PaymentOrderStatusDescription and hash =
 * HMAC-MD5(PaymentOrderID + MerchantOrderNumber + PaymentOrderStatusID +
 * CurrencyID + Amount + CurrencyBaseUnits, API password). The reply is
 * HTTP 202 or 200; Pays retries 20 times. The redirects back to the shop
 * are informative only.
 *
 * Pays has no public API: no status query, no refunds (made in the Pays
 * administration) and no recurring payments, so monthly donations use
 * reminder e-mails (RenewalMode::Reminder, owner decision M5).
 */
final class PaysGateway implements GatewayInterface {

	public const ID = 'pays';

	public const PAYMENT_URL = 'https://www.pays.cz/paymentorder';

	private const LANGUAGES = array(
		'cs' => 'CS-CZ',
		'sk' => 'SK-SK',
		'de' => 'DE-DE',
	);

	/**
	 * Constructor.
	 *
	 * @param Mode                     $mode        Site payment mode.
	 * @param \Closure(string): string $secret      Secret reader (Settings::get_secret).
	 * @param string|LazyUrl           $return_url  Return route of this gateway (shown for the Pays settings).
	 * @param string|LazyUrl           $webhook_url Notification route of this gateway (shown for the Pays settings).
	 */
	public function __construct(
		private Mode $mode,
		private \Closure $secret,
		private string|LazyUrl $return_url,
		private string|LazyUrl $webhook_url,
	) {
	}

	/**
	 * Gateway ID.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Name.
	 */
	public function label(): string {
		return 'Pays';
	}

	/**
	 * Features (monthly donations by reminder).
	 *
	 * @return list<string>
	 */
	public function features(): array {
		return array( self::FEATURE_ONE_TIME, self::FEATURE_RECURRING, self::FEATURE_TEST_MODE );
	}

	/**
	 * Method groups (the donor picks the instrument on the Pays page).
	 *
	 * @return list<string>
	 */
	public function methods(): array {
		return array( 'card', 'bank_button' );
	}

	/**
	 * Names of the stored secrets of a mode.
	 *
	 * @param Mode $mode Mode.
	 * @return array{merchant: string, shop: string, password: string}
	 */
	public static function secret_names( Mode $mode ): array {
		return array(
			'merchant' => 'pays_' . $mode->value . '_merchant',
			'shop'     => 'pays_' . $mode->value . '_shop',
			'password' => 'pays_' . $mode->value . '_api_password',
		);
	}

	/**
	 * Credentials of the current mode are complete.
	 */
	public function is_configured(): bool {
		return Credentials::complete( $this->credentials() );
	}

	/**
	 * Merchant and shop IDs (digits) and the API password of the current mode.
	 *
	 * @return list<array{key: string, label: string, state: string}>
	 */
	public function credentials(): array {
		$names  = self::secret_names( $this->mode );
		$fields = $this->settings_fields();
		return array(
			Credentials::item( $fields, $names['merchant'], $this->credential( 'merchant' ), 1 === preg_match( '/^\d{1,20}$/D', $this->credential( 'merchant' ) ) ),
			Credentials::item( $fields, $names['shop'], $this->credential( 'shop' ), 1 === preg_match( '/^\d{1,20}$/D', $this->credential( 'shop' ) ) ),
			Credentials::item( $fields, $names['password'], $this->credential( 'password' ), true ),
		);
	}

	/**
	 * Fields for the gateways page, with the addresses to send to Pays.
	 *
	 * @return list<array{key: string, type: string, label: string, description: string}>
	 */
	public function settings_fields(): array {
		$fields = array(
			array(
				'key'         => 'pays_url_ok',
				'type'        => 'info',
				'label'       => __( 'Successful payment address', 'donate-cz' ),
				'description' => LazyUrl::resolve( $this->return_url ),
			),
			array(
				'key'         => 'pays_url_error',
				'type'        => 'info',
				'label'       => __( 'Failed payment address', 'donate-cz' ),
				'description' => LazyUrl::resolve( $this->return_url ),
			),
			array(
				'key'         => 'pays_url_confirm',
				'type'        => 'info',
				'label'       => __( 'Background confirmation address', 'donate-cz' ),
				'description' => LazyUrl::resolve( $this->webhook_url ),
			),
		);
		foreach ( Mode::cases() as $mode ) {
			$names    = self::secret_names( $mode );
			$is_live  = Mode::Live === $mode;
			$fields[] = array(
				'key'         => $names['merchant'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'Merchant ID (live)', 'donate-cz' ) : __( 'Merchant ID (test)', 'donate-cz' ),
				'description' => $is_live ? '' : __( 'Pays has no separate test environment: use your shop with the test payment method that Pays enables after registration.', 'donate-cz' ),
			);
			$fields[] = array(
				'key'         => $names['shop'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'Shop ID (live)', 'donate-cz' ) : __( 'Shop ID (test)', 'donate-cz' ),
				'description' => '',
			);
			$fields[] = array(
				'key'         => $names['password'],
				'type'        => 'secret',
				'label'       => $is_live ? __( 'API password (live)', 'donate-cz' ) : __( 'API password (test)', 'donate-cz' ),
				'description' => __( 'In the Pays administration under Settings, Communication addresses, API password.', 'donate-cz' ),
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
	 * Builds the Pays payment URL.
	 *
	 * @param Donation       $donation Donation.
	 * @param PaymentContext $context  URLs and donor data.
	 */
	public function create_payment( Donation $donation, PaymentContext $context ): PaymentResult {
		if ( ! $this->is_configured() || $donation->mode !== $this->mode ) {
			return PaymentResult::error( 'not_configured', 'Pays is not configured for this mode.' );
		}
		$charged = $donation->charged_amount();
		if ( ! in_array( $charged->currency, array( 'CZK', 'EUR', 'USD' ), true ) ) {
			return PaymentResult::error( 'pays_currency', 'Currency not supported by Pays.' );
		}
		$query = array(
			'Merchant'            => $this->credential( 'merchant' ),
			'Shop'                => $this->credential( 'shop' ),
			'Currency'            => $charged->currency,
			'Amount'              => (string) $charged->amount,
			'MerchantOrderNumber' => $donation->public_id,
			'Email'               => $context->email,
			'Lang'                => self::LANGUAGES[ $context->language() ] ?? 'EN-US',
			'ReturnURL'           => $context->return_url,
		);
		return PaymentResult::redirect( self::PAYMENT_URL . '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) );
	}

	/**
	 * A monthly donation starts with an ordinary payment of its first month.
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
	 * The donor came back (informative only, never a state change).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function handle_return( \WP_REST_Request $request ): ReturnResult {
		$public_id = $request->get_param( 'donation' );
		if ( ! is_string( $public_id ) || ! Uuid::is_valid( $public_id ) ) {
			$public_id = $request->get_param( 'MerchantOrderNumber' );
		}
		$public_id = is_string( $public_id ) && Uuid::is_valid( $public_id ) ? $public_id : '';
		$state     = Param::text( $request, 'PaymentOrderStatusID' );
		return new ReturnResult( $public_id, '2' === $state );
	}

	/**
	 * Verifies the signed background confirmation.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request (GET).
	 * @return list<NormalizedEvent>
	 * @throws InvalidNotification When a field is missing or the hash does not match.
	 */
	public function handle_webhook( \WP_REST_Request $request ): array {
		if ( ! $this->is_configured() ) {
			throw new InvalidNotification( 'Pays is not configured.' );
		}
		$fields = array();
		foreach ( array( 'PaymentOrderID', 'MerchantOrderNumber', 'PaymentOrderStatusID', 'CurrencyID', 'Amount', 'CurrencyBaseUnits', 'hash' ) as $name ) {
			$value = $request->get_param( $name );
			if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 100 ) {
				throw new InvalidNotification( 'Missing Pays field.' );
			}
			$fields[ $name ] = $value;
		}
		if ( ! hash_equals( self::hash( $fields, $this->credential( 'password' ) ), strtolower( $fields['hash'] ) ) ) {
			throw new InvalidNotification( 'Invalid Pays hash.' );
		}
		if ( 1 !== preg_match( '/^\d{1,20}$/D', $fields['PaymentOrderID'] ) || 1 !== preg_match( '/^\d{1,15}$/D', $fields['Amount'] ) || '100' !== $fields['CurrencyBaseUnits'] ) {
			throw new InvalidNotification( 'Unexpected Pays values.' );
		}
		$public_id = Uuid::is_valid( $fields['MerchantOrderNumber'] ) ? $fields['MerchantOrderNumber'] : null;
		$type      = match ( $fields['PaymentOrderStatusID'] ) {
			'3'     => NormalizedEvent::PAYMENT_PAID,
			'2'     => NormalizedEvent::PAYMENT_FAILED,
			'1'     => NormalizedEvent::PAYMENT_PENDING,
			default => NormalizedEvent::UNKNOWN,
		};
		return array(
			new NormalizedEvent(
				gateway: self::ID,
				event_id: 'pays:' . $fields['PaymentOrderID'] . ':' . $fields['PaymentOrderStatusID'],
				type: null === $public_id ? NormalizedEvent::UNKNOWN : $type,
				donation_public_id: $public_id,
				gateway_payment_id: $fields['PaymentOrderID'],
				amount: (int) $fields['Amount'],
				currency: strtoupper( $fields['CurrencyID'] ),
				mode: $this->mode,
				payload_hash: hash( 'sha256', implode( '|', $fields ) ),
				failure_reason: FailureReason::for_event( $type, 'pays', 'status_' . $fields['PaymentOrderStatusID'] ),
			),
		);
	}

	/**
	 * The Pays hash of a confirmation (lowercase hex).
	 *
	 * @param array<string, string> $fields   Confirmation fields.
	 * @param string                $password API password.
	 */
	public static function hash( array $fields, string $password ): string {
		$data = '';
		foreach ( array( 'PaymentOrderID', 'MerchantOrderNumber', 'PaymentOrderStatusID', 'CurrencyID', 'Amount', 'CurrencyBaseUnits' ) as $name ) {
			$data .= $fields[ $name ] ?? '';
		}
		return hash_hmac( 'md5', $data, $password );
	}

	/**
	 * Pays has no status query: the result comes only by the confirmation.
	 *
	 * @param Donation $donation Donation.
	 * @throws StatusUnavailable Always.
	 */
	public function fetch_status( Donation $donation ): NormalizedEvent {
		unset( $donation );
		throw new StatusUnavailable( 'Pays offers no status query.' );
	}

	/**
	 * Refunds are made in the Pays administration.
	 *
	 * @param Donation $donation      Donation.
	 * @param int|null $amount_halere Amount.
	 */
	public function refund( Donation $donation, ?int $amount_halere ): RefundResult {
		unset( $donation, $amount_halere );
		return RefundResult::failed( __( 'Pays has no refund interface. Refund the payment in the Pays administration.', 'donate-cz' ) );
	}

	/**
	 * Not used (reminder mode).
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Donation     $renewal      Renewal.
	 */
	public function charge_renewal( Subscription $subscription, Donation $renewal ): PaymentResult {
		unset( $subscription, $renewal );
		return PaymentResult::error( 'pays_no_recurring', 'Pays has no recurring payments.' );
	}

	/**
	 * Nothing to cancel at Pays.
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
	 * A credential of the current mode.
	 *
	 * @param string $name merchant, shop or password.
	 */
	private function credential( string $name ): string {
		return trim( ( $this->secret )( self::secret_names( $this->mode )[ $name ] ) );
	}
}
