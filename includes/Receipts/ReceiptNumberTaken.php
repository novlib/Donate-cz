<?php
/**
 * A receipt number already exists.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Receipts;

defined( 'ABSPATH' ) || exit;

/**
 * Thrown by ReceiptStore::insert() when the unique number or sequence is
 * taken (a parallel request was faster); the caller takes the next one.
 */
final class ReceiptNumberTaken extends \RuntimeException {
}
