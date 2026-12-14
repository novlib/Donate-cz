<?php
/**
 * A donation form: its ordered, sanitized blocks.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Forms;

defined( 'ABSPATH' ) || exit;

/**
 * The form of one campaign (M12 F7). Built from the blocks of the campaign
 * content (from_blocks) or from its stored copy (from_array); both go
 * through the same rules, so a schema is always complete and safe:
 *
 * - only known blocks with sanitized attributes (FormFields),
 * - each core block at most once, the required ones always present,
 * - unique keys for custom fields, at most FormFields::MAX_CUSTOM,
 * - the donate button is the last block.
 *
 * The renderer draws the form from it and the validator accepts exactly
 * the fields it contains.
 */
final class FormSchema {

	/**
	 * Blocks.
	 *
	 * @var list<FormBlock>
	 */
	private array $blocks;

	/**
	 * Constructor (use the factories).
	 *
	 * @param list<FormBlock>      $blocks Blocks.
	 * @param array<string, mixed> $attrs  Attributes of the wrapper block.
	 */
	private function __construct( array $blocks, private array $attrs ) {
		$this->blocks = self::normalize( $blocks );
	}

	/**
	 * Schema from parsed blocks (parse_blocks()). Uses the first
	 * "dcz-form/form" block at the top level; null when there is none.
	 *
	 * @param array<mixed> $parsed Parsed blocks.
	 */
	public static function from_blocks( array $parsed ): ?self {
		foreach ( $parsed as $block ) {
			if ( is_array( $block ) && FormFields::NAMESPACE_PREFIX . FormFields::WRAPPER === ( $block['blockName'] ?? null ) ) {
				$blocks = array();
				foreach ( is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : array() as $inner ) {
					$name = is_array( $inner ) && is_string( $inner['blockName'] ?? null ) ? $inner['blockName'] : '';
					if ( str_starts_with( $name, FormFields::NAMESPACE_PREFIX ) ) {
						$item = FormFields::block( substr( $name, strlen( FormFields::NAMESPACE_PREFIX ) ), $inner['attrs'] ?? array() );
						if ( null !== $item && FormFields::WRAPPER !== $item->type ) {
							$blocks[] = $item;
						}
					}
				}
				$wrapper = FormFields::block( FormFields::WRAPPER, $block['attrs'] ?? array() );
				return new self( $blocks, null === $wrapper ? array() : $wrapper->attrs );
			}
		}
		return null;
	}

	/**
	 * Schema from its stored form (to_array()); null when the data is not a form.
	 *
	 * @param mixed $data Decoded data.
	 */
	public static function from_array( mixed $data ): ?self {
		if ( ! is_array( $data ) || ! isset( $data['blocks'] ) || ! is_array( $data['blocks'] ) ) {
			return null;
		}
		$blocks = array();
		foreach ( $data['blocks'] as $item ) {
			if ( is_array( $item ) && is_string( $item['type'] ?? null ) && FormFields::WRAPPER !== $item['type'] ) {
				$block = FormFields::block( $item['type'], $item['attrs'] ?? array() );
				if ( null !== $block ) {
					$blocks[] = $block;
				}
			}
		}
		$wrapper = FormFields::block( FormFields::WRAPPER, $data['attrs'] ?? array() );
		return new self( $blocks, null === $wrapper ? array() : $wrapper->attrs );
	}

	/**
	 * Schema from blocks built in code (FormDefaults).
	 *
	 * @param list<FormBlock>      $blocks Blocks.
	 * @param array<string, mixed> $attrs  Wrapper attributes.
	 */
	public static function of( array $blocks, array $attrs = array() ): self {
		return new self( $blocks, $attrs );
	}

	/**
	 * Storable form (JSON in post meta).
	 *
	 * @return array{attrs: array<string, mixed>, blocks: list<array{type: string, attrs: array<string, mixed>}>}
	 */
	public function to_array(): array {
		return array(
			'attrs'  => $this->attrs,
			'blocks' => array_map(
				static fn( FormBlock $b ): array => array(
					'type'  => $b->type,
					'attrs' => $b->attrs,
				),
				$this->blocks
			),
		);
	}

	/**
	 * Blocks in order.
	 *
	 * @return list<FormBlock>
	 */
	public function blocks(): array {
		return $this->blocks;
	}

	/**
	 * Wrapper attribute.
	 *
	 * @param string $name Attribute.
	 */
	public function wrapper( string $name ): string {
		$value = $this->attrs[ $name ] ?? '';
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Whether the form contains a block of this type.
	 *
	 * @param string $type Type.
	 */
	public function has( string $type ): bool {
		return null !== $this->first( $type );
	}

	/**
	 * First block of a type.
	 *
	 * @param string $type Type.
	 */
	public function first( string $type ): ?FormBlock {
		foreach ( $this->blocks as $block ) {
			if ( $type === $block->type ) {
				return $block;
			}
		}
		return null;
	}

	/**
	 * Custom fields in order.
	 *
	 * @return list<FormBlock>
	 */
	public function custom_fields(): array {
		return array_values( array_filter( $this->blocks, static fn( FormBlock $b ): bool => $b->is_custom() ) );
	}

	/**
	 * Steps: the blocks between page breaks, with the page break that opens
	 * each step after the first (null for the first step). Empty steps are
	 * dropped.
	 *
	 * @return list<array{break: FormBlock|null, blocks: list<FormBlock>}>
	 */
	public function steps(): array {
		$steps   = array();
		$current = array(
			'break'  => null,
			'blocks' => array(),
		);
		foreach ( $this->blocks as $block ) {
			if ( FormFields::PAGE_BREAK === $block->type ) {
				if ( array() !== $current['blocks'] ) {
					$steps[] = $current;
				}
				$current = array(
					'break'  => $block,
					'blocks' => array(),
				);
				continue;
			}
			$current['blocks'][] = $block;
		}
		if ( array() !== $current['blocks'] ) {
			$steps[] = $current;
		}
		return $steps;
	}

	/**
	 * Applies the rules of a complete form (see the class comment).
	 *
	 * @param list<FormBlock> $blocks Sanitized blocks.
	 * @return list<FormBlock>
	 */
	private static function normalize( array $blocks ): array {
		$out    = array();
		$seen   = array();
		$keys   = array();
		$custom = 0;
		$button = null;
		foreach ( array_slice( $blocks, 0, FormFields::MAX_BLOCKS ) as $block ) {
			if ( FormFields::PAGE_BREAK === $block->type && array() === $out ) {
				continue; // The first step needs no page break.
			}
			if ( in_array( $block->type, FormFields::CORE, true ) ) {
				if ( isset( $seen[ $block->type ] ) ) {
					continue;
				}
				$seen[ $block->type ] = true;
				if ( 'donate-button' === $block->type ) {
					$button = $block;
					continue;
				}
			}
			if ( $block->is_custom() ) {
				if ( ++$custom > FormFields::MAX_CUSTOM ) {
					continue;
				}
				$block = self::with_key( $block, $keys );
			}
			$out[] = $block;
		}
		foreach ( FormFields::REQUIRED as $type ) {
			if ( ! isset( $seen[ $type ] ) && 'donate-button' !== $type ) {
				$out[] = new FormBlock( $type, array() );
			}
		}
		// A page break right before the button would leave it alone in an empty step.
		$last = end( $out );
		while ( false !== $last && FormFields::PAGE_BREAK === $last->type ) {
			array_pop( $out );
			$last = end( $out );
		}
		$out[] = $button ?? new FormBlock( 'donate-button', array() );
		return $out;
	}

	/**
	 * Gives a custom field a unique key (from its label when it has none).
	 *
	 * @param FormBlock           $block Custom field.
	 * @param array<string, bool> $keys  Keys in use (updated).
	 */
	private static function with_key( FormBlock $block, array &$keys ): FormBlock {
		$base = $block->key();
		if ( '' === $base ) {
			$base = FormFields::key( $block->text( 'label' ) );
		}
		$base = '' === $base || ctype_digit( $base[0] ) ? 'field' . ( '' === $base ? '' : '_' . $base ) : $base;
		$base = substr( $base, 0, 36 );
		$key  = $base;
		for ( $i = 2; isset( $keys[ $key ] ); $i++ ) {
			$key = $base . '_' . $i;
		}
		$keys[ $key ] = true;
		return new FormBlock( $block->type, array( 'fieldKey' => $key ) + $block->attrs );
	}
}
