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
 * Whether receipt PDFs could be downloaded from the web (OPEN-QUESTIONS
 * 104). A folder outside the web root is fine. A folder inside it is
 * tested for real: a probe file with a random content is written there,
 * fetched over HTTP and removed. When the web server ignores .htaccess
 * (nginx), the probe comes back and the check fails.
 */
final class ReceiptStorageCheck {

	/**
	 * Constructor.
	 *
	 * @param string                                      $base     Receipts folder.
	 * @param bool                                        $constant DCZ_RECEIPTS_DIR is defined.
	 * @param string                                      $web_root Directory served at $site_url (ABSPATH).
	 * @param string                                      $site_url URL of $web_root.
	 * @param \Closure(string): ?array{0: int, 1: string} $fetch HTTP status and body, null when the request failed.
	 */
	public function __construct(
		private string $base,
		private bool $constant,
		private string $web_root,
		private string $site_url,
		private \Closure $fetch
	) {
	}

	/**
	 * Status row.
	 *
	 * @return array{0: string, 1: string} Status (ok, warning, error) and message.
	 */
	public function check(): array {
		$relative = $this->inside_web_root();
		if ( null === $relative ) {
			return $this->constant
				? array( 'ok', __( 'Receipts are stored outside the web root (DCZ_RECEIPTS_DIR).', 'donate-cz' ) )
				: array( 'warning', __( 'DCZ_RECEIPTS_DIR is not set. Recommended: define it in wp-config.php with a folder outside the web root.', 'donate-cz' ) );
		}

		$reachable = $this->probe( $relative );
		if ( true === $reachable ) {
			return array( 'error', __( 'Receipt files can be downloaded from the web: the server ignores .htaccess (for example nginx). Define DCZ_RECEIPTS_DIR in wp-config.php with a folder outside the web root, or deny access to the folder in the server configuration.', 'donate-cz' ) );
		}
		if ( null === $reachable ) {
			return array( 'warning', __( 'The protection of the receipts folder could not be tested. Recommended: define DCZ_RECEIPTS_DIR in wp-config.php with a folder outside the web root.', 'donate-cz' ) );
		}
		return $this->constant
			? array( 'warning', __( 'DCZ_RECEIPTS_DIR points inside the web root. The folder is protected now, but a folder outside the web root is safer.', 'donate-cz' ) )
			: array( 'warning', __( 'DCZ_RECEIPTS_DIR is not set. The receipts folder is protected now, but a folder outside the web root (DCZ_RECEIPTS_DIR in wp-config.php) is safer.', 'donate-cz' ) );
	}

	/**
	 * Path of the folder below the web root, or null when it is outside.
	 */
	private function inside_web_root(): ?string {
		$root = self::normalize( $this->web_root );
		$base = self::normalize( $this->base );
		if ( '' === $root || ! str_starts_with( $base . '/', $root . '/' ) ) {
			return null;
		}
		return ltrim( substr( $base, strlen( $root ) ), '/' );
	}

	/**
	 * Writes, fetches and removes a probe file.
	 *
	 * @param string $relative Folder below the web root.
	 * @return bool|null True when it was downloaded, null when the test could not run.
	 */
	private function probe( string $relative ): ?bool {
		try {
			( new ReceiptFiles( $this->base ) )->protect();
		} catch ( \RuntimeException $e ) {
			return null;
		}
		$token = bin2hex( random_bytes( 16 ) );
		$name  = 'dcz-probe-' . bin2hex( random_bytes( 8 ) ) . '.txt';
		$file  = $this->base . '/' . $name;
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
	 * Absolute path with forward slashes and no trailing slash.
	 *
	 * @param string $path Path.
	 */
	private static function normalize( string $path ): string {
		$real = realpath( $path );
		return rtrim( str_replace( '\\', '/', false === $real ? $path : $real ), '/' );
	}
}
