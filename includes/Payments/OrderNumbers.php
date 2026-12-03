<?php
/**
 * Numeric order numbers.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * Some gateways need a numeric, never repeated order number per payment
 * attempt: GP webpay ORDERNUMBER (max 15 digits, unique for every request
 * of the merchant) and ČSOB orderNo (max 10 digits). Each call hands out a
 * new number from the dcz_order_numbers sequence and remembers the donation.
 *
 * Numbers start at a base stored on first use (the Unix time then), so a
 * reinstalled plugin does not repeat numbers the gateway has already seen.
 */
interface OrderNumbers {

	/**
	 * Largest number that still fits ČSOB orderNo (10 digits).
	 */
	public const MAX = 9999999999;

	/**
	 * A new number for a payment attempt of a donation.
	 *
	 * @param int    $donation_id Donation ID.
	 * @param string $gateway     Gateway ID.
	 * @param string $now         UTC datetime.
	 * @throws \RuntimeException When no number can be allocated.
	 */
	public function next( int $donation_id, string $gateway, string $now ): int;

	/**
	 * Donation ID of a number handed out for this gateway, or null.
	 *
	 * @param int    $number  Order number.
	 * @param string $gateway Gateway ID.
	 */
	public function donation_id( int $number, string $gateway ): ?int;
}
