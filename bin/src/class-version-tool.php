<?php
/**
 * Version consistency checks and version bumping for the repository.
 *
 * Development tool only, never shipped in the release ZIP.
 *
 * @package Donate_Cz
 */

declare(strict_types=1);

namespace DonateCZ\Dev;

/**
 * Reads, checks and updates every place that carries the plugin version.
 *
 * The plugin header "Version:" in donate-cz.php is the single source of truth.
 */
final class Version_Tool {

	/**
	 * Semantic Versioning 2.0 (without build metadata, which tags do not use).
	 */
	public const SEMVER_PATTERN = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-((?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*))?$/D';

	/**
	 * Repository root directory.
	 *
	 * @var string
	 */
	private string $root;

	/**
	 * Constructor.
	 *
	 * @param string $root Repository root directory.
	 */
	public function __construct( string $root ) {
		$this->root = rtrim( $root, '/\\' );
	}

	/**
	 * Whether a string is a valid semantic version.
	 *
	 * @param string $version Version string.
	 */
	public static function is_valid( string $version ): bool {
		return 1 === preg_match( self::SEMVER_PATTERN, $version );
	}

	/**
	 * Reads the version from every known location.
	 *
	 * Missing optional files are skipped; a location whose file exists but whose
	 * version cannot be read is reported as an empty string.
	 *
	 * @return array<string, string> Location label => version.
	 */
	public function read_all(): array {
		$versions = array();

		$main = $this->read( 'donate-cz.php' );
		if ( null !== $main ) {
			$versions['donate-cz.php (Version header)'] = self::match( '/^[ \t\/*#@]*Version:[ \t]*(\S+)[ \t]*$/m', $main );
			$versions['donate-cz.php (DCZ_VERSION)']    = self::match( "/define\(\s*'DCZ_VERSION'\s*,\s*'([^']*)'\s*\)/", $main );
		}

		$readme = $this->read( 'readme.txt' );
		if ( null !== $readme ) {
			$versions['readme.txt (Stable tag)'] = self::match( '/^Stable tag:[ \t]*(\S+)[ \t]*$/mi', $readme );
		}

		foreach ( array( 'composer.json', 'package.json' ) as $file ) {
			$json = $this->read_json( $file );
			if ( null !== $json ) {
				$versions[ $file ] = isset( $json['version'] ) && is_string( $json['version'] ) ? $json['version'] : '';
			}
		}

		$lock = $this->read_json( 'package-lock.json' );
		if ( null !== $lock ) {
			$versions['package-lock.json'] = isset( $lock['version'] ) && is_string( $lock['version'] ) ? $lock['version'] : '';
			if ( isset( $lock['packages'][''] ) && is_array( $lock['packages'][''] ) ) {
				$root_package                             = $lock['packages'][''];
				$versions['package-lock.json (packages)'] = isset( $root_package['version'] ) && is_string( $root_package['version'] ) ? $root_package['version'] : '';
			}
		}

		return $versions;
	}

	/**
	 * Checks that every location carries the same, valid version.
	 *
	 * @param string|null $tag Optional Git tag (e.g. "v1.2.3") that must match too,
	 *                         and whose version must have a CHANGELOG.md section.
	 * @return list<string> Error messages; empty when everything matches.
	 */
	public function check( ?string $tag = null ): array {
		$errors   = array();
		$versions = $this->read_all();

		if ( ! isset( $versions['donate-cz.php (Version header)'] ) ) {
			return array( 'donate-cz.php not found.' );
		}

		$expected = $versions['donate-cz.php (Version header)'];
		if ( ! self::is_valid( $expected ) ) {
			$errors[] = sprintf( 'Plugin header version "%s" is not a valid semantic version.', $expected );
		}

		foreach ( $versions as $location => $version ) {
			if ( $version !== $expected ) {
				$errors[] = sprintf( '%s has version "%s", expected "%s".', $location, $version, $expected );
			}
		}

		if ( null !== $tag ) {
			if ( 'v' . $expected !== $tag ) {
				$errors[] = sprintf( 'Tag "%s" does not match plugin version "%s".', $tag, $expected );
			}
			$changelog = $this->read( 'CHANGELOG.md' );
			if ( null === $changelog || 1 !== preg_match( '/^## \[' . preg_quote( $expected, '/' ) . '\]/m', $changelog ) ) {
				$errors[] = sprintf( 'CHANGELOG.md has no "## [%s]" section.', $expected );
			}
		}

		return $errors;
	}

	/**
	 * Sets a new version everywhere and opens its CHANGELOG.md section.
	 *
	 * @param string $new_version New semantic version.
	 * @param string $date        Release date (Y-m-d) for the changelog heading.
	 * @return list<string> Files that were changed.
	 * @throws \InvalidArgumentException When the version is invalid or not newer.
	 * @throws \RuntimeException When a file cannot be updated.
	 */
	public function bump( string $new_version, string $date ): array {
		if ( ! self::is_valid( $new_version ) ) {
			throw new \InvalidArgumentException( sprintf( '"%s" is not a valid semantic version.', $new_version ) );
		}
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			throw new \InvalidArgumentException( sprintf( '"%s" is not a Y-m-d date.', $date ) );
		}

		$versions = $this->read_all();
		$current  = $versions['donate-cz.php (Version header)'] ?? '';
		if ( ! self::is_valid( $current ) ) {
			throw new \RuntimeException( 'Cannot read the current plugin version from donate-cz.php.' );
		}
		if ( ! version_compare( $new_version, $current, '>' ) ) {
			throw new \InvalidArgumentException( sprintf( 'New version "%s" must be greater than the current version "%s".', $new_version, $current ) );
		}

		$changed = array();

		$this->replace(
			'donate-cz.php',
			array(
				'/^([ \t\/*#@]*Version:[ \t]*)\S+/m' => '${1}' . $new_version,
				"/(define\(\s*'DCZ_VERSION'\s*,\s*')[^']*('\s*\))/" => '${1}' . $new_version . '${2}',
			),
			$changed
		);
		$this->replace( 'readme.txt', array( '/^(Stable tag:[ \t]*)\S+/mi' => '${1}' . $new_version ), $changed, true );

		foreach ( array( 'composer.json', 'package.json' ) as $file ) {
			$this->replace( $file, array( '/^(\s{2}"version":\s*")[^"]*(")/m' => '${1}' . $new_version . '${2}' ), $changed, true );
		}
		// package-lock.json carries the version twice: at the top and under packages[""].
		$this->replace( 'package-lock.json', array( '/^(\s{2}"version":\s*")[^"]*(")/m' => '${1}' . $new_version . '${2}' ), $changed, true );
		$this->replace( 'package-lock.json', array( '/("":\s*\{[^{}]*?"version":\s*")[^"]*(")/s' => '${1}' . $new_version . '${2}' ), $changed, true );

		$this->bump_changelog( $current, $new_version, $date, $changed );

		return array_values( array_unique( $changed ) );
	}

	/**
	 * Inserts the release heading under [Unreleased] and updates compare links.
	 *
	 * @param string   $current     Current version.
	 * @param string   $new_version New version.
	 * @param string   $date        Release date.
	 * @param string[] $changed     Changed files, appended to.
	 * @throws \RuntimeException When CHANGELOG.md has no [Unreleased] section.
	 */
	private function bump_changelog( string $current, string $new_version, string $date, array &$changed ): void {
		$content = $this->read( 'CHANGELOG.md' );
		if ( null === $content ) {
			return;
		}
		if ( 1 === preg_match( '/^## \[' . preg_quote( $new_version, '/' ) . '\]/m', $content ) ) {
			return;
		}
		if ( 1 !== preg_match( '/^## \[Unreleased\][ \t]*$/m', $content ) ) {
			throw new \RuntimeException( 'CHANGELOG.md has no "## [Unreleased]" section.' );
		}

		$content = (string) preg_replace(
			'/^## \[Unreleased\][ \t]*$/m',
			"## [Unreleased]\n\n## [" . $new_version . '] - ' . $date,
			$content,
			1
		);

		$unreleased_link = '/^\[Unreleased\]:[ \t]*(\S+)\/compare\/v' . preg_quote( $current, '/' ) . '\.\.\.HEAD[ \t]*$/m';
		if ( 1 === preg_match( $unreleased_link, $content, $m ) ) {
			$base    = $m[1];
			$content = (string) preg_replace(
				$unreleased_link,
				'[Unreleased]: ' . $base . '/compare/v' . $new_version . "...HEAD\n[" . $new_version . ']: ' . $base . '/compare/v' . $current . '...v' . $new_version,
				$content,
				1
			);
		}

		$this->write( 'CHANGELOG.md', $content );
		$changed[] = 'CHANGELOG.md';
	}

	/**
	 * Applies regex replacements to a file.
	 *
	 * @param string                $file     Path relative to the root.
	 * @param array<string, string> $patterns Pattern => replacement.
	 * @param string[]              $changed  Changed files, appended to.
	 * @param bool                  $optional Skip silently when the file does not exist.
	 * @throws \RuntimeException When a required file or pattern is missing.
	 */
	private function replace( string $file, array $patterns, array &$changed, bool $optional = false ): void {
		$content = $this->read( $file );
		if ( null === $content ) {
			if ( $optional ) {
				return;
			}
			throw new \RuntimeException( sprintf( '%s not found.', $file ) );
		}

		$updated = $content;
		foreach ( $patterns as $pattern => $replacement ) {
			$count   = 0;
			$updated = (string) preg_replace( $pattern, $replacement, $updated, 1, $count );
			if ( 0 === $count && ! $optional ) {
				throw new \RuntimeException( sprintf( 'Version pattern not found in %s.', $file ) );
			}
		}

		if ( $updated !== $content ) {
			$this->write( $file, $updated );
			$changed[] = $file;
		}
	}

	/**
	 * Returns the first capture group of a pattern, or an empty string.
	 *
	 * @param string $pattern Regex with one capture group.
	 * @param string $subject Text to search.
	 */
	private static function match( string $pattern, string $subject ): string {
		return 1 === preg_match( $pattern, $subject, $m ) ? $m[1] : '';
	}

	/**
	 * Reads a file relative to the root.
	 *
	 * @param string $file Relative path.
	 * @return string|null Null when the file does not exist.
	 */
	private function read( string $file ): ?string {
		$path = $this->root . '/' . $file;
		if ( ! is_file( $path ) ) {
			return null;
		}
		$content = file_get_contents( $path );
		return false === $content ? null : $content;
	}

	/**
	 * Reads and decodes a JSON file relative to the root.
	 *
	 * @param string $file Relative path.
	 * @return array<mixed>|null Null when missing; empty array when invalid.
	 */
	private function read_json( string $file ): ?array {
		$content = $this->read( $file );
		if ( null === $content ) {
			return null;
		}
		$data = json_decode( $content, true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Writes a file relative to the root.
	 *
	 * @param string $file    Relative path.
	 * @param string $content New content.
	 * @throws \RuntimeException When the file cannot be written.
	 */
	private function write( string $file, string $content ): void {
		if ( false === file_put_contents( $this->root . '/' . $file, $content ) ) {
			throw new \RuntimeException( sprintf( 'Cannot write %s.', $file ) );
		}
	}
}
