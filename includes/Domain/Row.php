<?php
/**
 * Helpers for converting database rows.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Small, side-effect-free conversions shared by entities.
 */
final class Row {

	/**
	 * Reads an integer column that may be NULL.
	 *
	 * @param array<string, mixed> $row Row.
	 * @param string               $key Column.
	 */
	public static function nullable_int( array $row, string $key ): ?int {
		return isset( $row[ $key ] ) && '' !== $row[ $key ] ? (int) $row[ $key ] : null;
	}

	/**
	 * Reads a string column that may be NULL.
	 *
	 * @param array<string, mixed> $row Row.
	 * @param string               $key Column.
	 */
	public static function nullable_string( array $row, string $key ): ?string {
		return isset( $row[ $key ] ) && '' !== $row[ $key ] ? (string) $row[ $key ] : null;
	}

	/**
	 * Decodes a JSON column into an array (never unserialize()).
	 *
	 * @param array<string, mixed> $row Row.
	 * @param string               $key Column.
	 * @return array<string, mixed>
	 */
	public static function json_array( array $row, string $key ): array {
		if ( empty( $row[ $key ] ) || ! is_string( $row[ $key ] ) ) {
			return array();
		}
		$data = json_decode( $row[ $key ], true, 32 );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Encodes an array for a JSON column; empty arrays are stored as NULL.
	 *
	 * @param array<mixed> $data Data.
	 */
	public static function encode_json( array $data ): ?string {
		if ( array() === $data ) {
			return null;
		}
		$json = json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Pure helper, also used without WordPress.
		return false === $json ? null : $json;
	}
}
