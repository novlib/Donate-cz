<?php
/**
 * The gateway offers no status query.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by fetch_status() of gateways that only report results through
 * their signed notification (Pays). Callers wait for the notification.
 */
final class StatusUnavailable extends \RuntimeException {
}
