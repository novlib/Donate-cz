<?php
/**
 * MySQL named lock.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * GET_LOCK()-based lock, scoped to the database and table prefix of the site.
 */
final class DbLock implements MigrationLock {

	/**
	 * Lock name.
	 *
	 * @var string
	 */
	private string $name;

	/**
	 * Constructor.
	 *
	 * @param \wpdb  $db      Database.
	 * @param string $purpose Lock purpose, e.g. "migrate".
	 * @param int    $timeout Seconds to wait for the lock (0 = do not wait).
	 */
	public function __construct( private \wpdb $db, string $purpose, private int $timeout = 0 ) {
		// MySQL limits lock names to 64 characters; hashing keeps long purposes unique.
		$this->name = 'dcz_' . md5( $purpose . '|' . $db->prefix . DB_NAME );
	}

	/**
	 * Tries to take the lock, waiting at most the configured timeout.
	 */
	public function acquire(): bool {
		return '1' === (string) $this->db->get_var( $this->db->prepare( 'SELECT GET_LOCK(%s, %d)', $this->name, $this->timeout ) );
	}

	/**
	 * Releases the lock.
	 */
	public function release(): void {
		$this->db->query( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $this->name ) );
	}
}
