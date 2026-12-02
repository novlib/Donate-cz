<?php
/**
 * Sets a new plugin version in every place that carries it and opens the
 * matching CHANGELOG.md section (entries from [Unreleased] move under it).
 *
 * Usage: php bin/bump-version.php <new-version> [--date=YYYY-MM-DD]
 *
 * @package Donate_Cz
 */

declare(strict_types=1);

require __DIR__ . '/src/class-version-tool.php';

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$dcz_version = null;
$dcz_date    = gmdate( 'Y-m-d' );
$dcz_usage   = false;
foreach ( array_slice( $argv, 1 ) as $dcz_arg ) {
	if ( str_starts_with( $dcz_arg, '--date=' ) ) {
		$dcz_date = substr( $dcz_arg, 7 );
	} elseif ( null === $dcz_version && ! str_starts_with( $dcz_arg, '-' ) ) {
		$dcz_version = ltrim( $dcz_arg, 'v' );
	} else {
		$dcz_usage = true;
	}
}

if ( null === $dcz_version || $dcz_usage ) {
	fwrite( STDERR, "Usage: php bin/bump-version.php <new-version> [--date=YYYY-MM-DD]\n" );
	exit( 2 );
}

$dcz_tool = new DonateCZ\Dev\Version_Tool( dirname( __DIR__ ) );

try {
	$dcz_changed = $dcz_tool->bump( $dcz_version, $dcz_date );
} catch ( InvalidArgumentException | RuntimeException $dcz_e ) {
	fwrite( STDERR, 'ERROR: ' . $dcz_e->getMessage() . "\n" );
	exit( 1 );
}

foreach ( $dcz_changed as $dcz_file ) {
	fwrite( STDOUT, 'Updated ' . $dcz_file . "\n" );
}

$dcz_errors = $dcz_tool->check();
if ( array() !== $dcz_errors ) {
	foreach ( $dcz_errors as $dcz_error ) {
		fwrite( STDERR, 'ERROR: ' . $dcz_error . "\n" );
	}
	exit( 1 );
}

fwrite( STDOUT, sprintf( "Version set to %s. Review CHANGELOG.md, then commit.\n", $dcz_version ) );
exit( 0 );
