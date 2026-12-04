<?php
/**
 * Reminders and abandonment of unpaid bank transfers.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking;

use DonateCZ\Core\Logger;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * Daily job (spec 7.10, OPEN-QUESTIONS 89): a transfer still awaited after
 * the reminder time (7 days by default, 0 = off) gets one reminder e-mail;
 * after the abandonment time (14 days) it becomes abandoned. A transfer
 * that arrives later is still matched (the state machine allows
 * abandoned → paid).
 */
final class TransferScheduler {

	public const BATCH = 100;

	/**
	 * Marker in gateway_extra of a reminded donation.
	 */
	public const REMINDED = 'transfer_reminded';

	/**
	 * Constructor.
	 *
	 * @param DonationStore                     $store     Storage.
	 * @param PaymentProcessor                  $processor State changes.
	 * @param Logger                            $logger    Log.
	 * @param \Closure(): array{0: int, 1: int} $days Reminder and abandonment days.
	 * @param \Closure(): int                   $clock     Unix time.
	 */
	public function __construct(
		private DonationStore $store,
		private PaymentProcessor $processor,
		private Logger $logger,
		private \Closure $days,
		private \Closure $clock,
	) {
	}

	/**
	 * One run.
	 *
	 * @return array{abandoned: int, reminded: int}
	 */
	public function run(): array {
		$time                 = ( $this->clock )();
		[ $remind, $abandon ] = ( $this->days )();
		$abandon              = max( 1, $abandon );

		$abandoned = 0;
		foreach ( $this->store->awaiting_transfers( gmdate( 'Y-m-d H:i:s', $time - $abandon * 86400 ), self::BATCH ) as $donation ) {
			$abandoned += $this->processor->abandon( $donation->public_id ) ? 1 : 0;
		}

		$reminded = 0;
		if ( $remind > 0 && $remind < $abandon ) {
			foreach ( $this->store->awaiting_transfers( gmdate( 'Y-m-d H:i:s', $time - $remind * 86400 ), self::BATCH ) as $donation ) {
				if ( ! empty( $donation->gateway_extra[ self::REMINDED ] ) ) {
					continue;
				}
				// Mark first: a failing mailer must not send the reminder every day.
				$donation->gateway_extra[ self::REMINDED ] = gmdate( 'Y-m-d H:i:s', $time );
				$this->store->update_donation( $donation );
				$subscription = null === $donation->subscription_id ? null : $this->store->find_subscription_by_id( $donation->subscription_id );

				/**
				 * Fires when an unpaid bank transfer is reminded to the donor.
				 *
				 * @param \DonateCZ\Domain\Donation          $donation     Donation awaiting the transfer.
				 * @param \DonateCZ\Domain\Subscription|null $subscription Standing order, if any.
				 */
				do_action( 'dcz_transfer_reminder', $donation, $subscription );
				++$reminded;
			}
		}

		if ( $abandoned + $reminded > 0 ) {
			$this->logger->info(
				'payments',
				'Unpaid bank transfers processed.',
				array(
					'abandoned' => $abandoned,
					'reminded'  => $reminded,
				)
			);
		}
		return array(
			'abandoned' => $abandoned,
			'reminded'  => $reminded,
		);
	}

	/**
	 * Whether a donation is a transfer that can still be marked paid by hand.
	 *
	 * @param DonationStatus $status State.
	 */
	public static function can_mark_paid( DonationStatus $status ): bool {
		return in_array( $status, array( DonationStatus::AwaitingTransfer, DonationStatus::Abandoned ), true );
	}
}
