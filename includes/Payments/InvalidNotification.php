<?php
/**
 * Notification authenticity failure.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by an adapter when a notification fails verification. The message
 * is for the log only and never sent back to the caller (spec 23.3).
 */
final class InvalidNotification extends \RuntimeException {
}
