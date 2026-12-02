<?php
/**
 * Writes an Ed25519 detached signature (<file>.sig, base64) for a release file,
 * or verifies one.
 *
 * Usage: php bin/sign-release.php <file>
 *        The secret key is read from the environment variable
 *        DCZ_SIGNING_SECRET_KEY, never from an argument (arguments are
 *        visible in process lists).
 *
 * Usage: php bin/sign-release.php --verify <file> <public-key-base64>
 *
 * @package Donate_Cz
 */

declare(strict_types=1);

require __DIR__ . '/src/class-release-signer.php';

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$dcz_args = array_slice( $argv, 1 );

if ( 3 === count( $dcz_args ) && '--verify' === $dcz_args[0] ) {
	$dcz_sig = is_file( $dcz_args[1] . '.sig' ) ? (string) file_get_contents( $dcz_args[1] . '.sig' ) : '';
	if ( DonateCZ\Dev\Release_Signer::verify_file( $dcz_args[1], $dcz_sig, $dcz_args[2] ) ) {
		fwrite( STDOUT, "OK: signature is valid.\n" );
		exit( 0 );
	}
	fwrite( STDERR, "ERROR: signature is NOT valid.\n" );
	exit( 1 );
}

if ( 1 !== count( $dcz_args ) ) {
	fwrite( STDERR, "Usage: php bin/sign-release.php <file>\n       php bin/sign-release.php --verify <file> <public-key-base64>\n" );
	exit( 2 );
}

$dcz_secret = getenv( 'DCZ_SIGNING_SECRET_KEY' );
if ( false === $dcz_secret || '' === $dcz_secret ) {
	fwrite( STDERR, "ERROR: environment variable DCZ_SIGNING_SECRET_KEY is not set.\n" );
	exit( 1 );
}

try {
	$dcz_signature = DonateCZ\Dev\Release_Signer::sign_file( $dcz_args[0], $dcz_secret );
} catch ( InvalidArgumentException | RuntimeException $dcz_e ) {
	fwrite( STDERR, 'ERROR: ' . $dcz_e->getMessage() . "\n" );
	exit( 1 );
}

if ( false === file_put_contents( $dcz_args[0] . '.sig', $dcz_signature . "\n" ) ) {
	fwrite( STDERR, "ERROR: cannot write the signature file.\n" );
	exit( 1 );
}

fwrite( STDOUT, 'Signed ' . basename( $dcz_args[0] ) . "\n" );
exit( 0 );
