<?php
/**
 * Receipt PDF.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Receipts;

use DonateCZ\Vendor\Dompdf\Dompdf;
use DonateCZ\Vendor\Dompdf\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Draws a receipt from its snapshot with the bundled Dompdf (prefixed by
 * Strauss) and DejaVu Sans, so Czech characters work everywhere.
 *
 * Safety (spec 23): remote resources, PHP and JavaScript are off, only
 * data: images are accepted (the signature image is embedded by the
 * caller), the HTML is built here and every value is escaped.
 */
final class PdfRenderer {

	/**
	 * Largest accepted signature image.
	 */
	public const MAX_IMAGE_BYTES = 1048576;

	/**
	 * Constructor.
	 *
	 * @param string $cache_dir Writable directory for Dompdf's font metrics.
	 */
	public function __construct( private string $cache_dir ) {
	}

	/**
	 * Renders the PDF.
	 *
	 * @param array<string, mixed> $snapshot Receipt snapshot (ReceiptService::snapshot()).
	 * @param string               $image    Signature image bytes ('' = none).
	 * @param string               $logo     Logo image bytes ('' = none).
	 * @return string PDF bytes.
	 */
	public function render( array $snapshot, string $image = '', string $logo = '' ): string {
		self::load();
		if ( ! is_dir( $this->cache_dir ) ) {
			mkdir( $this->cache_dir, 0750, true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- Private cache directory.
		}
		$fonts   = dirname( __DIR__, 2 ) . '/vendor-prefixed/dompdf/dompdf/lib/fonts';
		$options = new Options();
		$options->setIsRemoteEnabled( false );
		$options->setIsPhpEnabled( false );
		$options->setIsJavascriptEnabled( false );
		$options->setIsHtml5ParserEnabled( true );
		$options->setAllowedProtocols( array( 'data://' => array( 'rules' => array() ) ) );
		$options->setChroot( array( $fonts ) );
		$options->setFontDir( $fonts );
		$options->setFontCache( $this->cache_dir );
		$options->setTempDir( $this->cache_dir );
		$options->setDefaultFont( 'DejaVu Sans' );
		$options->setDefaultPaperSize( 'a4' );

		$dompdf = new Dompdf( $options );
		$dompdf->loadHtml( self::html( $snapshot, self::image_uri( $image ), self::image_uri( $logo ) ), 'UTF-8' );
		$dompdf->render();
		return (string) $dompdf->output();
	}

	/**
	 * The HTML of a receipt.
	 *
	 * @param array<string, mixed> $s     Snapshot.
	 * @param string               $image Data URI of the signature ('' = none).
	 * @param string               $logo  Data URI of the logo ('' = none).
	 */
	public static function html( array $s, string $image = '', string $logo = '' ): string {
		// Template texts may hold placeholders ({donor_name} …, ReceiptTemplate).
		$filled = array( 'title', 'intro', 'footer', 'page_footer', 'signatory' );
		$text   = static fn( string $key ): string => is_scalar( $s[ $key ] ?? null ) ? ( in_array( $key, $filled, true ) ? ReceiptTemplate::fill( (string) $s[ $key ], $s ) : (string) $s[ $key ] ) : '';
		$block  = static fn( string $value ): string => nl2br( esc_html( $value ), false );
		$org    = is_array( $s['organization'] ?? null ) ? $s['organization'] : array();
		$donor  = is_array( $s['donor'] ?? null ) ? $s['donor'] : array();
		$part   = static fn( array $from, string $key ): string => is_scalar( $from[ $key ] ?? null ) ? (string) $from[ $key ] : '';

		$css = '@page{margin:22mm 20mm}body{font-family:"DejaVu Sans",sans-serif;font-size:10pt;color:#111;line-height:1.45}'
			. 'h1{font-size:17pt;margin:0 0 2mm}.number{color:#444;margin:0 0 7mm}table{border-collapse:collapse;width:100%}'
			. '.parties td{vertical-align:top;width:50%;padding:0 4mm 5mm 0}.label{font-size:8pt;text-transform:uppercase;color:#555;letter-spacing:.04em;margin-bottom:1mm}'
			. '.gifts th,.gifts td{border-bottom:1px solid #bbb;padding:1.6mm 2mm;text-align:left}.gifts .amount{text-align:right;white-space:nowrap}'
			. '.gifts tfoot td{font-weight:bold;border-bottom:0}.facts td{padding:1mm 4mm 1mm 0;vertical-align:top}.facts td:first-child{color:#555;width:38mm}'
			. '.note{margin:5mm 0}.issued{margin-top:10mm}.signature img{max-height:28mm;max-width:60mm}'
			. '.void{border:2px solid #b00;color:#b00;padding:2mm 3mm;margin-bottom:5mm;font-weight:bold}'
			. '.test{position:fixed;top:95mm;left:0;right:0;text-align:center;font-size:44pt;color:#d33;opacity:.18}'
			. '.logo{margin:0 0 5mm}.logo img{max-height:22mm;max-width:70mm}'
			. '.page-footer{position:fixed;bottom:-14mm;left:0;right:0;font-size:8pt;color:#555;border-top:1px solid #ccc;padding-top:1.5mm;text-align:center}';

		$html  = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>' . esc_html( $text( 'number' ) ) . '</title><style>' . $css . '</style></head><body>';
		$html .= ! empty( $s['test'] ) ? '<div class="test">' . esc_html__( 'TEST – NOT VALID', 'donate-cz' ) . '</div>' : '';
		$html .= '' !== $text( 'page_footer' ) ? '<div class="page-footer">' . $block( $text( 'page_footer' ) ) . '</div>' : '';
		$html .= '' !== $logo ? '<div class="logo"><img src="' . esc_attr( $logo ) . '" alt=""></div>' : '';
		$html .= '<h1>' . esc_html( $text( 'title' ) ) . '</h1>';
		/* translators: %s: receipt number. */
		$html .= '<p class="number">' . esc_html( sprintf( __( 'Receipt number %s', 'donate-cz' ), $text( 'number' ) ) ) . '</p>';
		if ( '' !== $text( 'replaces_number' ) ) {
			/* translators: %s: number of the cancelled receipt. */
			$html .= '<div class="void">' . esc_html( sprintf( __( 'This corrected receipt replaces receipt %s, which is cancelled.', 'donate-cz' ), $text( 'replaces_number' ) ) ) . '</div>';
		}
		if ( '' !== $text( 'intro' ) ) {
			$html .= '<p class="note">' . $block( $text( 'intro' ) ) . '</p>';
		}

		$recipient = '<strong>' . esc_html( $part( $org, 'name' ) ) . '</strong><br>' . $block( $part( $org, 'address' ) );
		if ( '' !== $part( $org, 'ico' ) ) {
			/* translators: %s: company ID (IČO). */
			$recipient .= '<br>' . esc_html( sprintf( __( 'Company ID: %s', 'donate-cz' ), $part( $org, 'ico' ) ) );
		}
		$giver = '<strong>' . esc_html( $part( $donor, 'name' ) ) . '</strong>';
		if ( '' !== $part( $donor, 'company' ) ) {
			$giver .= '<br>' . esc_html( $part( $donor, 'company' ) );
		}
		$giver .= '' !== $part( $donor, 'address' ) ? '<br>' . $block( $part( $donor, 'address' ) ) : '';
		if ( '' !== $part( $donor, 'ico' ) ) {
			/* translators: %s: company ID (IČO). */
			$giver .= '<br>' . esc_html( sprintf( __( 'Company ID: %s', 'donate-cz' ), $part( $donor, 'ico' ) ) );
		}
		if ( '' !== $part( $donor, 'birth_date' ) ) {
			/* translators: %s: date of birth. */
			$giver .= '<br>' . esc_html( sprintf( __( 'Date of birth: %s', 'donate-cz' ), $part( $donor, 'birth_date' ) ) );
		}
		$html .= '<table class="parties"><tr><td><div class="label">' . esc_html__( 'Recipient of the donation', 'donate-cz' ) . '</div>' . $recipient . '</td>'
			. '<td><div class="label">' . esc_html__( 'Donor', 'donate-cz' ) . '</div>' . $giver . '</td></tr></table>';

		$html .= '<table class="gifts"><thead><tr><th>' . esc_html__( 'Date of the donation', 'donate-cz' ) . '</th><th class="amount">' . esc_html__( 'Value', 'donate-cz' ) . '</th></tr></thead><tbody>';
		foreach ( is_array( $s['donations'] ?? null ) ? $s['donations'] : array() as $gift ) {
			if ( is_array( $gift ) ) {
				$html .= '<tr><td>' . esc_html( $part( $gift, 'date' ) ) . '</td><td class="amount">' . esc_html( $part( $gift, 'amount' ) ) . '</td></tr>';
			}
		}
		$html .= '</tbody><tfoot><tr><td>' . esc_html__( 'Total value of the donations', 'donate-cz' ) . '</td><td class="amount">' . esc_html( $text( 'total' ) ) . '</td></tr></tfoot></table>';

		$html .= '<table class="facts" style="margin-top:5mm">'
			. '<tr><td>' . esc_html__( 'Subject of the donation', 'donate-cz' ) . '</td><td>' . esc_html__( 'Monetary donation', 'donate-cz' ) . '</td></tr>'
			. '<tr><td>' . esc_html__( 'Purpose', 'donate-cz' ) . '</td><td>' . $block( $text( 'purpose' ) ) . '</td></tr></table>';

		if ( '' !== $text( 'footer' ) ) {
			$html .= '<p class="note">' . $block( $text( 'footer' ) ) . '</p>';
		}
		$issued = '' !== $text( 'place' )
			/* translators: 1: place, 2: date of issue. */
			? sprintf( __( 'Place and date of issue: %1$s, %2$s', 'donate-cz' ), $text( 'place' ), $text( 'issued_date' ) )
			/* translators: %s: date of issue. */
			: sprintf( __( 'Date of issue: %s', 'donate-cz' ), $text( 'issued_date' ) );
		$html .= '<div class="issued">' . esc_html( $issued ) . '</div>';
		if ( '' !== $image ) {
			$html .= '<div class="signature"><img src="' . esc_attr( $image ) . '" alt=""></div>';
		}
		if ( '' !== $text( 'signatory' ) ) {
			$html .= '<div>' . $block( $text( 'signatory' ) ) . '</div>';
		}
		return $html . '</body></html>';
	}

	/**
	 * Data URI of a JPEG or PNG ('' when unusable). PNG needs GD in Dompdf.
	 *
	 * @param string $bytes Image bytes.
	 */
	public static function image_uri( string $bytes ): string {
		if ( '' === $bytes || strlen( $bytes ) > self::MAX_IMAGE_BYTES ) {
			return '';
		}
		if ( str_starts_with( $bytes, "\xFF\xD8\xFF" ) ) {
			return 'data:image/jpeg;base64,' . base64_encode( $bytes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Data URI of a local image.
		}
		if ( str_starts_with( $bytes, "\x89PNG\r\n\x1a\n" ) && extension_loaded( 'gd' ) ) {
			return 'data:image/png;base64,' . base64_encode( $bytes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Data URI of a local image.
		}
		return '';
	}

	/**
	 * Loads the prefixed Dompdf on first use only.
	 *
	 * @throws \RuntimeException When the bundled library is missing.
	 */
	private static function load(): void {
		if ( class_exists( Dompdf::class, false ) ) {
			return;
		}
		$autoload = dirname( __DIR__, 2 ) . '/vendor-prefixed/autoload.php';
		if ( ! is_file( $autoload ) ) {
			throw new \RuntimeException( 'The PDF library is missing.' );
		}
		require_once $autoload;
	}
}
