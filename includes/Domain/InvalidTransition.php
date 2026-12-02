<?php
/**
 * Invalid state transition exception.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown when a state machine refuses a transition.
 */
final class InvalidTransition extends \DomainException {
}
