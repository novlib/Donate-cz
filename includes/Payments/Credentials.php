<?php
/**
 * State of the credentials a gateway needs in the current mode.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * Builds and sums up GatewayInterface::credentials() lists. A gateway is
 * configured exactly when every credential is "ok" (one source of truth for
 * the payments tabs, the dashboard alert and the payment flow).
 */
final class Credentials {

	public const OK      = 'ok';
	public const MISSING = 'missing';
	public const INVALID = 'invalid';

	public const READY   = 'ready';
	public const PARTIAL = 'partial';
	public const NONE    = 'none';

	/**
	 * One credential: its label from the gateway's settings fields and its state.
	 *
	 * @param list<array{key: string, type: string, label: string, description: string}> $fields Settings fields of the gateway.
	 * @param string                                                                     $key    Secret name.
	 * @param string                                                                     $value  Current value (stored or from a constant).
	 * @param bool                                                                       $valid  Whether the value has the expected format.
	 * @return array{key: string, label: string, state: string}
	 */
	public static function item( array $fields, string $key, string $value, bool $valid ): array {
		$label = $key;
		foreach ( $fields as $field ) {
			if ( $field['key'] === $key ) {
				$label = $field['label'];
				break;
			}
		}
		return array(
			'key'   => $key,
			'label' => $label,
			'state' => '' === trim( $value ) ? self::MISSING : ( $valid ? self::OK : self::INVALID ),
		);
	}

	/**
	 * Whether every credential is set and valid.
	 *
	 * @param list<array{key: string, label: string, state: string}> $items Credentials.
	 */
	public static function complete( array $items ): bool {
		if ( array() === $items ) {
			return false;
		}
		foreach ( $items as $item ) {
			if ( self::OK !== $item['state'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Summary: "ready" (all set and valid), "none" (nothing set) or "partial".
	 *
	 * @param list<array{key: string, label: string, state: string}> $items Credentials.
	 */
	public static function summary( array $items ): string {
		if ( self::complete( $items ) ) {
			return self::READY;
		}
		foreach ( $items as $item ) {
			if ( self::MISSING !== $item['state'] ) {
				return self::PARTIAL;
			}
		}
		return self::NONE;
	}

	/**
	 * Labels of the credentials in one state.
	 *
	 * @param list<array{key: string, label: string, state: string}> $items Credentials.
	 * @param string                                                 $state State.
	 * @return list<string>
	 */
	public static function labels( array $items, string $state ): array {
		$out = array();
		foreach ( $items as $item ) {
			if ( $state === $item['state'] ) {
				$out[] = $item['label'];
			}
		}
		return $out;
	}
}
