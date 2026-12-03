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
 * stylesheets). Logo and colours become configurable in M8.
 */
final class EmailLayout {

	/**
	 * Wraps the body.
	 *
	 * @param string $subject   Subject (plain text, used as the title).
	 * @param string $body_html Body HTML (already escaped).
	 * @param string $footer    Footer (plain text).
	 * @param string $lang      Language code for the html element.
	 */
	public static function render( string $subject, string $body_html, string $footer, string $lang = 'cs' ): string {
		$lang = 1 === preg_match( '/^[a-z]{2}(-[A-Za-z]{2})?$/D', $lang ) ? $lang : 'cs';
		return '<!DOCTYPE html><html lang="' . esc_attr( $lang ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html( $subject ) . '</title></head>'
			. '<body style="margin:0;padding:0;background:#f4f5f7;">'
			. '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f4f5f7;"><tr><td align="center" style="padding:24px 12px;">'
			. '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:600px;background:#ffffff;border-radius:8px;">'
			. '<tr><td style="padding:32px 28px;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Arial,sans-serif;font-size:16px;line-height:1.55;color:#1d2327;">'
			. $body_html
			. '</td></tr></table>'
			. ( '' !== $footer ? '<p style="max-width:600px;margin:16px auto 0;font-family:Arial,sans-serif;font-size:12px;line-height:1.5;color:#646970;">' . esc_html( $footer ) . '</p>' : '' )
			. '</td></tr></table></body></html>';
	}
}
