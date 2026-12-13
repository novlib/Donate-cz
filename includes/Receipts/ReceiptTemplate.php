<?php
/**
 * Editable template of the receipt PDF.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Receipts;

defined( 'ABSPATH' ) || exit;

/**
 * Texts, images and placeholders of the receipt PDF (M12, point 9).
 *
 * The texts are plain text. Placeholders such as {donor_name} are replaced
 * when the PDF is drawn, from the receipt's stored snapshot, so a receipt
 * redrawn later shows the same values. The replaced text is escaped by
 * PdfRenderer like any other value: a placeholder never inserts HTML.
 */
final class ReceiptTemplate {

	/**
	 * Settings of the template (Settings::schema() keys), reset together.
	 */
	public const KEYS = array(
		'receipt_title',
		'receipt_intro',
		'receipt_footer',
		'receipt_page_footer',
		'receipt_place',
		'receipt_signatory',
		'receipt_logo_image',
		'receipt_signature_image',
	);

	/**
	 * Placeholders with their descriptions.
	 *
	 * @return array<string, string>
	 */
	public static function placeholders(): array {
		return array(
			'donor_name'        => __( 'Name of the donor', 'donate-cz' ),
			'donor_company'     => __( 'Company of the donor', 'donate-cz' ),
			'donor_address'     => __( 'Address of the donor', 'donate-cz' ),
			'amount'            => __( 'Total value of the donations', 'donate-cz' ),
			'year'              => __( 'Year of the donations', 'donate-cz' ),
			'donation_list'     => __( 'List of the donations (date and value, one per line)', 'donate-cz' ),
			'receipt_number'    => __( 'Receipt number', 'donate-cz' ),
			'issue_date'        => __( 'Date of issue', 'donate-cz' ),
			'organization_name' => __( 'Name of the organization', 'donate-cz' ),
			'organization_ico'  => __( 'Company ID of the organization', 'donate-cz' ),
			'purpose'           => __( 'Purpose of the donation', 'donate-cz' ),
		);
	}

	/**
	 * Replaces the placeholders of a text with plain values of a snapshot.
	 * Unknown placeholders stay as they are.
	 *
	 * @param string               $text Template text.
	 * @param array<string, mixed> $s    Receipt snapshot.
	 */
	public static function fill( string $text, array $s ): string {
		if ( ! str_contains( $text, '{' ) ) {
			return $text;
		}
		$values = self::values( $s );
		return (string) preg_replace_callback(
			'/\{([a-z_]{2,30})\}/',
			static fn( array $m ): string => $values[ $m[1] ] ?? $m[0],
			$text
		);
	}

	/**
	 * Plain values of the placeholders.
	 *
	 * @param array<string, mixed> $s Receipt snapshot.
	 * @return array<string, string>
	 */
	public static function values( array $s ): array {
		$part  = static fn( mixed $from, string $key ): string => is_array( $from ) && is_scalar( $from[ $key ] ?? null ) ? (string) $from[ $key ] : '';
		$lines = array();
		foreach ( is_array( $s['donations'] ?? null ) ? $s['donations'] : array() as $gift ) {
			$lines[] = trim( $part( $gift, 'date' ) . ' – ' . $part( $gift, 'amount' ) );
		}
		$year = $part( $s, 'year' );
		if ( '' === $year && 1 === preg_match( '/(\d{4})/', $part( $s, 'issued_date' ), $m ) ) {
			$year = $m[1];
		}
		return array(
			'donor_name'        => $part( $s['donor'] ?? null, 'name' ),
			'donor_company'     => $part( $s['donor'] ?? null, 'company' ),
			'donor_address'     => $part( $s['donor'] ?? null, 'address' ),
			'amount'            => $part( $s, 'total' ),
			'year'              => $year,
			'donation_list'     => implode( "\n", $lines ),
			'receipt_number'    => $part( $s, 'number' ),
			'issue_date'        => $part( $s, 'issued_date' ),
			'organization_name' => $part( $s['organization'] ?? null, 'name' ),
			'organization_ico'  => $part( $s['organization'] ?? null, 'ico' ),
			'purpose'           => $part( $s, 'purpose' ),
		);
	}

	/**
	 * Snapshot of a sample annual receipt for the preview. The template
	 * values come from $settings (saved or submitted); the preview is always
	 * marked as a test, so it never passes for a valid receipt.
	 *
	 * @param array<string, mixed> $settings Settings (Settings::all() shape).
	 * @param int                  $year     Year of the sample donations.
	 * @return array<string, mixed>
	 */
	public static function sample( array $settings, int $year ): array {
		$text  = static fn( string $key ): string => is_scalar( $settings[ $key ] ?? null ) ? (string) $settings[ $key ] : '';
		$title = trim( $text( 'receipt_title' ) );
		return array(
			/* translators: %d: year. */
			'title'           => '' !== $title ? $title : sprintf( __( 'Annual donation receipt for %d', 'donate-cz' ), $year ),
			'number'          => sprintf( 'P-%d-0001', $year ),
			'replaces_number' => '',
			'year'            => (string) $year,
			'organization'    => array(
				'name'    => '' !== $text( 'organization_name' ) ? $text( 'organization_name' ) : __( 'Sample organization, z. s.', 'donate-cz' ),
				'ico'     => $text( 'organization_ico' ),
				'address' => $text( 'organization_address' ),
			),
			'donor'           => array(
				'name'       => __( 'Jana Nováková', 'donate-cz' ),
				'company'    => '',
				'ico'        => '',
				'address'    => "Květná 12\n602 00 Brno",
				'birth_date' => '',
			),
			'donations'       => array(
				array(
					'date'   => sprintf( '15. 3. %d', $year ),
					'amount' => '500,00 Kč',
				),
				array(
					'date'   => sprintf( '15. 6. %d', $year ),
					'amount' => '1 000,00 Kč',
				),
				array(
					'date'   => sprintf( '24. 12. %d', $year ),
					'amount' => '1 500,00 Kč',
				),
			),
			'total'           => '3 000,00 Kč',
			'purpose'         => '' !== trim( $text( 'receipt_purpose' ) ) ? $text( 'receipt_purpose' ) : __( 'Support of the public benefit activities of the recipient', 'donate-cz' ),
			'intro'           => $text( 'receipt_intro' ),
			'footer'          => $text( 'receipt_footer' ),
			'page_footer'     => $text( 'receipt_page_footer' ),
			'place'           => $text( 'receipt_place' ),
			'signatory'       => $text( 'receipt_signatory' ),
			'logo_image'      => (int) ( $settings['receipt_logo_image'] ?? 0 ),
			'signature_image' => (int) ( $settings['receipt_signature_image'] ?? 0 ),
			'issued_date'     => sprintf( '10. 1. %d', $year + 1 ),
			'test'            => true,
		);
	}

	/**
	 * Bytes of a media library image for the PDF ('' when unusable).
	 *
	 * @param int $attachment Attachment ID.
	 */
	public static function attachment_bytes( int $attachment ): string {
		$file = $attachment > 0 ? get_attached_file( $attachment ) : false;
		if ( ! is_string( $file ) || ! is_file( $file ) || filesize( $file ) > PdfRenderer::MAX_IMAGE_BYTES ) {
			return '';
		}
		return (string) file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local media file, checked by PdfRenderer::image_uri().
	}
}
