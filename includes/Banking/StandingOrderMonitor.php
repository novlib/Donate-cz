<?php
/**
 * Missed standing order payments.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking;

use DonateCZ\Domain\MonthlySchedule;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Payments\SubscriptionLifecycle;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * A standing order is set up by the donor in their bank, so the plugin
 * can only watch for the money (owner decision 4. 12. 2026, point 4):
 *
 * - 7 days after a due date without a payment the monthly donation is
 *   past due and the donor and the administrator get an e-mail
 *   (dcz_subscription_payment_failed with the reason standing_order_missed);
 * - after the second missed payment in a row it is cancelled
 *   (dcz_subscription_cancelled): the e-mail tells the donor to cancel
 *   the standing order in their bank and links to renewing it;
 * - any payment that arrives later makes it active again (Matcher), and
 *   one for a cancelled standing order is recorded and reported.
 */
final class StandingOrderMonitor {

	public const GRACE_DAYS = 7;
	public const MAX_MISSED = 2;
	public const REASON     = 'standing_order_missed';

	/**
	 * Constructor.
	 *
	 * @param DonationStore         $store     Subscriptions.
	 * @param SubscriptionLifecycle $lifecycle Cancelling.
	 * @param \Closure(): int       $clock     Unix time.
	 */
	public function __construct(
		private DonationStore $store,
		private SubscriptionLifecycle $lifecycle,
		private \Closure $clock,
	) {
	}

	/**
	 * Checks the standing orders whose due date passed 7 days ago.
	 *
	 * @return int Missed payments recorded.
	 */
	public function run(): int {
		$time   = ( $this->clock )();
		$now    = gmdate( 'Y-m-d H:i:s', $time );
		$cutoff = gmdate( 'Y-m-d H:i:s', $time - self::GRACE_DAYS * 86400 );
		$count  = 0;
		foreach ( $this->store->due_subscriptions( RenewalMode::BankStandingOrder, $cutoff, 50 ) as $subscription ) {
			if ( ! $subscription->status->is_running() || null === $subscription->next_payment_at ) {
				continue;
			}
			$this->missed( $subscription, $now );
			++$count;
		}
		return $count;
	}

	/**
	 * One missed payment.
	 *
	 * @param Subscription $subscription Running standing order.
	 * @param string       $now          UTC datetime.
	 */
	private function missed( Subscription $subscription, string $now ): void {
		$first = SubscriptionStatus::Active === $subscription->status;
		++$subscription->failed_attempts;
		if ( $subscription->failed_attempts >= self::MAX_MISSED ) {
			$this->lifecycle->cancelled( $subscription, self::REASON, $now );
			return;
		}
		$subscription->status          = SubscriptionStatus::PastDue;
		$subscription->next_payment_at = MonthlySchedule::add_months( (string) $subscription->next_payment_at, $subscription->day_of_month );
		$this->store->update_subscription( $subscription );
		/** This action is documented in includes/Payments/SubscriptionLifecycle.php */
		do_action( 'dcz_subscription_payment_failed', $subscription, self::REASON, $first );
	}
}
