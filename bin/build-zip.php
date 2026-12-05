<?php
/**
 * Builds the production ZIP (donate-cz/ inside) and verifies its content.
 *
 * Usage: php bin/build-zip.php [output.zip]
 * Default output: build/donate-cz-<version>.zip
 *
 * @package Donate_Cz
 */

declare(strict_types=1);

require __DIR__ . '/src/class-dist-builder.php';
require __DIR__ . '/src/class-version-tool.php';

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$dcz_root     = dirname( __DIR__ );
$dcz_versions = ( new DonateCZ\Dev\Version_Tool( $dcz_root ) )->read_all();
$dcz_version  = $dcz_versions['donate-cz.php (Version header)'] ?? '';
if ( ! DonateCZ\Dev\Version_Tool::is_valid( $dcz_version ) ) {
	fwrite( STDERR, "ERROR: cannot read the plugin version.\n" );
	exit( 1 );
}

$dcz_output = $argv[1] ?? $dcz_root . '/build/donate-cz-' . $dcz_version . '.zip';
$dcz_dir    = dirname( $dcz_output );
if ( ! is_dir( $dcz_dir ) && ! mkdir( $dcz_dir, 0755, true ) ) {
	fwrite( STDERR, 'ERROR: cannot create ' . $dcz_dir . "\n" );
	exit( 1 );
}

// The admin app is built, not committed (OPEN-QUESTIONS 146): no package without it.
foreach ( array( 'assets/app/admin.js', 'assets/app/admin.asset.php', 'assets/app/index.php' ) as $dcz_app_file ) {
	if ( ! is_file( $dcz_root . '/' . $dcz_app_file ) ) {
		fwrite( STDERR, 'ERROR: ' . $dcz_app_file . " is missing. Run: npm ci && npm run build:admin\n" );
		exit( 1 );
	}
}

$dcz_builder = new DonateCZ\Dev\Dist_Builder( $dcz_root );

try {
	$dcz_files = $dcz_builder->build( $dcz_output );
} catch ( RuntimeException $dcz_e ) {
	fwrite( STDERR, 'ERROR: ' . $dcz_e->getMessage() . "\n" );
	exit( 1 );
}

foreach ( $dcz_files as $dcz_file ) {
	fwrite( STDOUT, '  ' . DonateCZ\Dev\Dist_Builder::SLUG . '/' . $dcz_file . "\n" );
}

$dcz_errors = $dcz_builder->verify( $dcz_output );
if ( array() !== $dcz_errors ) {
	foreach ( $dcz_errors as $dcz_error ) {
		fwrite( STDERR, 'ERROR: ' . $dcz_error . "\n" );
	}
	exit( 1 );
}

fwrite( STDOUT, sprintf( "OK: %s (%d files, sha256 %s)\n", $dcz_output, count( $dcz_files ), hash_file( 'sha256', $dcz_output ) ) );
exit( 0 );
