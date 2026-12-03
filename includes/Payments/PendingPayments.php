<?php
/**
 * Checks payments that have no result yet.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

use DonateCZ\Core\Logger;
use DonateCZ\Http\HttpError;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * The shared pending-payments job (spec 7.9). Some gateways report the
 * result only through the donor's browser (GP webpay, ČSOB) and any
 * notification can get lost, so every few minutes pending donations older
 * than five minutes and younger than 48 hours are checked with an active
 * status query. Donations still pending after the configured time (24 hours
 * by default) are abandoned, without an e-mail to the donor.
 */
final class PendingPayments {

	/**
	 * Donations checked per run (each check is one gateway request).
	 */
	public const BATCH = 20;

	/**
	 * A payment is checked from this age on (seconds).
	 */
	public const MIN_AGE = 300;

	/**
	 * Up to this age (seconds).
	 */
	public const MAX_AGE = 172800;

	/**
	 * Constructor.
	 *
	 * @param DonationStore    $store         Storage.
	 * @param GatewayRegistry  $gateways      Gateways.
	 * @param PaymentProcessor $processor     State changes.
	 * @param Logger           $logger        Log.
	 * @param \Closure(): int  $abandon_after Hours after which a pending donation is abandoned.
	 * @param \Closure(): int  $clock         Unix time.
	 */
	public function __construct(
		private DonationStore $store,
		private GatewayRegistry $gateways,
		private PaymentProcessor $processor,
		private Logger $logger,
		private \Closure $abandon_after,
		private \Closure $clock,
	) {
	}

	/**
	 * One run: status queries, then abandonment.
	 *
	 * @return array{checked: int, abandoned: int}
	 */
	public function run(): array {
		$time = ( $this->clock )();
		return array(
			'checked'   => $this->check( $time ),
			'abandoned' => $this->abandon( $time ),
		);
	}

	/**
	 * Asks the gateways about pending payments.
	 *
	 * @param int $time Unix time.
	 */
	private function check( int $time ): int {
		$checked = 0;
		$touched = gmdate( 'Y-m-d H:i:s', $time );
		foreach ( $this->store->pending_donations( gmdate( 'Y-m-d H:i:s', $time - self::MAX_AGE ), gmdate( 'Y-m-d H:i:s', $time - self::MIN_AGE ), self::BATCH ) as $donation ) {
			$gateway = $this->gateways->get( $donation->gateway );
			if ( null === $gateway || ! $gateway->is_configured() ) {
				continue;
			}
			// Remember the check, so the next run starts with other donations.
			$donation->updated_at = $touched;
			$this->store->update_donation( $donation );
			try {
				$this->processor->process( $gateway->fetch_status( $donation ) );
				++$checked;
			} catch ( StatusUnavailable $e ) {
				// The gateway reports only by its notification (Pays).
				unset( $e );
			} catch ( HttpError | InvalidNotification $e ) {
				$this->logger->warning(
					'payments',
					'The state of a pending payment could not be checked.',
					array(
						'gateway' => $donation->gateway,
						'error'   => $e->getMessage(),
					)
				);
			} catch ( \Throwable $e ) {
				$this->logger->error(
					'payments',
					'Checking a pending payment failed.',
					array(
						'gateway' => $donation->gateway,
						'error'   => get_class( $e ) . ': ' . $e->getMessage(),
					)
				);
			}
		}
		return $checked;
	}

	/**
	 * Abandons donations nobody paid.
	 *
	 * @param int $time Unix time.
	 */
	private function abandon( int $time ): int {
		$hours     = max( 1, min( 168, ( $this->abandon_after )() ) );
		$abandoned = 0;
		foreach ( $this->store->stale_donations( gmdate( 'Y-m-d H:i:s', $time - $hours * 3600 ), self::BATCH ) as $donation ) {
			$abandoned += $this->processor->abandon( $donation->public_id ) ? 1 : 0;
		}
		return $abandoned;
	}
}
