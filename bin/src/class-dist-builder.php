<?php
/**
 * Builds and verifies the production release ZIP.
 *
 * Development tool only, never shipped in the release ZIP.
 *
 * @package Donate_Cz
 */

declare(strict_types=1);

namespace DonateCZ\Dev;

/**
 * Packs the plugin into "donate-cz/" inside a ZIP, honouring .distignore.
 */
final class Dist_Builder {

	/**
	 * Directory name inside the ZIP.
	 */
	public const SLUG = 'donate-cz';

	/**
	 * Patterns that are never packaged, whatever .distignore says.
	 * A safety net against leaking secrets or development files.
	 */
	public const ALWAYS_EXCLUDED = array(
		'.*',
		'.git',
		'.git/',
		'.github/',
		'.githooks/',
		'.claude/',
		'.env',
		'.env.*',
		'*.pem',
		'*.key',
		'*.p12',
		'*.pfx',
		'auth.json',
		'wp-config.php',
		'node_modules/',
		'tests/',
		'bin/',
		'build/',
		'dist/',
		'CLAUDE.md',
		'docs/',
		'*.zip',
	);

	/**
	 * Files that must exist in a valid package (relative to the slug directory).
	 */
	public const REQUIRED_FILES = array( 'donate-cz.php', 'readme.txt', 'LICENSE', 'uninstall.php', 'index.php' );

	/**
	 * Repository root directory.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * Exclusion patterns.
	 *
	 * @var list<string>
	 */
	private array $patterns;

	/**
	 * Constructor.
	 *
	 * @param string $root Repository root directory.
	 */
	public function __construct( string $root ) {
		$this->root     = rtrim( str_replace( '\\', '/', $root ), '/' );
		$this->patterns = array_values( array_unique( array_merge( self::ALWAYS_EXCLUDED, $this->read_distignore() ) ) );
	}

	/**
	 * Lists the files that go into the package, sorted.
	 *
	 * @return list<string> Paths relative to the root, with forward slashes.
	 */
	public function files(): array {
		$files = array();
		$this->collect( '', $files );
		sort( $files, SORT_STRING );
		return $files;
	}

	/**
	 * Whether a relative path is excluded from the package.
	 *
	 * Pattern rules (a subset of .gitignore syntax):
	 * - "name/" matches a directory with that name at any depth,
	 * - "/path" is anchored to the repository root,
	 * - patterns without a slash match the base name at any depth,
	 * - other patterns match the full relative path; "*" and "?" are globs.
	 *
	 * @param string $relative Path relative to the root (forward slashes).
	 * @param bool   $is_dir   Whether the path is a directory.
	 */
	public function is_excluded( string $relative, bool $is_dir ): bool {
		$base = basename( $relative );

		foreach ( $this->patterns as $pattern ) {
			$dir_only = str_ends_with( $pattern, '/' );
			$pattern  = rtrim( $pattern, '/' );
			if ( '' === $pattern || ( $dir_only && ! $is_dir ) ) {
				continue;
			}

			if ( str_starts_with( $pattern, '/' ) ) {
				if ( fnmatch( ltrim( $pattern, '/' ), $relative, FNM_PATHNAME ) ) {
					return true;
				}
				continue;
			}

			if ( ! str_contains( $pattern, '/' ) ) {
				if ( fnmatch( $pattern, $base ) ) {
					return true;
				}
				continue;
			}

			if ( fnmatch( $pattern, $relative, FNM_PATHNAME ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Builds the ZIP.
	 *
	 * The archive is reproducible: entries are sorted and carry a fixed time.
	 *
	 * @param string $zip_path Output file; overwritten if it exists.
	 * @param int    $mtime    Timestamp stored for every entry.
	 * @return list<string> Packaged files (relative to the root).
	 * @throws \RuntimeException When the ZIP cannot be written or a required file is missing.
	 */
	public function build( string $zip_path, int $mtime = 315532800 ): array {
		$files = $this->files();

		foreach ( self::REQUIRED_FILES as $required ) {
			if ( ! in_array( $required, $files, true ) ) {
				throw new \RuntimeException( sprintf( 'Required file %s is missing or excluded.', $required ) );
			}
		}

		if ( is_file( $zip_path ) && ! unlink( $zip_path ) ) {
			throw new \RuntimeException( sprintf( 'Cannot overwrite %s.', $zip_path ) );
		}

		$zip = new \ZipArchive();
		if ( true !== $zip->open( $zip_path, \ZipArchive::CREATE | \ZipArchive::EXCL ) ) {
			throw new \RuntimeException( sprintf( 'Cannot create %s.', $zip_path ) );
		}

		$directories = array();
		foreach ( $files as $file ) {
			$parts = explode( '/', $file );
			array_pop( $parts );
			$dir = self::SLUG;
			foreach ( $parts as $part ) {
				$dir                .= '/' . $part;
				$directories[ $dir ] = true;
			}
		}
		$directories = array_merge( array( self::SLUG => true ), $directories );
		ksort( $directories, SORT_STRING );

		foreach ( array_keys( $directories ) as $dir ) {
			$zip->addEmptyDir( $dir );
			$zip->setMtimeName( $dir . '/', $mtime );
		}

		foreach ( $files as $file ) {
			$name = self::SLUG . '/' . $file;
			$zip->addFile( $this->root . '/' . $file, $name );
			$zip->setMtimeName( $name, $mtime );
			$zip->setExternalAttributesName( $name, \ZipArchive::OPSYS_UNIX, 0100644 << 16 );
		}

		if ( ! $zip->close() ) {
			throw new \RuntimeException( sprintf( 'Cannot write %s.', $zip_path ) );
		}

		return $files;
	}

	/**
	 * Verifies a built package.
	 *
	 * @param string $zip_path ZIP to verify.
	 * @return list<string> Error messages; empty when the package is valid.
	 */
	public function verify( string $zip_path ): array {
		$zip = new \ZipArchive();
		if ( true !== $zip->open( $zip_path, \ZipArchive::RDONLY ) ) {
			return array( sprintf( 'Cannot open %s.', $zip_path ) );
		}

		$errors = array();
		$names  = array();
		$count  = $zip->count();
		for ( $i = 0; $i < $count; $i++ ) {
			$name = $zip->getNameIndex( $i );
			if ( false !== $name ) {
				$names[] = $name;
			}
		}
		$zip->close();

		foreach ( $names as $name ) {
			if ( ! str_starts_with( $name, self::SLUG . '/' ) ) {
				$errors[] = sprintf( 'Entry outside the %s/ directory: %s', self::SLUG, $name );
				continue;
			}
			if ( str_contains( $name, '..' ) || str_contains( $name, '\\' ) ) {
				$errors[] = sprintf( 'Unsafe entry name: %s', $name );
				continue;
			}

			$relative = substr( $name, strlen( self::SLUG ) + 1 );
			if ( '' === $relative ) {
				continue;
			}
			$is_dir   = str_ends_with( $relative, '/' );
			$relative = rtrim( $relative, '/' );

			// Check every ancestor too: "tests/x.php" is excluded because of "tests/".
			$parts = explode( '/', $relative );
			$path  = '';
			foreach ( $parts as $index => $part ) {
				$path        = '' === $path ? $part : $path . '/' . $part;
				$is_last     = count( $parts ) - 1 === $index;
				$part_is_dir = ! $is_last || $is_dir;
				if ( $this->is_excluded( $path, $part_is_dir ) ) {
					$errors[] = sprintf( 'Development or secret file in package: %s', $name );
					break;
				}
			}
		}

		foreach ( self::REQUIRED_FILES as $required ) {
			if ( ! in_array( self::SLUG . '/' . $required, $names, true ) ) {
				$errors[] = sprintf( 'Required file missing from package: %s', $required );
			}
		}

		return $errors;
	}

	/**
	 * Recursively collects packaged files.
	 *
	 * @param string   $relative Directory relative to the root ('' for the root).
	 * @param string[] $files    Collected files, appended to.
	 * @throws \RuntimeException When a directory cannot be read.
	 */
	private function collect( string $relative, array &$files ): void {
		$dir     = '' === $relative ? $this->root : $this->root . '/' . $relative;
		$entries = scandir( $dir );
		if ( false === $entries ) {
			throw new \RuntimeException( sprintf( 'Cannot read directory %s.', $dir ) );
		}

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = '' === $relative ? $entry : $relative . '/' . $entry;
			$full = $this->root . '/' . $path;

			// Never follow symlinks: they could point outside the repository.
			if ( is_link( $full ) ) {
				continue;
			}

			$is_dir = is_dir( $full );
			if ( $this->is_excluded( $path, $is_dir ) ) {
				continue;
			}

			if ( $is_dir ) {
				$this->collect( $path, $files );
			} else {
				$files[] = $path;
			}
		}
	}

	/**
	 * Reads .distignore patterns.
	 *
	 * @return list<string>
	 */
	private function read_distignore(): array {
		$path = $this->root . '/.distignore';
		if ( ! is_file( $path ) ) {
			return array();
		}
		$lines = file( $path, FILE_IGNORE_NEW_LINES );
		if ( false === $lines ) {
			return array();
		}

		$patterns = array();
		foreach ( $lines as $line ) {
			$line = trim( $line );
			if ( '' === $line || str_starts_with( $line, '#' ) ) {
				continue;
			}
			$patterns[] = $line;
		}
		return $patterns;
	}
}
