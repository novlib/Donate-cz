<?php
/**
 * Sends a receipt PDF to the browser.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Receipts;

defined( 'ABSPATH' ) || exit;

/**
 * Response headers for a private file: download only, never cached,
 * never indexed, no MIME sniffing (spec 23.4, 23.5). Only called after the
 * caller checked the donor's session or the user's capability.
 */
final class ReceiptDownload {

	/**
	 * Headers of the response.
	 *
	 * @param string $name  File name (ReceiptService::file_name()).
	 * @param int    $bytes Length.
	 * @return array<string, string>
	 */
	public static function headers( string $name, int $bytes ): array {
		$safe = (string) preg_replace( '/[^A-Za-z0-9._-]+/', '-', $name );
		return array(
			'Content-Type'           => 'application/pdf',
			'Content-Disposition'    => 'attachment; filename="' . $safe . '"',
			'Content-Length'         => (string) $bytes,
			'Cache-Control'          => 'no-store, private, max-age=0',
			'X-Content-Type-Options' => 'nosniff',
			'X-Robots-Tag'           => 'noindex, nofollow',
			'Referrer-Policy'        => 'no-referrer',
		);
	}

	/**
	 * Sends the PDF and stops.
	 *
	 * @param string $pdf  PDF bytes.
	 * @param string $name File name.
	 */
	public static function send( string $pdf, string $name ): never {
		if ( ! headers_sent() ) {
			foreach ( self::headers( $name, strlen( $pdf ) ) as $header => $value ) {
				header( $header . ': ' . $value );
			}
		}
		echo $pdf; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary PDF from the private store, sent as an attachment.
		exit;
	}
}
