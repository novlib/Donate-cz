<?php
/**
 * Data a gateway needs to start a payment.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * URLs and donor details for create_payment() / create_subscription().
 */
final class PaymentContext {

	/**
	 * Constructor.
	 *
	 * @param string $return_url       Where the donor returns after paying.
	 * @param string $cancel_url       Where the donor returns after cancelling.
	 * @param string $notification_url Server-to-server notification URL.
	 * @param string $description      Payment description (campaign title).
	 * @param string $email            Donor e-mail.
	 * @param string $first_name       Donor first name.
	 * @param string $last_name        Donor last name.
	 * @param string $locale           Donor locale, e.g. "cs_CZ".
	 * @param string $method           Requested method group.
	 */
	public function __construct(
		public readonly string $return_url,
		public readonly string $cancel_url,
		public readonly string $notification_url,
		public readonly string $description,
		public readonly string $email,
		public readonly string $first_name = '',
		public readonly string $last_name = '',
		public readonly string $locale = 'cs_CZ',
		public readonly string $method = '',
	) {
	}

	/**
	 * Two-letter language for gateways ("cs", "en", ...).
	 */
	public function language(): string {
		return strtolower( substr( $this->locale, 0, 2 ) );
	}
}
