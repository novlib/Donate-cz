<?php
/**
 * Transport failure.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown when a request could not be completed (no HTTP response).
 */
final class HttpError extends \RuntimeException {
}
