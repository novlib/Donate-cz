<?php
/**
 * Generates an Ed25519 key pair for signing releases.
 *
 * Usage: php bin/make-signing-key.php
 *
 * The keys are printed only; nothing is written to disk. Never commit the
 * secret key and never paste it into an issue, chat or log.
 *
 * @package Donate_Cz
 */

declare(strict_types=1);

require __DIR__ . '/src/class-release-signer.php';

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

if ( ! function_exists( 'sodium_crypto_sign_keypair' ) ) {
	fwrite( STDERR, "ERROR: the sodium PHP extension is required.\n" );
	exit( 1 );
}

$dcz_keys = DonateCZ\Dev\Release_Signer::generate_key_pair();

$dcz_lines = array(
	'Release signing key pair (Ed25519)',
	'==================================',
	'',
	'PUBLIC key (safe to publish, goes into PUBLIC_KEYS in includes/Updates/ReleaseVerifier.php):',
	'',
	'  ' . $dcz_keys['public'],
	'',
	'SECRET key (keep private):',
	'',
	'  ' . $dcz_keys['secret'],
	'',
	'What to do now:',
	'  1. In GitHub open Settings > Environments > release > Environment secrets',
	'     and create the secret DCZ_SIGNING_SECRET_KEY with the SECRET key above.',
	'  2. Store a copy of the SECRET key offline (password manager).',
	'  3. Give the PUBLIC key to the developer; it is added to the plugin source.',
	'  4. Clear your terminal scrollback. Never commit, e-mail or paste the SECRET key.',
	'',
	'See SECURITY.md for what to do if the secret key leaks.',
	'',
);

fwrite( STDOUT, implode( "\n", $dcz_lines ) );
exit( 0 );
