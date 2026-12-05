<?php
/**
 * Prefixes the production dependencies (Dompdf) into vendor-prefixed/.
 *
 * Usage: php bin/prefix-dependencies.php [--check]
 *
 * Runs Strauss (configured in composer.json "extra.strauss"), then fixes
 * what Strauss cannot see and trims files the plugin never uses:
 *  - php-font-lib builds class names from strings ("FontLib\\$class"),
 *    which Strauss leaves unprefixed;
 *  - the receipts use only DejaVu Sans, so DejaVu Serif and Sans Mono are
 *    removed together with their entries in installed-fonts.dist.json.
 *
 * With --check the result is compared with the committed vendor-prefixed/
 * and the script fails when they differ (used in CI).
 *
 * Strauss is pinned to 0.19.x: newer releases fail on Windows paths.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI build tool, not loaded by WordPress.

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

/**
 * Prints a message and exits.
 *
 * @param string $message Message.
 */
function dcz_prefix_fail( string $message ): never {
	fwrite( STDERR, $message . PHP_EOL );
	exit( 1 );
}

/**
 * Hashes of every file below a directory.
 *
 * @param string $dir Directory.
 * @return array<string, string> Relative path => sha256.
 */
function dcz_prefix_hashes( string $dir ): array {
	$out = array();
	if ( ! is_dir( $dir ) ) {
		return $out;
	}
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
	foreach ( $it as $file ) {
		assert( $file instanceof SplFileInfo );
		$path         = str_replace( '\\', '/', substr( $file->getPathname(), strlen( $dir ) + 1 ) );
		$content      = (string) file_get_contents( $file->getPathname() );
		$out[ $path ] = hash( 'sha256', str_replace( "\r\n", "\n", $content ) );
	}
	ksort( $out );
	return $out;
}

/**
 * Removes a directory tree.
 *
 * @param string $dir Directory.
 */
function dcz_prefix_remove( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $file ) {
		assert( $file instanceof SplFileInfo );
		$file->isDir() ? rmdir( $file->getPathname() ) : unlink( $file->getPathname() );
	}
	rmdir( $dir );
}

/**
 * Sorts the entries of Strauss's classmap by class name (byte order).
 *
 * @param string $file autoload-classmap.php.
 */
function dcz_prefix_sort_classmap( string $file ): void {
	$lines = explode( "\n", str_replace( "\r\n", "\n", (string) file_get_contents( $file ) ) );
	$open  = array_search( 'return array(', $lines, true );
	$close = array_search( ');', $lines, true );
	if ( false === $open || false === $close || $close <= $open ) {
		dcz_prefix_fail( 'Unexpected format of autoload-classmap.php: check the Strauss update.' );
	}
	$entries = array_slice( $lines, $open + 1, $close - $open - 1 );
	foreach ( $entries as $entry ) {
		if ( 1 !== preg_match( "/^   '[^']+' => \\\$strauss_src \\. '[^']+',\$/", $entry ) ) {
			dcz_prefix_fail( 'Unexpected classmap line: ' . $entry );
		}
	}
	usort( $entries, 'strcmp' );
	array_splice( $lines, $open + 1, $close - $open - 1, $entries );
	file_put_contents( $file, implode( "\n", $lines ) );
}

/**
 * Runs the build.
 *
 * @param list<string> $args Command-line arguments.
 */
function dcz_prefix_run( array $args ): void {
	$root   = dirname( __DIR__ );
	$target = $root . '/vendor-prefixed';
	$check  = in_array( '--check', $args, true );

	$before = $check ? dcz_prefix_hashes( $target ) : array();
	dcz_prefix_remove( $target );

	$strauss = $root . '/vendor/brianhenryie/strauss/bin/strauss';
	if ( ! is_file( $strauss ) ) {
		dcz_prefix_fail( 'Strauss is not installed: run composer install.' );
	}
	passthru( escapeshellarg( PHP_BINARY ) . ' -d memory_limit=1G ' . escapeshellarg( $strauss ), $status );
	if ( 0 !== $status || ! is_file( $target . '/autoload.php' ) ) {
		dcz_prefix_fail( 'Strauss failed.' );
	}

	// Strauss writes the classmap in the order the file system returns the
	// files (alphabetical on NTFS, arbitrary on ext4), so the same input gave
	// different files on Windows and on the Linux CI runner. Sort it.
	dcz_prefix_sort_classmap( $target . '/autoload-classmap.php' );

	// Dynamic class names Strauss does not rewrite.
	$fixes = array(
		'dompdf/php-font-lib/src/FontLib/Font.php' => array( '"FontLib\\\\$class"' => '"DonateCZ\\\\Vendor\\\\FontLib\\\\$class"' ),
		'dompdf/php-font-lib/src/FontLib/TrueType/File.php' => array(
			'"FontLib\\\\$type\\\\TableDirectoryEntry"' => '"DonateCZ\\\\Vendor\\\\FontLib\\\\$type\\\\TableDirectoryEntry"',
			// The font type is read from the class name, which has two more parts now.
			'return $class_parts[1];'                   => 'return $class_parts[3];',
		),
	);
	foreach ( $fixes as $file => $replacements ) {
		$path    = $target . '/' . $file;
		$content = (string) file_get_contents( $path );
		foreach ( $replacements as $from => $to ) {
			if ( 1 !== substr_count( $content, $from ) ) {
				dcz_prefix_fail( "Expected one '{$from}' in {$file}: check the Dompdf update." );
			}
			$content = str_replace( $from, $to, $content );
		}
		file_put_contents( $path, $content );
	}

	// Files Strauss does not copy: Dompdf reads its VERSION; the licences must ship with the code.
	$copies = array(
		'dompdf/dompdf/VERSION'                => 'dompdf/dompdf/VERSION',
		'dompdf/dompdf/LICENSE.LGPL'           => 'dompdf/dompdf/LICENSE.LGPL',
		'dompdf/php-font-lib/LICENSE'          => 'dompdf/php-font-lib/LICENSE',
		'dompdf/php-svg-lib/LICENSE'           => 'dompdf/php-svg-lib/LICENSE',
		'masterminds/html5/LICENSE.txt'        => 'masterminds/html5/LICENSE.txt',
		'sabberworm/php-css-parser/LICENSE'    => 'sabberworm/php-css-parser/LICENSE',
		'../licenses/DejaVu-Fonts-LICENSE.txt' => 'dompdf/dompdf/lib/fonts/LICENSE-DejaVu.txt',
	);
	foreach ( $copies as $from => $to ) {
		$source = str_starts_with( $from, '../' ) ? $root . '/' . substr( $from, 3 ) : $root . '/vendor/' . $from;
		if ( ! is_file( $source ) || ! copy( $source, $target . '/' . $to ) ) {
			dcz_prefix_fail( 'Could not copy ' . $from );
		}
	}

	// Unused fonts.
	$fonts = $target . '/dompdf/dompdf/lib/fonts';
	foreach ( array_merge( (array) glob( $fonts . '/DejaVuSerif*' ), (array) glob( $fonts . '/DejaVuSansMono*' ), (array) glob( $fonts . '/mustRead.html' ) ) as $font ) {
		unlink( (string) $font );
	}
	$installed = $fonts . '/installed-fonts.dist.json';
	$families  = json_decode( (string) file_get_contents( $installed ), true );
	if ( ! is_array( $families ) || ! isset( $families['dejavu sans'] ) ) {
		dcz_prefix_fail( 'installed-fonts.dist.json has no DejaVu Sans.' );
	}
	foreach ( array( 'dejavu serif', 'dejavu sans mono' ) as $family ) {
		unset( $families[ $family ] );
	}
	file_put_contents( $installed, json_encode( $families, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );

	// No directory listing on servers that allow it.
	$dirs = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $target, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
	foreach ( array_merge( array( $target ), array_map( 'strval', array_keys( iterator_to_array( $dirs ) ) ) ) as $dir ) {
		if ( is_dir( $dir ) && ! is_file( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		}
	}

	// Leftover references to the original namespaces.
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $target, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
		assert( $file instanceof SplFileInfo );
		if ( 'php' !== $file->getExtension() ) {
			continue;
		}
		$content = (string) file_get_contents( $file->getPathname() );
		if ( 1 === preg_match( '/["\'](?:\\\\\\\\)?(?:Dompdf|FontLib|Svg|Masterminds|Sabberworm)\\\\\\\\/', $content ) ) {
			dcz_prefix_fail( 'Unprefixed class name string in ' . $file->getPathname() );
		}
	}

	if ( $check ) {
		$after = dcz_prefix_hashes( $target );
		if ( $before !== $after ) {
			$changed = array_keys( array_diff_assoc( $after, $before ) + array_diff_assoc( $before, $after ) );
			dcz_prefix_fail( "vendor-prefixed/ is out of date. Run php bin/prefix-dependencies.php and commit the result.\n" . implode( "\n", array_slice( $changed, 0, 20 ) ) );
		}
	}
	echo "vendor-prefixed/ is ready.\n";
}

dcz_prefix_run( $argv );
