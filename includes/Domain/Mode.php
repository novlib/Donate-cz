<?php
/**
 * Payment mode.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Live or test mode. A test notification must never change a live donation
 * and vice versa (spec 23.3).
 */
enum Mode: string {

	case Live = 'live';
	case Test = 'test';
}
