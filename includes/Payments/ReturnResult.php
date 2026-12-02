<?php
/**
 * Result of the donor returning from a gateway.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * Identifies the donation only. It deliberately carries no payment state:
 * the caller must confirm the state with fetch_status() (spec 2.5, 23.3).
 */
final class ReturnResult {

	/**
	 * Constructor.
	 *
	 * @param string $donation_public_id Public ID of the donation, or empty when unknown.
	 * @param bool   $cancelled_by_donor The donor pressed "cancel" (informational only).
	 */
	public function __construct(
		public readonly string $donation_public_id,
		public readonly bool $cancelled_by_donor = false,
	) {
	}
}
