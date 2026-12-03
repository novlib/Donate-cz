<?php
/**
 * Lock against concurrent migrations.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Mutual exclusion between simultaneous migrations.
 */
interface MigrationLock extends Lock {
}
