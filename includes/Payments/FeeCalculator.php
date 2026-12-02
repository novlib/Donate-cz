<?php
/**
 * "Donor covers the fees" calculation.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

use DonateCZ\Domain\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Grosses the donation up so that after the gateway fee (percentage of the
 * charged amount + fixed fee) the organization receives the intended amount.
 * Integer arithmetic only; rounding is always up to whole haléře, so the
 * organization never receives less than intended.
 */
final class FeeCalculator {

	/**
	 * Fee the donor adds on top of the amount.
	 *
	 * @param int $amount    Intended amount in haléře.
	 * @param int $fee_bp    Percentage fee in basis points (0–2000).
	 * @param int $fee_fixed Fixed fee in haléře.
	 * @return int Fee in haléře (0 when there is no fee).
	 * @throws \InvalidArgumentException For negative values or a fee of 100 % or more.
	 */
	public static function covered_fee( int $amount, int $fee_bp, int $fee_fixed ): int {
		if ( $amount < 0 || $fee_bp < 0 || $fee_fixed < 0 || $fee_bp >= 10000 ) {
			throw new \InvalidArgumentException( 'Invalid fee parameters.' );
		}
		if ( 0 === $fee_bp && 0 === $fee_fixed ) {
			return 0;
		}
		// total = ceil( (amount + fixed) * 10000 / (10000 - bp) ).
		$numerator   = ( $amount + $fee_fixed ) * 10000;
		$denominator = 10000 - $fee_bp;
		$total       = intdiv( $numerator + $denominator - 1, $denominator );
		$fee         = $total - $amount;
		if ( $amount + $fee > Money::MAX_AMOUNT ) {
			throw new \InvalidArgumentException( 'Amount with fees is too large.' );
		}
		return $fee;
	}
}
