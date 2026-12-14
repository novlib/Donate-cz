<?php
/**
 * Test gateway whose monthly donations are paid from a reminder e-mail.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\Domain\Donation;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Payments\GatewayInterface;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\PaymentContext;
use DonateCZ\Payments\PaymentResult;
use DonateCZ\Payments\RefundResult;
use DonateCZ\Payments\ReturnResult;

/**
 * Stands in for the add-on gateways with RenewalMode::Reminder (Pays,
 * GP webpay) in core tests: only what the form and routing ask for.
 */
final class ReminderGateway implements GatewayInterface {

	public const ID = 'reminder';

	/**
	 * @param list<array{key: string, type: string, label: string, description: string}> $fields Settings fields (e.g. key fields).
	 */
	public function __construct( private array $fields = array() ) {
	}

	public function id(): string {
		return self::ID;
	}

	public function label(): string {
		return 'Reminder gateway';
	}

	public function features(): array {
		return array( self::FEATURE_ONE_TIME, self::FEATURE_RECURRING, self::FEATURE_TEST_MODE );
	}

	public function methods(): array {
		return array( 'card', 'bank_button' );
	}

	public function is_configured(): bool {
		return true;
	}

	public function credentials(): array {
		return array();
	}

	public function settings_fields(): array {
		return $this->fields;
	}

	public function create_payment( Donation $donation, PaymentContext $context ): PaymentResult {
		throw new \LogicException( 'Not used in tests.' );
	}

	public function handle_return( \WP_REST_Request $request ): ReturnResult {
		throw new \LogicException( 'Not used in tests.' );
	}

	public function handle_webhook( \WP_REST_Request $request ): array {
		return array();
	}

	public function fetch_status( Donation $donation ): NormalizedEvent {
		throw new \LogicException( 'Not used in tests.' );
	}

	public function refund( Donation $donation, ?int $amount_halere ): RefundResult {
		throw new \LogicException( 'Not used in tests.' );
	}

	public function renewal_mode(): RenewalMode {
		return RenewalMode::Reminder;
	}

	public function create_subscription( Subscription $subscription, Donation $initial, PaymentContext $context ): PaymentResult {
		throw new \LogicException( 'Not used in tests.' );
	}

	public function charge_renewal( Subscription $subscription, Donation $renewal ): PaymentResult {
		throw new \LogicException( 'Not used in tests.' );
	}

	public function cancel_subscription( Subscription $subscription ): bool {
		return true;
	}

	public function change_subscription_amount( Subscription $subscription, Money $amount ): ?bool {
		return null;
	}
}
