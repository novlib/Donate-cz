<?php
/**
 * One block of a donation form.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * A sanitized form block: its type (block name without the namespace, e.g.
 * "amount" or "text") and attributes. Built only by FormFields::block().
 */
final class FormBlock {

	/**
	 * Constructor.
	 *
	 * @param string               $type  Type (see FormFields).
	 * @param array<string, mixed> $attrs Sanitized attributes.
	 */
	public function __construct(
		public readonly string $type,
		public readonly array $attrs,
	) {
	}

	/**
	 * Attribute value.
	 *
	 * @param string $name    Attribute.
	 * @param mixed  $fallback Value when missing.
	 * @return mixed
	 */
	public function attr( string $name, mixed $fallback = null ): mixed {
		return $this->attrs[ $name ] ?? $fallback;
	}

	/**
	 * Text attribute ('' when missing).
	 *
	 * @param string $name Attribute.
	 */
	public function text( string $name ): string {
		$value = $this->attrs[ $name ] ?? '';
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Whether the block is a field whose value the donor submits as a custom field.
	 */
	public function is_custom(): bool {
		return isset( FormFields::CUSTOM[ $this->type ] );
	}

	/**
	 * Key of a custom field ('' for other blocks).
	 */
	public function key(): string {
		return $this->is_custom() ? $this->text( 'fieldKey' ) : '';
	}
}
