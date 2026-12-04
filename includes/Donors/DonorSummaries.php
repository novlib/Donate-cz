<?php
/**
 * Stored donor totals.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Donors;

use DonateCZ\Domain\Donation;
use DonateCZ\Domain\Mode;
use DonateCZ\Repositories\DonorStore;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the donor's "total donated", "number of donations" and first and
 * last donation current (OPEN-QUESTIONS 49): recomputed for that donor
 * whenever a live donation changes state or is refunded. The donor list
 * sorts by the stored columns instead of summing every donation per page.
 * Merging donors recomputes the kept donor (DonorStore::reassign()), the
 * database migration fills existing donors once.
 */
final class DonorSummaries {

	/**
	 * Constructor.
	 *
	 * @param \Closure(): DonorStore $store Donor store (resolved when needed).
	 */
	public function __construct( private \Closure $store ) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'dcz_donation_status_changed', array( $this, 'donation_changed' ) );
		add_action( 'dcz_donation_refunded', array( $this, 'donation_changed' ) );
	}

	/**
	 * Recomputes the donor of a donation.
	 *
	 * @param Donation $donation Donation.
	 */
	public function donation_changed( Donation $donation ): void {
		if ( Mode::Live !== $donation->mode || null === $donation->donor_id || $donation->donor_id <= 0 ) {
			return;
		}
		( $this->store )()->refresh_summary( $donation->donor_id );
	}
}
