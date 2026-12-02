<?php
/**
 * Subscription entity.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Monthly donation, a row of dcz_subscriptions.
 */
final class Subscription {

	public const INTERVAL_MONTH = 'month';

	/**
	 * Internal database ID.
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
	 * Donor ID.
	 *
	 * @var int
	 */
	public int $donor_id = 0;

	/**
	 * Campaign post ID.
	 *
	 * @var int
	 */
	public int $campaign_id = 0;

	/**
	 * Monthly amount.
	 *
	 * @var Money
	 */
	public Money $amount;

	/**
	 * Billing interval; only "month" today (spec 1.1).
	 *
	 * @var string
	 */
	public string $billing_interval = self::INTERVAL_MONTH;

	/**
	 * Day of month for charges (1–31; shorter months use their last day).
	 *
	 * @var int
	 */
	public int $day_of_month = 1;

	/**
	 * Current state.
	 *
	 * @var SubscriptionStatus
	 */
	public SubscriptionStatus $status = SubscriptionStatus::Pending;

	/**
	 * Gateway ID.
	 *
	 * @var string
	 */
	public string $gateway = '';

	/**
	 * Payment method group.
	 *
	 * @var string
	 */
	public string $gateway_method = '';

	/**
	 * Subscription ID at the gateway.
	 *
	 * @var string|null
	 */
	public ?string $gateway_subscription_id = null;

	/**
	 * ID of the first payment at the gateway.
	 *
	 * @var string|null
	 */
	public ?string $gateway_initial_payment_id = null;

	/**
	 * How renewals are collected.
	 *
	 * @var RenewalMode
	 */
	public RenewalMode $mode_of_renewal = RenewalMode::GatewayNative;

	/**
	 * Fixed variable symbol for standing orders.
	 *
	 * @var string|null
	 */
	public ?string $variable_symbol = null;

	/**
	 * Number of installments (null = unlimited).
	 *
	 * @var int|null
	 */
	public ?int $installments_total = null;

	/**
	 * Installments paid so far.
	 *
	 * @var int
	 */
	public int $installments_paid = 0;

	/**
	 * Optional end date, UTC.
	 *
	 * @var string|null
	 */
	public ?string $end_at = null;

	/**
	 * Next expected payment, UTC.
	 *
	 * @var string|null
	 */
	public ?string $next_payment_at = null;

	/**
	 * Consecutive failed attempts.
	 *
	 * @var int
	 */
	public int $failed_attempts = 0;

	/**
	 * Live or test mode.
	 *
	 * @var Mode
	 */
	public Mode $mode = Mode::Test;

	/**
	 * SHA-256 hash of the management token.
	 *
	 * @var string
	 */
	public string $manage_token_hash = '';

	/**
	 * Creation time, UTC.
	 *
	 * @var string
	 */
	public string $created_at = '';

	/**
	 * Cancellation time, UTC.
	 *
	 * @var string|null
	 */
	public ?string $cancelled_at = null;

	/**
	 * Cancellation reason.
	 *
	 * @var string
	 */
	public string $cancel_reason = '';

	/**
	 * Constructor.
	 *
	 * @param Money $amount Monthly amount.
	 */
	public function __construct( Money $amount ) {
		$this->amount = $amount;
	}

	/**
	 * Builds the entity from a database row.
	 *
	 * @param array<string, mixed> $row Row from dcz_subscriptions.
	 */
	public static function from_row( array $row ): self {
		$s                             = new self( Money::of( (int) ( $row['amount'] ?? 0 ), (string) ( $row['currency'] ?? Money::DEFAULT_CURRENCY ) ) );
		$s->id                         = (int) ( $row['id'] ?? 0 );
		$s->public_id                  = (string) ( $row['public_id'] ?? '' );
		$s->donor_id                   = (int) ( $row['donor_id'] ?? 0 );
		$s->campaign_id                = (int) ( $row['campaign_id'] ?? 0 );
		$s->billing_interval           = (string) ( $row['billing_interval'] ?? self::INTERVAL_MONTH );
		$s->day_of_month               = max( 1, min( 31, (int) ( $row['day_of_month'] ?? 1 ) ) );
		$s->status                     = SubscriptionStatus::tryFrom( (string) ( $row['status'] ?? '' ) ) ?? SubscriptionStatus::Pending;
		$s->gateway                    = (string) ( $row['gateway'] ?? '' );
		$s->gateway_method             = (string) ( $row['gateway_method'] ?? '' );
		$s->gateway_subscription_id    = Row::nullable_string( $row, 'gateway_subscription_id' );
		$s->gateway_initial_payment_id = Row::nullable_string( $row, 'gateway_initial_payment_id' );
		$s->mode_of_renewal            = RenewalMode::tryFrom( (string) ( $row['mode_of_renewal'] ?? '' ) ) ?? RenewalMode::Reminder;
		$s->variable_symbol            = Row::nullable_string( $row, 'variable_symbol' );
		$s->installments_total         = Row::nullable_int( $row, 'installments_total' );
		$s->installments_paid          = (int) ( $row['installments_paid'] ?? 0 );
		$s->end_at                     = Row::nullable_string( $row, 'end_at' );
		$s->next_payment_at            = Row::nullable_string( $row, 'next_payment_at' );
		$s->failed_attempts            = (int) ( $row['failed_attempts'] ?? 0 );
		$s->mode                       = Mode::tryFrom( (string) ( $row['mode'] ?? '' ) ) ?? Mode::Test;
		$s->manage_token_hash          = (string) ( $row['manage_token_hash'] ?? '' );
		$s->created_at                 = (string) ( $row['created_at'] ?? '' );
		$s->cancelled_at               = Row::nullable_string( $row, 'cancelled_at' );
		$s->cancel_reason              = (string) ( $row['cancel_reason'] ?? '' );
		return $s;
	}

	/**
	 * Converts the entity to a database row (without the ID).
	 *
	 * @return array<string, int|string|null>
	 */
	public function to_row(): array {
		return array(
			'public_id'                  => $this->public_id,
			'donor_id'                   => $this->donor_id,
			'campaign_id'                => $this->campaign_id,
			'amount'                     => $this->amount->amount,
			'currency'                   => $this->amount->currency,
			'billing_interval'           => $this->billing_interval,
			'day_of_month'               => $this->day_of_month,
			'status'                     => $this->status->value,
			'gateway'                    => $this->gateway,
			'gateway_method'             => $this->gateway_method,
			'gateway_subscription_id'    => $this->gateway_subscription_id,
			'gateway_initial_payment_id' => $this->gateway_initial_payment_id,
			'mode_of_renewal'            => $this->mode_of_renewal->value,
			'variable_symbol'            => $this->variable_symbol,
			'installments_total'         => $this->installments_total,
			'installments_paid'          => $this->installments_paid,
			'end_at'                     => $this->end_at,
			'next_payment_at'            => $this->next_payment_at,
			'failed_attempts'            => $this->failed_attempts,
			'mode'                       => $this->mode->value,
			'manage_token_hash'          => $this->manage_token_hash,
			'created_at'                 => $this->created_at,
			'cancelled_at'               => $this->cancelled_at,
			'cancel_reason'              => $this->cancel_reason,
		);
	}
}
