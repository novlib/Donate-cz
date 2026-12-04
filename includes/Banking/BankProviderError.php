<?php
/**
 * Bank provider failure.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking;

defined( 'ABSPATH' ) || exit;

/**
 * Why movements could not be downloaded. The message never contains the
 * token (it is part of the Fio URL).
 */
final class BankProviderError extends \RuntimeException {

	public const RATE_LIMITED   = 'rate_limited';
	public const INVALID_TOKEN  = 'invalid_token';
	public const TOO_MANY       = 'too_many';
	public const TOO_OLD        = 'too_old';
	public const NOT_CONFIGURED = 'not_configured';
	public const BUSY           = 'busy';
	public const UNAVAILABLE    = 'unavailable';
	public const BAD_RESPONSE   = 'bad_response';

	/**
	 * Constructor.
	 *
	 * @param string $reason      One of the class constants.
	 * @param string $message     Technical message for the log.
	 * @param int    $retry_after Seconds until the next request is allowed (RATE_LIMITED).
	 */
	public function __construct( public readonly string $reason, string $message = '', public readonly int $retry_after = 0 ) {
		parent::__construct( '' !== $message ? $message : $reason );
	}
}
