<?php
/**
 * System status check of the receipts folder.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Receipts;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Probe file in the private plugin directory.

/**
 * Where receipt PDFs are stored and whether that works (OPEN-QUESTIONS 104
 * and 174). Every result names the folder it found, so the site owner can
 * compare it with wp-config.php. In order:
 *
 * - DCZ_RECEIPTS_DIR missing: the uploads folder is used (tested below);
 * - the constant is empty or not an absolute path;
 * - PHP may not open the folder (open_basedir);
 * - the folder does not exist;
 * - PHP cannot write to it;
 * - it is inside the web root: a probe file with a random content is
 *   written there, fetched over HTTP and removed (nginx ignores .htaccess);
 * - otherwise all is fine.
 */
final class ReceiptStorageCheck {

	/**
	 * Constructor.
	 *
	 * @param string                                      $base         Receipts folder in use.
	 * @param string|null                                 $constant     Value of DCZ_RECEIPTS_DIR as PHP sees it, null when it is not defined.
	 * @param string                                      $web_root     Directory served at $site_url (ABSPATH).
	 * @param string                                      $site_url     URL of $web_root.
	 * @param \Closure(string): ?array{0: int, 1: string} $fetch        HTTP status and body, null when the request failed.
	 * @param string                                      $open_basedir The open_basedir setting of PHP ('' when unrestricted).
	 * @param list<string>                                $similar      Defined constants whose name resembles DCZ_RECEIPTS_DIR (a typo).
	 */
	public function __construct(
		private string $base,
		private ?string $constant,
		private string $web_root,
		private string $site_url,
		private \Closure $fetch,
		private string $open_basedir = '',
		private array $similar = array()
	) {
	}

	/**
	 * Status row.
	 *
	 * @return array{0: string, 1: string} Status (ok, warning, error) and message.
	 */
	public function check(): array {
		if ( null === $this->constant ) {
			return $this->without_constant();
		}

		$path = rtrim( trim( $this->constant ), '/\\' );
		if ( '' === $path ) {
			return array( 'error', __( 'DCZ_RECEIPTS_DIR is defined in wp-config.php but empty. Set it to the absolute path of a folder outside the web root.', 'donate-cz' ) );
		}
		if ( ! self::absolute( $path ) ) {
			return array(
				'error',
				/* translators: %s: folder path. */
				sprintf( __( 'DCZ_RECEIPTS_DIR must be an absolute path (starting with /), not "%s".', 'donate-cz' ), $path ),
			);
		}
		if ( ! self::allowed_by_open_basedir( $path, $this->open_basedir ) ) {
			return array(
				'error',
				/* translators: 1: folder path, 2: open_basedir setting. */
				sprintf( __( 'PHP may not open the folder %1$s: it is outside the open_basedir setting (%2$s). Add the folder to open_basedir in the hosting or PHP settings, or choose a folder inside it.', 'donate-cz' ), $path, $this->open_basedir ),
			);
		}
		if ( ! is_dir( $path ) ) {
			return array(
				'error',
				/* translators: %s: folder path. */
				sprintf( __( 'The folder %s from DCZ_RECEIPTS_DIR does not exist. Create it, or correct the path in wp-config.php.', 'donate-cz' ), $path ),
			);
		}
		if ( ! is_writable( $path ) ) {
			return array(
				'error',
				/* translators: %s: folder path. */
				sprintf( __( 'PHP cannot write to the folder %s from DCZ_RECEIPTS_DIR, so no receipt can be saved. Allow writing for the user PHP runs as.', 'donate-cz' ), $path ),
			);
		}

		$relative = $this->inside_web_root( $path );
		if ( null === $relative ) {
			return array(
				'ok',
				/* translators: %s: folder path. */
				sprintf( __( 'Receipts are stored outside the web root in %s (DCZ_RECEIPTS_DIR).', 'donate-cz' ), $path ),
			);
		}
		$reachable = $this->probe( $path, $relative );
		if ( true === $reachable ) {
			return array( 'error', $this->downloadable( $path ) );
		}
		if ( null === $reachable ) {
			return array(
				'warning',
				/* translators: %s: folder path. */
				sprintf( __( 'DCZ_RECEIPTS_DIR points inside the web root (%s) and the protection of the folder could not be tested. A folder outside the web root is safer.', 'donate-cz' ), $path ),
			);
		}
		return array(
			'warning',
			/* translators: %s: folder path. */
			sprintf( __( 'DCZ_RECEIPTS_DIR points inside the web root (%s). The folder is protected now, but a folder outside the web root is safer.', 'donate-cz' ), $path ),
		);
	}

	/**
	 * The default folder in the uploads, used while the constant is missing.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function without_constant(): array {
		$path = rtrim( $this->base, '/\\' );
		$hint = array() === $this->similar
			? ''
			/* translators: %s: constant names. */
			: ' ' . sprintf( __( 'A constant with a similar name is defined: %s. Check the spelling (upper case, RECEIPTS) and that the line is above "That\'s all, stop editing!" in wp-config.php.', 'donate-cz' ), implode( ', ', $this->similar ) );

		$relative  = $this->inside_web_root( $path );
		$reachable = null === $relative ? false : $this->probe( $path, $relative );
		if ( true === $reachable ) {
			return array( 'error', $this->downloadable( $path ) . $hint );
		}
		return array(
			'warning',
			sprintf(
				/* translators: %s: folder path. */
				__( 'DCZ_RECEIPTS_DIR is not set in wp-config.php (PHP does not see the constant), so receipts are stored in %s. Recommended: define it with a folder outside the web root.', 'donate-cz' ),
				$path
			) . $hint,
		);
	}

	/**
	 * Message for a folder whose files the web server hands out.
	 *
	 * @param string $path Folder.
	 */
	private function downloadable( string $path ): string {
		/* translators: %s: folder path. */
		return sprintf( __( 'Receipt files in %s can be downloaded from the web: the server ignores .htaccess (for example nginx). Define DCZ_RECEIPTS_DIR in wp-config.php with a folder outside the web root, or deny access to the folder in the server configuration.', 'donate-cz' ), $path );
	}

	/**
	 * Path of the folder below the web root, or null when it is outside.
	 *
	 * @param string $path Folder.
	 */
	private function inside_web_root( string $path ): ?string {
		$root = self::normalize( $this->web_root );
		$base = self::normalize( $path );
		if ( '' === $root || ! str_starts_with( $base . '/', $root . '/' ) ) {
			return null;
		}
		return ltrim( substr( $base, strlen( $root ) ), '/' );
	}

	/**
	 * Writes, fetches and removes a probe file.
	 *
	 * @param string $path     Folder.
	 * @param string $relative Folder below the web root.
	 * @return bool|null True when it was downloaded, null when the test could not run.
	 */
	private function probe( string $path, string $relative ): ?bool {
		try {
			( new ReceiptFiles( $path ) )->protect();
		} catch ( \RuntimeException $e ) {
			return null;
		}
		$token = bin2hex( random_bytes( 16 ) );
		$name  = 'dcz-probe-' . bin2hex( random_bytes( 8 ) ) . '.txt';
		$file  = $path . '/' . $name;
		if ( false === file_put_contents( $file, $token ) ) {
			return null;
		}
		try {
			$url      = rtrim( $this->site_url, '/' ) . '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $relative ) ) ) . '/' . $name;
			$response = ( $this->fetch )( $url );
		} finally {
			unlink( $file );
		}
		if ( null === $response ) {
			return null;
		}
		return 200 === $response[0] && str_contains( $response[1], $token );
	}

	/**
	 * Whether a path is absolute (Unix, or a Windows drive or share).
	 *
	 * @param string $path Path.
	 */
	public static function absolute( string $path ): bool {
		return str_starts_with( $path, '/' ) || 1 === preg_match( '#^([A-Za-z]:[\\\\/]|\\\\\\\\)#', $path );
	}

	/**
	 * Whether open_basedir lets PHP open a path. PHP compares each entry as
	 * a prefix of the path. Relative entries ("." or "tmp") depend on the
	 * current directory, so they are not judged: then the path counts as
	 * allowed and the next checks report what PHP really sees.
	 *
	 * @param string $path         Absolute path.
	 * @param string $open_basedir Setting, entries separated by PATH_SEPARATOR.
	 */
	public static function allowed_by_open_basedir( string $path, string $open_basedir ): bool {
		if ( '' === trim( $open_basedir ) ) {
			return true;
		}
		$target = str_replace( '\\', '/', $path ) . '/';
		foreach ( explode( PATH_SEPARATOR, $open_basedir ) as $entry ) {
			$entry = str_replace( '\\', '/', trim( $entry ) );
			if ( '' === $entry ) {
				continue;
			}
			if ( ! self::absolute( $entry ) || str_starts_with( $target, $entry ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Names of defined constants that look like a misspelled DCZ_RECEIPTS_DIR.
	 *
	 * @param list<string> $names Names of the user-defined constants.
	 * @return list<string>
	 */
	public static function similar_names( array $names ): array {
		$out = array();
		foreach ( $names as $name ) {
			$key = strtoupper( str_replace( '-', '_', $name ) );
			if ( ReceiptFiles::CONSTANT !== $name && ( ReceiptFiles::CONSTANT === $key || ( str_contains( $key, 'RECEIPT' ) && str_contains( $key, 'DIR' ) ) ) ) {
				$out[] = $name;
			}
		}
		return $out;
	}

	/**
	 * Absolute path with forward slashes and no trailing slash.
	 *
	 * @param string $path Path.
	 */
	private static function normalize( string $path ): string {
		$real = realpath( $path );
		return rtrim( str_replace( '\\', '/', false === $real ? $path : $real ), '/' );
	}
}
