<?php
/**
 * Import of a bank statement file.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking\Import;

use DonateCZ\Banking\BankTransaction;
use DonateCZ\Banking\Matcher;
use DonateCZ\Core\Logger;
use DonateCZ\Repositories\BankTransactionStore;

defined( 'ABSPATH' ) || exit;

/**
 * Parses an uploaded statement in memory (it is never written to disk,
 * owner decision 4. 12. 2026, point 2), stores the new incoming
 * movements and matches them like the Fio download. A movement already
 * stored (same ID or fingerprint) is a duplicate and is not processed
 * again, so the same file may be imported twice safely.
 */
final class StatementImport {

	public const FORMATS = array( GpcParser::PROVIDER, CamtParser::PROVIDER, CsvParser::PROVIDER );

	/**
	 * Constructor.
	 *
	 * @param BankTransactionStore $transactions Storage.
	 * @param Matcher              $matcher      Matching.
	 * @param Logger               $logger       Log.
	 * @param \Closure(): int      $clock        Unix time.
	 */
	public function __construct(
		private BankTransactionStore $transactions,
		private Matcher $matcher,
		private Logger $logger,
		private \Closure $clock,
	) {
	}

	/**
	 * Imports a file.
	 *
	 * @param string                                                                                         $format  gpc, camt or csv.
	 * @param string                                                                                         $bytes   File content.
	 * @param array{delimiter: string, encoding: string, header_rows: int, columns: array<string, int>}|null $mapping CSV mapping.
	 * @param string                                                                                         $account Our account (for CSV).
	 * @return array{ok: bool, reason: string, downloaded: int, new: int, duplicates: int, skipped: int, matched: int, amount_mismatch: int, unmatched: int}
	 */
	public function import( string $format, string $bytes, ?array $mapping, string $account ): array {
		$result = array(
			'ok'              => false,
			'reason'          => '',
			'downloaded'      => 0,
			'new'             => 0,
			'duplicates'      => 0,
			'skipped'         => 0,
			'matched'         => 0,
			'amount_mismatch' => 0,
			'unmatched'       => 0,
		);
		if ( ! in_array( $format, self::FORMATS, true ) ) {
			$result['reason'] = ImportError::BAD_FORMAT;
			return $result;
		}
		$skipped = 0;
		try {
			$movements = match ( $format ) {
				GpcParser::PROVIDER  => GpcParser::parse( $bytes ),
				CamtParser::PROVIDER => CamtParser::parse( $bytes ),
				default              => CsvParser::parse( $bytes, $mapping ?? CsvParser::mapping( array() ), $account, $skipped ),
			};
		} catch ( ImportError $e ) {
			$result['reason'] = $e->reason;
			$this->logger->warning(
				'bank',
				'A bank statement could not be imported.',
				array(
					'format' => $format,
					'reason' => $e->getMessage(),
				)
			);
			return $result;
		}
		$result['skipped']    = $skipped;
		$result['downloaded'] = count( $movements );

		$now   = gmdate( 'Y-m-d H:i:s', ( $this->clock )() );
		$fresh = array();
		try {
			foreach ( $movements as $transaction ) {
				$id = $this->transactions->insert( $transaction, $now );
				if ( null === $id ) {
					++$result['duplicates'];
					continue;
				}
				$transaction->id = $id;
				$fresh[]         = $transaction;
			}
			$result['ok'] = true;
		} catch ( \Throwable $e ) {
			// Saved movements are matched below; importing the file again adds the rest.
			$result['reason'] = 'storage';
			$this->logger->error( 'bank', 'Imported bank movements could not be saved; import the file again.', array( 'error' => get_class( $e ) ) );
		}

		$result['new'] = count( $fresh );
		foreach ( $fresh as $transaction ) {
			try {
				$status = $this->matcher->match( $transaction );
			} catch ( \Throwable $e ) {
				$this->logger->error( 'bank', 'A bank movement could not be matched.', array( 'error' => get_class( $e ) . ': ' . $e->getMessage() ) );
				continue;
			}
			if ( in_array( $status, array( BankTransaction::STATUS_MATCHED, BankTransaction::STATUS_AMOUNT_MISMATCH, BankTransaction::STATUS_UNMATCHED ), true ) ) {
				++$result[ $status ];
			}
		}
		$this->logger->info( 'bank', 'Bank statement imported.', array( 'format' => $format ) + array_intersect_key( $result, array_flip( array( 'downloaded', 'new', 'duplicates', 'skipped', 'matched', 'amount_mismatch', 'unmatched' ) ) ) );
		return $result;
	}

	/**
	 * The bytes of an uploaded file, read into memory; the temporary file
	 * stays where PHP put it and is removed by PHP after the request.
	 *
	 * @param mixed                    $file        Entry of $_FILES.
	 * @param \Closure(string): bool   $is_uploaded is_uploaded_file().
	 * @param \Closure(string): string $read        Reads a file.
	 * @throws ImportError When there is no valid upload.
	 */
	public static function uploaded_bytes( mixed $file, \Closure $is_uploaded, \Closure $read ): string {
		if ( ! is_array( $file ) || ! is_string( $file['tmp_name'] ?? null ) || ! is_int( $file['error'] ?? null ) ) {
			throw new ImportError( ImportError::NOT_UPLOADED );
		}
		if ( in_array( $file['error'], array( UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE ), true ) || ( is_int( $file['size'] ?? null ) && $file['size'] > Statement::MAX_BYTES ) ) {
			throw new ImportError( ImportError::TOO_LARGE );
		}
		if ( UPLOAD_ERR_OK !== $file['error'] || ! $is_uploaded( $file['tmp_name'] ) ) {
			throw new ImportError( ImportError::NOT_UPLOADED );
		}
		$name = is_string( $file['name'] ?? null ) ? strtolower( $file['name'] ) : '';
		if ( 1 !== preg_match( '/\.(gpc|txt|abo|xml|csv)$/D', $name ) ) {
			throw new ImportError( ImportError::BAD_FORMAT, 'extension' );
		}
		$bytes = $read( $file['tmp_name'] );
		Statement::check_size( $bytes );
		return $bytes;
	}
}
