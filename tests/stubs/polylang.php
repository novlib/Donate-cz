<?php
/**
 * Signatures of the Polylang API functions the plugin calls, for static
 * analysis only (never loaded at runtime or in tests).
 *
 * @package DonateCZ
 */

// phpcs:disable

/**
 * @param array<string, mixed> $args Arguments.
 * @return list<string>|list<\stdClass>
 */
function pll_languages_list( array $args = array() ): array {
	return array();
}

function pll_register_string( string $name, string $string, string $context = 'Polylang', bool $multiline = false ): void {
}

/**
 * @return string|false
 */
function pll_translate_string( string $string, string $lang ) {
	return $string;
}

/**
 * @return int|false|null
 */
function pll_get_post( int $post_id, string $lang = '' ) {
	return $post_id;
}

/**
 * @return string|false
 */
function pll_default_language( string $field = 'slug' ) {
	return '';
}
