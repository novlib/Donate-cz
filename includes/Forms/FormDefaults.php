<?php
/**
 * The default form of a campaign and its block markup.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Forms;

use DonateCZ\Domain\Campaign;

defined( 'ABSPATH' ) || exit;

/**
 * The form Donate CZ drew before the builder (amount, details, payment in
 * three steps), from the settings of a campaign. Used by the migration of
 * existing campaigns, for new campaigns and when a campaign has no form.
 * Labels stay empty, so they follow the language of the page.
 */
final class FormDefaults {

	/**
	 * Default form of a campaign.
	 *
	 * @param Campaign|null $campaign Campaign (null: a new campaign).
	 */
	public static function for_campaign( ?Campaign $campaign = null ): FormSchema {
		$c     = $campaign ?? new Campaign();
		$types = array( 'amount', 'page-break', 'donor-name', 'email', 'phone', 'tax-receipt' );
		if ( $c->get( 'allow_anonymous' ) ) {
			$types[] = 'anonymous';
		}
		if ( $c->get( 'allow_message' ) ) {
			$types[] = 'comment';
		}
		if ( $c->get( 'allow_dedication' ) ) {
			$types[] = 'dedication';
		}
		array_push( $types, 'page-break', 'payment-methods', 'cover-fees', 'consent', 'marketing', 'donate-button' );
		return FormSchema::of( array_map( static fn( string $type ): FormBlock => new FormBlock( $type, array() ), $types ) );
	}

	/**
	 * Block markup of a form (what the block editor saves), with the same
	 * attribute escaping as serialize_block_attributes() in WordPress.
	 *
	 * @param FormSchema $form Form.
	 */
	public static function markup( FormSchema $form ): string {
		$data  = $form->to_array();
		$inner = '';
		foreach ( $data['blocks'] as $block ) {
			$inner .= '<!-- wp:' . FormFields::NAMESPACE_PREFIX . $block['type'] . self::attributes( $block['attrs'] ) . " /-->\n";
		}
		$name = FormFields::NAMESPACE_PREFIX . FormFields::WRAPPER;
		return '<!-- wp:' . $name . self::attributes( $data['attrs'] ) . " -->\n" . $inner . '<!-- /wp:' . $name . " -->\n";
	}

	/**
	 * Serialized attributes with a leading space ('' when there are none).
	 *
	 * @param array<string, mixed> $attrs Attributes.
	 */
	private static function attributes( array $attrs ): string {
		if ( array() === $attrs ) {
			return '';
		}
		$json = (string) wp_json_encode( $attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$json = (string) preg_replace( '/--/', '\\u002d\\u002d', $json );
		$json = (string) preg_replace( '/</', '\\u003c', $json );
		$json = (string) preg_replace( '/>/', '\\u003e', $json );
		$json = (string) preg_replace( '/&/', '\\u0026', $json );
		$json = (string) preg_replace( '/\\\\"/', '\\u0022', $json );
		return ' ' . $json;
	}
}
