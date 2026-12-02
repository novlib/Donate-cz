<?php
/**
 * Plugin deactivation.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Removes scheduled tasks. Data stays (spec 18).
 */
final class Deactivator {

	/**
	 * Deactivation hook.
	 */
	public static function deactivate(): void {
		Cron::unschedule_all();
	}
}
