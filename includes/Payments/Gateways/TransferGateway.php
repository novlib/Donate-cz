<?php
/**
 * Bank transfer with a QR payment.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments\Gateways;

use DonateCZ\Banking\TransferInstructions;
use DonateCZ\Banking\VariableSymbols;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Payments\Credentials;
use DonateCZ\Payments\GatewayInterface;
use DonateCZ\Payments\InvalidNotification;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\PaymentContext;
use DonateCZ\Payments\PaymentResult;
use DonateCZ\Payments\RefundResult;
use DonateCZ\Payments\ReturnResult;
use DonateCZ\Payments\StatusUnavailable;

defined( 'ABSPATH' ) || exit;

/**
 * "Bank transfer" (spec 7.10): the donation waits in awaiting_transfer
 * with a unique variable symbol and the donor gets the account, the
 * symbol, the amount and a QR payment. Nothing here changes a payment
 * state: a donation becomes paid only when a bank movement is matched or
 * an administrator marks it (no notification, no return, no status query).
 *
 * Monthly donations are standing orders with the fixed variable symbol of
 * the subscription (RenewalMode::BankStandingOrder, OPEN-QUESTIONS 17):
 * the donor sets the order up in the bank, the plugin matches every
 * payment.
 */
final class TransferGateway implements GatewayInterface {

	public const ID = 'transfer';

	/**
	 * Constructor.
	 *
	 * @param TransferInstructions $instructions Account, message and QR.
	 * @param VariableSymbols      $symbols      Variable symbol generator.
	 */
	public function __construct(
		private TransferInstructions $instructions,
		private VariableSymbols $symbols,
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
		return __( 'Bank transfer', 'donate-cz' );
	}

	/**
	 * Features: one-time and monthly (standing order). No refunds online.
	 *
	 * @return list<string>
	 */
	public function features(): array {
		return array( self::FEATURE_ONE_TIME, self::FEATURE_RECURRING, self::FEATURE_TEST_MODE );
	}

	/**
	 * Method groups.
	 *
	 * @return list<string>
	 */
	public function methods(): array {
		return array( 'transfer' );
	}

	/**
	 * The site account is set and valid.
	 */
	public function is_configured(): bool {
		return Credentials::complete( $this->credentials() );
	}

	/**
	 * The site's bank account (set on the "Bank transfer and matching" tab).
	 *
	 * @return list<array{key: string, label: string, state: string}>
	 */
	public function credentials(): array {
		return array(
			array(
				'key'   => 'transfer_settings',
				'label' => __( 'Bank account', 'donate-cz' ),
				'state' => null !== $this->instructions->default_account() ? Credentials::OK : Credentials::MISSING,
			),
		);
	}

	/**
	 * The account is set on the "Bank transfer and matching" tab.
	 *
	 * @return list<array{key: string, type: string, label: string, description: string}>
	 */
	public function settings_fields(): array {
		return array(
			array(
				'key'         => 'transfer_settings',
				'type'        => 'info',
				'label'       => __( 'Bank account', 'donate-cz' ),
				'description' => __( 'Set the account, the message for the recipient and the matching of bank movements under Settings, section "Bank transfer and matching".', 'donate-cz' ),
			),
		);
	}

	/**
	 * Standing orders matched from the bank.
	 */
	public function renewal_mode(): RenewalMode {
		return RenewalMode::BankStandingOrder;
	}

	/**
	 * A one-time transfer: new variable symbol and the instructions.
	 *
	 * @param Donation       $donation Donation.
	 * @param PaymentContext $context  Context (unused).
	 */
	public function create_payment( Donation $donation, PaymentContext $context ): PaymentResult {
		unset( $context );
		return $this->instructions_result( $donation, false );
	}

	/**
	 * A standing order: the variable symbol belongs to the subscription.
	 *
	 * @param Subscription   $subscription Subscription.
	 * @param Donation       $initial      First payment.
	 * @param PaymentContext $context      Context (unused).
	 */
	public function create_subscription( Subscription $subscription, Donation $initial, PaymentContext $context ): PaymentResult {
		unset( $subscription, $context );
		return $this->instructions_result( $initial, true );
	}

	/**
	 * Instructions with a fresh variable symbol.
	 *
	 * @param Donation $donation       Donation.
	 * @param bool     $standing_order Monthly donation.
	 */
	private function instructions_result( Donation $donation, bool $standing_order ): PaymentResult {
		if ( ! $this->is_configured() ) {
			return PaymentResult::error( 'transfer_not_configured', __( 'This payment method is not available.', 'donate-cz' ) );
		}
		try {
			$symbol = $this->symbols->next();
		} catch ( \RuntimeException $e ) {
			return PaymentResult::error( 'transfer_no_symbol', $e->getMessage() );
		}
		$data = $this->instructions->for_donation( $donation, $symbol );
		if ( null === $data ) {
			return PaymentResult::error( 'transfer_not_configured', __( 'This payment method is not available.', 'donate-cz' ) );
		}
		unset( $data['spayd'] );
		$data['standing_order'] = $standing_order;
		return PaymentResult::transfer( $data );
	}

	/**
	 * There is no gateway page to return from.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function handle_return( \WP_REST_Request $request ): ReturnResult {
		unset( $request );
		return new ReturnResult( '' );
	}

	/**
	 * Transfers have no notifications (bank movements are matched instead).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @throws InvalidNotification Always.
	 */
	public function handle_webhook( \WP_REST_Request $request ): array {
		unset( $request );
		throw new InvalidNotification( 'Bank transfers have no notifications.' );
	}

	/**
	 * No status query: the bank movements decide.
	 *
	 * @param Donation $donation Donation.
	 * @throws StatusUnavailable Always.
	 */
	public function fetch_status( Donation $donation ): NormalizedEvent {
		unset( $donation );
		throw new StatusUnavailable( 'Bank transfers have no status query.' );
	}

	/**
	 * A transfer is returned by a transfer from the bank.
	 *
	 * @param Donation $donation      Donation.
	 * @param int|null $amount_halere Amount.
	 */
	public function refund( Donation $donation, ?int $amount_halere ): RefundResult {
		unset( $donation, $amount_halere );
		return RefundResult::failed( __( 'Return a bank transfer by a transfer from your bank.', 'donate-cz' ) );
	}

	/**
	 * Not used (the donor's bank sends the standing order).
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Donation     $renewal      Renewal.
	 */
	public function charge_renewal( Subscription $subscription, Donation $renewal ): PaymentResult {
		unset( $subscription, $renewal );
		return PaymentResult::error( 'transfer_no_charge', 'Standing orders are sent by the donor\'s bank.' );
	}

	/**
	 * The donor cancels the standing order in the bank (owner decision 4. 12. 2026).
	 *
	 * @param Subscription $subscription Subscription.
	 */
	public function cancel_subscription( Subscription $subscription ): bool {
		unset( $subscription );
		return true;
	}

	/**
	 * The expected amount changes; the donor changes the standing order.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Money        $amount       New amount.
	 */
	public function change_subscription_amount( Subscription $subscription, Money $amount ): bool {
		unset( $subscription, $amount );
		return true;
	}
}
