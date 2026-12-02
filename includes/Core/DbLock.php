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
	 */
	public function __construct( private \wpdb $db, string $purpose ) {
		// MySQL limits lock names to 64 characters.
		$this->name = substr( 'dcz_' . $purpose . '_' . md5( $db->prefix . DB_NAME ), 0, 64 );
	}

	/**
	 * Tries to take the lock without waiting.
	 */
	public function acquire(): bool {
		return '1' === (string) $this->db->get_var( $this->db->prepare( 'SELECT GET_LOCK(%s, 0)', $this->name ) );
	}

	/**
	 * Releases the lock.
	 */
	public function release(): void {
		$this->db->query( $this->db->prepare( 'SELECT RELEASE_LOCK(%s)', $this->name ) );
	}
}
