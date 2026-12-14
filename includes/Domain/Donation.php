<?php
/**
 * Donation entity.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * One payment (one-time gift or one monthly installment), a row of dcz_donations.
 *
 * The autoincrement $id is internal only; anything public uses $public_id.
 */
final class Donation {

	/**
	 * Internal database ID (0 until stored).
	 *
	 * @var int
	 */
	public int $id = 0;

	/**
	 * Public identifier (UUID v4).
	 *
	 * @var string
	 */
	public string $public_id = '';

	/**
	 * Campaign post ID.
	 *
	 * @var int
	 */
	public int $campaign_id = 0;

	/**
	 * Donor ID.
	 *
	 * @var int|null
	 */
	public ?int $donor_id = null;

	/**
	 * Subscription ID for monthly gifts.
	 *
	 * @var int|null
	 */
	public ?int $subscription_id = null;

	/**
	 * Total charged amount (including covered fees).
	 *
	 * @var Money
	 */
	public Money $amount;

	/**
	 * Part of the amount that covers gateway fees.
	 *
	 * @var int
	 */
	public int $fee_covered_amount = 0;

	/**
	 * Current state.
	 *
	 * @var DonationStatus
	 */
	public DonationStatus $status = DonationStatus::Pending;

	/**
	 * Type of the payment.
	 *
	 * @var DonationType
	 */
	public DonationType $type = DonationType::OneTime;

	/**
	 * Gateway ID.
	 *
	 * @var string
	 */
	public string $gateway = '';

	/**
	 * Payment method group (card, bank_button, qr, paypal, transfer, ...).
	 *
	 * @var string
	 */
	public string $gateway_method = '';

	/**
	 * Payment ID at the gateway.
	 *
	 * @var string|null
	 */
	public ?string $gateway_payment_id = null;

	/**
	 * Additional gateway data.
	 *
	 * @var array<string, mixed>
	 */
	public array $gateway_extra = array();

	/**
	 * Variable symbol (10 digits) for bank transfers.
	 *
	 * @var string|null
	 */
	public ?string $variable_symbol = null;

	/**
	 * Whether the donor asked to stay anonymous in public lists.
	 *
	 * @var bool
	 */
	public bool $is_anonymous = false;

	/**
	 * Donor's message.
	 *
	 * @var string
	 */
	public string $message = '';

	/**
	 * Dedication type (in_honor, in_memory) or empty.
	 *
	 * @var string
	 */
	public string $dedication_type = '';

	/**
	 * Dedication name.
	 *
	 * @var string
	 */
	public string $dedication_name = '';

	/**
	 * Values of the custom fields of the form (M12 F7): label and value as
	 * the donor saw them, so they stay readable when the form changes.
	 *
	 * @var list<array{key: string, label: string, value: string}>
	 */
	public array $form_fields = array();

	/**
	 * Whether the donor requested a tax receipt.
	 *
	 * @var bool
	 */
	public bool $tax_receipt_requested = false;

	/**
	 * Receipt ID.
	 *
	 * @var int|null
	 */
	public ?int $receipt_id = null;

	/**
	 * Live or test mode.
	 *
	 * @var Mode
	 */
	public Mode $mode = Mode::Test;

	/**
	 * Salted hash of the donor's IP address.
	 *
	 * @var string
	 */
	public string $ip_hash = '';

	/**
	 * UTM parameters.
	 *
	 * @var array<string, string>
	 */
	public array $utm = array();

	/**
	 * Page the form was submitted from.
	 *
	 * @var int|null
	 */
	public ?int $source_page_id = null;

	/**
	 * Donor locale (cs_CZ, en_US, ...).
	 *
	 * @var string
	 */
	public string $locale = '';

	/**
	 * Creation time, UTC "Y-m-d H:i:s".
	 *
	 * @var string
	 */
	public string $created_at = '';

	/**
	 * Last update, UTC.
	 *
	 * @var string|null
	 */
	public ?string $updated_at = null;

	/**
	 * Payment time, UTC.
	 *
	 * @var string|null
	 */
	public ?string $paid_at = null;

	/**
	 * Refund time, UTC.
	 *
	 * @var string|null
	 */
	public ?string $refunded_at = null;

	/**
	 * Refunded amount in minor units.
	 *
	 * @var int
	 */
	public int $refunded_amount = 0;

	/**
	 * Why the payment failed: gateway code (OPEN-QUESTIONS 117).
	 *
	 * @var string
	 */
	public string $failure_code = '';

	/**
	 * Cleaned gateway message of a failure (no card or personal data).
	 *
	 * @var string
	 */
	public string $failure_message = '';

	/**
	 * Constructor.
	 *
	 * @param Money $amount Charged amount.
	 */
	public function __construct( Money $amount ) {
		$this->amount = $amount;
	}

	/**
	 * Amount the donor is charged: the donation plus covered fees.
	 */
	public function charged_amount(): Money {
		return $this->amount->add( Money::of( $this->fee_covered_amount, $this->amount->currency ) );
	}

	/**
	 * Builds the entity from a database row.
	 *
	 * @param array<string, mixed> $row Row from dcz_donations.
	 */
	public static function from_row( array $row ): self {
		$d                        = new self( Money::of( (int) ( $row['amount'] ?? 0 ), (string) ( $row['currency'] ?? Money::DEFAULT_CURRENCY ) ) );
		$d->id                    = (int) ( $row['id'] ?? 0 );
		$d->public_id             = (string) ( $row['public_id'] ?? '' );
		$d->campaign_id           = (int) ( $row['campaign_id'] ?? 0 );
		$d->donor_id              = Row::nullable_int( $row, 'donor_id' );
		$d->subscription_id       = Row::nullable_int( $row, 'subscription_id' );
		$d->fee_covered_amount    = (int) ( $row['fee_covered_amount'] ?? 0 );
		$d->status                = DonationStatus::tryFrom( (string) ( $row['status'] ?? '' ) ) ?? DonationStatus::Pending;
		$d->type                  = DonationType::tryFrom( (string) ( $row['type'] ?? '' ) ) ?? DonationType::OneTime;
		$d->gateway               = (string) ( $row['gateway'] ?? '' );
		$d->gateway_method        = (string) ( $row['gateway_method'] ?? '' );
		$d->gateway_payment_id    = Row::nullable_string( $row, 'gateway_payment_id' );
		$d->gateway_extra         = Row::json_array( $row, 'gateway_extra' );
		$d->variable_symbol       = Row::nullable_string( $row, 'variable_symbol' );
		$d->is_anonymous          = ! empty( $row['is_anonymous'] );
		$d->message               = (string) ( $row['message'] ?? '' );
		$d->dedication_type       = (string) ( $row['dedication_type'] ?? '' );
		$d->dedication_name       = (string) ( $row['dedication_name'] ?? '' );
		$d->form_fields           = self::form_fields_of( Row::json_array( $row, 'form_fields' ) );
		$d->tax_receipt_requested = ! empty( $row['tax_receipt_requested'] );
		$d->receipt_id            = Row::nullable_int( $row, 'receipt_id' );
		$d->mode                  = Mode::tryFrom( (string) ( $row['mode'] ?? '' ) ) ?? Mode::Test;
		$d->ip_hash               = (string) ( $row['ip_hash'] ?? '' );
		$d->utm                   = array_map( 'strval', Row::json_array( $row, 'utm' ) );
		$d->source_page_id        = Row::nullable_int( $row, 'source_page_id' );
		$d->locale                = (string) ( $row['locale'] ?? '' );
		$d->created_at            = (string) ( $row['created_at'] ?? '' );
		$d->updated_at            = Row::nullable_string( $row, 'updated_at' );
		$d->paid_at               = Row::nullable_string( $row, 'paid_at' );
		$d->refunded_at           = Row::nullable_string( $row, 'refunded_at' );
		$d->refunded_amount       = (int) ( $row['refunded_amount'] ?? 0 );
		$d->failure_code          = (string) ( $row['failure_code'] ?? '' );
		$d->failure_message       = (string) ( $row['failure_message'] ?? '' );
		return $d;
	}

	/**
	 * Converts the entity to a database row (without the ID).
	 *
	 * @return array<string, int|string|null>
	 */
	public function to_row(): array {
		return array(
			'public_id'             => $this->public_id,
			'campaign_id'           => $this->campaign_id,
			'donor_id'              => $this->donor_id,
			'subscription_id'       => $this->subscription_id,
			'amount'                => $this->amount->amount,
			'fee_covered_amount'    => $this->fee_covered_amount,
			'currency'              => $this->amount->currency,
			'status'                => $this->status->value,
			'type'                  => $this->type->value,
			'gateway'               => $this->gateway,
			'gateway_method'        => $this->gateway_method,
			'gateway_payment_id'    => $this->gateway_payment_id,
			'gateway_extra'         => Row::encode_json( $this->gateway_extra ),
			'variable_symbol'       => $this->variable_symbol,
			'is_anonymous'          => $this->is_anonymous ? 1 : 0,
			'message'               => $this->message,
			'dedication_type'       => $this->dedication_type,
			'dedication_name'       => $this->dedication_name,
			'form_fields'           => Row::encode_json( $this->form_fields ),
			'tax_receipt_requested' => $this->tax_receipt_requested ? 1 : 0,
			'receipt_id'            => $this->receipt_id,
			'mode'                  => $this->mode->value,
			'ip_hash'               => $this->ip_hash,
			'utm'                   => Row::encode_json( $this->utm ),
			'source_page_id'        => $this->source_page_id,
			'locale'                => $this->locale,
			'created_at'            => $this->created_at,
			'updated_at'            => $this->updated_at,
			'paid_at'               => $this->paid_at,
			'refunded_at'           => $this->refunded_at,
			'refunded_amount'       => $this->refunded_amount,
			'failure_code'          => $this->failure_code,
			'failure_message'       => $this->failure_message,
		);
	}

	/**
	 * Stored custom field values: well-formed entries only.
	 *
	 * @param array<mixed> $data Decoded JSON.
	 * @return list<array{key: string, label: string, value: string}>
	 */
	public static function form_fields_of( array $data ): array {
		$out = array();
		foreach ( $data as $field ) {
			if ( is_array( $field ) && is_string( $field['key'] ?? null ) && is_string( $field['label'] ?? null ) && is_string( $field['value'] ?? null ) ) {
				$out[] = array(
					'key'   => $field['key'],
					'label' => $field['label'],
					'value' => $field['value'],
				);
			}
		}
		return $out;
	}
}
