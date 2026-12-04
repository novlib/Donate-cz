<?php
/**
 * Private storage of receipt PDFs.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Receipts;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Private plugin directory; WP_Filesystem may need FTP credentials, which a payment notification cannot ask for.

/**
 * PDFs live in wp-content/uploads/donate-cz/private/receipts/ (or the
 * DCZ_RECEIPTS_DIR constant, ideally outside the web root), protected by
 * .htaccess, web.config and index.php, with random names. They are only
 * read through the authorized download (never by a URL). A stored path
 * must match "YYYY/<32 hex>.pdf", so no path from the database or a
 * request can leave the directory.
 */
final class ReceiptFiles {

	public const CONSTANT = 'DCZ_RECEIPTS_DIR';

	private const PATH = '/^\d{4}\/[0-9a-f]{32}\.pdf$/D';

	private const HTACCESS = "# Donate CZ: receipts are downloaded through the plugin only.\n<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";

	private const WEB_CONFIG = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n";

	/**
	 * Constructor.
	 *
	 * @param string $base Absolute directory without a trailing slash.
	 */
	public function __construct( private string $base ) {
	}

	/**
	 * The directory WordPress would use.
	 */
	public static function wordpress_base(): string {
		if ( defined( self::CONSTANT ) && is_string( constant( self::CONSTANT ) ) && '' !== constant( self::CONSTANT ) ) {
			return rtrim( (string) constant( self::CONSTANT ), '/\\' );
		}
		$uploads = wp_upload_dir( null, false );
		return rtrim( (string) $uploads['basedir'], '/\\' ) . '/donate-cz/private/receipts';
	}

	/**
	 * Whether a stored path has the safe form.
	 *
	 * @param string $path Relative path.
	 */
	public static function valid_path( string $path ): bool {
		return 1 === preg_match( self::PATH, $path );
	}

	/**
	 * Stores a PDF under a new random name.
	 *
	 * @param string $bytes PDF.
	 * @param int    $year  Folder.
	 * @return string Relative path.
	 * @throws \RuntimeException When the file cannot be written.
	 */
	public function store( string $bytes, int $year ): string {
		if ( ! str_starts_with( $bytes, '%PDF-' ) ) {
			throw new \RuntimeException( 'Not a PDF.' );
		}
		$this->protect();
		$folder = sprintf( '%04d', $year );
		$this->directory( $this->base . '/' . $folder );
		$path = $folder . '/' . bin2hex( random_bytes( 16 ) ) . '.pdf';
		if ( false === file_put_contents( $this->base . '/' . $path, $bytes, LOCK_EX ) ) {
			throw new \RuntimeException( 'The receipt could not be written.' );
		}
		return $path;
	}

	/**
	 * Reads a stored PDF.
	 *
	 * @param string $path Relative path from the receipt.
	 * @return string|null PDF bytes, null when missing or the path is unsafe.
	 */
	public function read( string $path ): ?string {
		$file = $this->absolute( $path );
		if ( null === $file ) {
			return null;
		}
		$bytes = file_get_contents( $file );
		return is_string( $bytes ) && str_starts_with( $bytes, '%PDF-' ) ? $bytes : null;
	}

	/**
	 * Deletes a stored PDF (anonymization). Unsafe paths are ignored.
	 *
	 * @param string $path Relative path.
	 */
	public function delete( string $path ): void {
		$file = $this->absolute( $path );
		if ( null !== $file ) {
			unlink( $file );
		}
	}

	/**
	 * Absolute path of an existing file inside the directory.
	 *
	 * @param string $path Relative path.
	 */
	public function absolute( string $path ): ?string {
		if ( ! self::valid_path( $path ) ) {
			return null;
		}
		$base = realpath( $this->base );
		$file = realpath( $this->base . '/' . $path );
		if ( false === $base || false === $file || ! is_file( $file ) || ! str_starts_with( $file, $base . DIRECTORY_SEPARATOR ) ) {
			return null;
		}
		return $file;
	}

	/**
	 * Creates the directory with its protection files.
	 *
	 * @throws \RuntimeException When it cannot be created.
	 */
	public function protect(): void {
		$this->directory( $this->base );
		$files = array(
			'.htaccess'  => self::HTACCESS,
			'web.config' => self::WEB_CONFIG,
			'index.php'  => "<?php\n// Silence is golden.\n",
		);
		foreach ( $files as $name => $content ) {
			if ( ! is_file( $this->base . '/' . $name ) ) {
				file_put_contents( $this->base . '/' . $name, $content );
			}
		}
	}

	/**
	 * Removes all receipts (uninstall with data deletion only).
	 */
	public function delete_all(): void {
		if ( ! is_dir( $this->base ) ) {
			return;
		}
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->base, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $file ) {
			if ( $file instanceof \SplFileInfo ) {
				$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
			}
		}
		rmdir( $this->base );
	}

	/**
	 * Creates a directory with an index.php.
	 *
	 * @param string $dir Directory.
	 * @throws \RuntimeException When it cannot be created.
	 */
	private function directory( string $dir ): void {
		if ( ! is_dir( $dir ) && ! mkdir( $dir, 0750, true ) && ! is_dir( $dir ) ) {
			throw new \RuntimeException( 'The receipts directory could not be created.' );
		}
		if ( ! is_file( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
	}
}
