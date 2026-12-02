<?php
/**
 * Checks that every place carrying the plugin version agrees.
 *
 * Usage: php bin/check-version.php [--tag=vX.Y.Z]
 * Exit code 0 when all versions match, 1 otherwise.
 *
 * @package Donate_Cz
 */

declare(strict_types=1);

require __DIR__ . '/src/class-version-tool.php';

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$dcz_tag = null;
foreach ( array_slice( $argv, 1 ) as $dcz_arg ) {
	if ( str_starts_with( $dcz_arg, '--tag=' ) ) {
		$dcz_tag = substr( $dcz_arg, 6 );
	} else {
		fwrite( STDERR, "Usage: php bin/check-version.php [--tag=vX.Y.Z]\n" );
		exit( 2 );
	}
}

$dcz_tool   = new DonateCZ\Dev\Version_Tool( dirname( __DIR__ ) );
$dcz_errors = $dcz_tool->check( $dcz_tag );

foreach ( $dcz_tool->read_all() as $dcz_location => $dcz_version ) {
	fwrite( STDOUT, sprintf( "%-34s %s\n", $dcz_location, '' === $dcz_version ? '(missing)' : $dcz_version ) );
}

if ( array() !== $dcz_errors ) {
	foreach ( $dcz_errors as $dcz_error ) {
		fwrite( STDERR, 'ERROR: ' . $dcz_error . "\n" );
	}
	exit( 1 );
}

fwrite( STDOUT, "OK: all versions match.\n" );
exit( 0 );
