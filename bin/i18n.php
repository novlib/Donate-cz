<?php
/**
 * Translation helper.
 *
 * Usage:
 *   php bin/i18n.php missing   Lists source strings without a cs_CZ translation (as .po entries).
 *   php bin/i18n.php compile   Compiles languages/*.po to .mo, and the strings of the admin app
 *                              to languages/donate-cz-{locale}-dcz-admin-app.json.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

require __DIR__ . '/src/class-i18n-catalog.php';

use DonateCZ\Dev\I18n_Catalog;

/**
 * Production PHP files that may contain translatable strings.
 *
 * @param string $root Repository root.
 * @return list<string>
 */
function dcz_i18n_files( string $root ): array {
	$files = array( $root . '/donate-cz.php' );
	foreach ( array( 'includes', 'templates' ) as $dir ) {
		if ( ! is_dir( $root . '/' . $dir ) ) {
			continue;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/' . $dir, FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( $file instanceof SplFileInfo && 'php' === $file->getExtension() ) {
				$files[] = $file->getPathname();
			}
		}
	}
	sort( $files );
	return $files;
}

/**
 * JavaScript sources of the admin app.
 *
 * @param string $root Repository root.
 * @return list<string>
 */
function dcz_i18n_js_files( string $root ): array {
	$files = array();
	if ( is_dir( $root . '/src/admin' ) ) {
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/src/admin', FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( $file instanceof SplFileInfo && 'js' === $file->getExtension() ) {
				$files[] = $file->getPathname();
			}
		}
	}
	sort( $files );
	return $files;
}

/**
 * Formats a string as a .po literal.
 *
 * @param string $text Text.
 */
function dcz_i18n_quote( string $text ): string {
	return '"' . addcslashes( $text, "\"\\\n" ) . '"';
}

/**
 * Runs the command.
 *
 * @param string $root    Repository root.
 * @param string $command Command name.
 * @return int Exit code.
 */
function dcz_i18n_main( string $root, string $command ): int {
	if ( 'missing' === $command ) {
		$po      = I18n_Catalog::parse_po( (string) file_get_contents( $root . '/languages/donate-cz-cs_CZ.po' ) );
		$missing = 0;
		foreach ( I18n_Catalog::extract( dcz_i18n_files( $root ), $root ) + I18n_Catalog::extract_js( dcz_i18n_js_files( $root ), $root ) as $key => $entry ) {
			if ( isset( $po[ $key ] ) && '' !== implode( '', $po[ $key ]['msgstr'] ) ) {
				continue;
			}
			++$missing;
			$out  = null === $entry['context'] ? '' : 'msgctxt ' . dcz_i18n_quote( $entry['context'] ) . "\n";
			$out .= 'msgid ' . dcz_i18n_quote( $entry['msgid'] ) . "\n";
			$out .= null === $entry['plural']
				? "msgstr \"\"\n\n"
				: 'msgid_plural ' . dcz_i18n_quote( $entry['plural'] ) . "\nmsgstr[0] \"\"\nmsgstr[1] \"\"\nmsgstr[2] \"\"\n\n";
			fwrite( STDOUT, $out );
		}
		fwrite( STDERR, $missing . " missing translation(s).\n" );
		return $missing > 0 ? 1 : 0;
	}

	if ( 'compile' === $command ) {
		$po_files = glob( $root . '/languages/*.po' );
		foreach ( false === $po_files ? array() : $po_files as $po_file ) {
			$mo_file = substr( $po_file, 0, -3 ) . '.mo';
			$entries = I18n_Catalog::parse_po( (string) file_get_contents( $po_file ) );
			file_put_contents( $mo_file, I18n_Catalog::compile_mo( $entries ) );
			fwrite( STDOUT, 'Compiled ' . basename( $mo_file ) . "\n" );
			$locale    = (string) preg_replace( '/^donate-cz-/', '', basename( $po_file, '.po' ) );
			$json_file = dirname( $po_file ) . '/donate-cz-' . $locale . '-' . I18n_Catalog::SCRIPT_HANDLE . '.json';
			file_put_contents( $json_file, I18n_Catalog::compile_json( $entries, array_keys( I18n_Catalog::extract_js( dcz_i18n_js_files( $root ), $root ) ), $locale ) );
			fwrite( STDOUT, 'Compiled ' . basename( $json_file ) . "\n" );
		}
		return 0;
	}

	fwrite( STDERR, "Usage: php bin/i18n.php missing|compile\n" );
	return 2;
}

exit( dcz_i18n_main( dirname( __DIR__ ), $argv[1] ?? '' ) );
