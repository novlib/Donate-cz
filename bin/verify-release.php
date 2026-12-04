<?php
/**
 * Verifies a release ZIP exactly like the plugin's updater does.
 *
 * Usage: php bin/verify-release.php <file.zip>
 * Needs <file.zip>.sha256 and <file.zip>.sig next to it. Uses the public
 * keys built into includes/Updates/ReleaseVerifier.php, so a release signed
 * with a key the plugin does not know fails here, before publishing.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Lets the plugin class load outside WordPress.
require dirname( __DIR__ ) . '/includes/Updates/ReleaseVerifier.php';

$dcz_file = $argv[1] ?? '';
if ( '' === $dcz_file || ! is_file( $dcz_file ) ) {
	fwrite( STDERR, "Usage: php bin/verify-release.php <file.zip>\n" );
	exit( 2 );
}

$dcz_read = static function ( string $path ): string {
	$content = is_file( $path ) ? file_get_contents( $path ) : false;
	return false === $content ? '' : $content;
};

$dcz_problem = ( new DonateCZ\Updates\ReleaseVerifier() )->check( $dcz_read( $dcz_file ), $dcz_read( $dcz_file . '.sha256' ), $dcz_read( $dcz_file . '.sig' ) );
if ( '' !== $dcz_problem ) {
	fwrite( STDERR, 'ERROR: ' . $dcz_problem . "\n" );
	exit( 1 );
}
fwrite( STDOUT, 'OK: ' . basename( $dcz_file ) . " is verified with the built-in public key.\n" );
exit( 0 );
