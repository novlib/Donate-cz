<?php
/**
 * Payment gateway adapter contract.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

use DonateCZ\Domain\Donation;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;

defined( 'ABSPATH' ) || exit;

/**
 * Every gateway is an adapter behind this interface (spec 2.5). The rest of
 * the plugin knows nothing about a particular gateway.
 *
 * Rules for all adapters:
 *  - only server-to-server notifications and active status queries decide
 *    that a donation is paid, never the donor's return redirect;
 *  - notifications are verified in the adapter and normalized to
 *    NormalizedEvent; PaymentProcessor does idempotency, amount checks and
 *    state transitions;
 *  - secrets are compared with hash_equals() and never logged.
 */
interface GatewayInterface {

	public const FEATURE_ONE_TIME  = 'one_time';
	public const FEATURE_RECURRING = 'recurring';
	public const FEATURE_REFUND    = 'refund';
	public const FEATURE_INLINE    = 'inline';
	public const FEATURE_TEST_MODE = 'test_mode';

	/**
	 * Gateway ID, e.g. "stripe" (lowercase, used in webhook URLs).
	 */
	public function id(): string;

	/**
	 * Human-readable name.
	 */
	public function label(): string;

	/**
	 * Supported features (FEATURE_* constants).
	 *
	 * @return list<string>
	 */
	public function features(): array;

	/**
	 * Payment method groups: card, wallet, bank_button, qr, paypal, transfer.
	 *
	 * @return list<string>
	 */
	public function methods(): array;

	/**
	 * Whether credentials for the current mode are complete: every item of
	 * credentials() is "ok" (Credentials::complete()).
	 */
	public function is_configured(): bool;

	/**
	 * Credentials the current mode needs, stored or from a wp-config.php
	 * constant (the constant wins), each with its state: "ok", "missing" or
	 * "invalid" (set, but not in the expected format). Values are never
	 * returned.
	 *
	 * @return list<array{key: string, label: string, state: string}>
	 */
	public function credentials(): array;

	/**
	 * Settings fields for automatic rendering.
	 *
	 * Supported types: "secret" (stored encrypted, see GatewaysPage). Keys
	 * must start with the gateway ID and an underscore.
	 *
	 * @return list<array{key: string, type: string, label: string, description: string}>
	 */
	public function settings_fields(): array;

	/**
	 * Starts a payment (redirect URL, inline data or an error).
	 *
	 * @param Donation       $donation Stored donation.
	 * @param PaymentContext $context  URLs and donor data.
	 */
	public function create_payment( Donation $donation, PaymentContext $context ): PaymentResult;

	/**
	 * Handles the donor returning from the gateway. Never a source of truth.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function handle_return( \WP_REST_Request $request ): ReturnResult;

	/**
	 * Verifies and normalizes a notification.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return list<NormalizedEvent>
	 * @throws InvalidNotification When authenticity cannot be verified.
	 */
	public function handle_webhook( \WP_REST_Request $request ): array;

	/**
	 * Asks the gateway for the current state of a payment.
	 *
	 * @param Donation $donation Donation with a gateway payment ID.
	 */
	public function fetch_status( Donation $donation ): NormalizedEvent;

	/**
	 * Refunds a payment fully (null) or partially.
	 *
	 * @param Donation $donation      Paid donation.
	 * @param int|null $amount_halere Amount to refund or null for the rest.
	 */
	public function refund( Donation $donation, ?int $amount_halere ): RefundResult;

	/**
	 * Who collects the monthly payments (spec 8.2). Only asked of gateways
	 * with FEATURE_RECURRING.
	 */
	public function renewal_mode(): RenewalMode;

	/**
	 * Starts a monthly donation: the donor pays the first instalment
	 * ($initial) and authorizes the following ones.
	 *
	 * @param Subscription   $subscription Stored subscription.
	 * @param Donation       $initial      Stored first payment (type recurring_initial).
	 * @param PaymentContext $context      URLs and donor data.
	 */
	public function create_subscription( Subscription $subscription, Donation $initial, PaymentContext $context ): PaymentResult;

	/**
	 * Charges one renewal without the donor (RenewalMode::GatewayMerchantInitiated).
	 * The result only starts the payment: its state arrives as a verified
	 * notification or status query like any other payment.
	 *
	 * @param Subscription $subscription Running subscription.
	 * @param Donation     $renewal      Stored pending renewal (type recurring_renewal).
	 */
	public function charge_renewal( Subscription $subscription, Donation $renewal ): PaymentResult;

	/**
	 * Cancels a monthly donation at the gateway, so no further payment is
	 * taken. Returns false when the gateway refused or could not be reached.
	 *
	 * @param Subscription $subscription Subscription.
	 */
	public function cancel_subscription( Subscription $subscription ): bool;

	/**
	 * Changes the monthly amount from the next payment on, without asking
	 * the donor again. Returns true when the gateway accepted it (or the
	 * plugin charges the amount itself), false when it failed, and null
	 * when the gateway cannot do it: the plugin then starts a new monthly
	 * donation that replaces this one.
	 *
	 * @param Subscription $subscription Running subscription.
	 * @param Money        $amount       New monthly amount.
	 */
	public function change_subscription_amount( Subscription $subscription, Money $amount ): ?bool;
}
