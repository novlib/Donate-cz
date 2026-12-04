<?php
/**
 * Why a receipt cannot be issued or changed.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Receipts;

defined( 'ABSPATH' ) || exit;

/**
 * Expected refusal with a reason code for the administrator.
 */
final class ReceiptError extends \RuntimeException {

	public const ALREADY    = 'already';
	public const NOT_PAID   = 'not_paid';
	public const CAMPAIGN   = 'campaign';
	public const NO_DONOR   = 'no_donor';
	public const INCOMPLETE = 'incomplete';
	public const VOIDED     = 'voided';
	public const DISABLED   = 'disabled';

	/**
	 * Constructor.
	 *
	 * @param string $reason One of the constants.
	 */
	public function __construct( public readonly string $reason ) {
		parent::__construct( 'Receipt refused: ' . $reason );
	}
}
