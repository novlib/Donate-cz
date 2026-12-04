<?php
/**
 * Resolving bank movements by hand.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking;

use DonateCZ\Campaigns\CampaignSource;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Uuid;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\Subscription;
use DonateCZ\Payments\Gateways\TransferGateway;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Repositories\BankTransactionStore;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * The administrator's actions on movements the matcher left open (owner
 * decision 4. 12. 2026, points 4 and 5): assign to a waiting transfer
 * donation or a bank standing order, accept a different amount, ignore,
 * or create a new paid donation in a campaign. Every action changes
 * state only through the payment processor and is written to the audit
 * log; a movement is resolved at most once.
 */
final class Reconciliation {

	public const OK          = 'ok';
	public const NOT_FOUND   = 'not_found';
	public const NOT_OPEN    = 'not_open';
	public const NOT_ALLOWED = 'not_allowed';
	public const AMOUNT      = 'amount';
	public const INVALID     = 'invalid';
	public const FAILED      = 'failed';

	/**
	 * Constructor.
	 *
	 * @param DonationStore        $donations    Donations, donors and subscriptions.
	 * @param BankTransactionStore $transactions Movements.
	 * @param Matcher              $matcher      Payments by movement.
	 * @param CampaignSource       $campaigns    Campaigns.
	 * @param AuditLog             $audit        Audit log.
	 * @param \Closure(): int      $clock        Unix time.
	 */
	public function __construct(
		private DonationStore $donations,
		private BankTransactionStore $transactions,
		private Matcher $matcher,
		private CampaignSource $campaigns,
		private AuditLog $audit,
		private \Closure $clock,
	) {
	}

	/**
	 * Assigns a movement to a donation or a standing order.
	 *
	 * @param int    $transaction_id Movement.
	 * @param string $target         Donation number, or a donation or monthly donation public ID.
	 * @param bool   $accept_amount  Accept an amount other than the expected one.
	 * @return string Result constant.
	 */
	public function assign( int $transaction_id, string $target, bool $accept_amount ): string {
		$tx = $this->open( $transaction_id );
		if ( ! $tx instanceof BankTransaction ) {
			return $tx;
		}
		$target = trim( $target );
		if ( 1 === preg_match( '/^\d{1,18}$/D', $target ) ) {
			$donation = $this->donations->find_donation_by_id( (int) $target );
			return null === $donation ? self::NOT_FOUND : $this->to_donation( $tx, $donation, $accept_amount, 'bank.assigned' );
		}
		if ( 1 !== preg_match( '/^[0-9a-f-]{36}$/D', strtolower( $target ) ) ) {
			return self::NOT_FOUND;
		}
		$donation = $this->donations->find_donation( strtolower( $target ) );
		if ( null !== $donation ) {
			return $this->to_donation( $tx, $donation, $accept_amount, 'bank.assigned' );
		}
		$subscription = $this->donations->find_subscription( strtolower( $target ) );
		return null === $subscription ? self::NOT_FOUND : $this->to_standing_order( $tx, $subscription, $accept_amount, 'bank.assigned' );
	}

	/**
	 * Accepts the amount of a movement the matcher held back.
	 *
	 * @param int $transaction_id Movement (amount_mismatch).
	 * @return string Result constant.
	 */
	public function accept( int $transaction_id ): string {
		$tx = $this->open( $transaction_id );
		if ( ! $tx instanceof BankTransaction ) {
			return $tx;
		}
		if ( BankTransaction::STATUS_AMOUNT_MISMATCH !== $tx->status ) {
			return self::NOT_OPEN;
		}
		if ( null !== $tx->subscription_id ) {
			$subscription = $this->donations->find_subscription_by_id( $tx->subscription_id );
			return null === $subscription ? self::NOT_FOUND : $this->to_standing_order( $tx, $subscription, true, 'bank.amount_accepted' );
		}
		$donation = null === $tx->donation_id ? null : $this->donations->find_donation_by_id( $tx->donation_id );
		return null === $donation ? self::NOT_FOUND : $this->to_donation( $tx, $donation, true, 'bank.amount_accepted' );
	}

	/**
	 * Marks a movement as not a donation.
	 *
	 * @param int $transaction_id Movement.
	 * @return string Result constant.
	 */
	public function ignore( int $transaction_id ): string {
		$tx = $this->open( $transaction_id );
		if ( ! $tx instanceof BankTransaction ) {
			return $tx;
		}
		$tx->status = BankTransaction::STATUS_IGNORED;
		$this->transactions->update( $tx );
		$this->audit->record( 'bank.ignored', 'bank_transaction', (string) $tx->id );
		return self::OK;
	}

	/**
	 * Creates a paid donation from a movement. The donor is optional: an
	 * e-mail and the address can be added later on the donation (owner
	 * decision 4. 12. 2026, point 5); without an e-mail nobody is written to.
	 *
	 * @param int                   $transaction_id Movement.
	 * @param int                   $campaign_id    Campaign.
	 * @param array<string, string> $donor          Sanitized donor fields (email, first_name, last_name).
	 * @return string Result constant.
	 */
	public function create( int $transaction_id, int $campaign_id, array $donor ): string {
		$tx = $this->open( $transaction_id );
		if ( ! $tx instanceof BankTransaction ) {
			return $tx;
		}
		if ( null === $this->campaigns->find( $campaign_id ) ) {
			return self::INVALID;
		}
		$email = $donor['email'] ?? '';
		if ( '' !== $email && ! is_email( $email ) ) {
			return self::INVALID;
		}
		$now                      = gmdate( 'Y-m-d H:i:s', ( $this->clock )() );
		$donation                 = new Donation( Money::of( $tx->amount, strtoupper( $tx->currency ) ) );
		$donation->public_id      = Uuid::v4();
		$donation->campaign_id    = $campaign_id;
		$donation->type           = DonationType::OneTime;
		$donation->status         = DonationStatus::AwaitingTransfer;
		$donation->gateway        = TransferGateway::ID;
		$donation->gateway_method = 'transfer';
		$donation->mode           = Mode::Live;
		$donation->created_at     = $now;
		$donation->gateway_extra  = array( 'created_from_bank' => (int) $tx->id );
		if ( '' !== $email ) {
			$donation->donor_id = $this->donations->find_or_create_donor(
				array(
					'email'      => $email,
					'first_name' => $donor['first_name'] ?? '',
					'last_name'  => $donor['last_name'] ?? '',
				),
				$now
			);
		}
		$donation->id = $this->donations->insert_donation( $donation );
		if ( PaymentProcessor::PROCESSED !== $this->matcher->pay( $donation, $tx ) ) {
			return self::FAILED;
		}
		$this->resolved( $tx, $donation, null, 'bank.donation_created' );
		return self::OK;
	}

	/**
	 * The movement when it is still open, otherwise the result constant.
	 *
	 * @param int $transaction_id Movement.
	 */
	private function open( int $transaction_id ): BankTransaction|string {
		$tx = $this->transactions->find( $transaction_id );
		if ( null === $tx ) {
			return self::NOT_FOUND;
		}
		return $tx->is_open() ? $tx : self::NOT_OPEN;
	}

	/**
	 * Pays a waiting transfer donation.
	 *
	 * @param BankTransaction $tx       Movement.
	 * @param Donation        $donation Donation.
	 * @param bool            $accept   Accept another amount.
	 * @param string          $action   Audit action.
	 */
	private function to_donation( BankTransaction $tx, Donation $donation, bool $accept, string $action ): string {
		if ( TransferGateway::ID !== $donation->gateway || ! $donation->status->can_transition_to( DonationStatus::Paid ) ) {
			return self::NOT_ALLOWED;
		}
		$charged = $donation->charged_amount();
		if ( strtoupper( $tx->currency ) !== $charged->currency ) {
			return self::AMOUNT;
		}
		$expected = $charged->amount;
		$original = array( $donation->amount, $donation->fee_covered_amount );
		if ( $tx->amount !== $expected ) {
			if ( ! $accept ) {
				return self::AMOUNT;
			}
			// The donation is worth what arrived; a covered fee no longer applies.
			$donation->amount             = Money::of( $tx->amount, $charged->currency );
			$donation->fee_covered_amount = 0;
			$this->donations->update_donation( $donation );
		}
		if ( PaymentProcessor::PROCESSED !== $this->matcher->pay( $donation, $tx ) ) {
			if ( $tx->amount !== $expected ) {
				// Not paid: the donation keeps its original amount.
				$current = $this->donations->find_donation_by_id( $donation->id );
				if ( null !== $current && ! $current->status->counts_as_income() ) {
					[ $current->amount, $current->fee_covered_amount ] = $original;
					$this->donations->update_donation( $current );
				}
			}
			return self::FAILED;
		}
		$this->resolved( $tx, $donation, null, $action, $expected );
		return self::OK;
	}

	/**
	 * Records a standing order instalment.
	 *
	 * @param BankTransaction $tx           Movement.
	 * @param Subscription    $subscription Monthly donation.
	 * @param bool            $accept       Accept another amount.
	 * @param string          $action       Audit action.
	 */
	private function to_standing_order( BankTransaction $tx, Subscription $subscription, bool $accept, string $action ): string {
		if ( TransferGateway::ID !== $subscription->gateway ) {
			return self::NOT_ALLOWED;
		}
		$expected = $subscription->amount->amount;
		if ( strtoupper( $tx->currency ) !== $subscription->amount->currency || ( $tx->amount !== $expected && ! $accept ) ) {
			return self::AMOUNT;
		}
		$renewal = $this->matcher->renew( $subscription, $tx, $tx->amount !== $expected );
		if ( null === $renewal ) {
			return self::FAILED;
		}
		$this->resolved( $tx, $renewal, $subscription, $action, $expected );
		if ( ! $subscription->status->is_running() ) {
			$this->matcher->late( $tx, $subscription, $renewal );
		}
		return self::OK;
	}

	/**
	 * Saves the movement as matched and audits the action.
	 *
	 * @param BankTransaction   $tx           Movement.
	 * @param Donation          $donation     Paid donation.
	 * @param Subscription|null $subscription Standing order.
	 * @param string            $action       Audit action.
	 * @param int|null          $expected     Expected amount.
	 */
	private function resolved( BankTransaction $tx, Donation $donation, ?Subscription $subscription, string $action, ?int $expected = null ): void {
		$tx->status          = BankTransaction::STATUS_MATCHED;
		$tx->donation_id     = $donation->id;
		$tx->subscription_id = null === $subscription ? $tx->subscription_id : $subscription->id;
		$tx->reason          = '';
		$this->transactions->update( $tx );
		$this->audit->record(
			$action,
			'bank_transaction',
			(string) $tx->id,
			array(
				'donation' => $donation->public_id,
				'amount'   => $tx->amount,
				'expected' => $expected,
			)
		);
	}
}
