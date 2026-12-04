<?php
/**
 * HTML frame of e-mails.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * A simple responsive layout with inline styles (mail clients ignore
 * stylesheets). Logo, colours and an extra footer line come from the
 * e-mail settings (spec 14.3).
 */
final class EmailLayout {

	/**
	 * Wraps the body.
	 *
	 * @param string               $subject   Subject (plain text, used as the title).
	 * @param string               $body_html Body HTML (already escaped).
	 * @param string               $footer    Footer (plain text).
	 * @param string               $lang      Language code for the html element.
	 * @param array<string, mixed> $look Look from EmailSettings::look() (sanitized again here).
	 */
	public static function render( string $subject, string $body_html, string $footer, string $lang = 'cs', array $look = array() ): string {
		$lang   = 1 === preg_match( '/^[a-z]{2}(-[A-Za-z]{2})?$/D', $lang ) ? $lang : 'cs';
		$look   = EmailSettings::look( $look );
		$accent = $look['accent'];
		$bg     = $look['background'];
		$logo   = '' === $look['logo_url'] ? '' : '<tr><td align="center" style="padding:24px 28px 0;"><img src="' . esc_url( $look['logo_url'], array( 'https' ) ) . '" width="' . esc_attr( (string) $look['logo_width'] ) . '" alt="" style="display:block;max-width:100%;height:auto;border:0;"></td></tr>';
		// Mail clients ignore style sheets: links get the accent colour inline.
		$body  = (string) preg_replace( '/<a (?![^>]*\bstyle=)/i', '<a style="color:' . $accent . ';" ', $body_html );
		$lines = array_filter( array( $footer, $look['footer_text'] ), static fn( string $l ): bool => '' !== $l );
		$foot  = array() === $lines ? '' : '<p style="max-width:600px;margin:16px auto 0;font-family:Arial,sans-serif;font-size:12px;line-height:1.5;color:#50575e;">' . implode( '<br>', array_map( 'esc_html', $lines ) ) . '</p>';

		return '<!DOCTYPE html><html lang="' . esc_attr( $lang ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html( $subject ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:' . $bg . ';">'
			. '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:' . $bg . ';"><tr><td align="center" style="padding:24px 12px;">'
			. '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;background:#ffffff;border-radius:8px;border-top:4px solid ' . $accent . ';">'
			. $logo
			. '<tr><td style="padding:32px 28px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Arial,sans-serif;font-size:16px;line-height:1.55;color:#1d2327;">'
			. $body
			. '</td></tr></table>'
			. $foot
			. '</td></tr></table></body></html>';
	}
}
