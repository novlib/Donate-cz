<?php
/**
 * Prints QR matrices of the plugin's encoder as JSON for tests/qr/decode.js.
 *
 * Usage: php tests/qr/matrices.php | node tests/qr/decode.js
 *
 * @package DonateCZ
 */

declare(strict_types=1);

// phpcs:disable WordPress.WP.AlternativeFunctions -- Command-line tool outside WordPress.

define( 'ABSPATH', __DIR__ . '/' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- The plugin files check it.

$dcz_root = dirname( __DIR__, 2 );
require $dcz_root . '/includes/Banking/BankAccount.php';
require $dcz_root . '/includes/Banking/Spayd.php';
require $dcz_root . '/includes/Banking/QrCode.php';

use DonateCZ\Banking\QrCode;
use DonateCZ\Banking\Spayd;

$dcz_texts = array(
	'hello',
	(string) Spayd::build( 'CZ6508000000192000145399', 50000, '1234567890', 'Dar pro Spolek Střecha – kampaň Zima 2026', 'Spolek Střecha z.s.' ),
	(string) Spayd::build( 'CZ6508000000192000145399', 5, '', 'Dar * 100%' ),
	(string) Spayd::build( 'CZ6508000000192000145399', 999999999, '1', str_repeat( 'X', 80 ), str_repeat( 'Y', 50 ) ),
	"Binary \x00\x01\xFF bytes",
);
// Every version from 1 to 15: the largest payload of each.
for ( $dcz_version = 1; $dcz_version <= QrCode::MAX_VERSION; $dcz_version++ ) {
	$dcz_bits    = QrCode::data_codewords( $dcz_version ) * 8 - 4 - ( $dcz_version < 10 ? 8 : 16 );
	$dcz_texts[] = substr( str_repeat( 'Příliš žluťoučký kůň úpěl ďábelské ódy 0123456789 ', 20 ), 0, intdiv( $dcz_bits, 8 ) );
}

$dcz_cases = array();
foreach ( $dcz_texts as $dcz_text ) {
	foreach ( array( null, 0, 1, 2, 3, 4, 5, 6, 7 ) as $dcz_mask ) {
		$dcz_qr = QrCode::encode( $dcz_text, $dcz_mask );
		if ( null === $dcz_qr ) {
			fwrite( STDERR, 'Does not fit: ' . strlen( $dcz_text ) . " bytes\n" );
			exit( 1 );
		}
		$dcz_rows = array();
		$dcz_size = $dcz_qr->size();
		for ( $dcz_r = 0; $dcz_r < $dcz_size; $dcz_r++ ) {
			$dcz_row = '';
			for ( $dcz_c = 0; $dcz_c < $dcz_size; $dcz_c++ ) {
				$dcz_row .= $dcz_qr->dark( $dcz_r, $dcz_c ) ? '1' : '0';
			}
			$dcz_rows[] = $dcz_row;
		}
		$dcz_cases[] = array(
			'hex'     => bin2hex( $dcz_text ),
			'version' => $dcz_qr->version,
			'mask'    => $dcz_qr->mask,
			'rows'    => $dcz_rows,
		);
	}
}
echo json_encode( $dcz_cases );
