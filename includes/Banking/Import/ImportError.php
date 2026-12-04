<?php
/**
 * A statement file that cannot be imported.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking\Import;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by the statement parsers. The message is a fixed English text
 * for the administrator (translated by the screen through the reason);
 * it never contains file content.
 */
final class ImportError extends \RuntimeException {

	public const EMPTY_FILE   = 'empty';
	public const TOO_LARGE    = 'too_large';
	public const BAD_FORMAT   = 'bad_format';
	public const UNSAFE_XML   = 'unsafe_xml';
	public const BAD_MAPPING  = 'bad_mapping';
	public const TOO_MANY     = 'too_many';
	public const NOT_UPLOADED = 'not_uploaded';

	/**
	 * Constructor.
	 *
	 * @param string $reason Reason constant.
	 * @param string $detail Fixed technical detail (never file content).
	 */
	public function __construct( public readonly string $reason, string $detail = '' ) {
		parent::__construct( '' === $detail ? $reason : $reason . ': ' . $detail );
	}
}
