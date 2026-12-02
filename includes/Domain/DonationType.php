<?php
/**
 * Donation type.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * One-time gift, first payment of a monthly gift, or a renewal payment.
 */
enum DonationType: string {

	case OneTime          = 'one_time';
	case RecurringInitial = 'recurring_initial';
	case RecurringRenewal = 'recurring_renewal';
}
