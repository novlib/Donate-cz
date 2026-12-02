<?php
/**
 * Subscription renewal mode.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Who collects the next monthly payment (spec 8.2).
 */
enum RenewalMode: string {

	/** The gateway charges by itself (Stripe Billing, PayPal Subscriptions, GoPay). */
	case GatewayNative = 'gateway_native';

	/** The plugin calls the gateway API on the due date with a stored token. */
	case GatewayMerchantInitiated = 'gateway_merchant_initiated';

	/** The donor pays each month from an e-mailed link. */
	case Reminder = 'reminder';

	/** The donor has a bank standing order; the plugin matches each transfer. */
	case BankStandingOrder = 'bank_standing_order';
}
