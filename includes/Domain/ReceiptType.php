<?php
/**
 * Receipt types.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Single receipt (one donation) or annual summary.
 */
enum ReceiptType: string {
	case Single = 'single';
	case Annual = 'annual';
}
