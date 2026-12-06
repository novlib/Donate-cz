<?php
/**
 * DCZ_ENCRYPTION_KEY help: the key generator in System status and the
 * note in Settings, Security.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * The key is generated only in the browser (assets/js/admin.js,
 * crypto.getRandomValues): the server never creates, receives or stores
 * it, so this markup holds no key. The generator is offered only to
 * administrators (manage_options) while the constant is missing.
 */
final class EncryptionKeyHelp {

	/**
	 * Capability that may see the generator.
	 */
	public const CAPABILITY = 'manage_options';

	/**
	 * Id of the generator section in System status.
	 */
	public const ANCHOR = 'dcz-keygen';

	/**
	 * Whether the generator is offered.
	 *
	 * @param bool $defined   DCZ_ENCRYPTION_KEY is defined.
	 * @param bool $can_admin The user has manage_options.
	 */
	public static function offer_generator( bool $defined, bool $can_admin ): bool {
		return ! $defined && $can_admin;
	}

	/**
	 * "Generate key" button for the "Secret encryption" row; shown by the
	 * script, so it stays hidden without JavaScript.
	 */
	public static function button(): string {
		return ' <button type="button" class="button button-small" id="dcz-keygen-button" data-dcz-keygen="' . esc_attr( self::ANCHOR ) . '" aria-controls="dcz-keygen-result" hidden>'
			. esc_html__( 'Generate key', 'donate-cz' ) . '</button>';
	}

	/**
	 * The generator section below the System status table.
	 *
	 * @param string $status_url URL of System status (to reload it).
	 */
	public static function generator( string $status_url ): string {
		$html  = '<section id="' . esc_attr( self::ANCHOR ) . '" class="dcz-keygen" data-dcz-keygen-section aria-labelledby="dcz-keygen-title">';
		$html .= '<h2 id="dcz-keygen-title">' . esc_html__( 'Encryption key for wp-config.php', 'donate-cz' ) . '</h2>';
		$html .= '<p>' . esc_html__( 'The "Generate key" button in the "Secret encryption" row creates a key in your browser (crypto.getRandomValues). The key is not sent to the server or stored anywhere, and it disappears when you leave this page.', 'donate-cz' ) . '</p>';
		$html .= '<p data-dcz-keygen-nojs>' . esc_html__( 'The generator needs JavaScript. Without it, create the key on the command line: openssl rand -hex 32', 'donate-cz' ) . '</p>';
		$html .= '<div class="notice notice-warning inline" data-dcz-keygen-insecure hidden><p>'
			. esc_html__( 'This page is not loaded over HTTPS. Do not generate the key over an insecure connection: anyone on the way could change this page and learn the key. Open the administration at https:// or create the key on the command line: openssl rand -hex 32', 'donate-cz' )
			. '</p></div>';
		$html .= '<div id="dcz-keygen-result" data-dcz-keygen-result hidden>';
		$html .= '<p><label for="dcz-key-line">' . esc_html__( 'Line for wp-config.php', 'donate-cz' ) . '</label><br>';
		$html .= '<input type="text" class="large-text code" id="dcz-key-line" value="" readonly autocomplete="off" spellcheck="false" aria-describedby="dcz-keygen-steps"> ';
		$html .= '<button type="button" class="button" data-dcz-copy="dcz-key-line" data-dcz-copied="' . esc_attr__( 'Copied', 'donate-cz' ) . '" data-dcz-copy-status="dcz-keygen-status">' . esc_html__( 'Copy', 'donate-cz' ) . '</button> ';
		$html .= '<button type="button" class="button" data-dcz-keygen="' . esc_attr( self::ANCHOR ) . '">' . esc_html__( 'Generate another key', 'donate-cz' ) . '</button></p>';
		$html .= '</div>';
		$html .= '<p class="screen-reader-text" role="status" id="dcz-keygen-status" data-dcz-keygen-status data-dcz-generated="' . esc_attr__( 'A new key was generated. It is in the field "Line for wp-config.php".', 'donate-cz' ) . '"></p>';
		$html .= '<ol id="dcz-keygen-steps">';
		$html .= '<li>' . esc_html__( 'Paste the line into wp-config.php above the line "That\'s all, stop editing!".', 'donate-cz' ) . '</li>';
		$html .= '<li>' . esc_html__( 'Save the key in your password manager as a backup: without it, the saved gateway secrets cannot be decrypted after the site is moved or restored.', 'donate-cz' ) . '</li>';
		$html .= '<li>' . esc_html__( 'Every site needs its own key: do not use this one on another site.', 'donate-cz' ) . '</li>';
		$html .= '<li>' . esc_html__( 'Then reload System status: the "Secret encryption" row shows OK and the generator disappears.', 'donate-cz' )
			. ' <a href="' . esc_url( $status_url ) . '">' . esc_html__( 'Reload System status', 'donate-cz' ) . '</a></li>';
		$html .= '</ol>';
		$html .= '<p>' . esc_html__( 'Secrets saved so far stay readable. Once the key is set, do not change or remove it: stored secrets could not be decrypted. To replace it, keep the old value as DCZ_ENCRYPTION_KEY_PREVIOUS and save the secrets again.', 'donate-cz' ) . '</p>';
		return $html . '</section>';
	}

	/**
	 * Shown instead of the generator once the constant is defined.
	 */
	public static function key_is_set(): string {
		return '<p>' . esc_html__( 'DCZ_ENCRYPTION_KEY is set in wp-config.php.', 'donate-cz' ) . '</p>'
			. '<div class="notice notice-warning inline"><p>'
			. esc_html__( 'Changing or removing the key means entering the saved gateway secrets again (Settings, Payments): secrets encrypted with the old key cannot be read. To replace the key without that, keep the old value as DCZ_ENCRYPTION_KEY_PREVIOUS until the secrets are saved again.', 'donate-cz' )
			. '</p></div>';
	}

	/**
	 * Section in Settings, Security: the state of the key and, for
	 * administrators while it is missing, a link to the generator.
	 *
	 * @param bool   $defined    DCZ_ENCRYPTION_KEY is defined.
	 * @param bool   $can_admin  The user has manage_options.
	 * @param string $status_url URL of System status.
	 */
	public static function security_section( bool $defined, bool $can_admin, string $status_url ): string {
		if ( ! $defined && ! $can_admin ) {
			return '';
		}
		$html = '<h2 id="dcz-encryption-key">' . esc_html__( 'Encryption key for wp-config.php', 'donate-cz' ) . '</h2>';
		if ( $defined ) {
			return $html . self::key_is_set();
		}
		return $html . '<p>' . esc_html__( 'DCZ_ENCRYPTION_KEY is not set: the gateway secrets are encrypted with the WordPress salts only. Add your own key to wp-config.php; the generator creates it in your browser and shows the line to paste and the next steps.', 'donate-cz' ) . '</p>'
			. '<p><a class="button" href="' . esc_url( $status_url . '#' . self::ANCHOR ) . '">' . esc_html__( 'Generate a key in System status', 'donate-cz' ) . '</a></p>';
	}
}
