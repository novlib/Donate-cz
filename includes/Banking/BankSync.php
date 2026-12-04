<?php
/**
 * Downloads and matches bank movements.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking;

use DonateCZ\Core\Logger;
use DonateCZ\Repositories\BankTransactionStore;

defined( 'ABSPATH' ) || exit;

/**
 * One download: the provider's new movements are stored (duplicates are
 * dropped by the unique key) and each new one is matched. Used by the
 * cron job (every 15 minutes by default) and the "Download now" button.
 */
final class BankSync {

	public const LAST_RUN_OPTION = 'dcz_bank_last_run';

	/**
	 * Constructor.
	 *
	 * @param BankProviderInterface                $provider     Movements source.
	 * @param BankTransactionStore                 $transactions Storage.
	 * @param Matcher                              $matcher      Matching.
	 * @param Logger                               $logger       Log.
	 * @param \Closure(): int                      $clock        Unix time.
	 * @param \Closure(array<string, mixed>): void $remember     Stores the last result (for the administration).
	 */
	public function __construct(
		private BankProviderInterface $provider,
		private BankTransactionStore $transactions,
		private Matcher $matcher,
		private Logger $logger,
		private \Closure $clock,
		private \Closure $remember,
	) {
	}

	/**
	 * Downloads and matches.
	 *
	 * @return array{ok: bool, reason: string, retry_after: int, downloaded: int, new: int, duplicates: int, matched: int, amount_mismatch: int, unmatched: int}
	 */
	public function run(): array {
		$result = array(
			'ok'              => false,
			'reason'          => '',
			'retry_after'     => 0,
			'downloaded'      => 0,
			'new'             => 0,
			'duplicates'      => 0,
			'matched'         => 0,
			'amount_mismatch' => 0,
			'unmatched'       => 0,
		);
		$now    = gmdate( 'Y-m-d H:i:s', ( $this->clock )() );
		$fresh  = array();
		try {
			$result['downloaded'] = $this->provider->fetch(
				function ( array $movements ) use ( $now, &$fresh, &$result ): void {
					foreach ( $movements as $transaction ) {
						$id = $this->transactions->insert( $transaction, $now );
						if ( null === $id ) {
							++$result['duplicates'];
							continue;
						}
						$transaction->id = $id;
						$fresh[]         = $transaction;
					}
				}
			);
			$result['ok']         = true;
		} catch ( BankProviderError $e ) {
			$result['reason']      = $e->reason;
			$result['retry_after'] = $e->retry_after;
			if ( ! in_array( $e->reason, array( BankProviderError::RATE_LIMITED, BankProviderError::BUSY ), true ) ) {
				$this->logger->warning(
					'bank',
					'Bank movements could not be downloaded.',
					array(
						'reason' => $e->reason,
						'error'  => $e->getMessage(),
					)
				);
			}
		} catch ( \Throwable $e ) {
			$result['reason'] = 'storage';
			$this->logger->error( 'bank', 'Bank movements could not be saved; the download is repeated next time.', array( 'error' => get_class( $e ) ) );
		}

		$result['new'] = count( $fresh );
		foreach ( $fresh as $transaction ) {
			try {
				$status = $this->matcher->match( $transaction );
			} catch ( \Throwable $e ) {
				$this->logger->error( 'bank', 'A bank movement could not be matched.', array( 'error' => get_class( $e ) . ': ' . $e->getMessage() ) );
				continue;
			}
			if ( isset( $result[ $status ] ) && is_int( $result[ $status ] ) ) {
				++$result[ $status ];
			}
		}
		if ( $result['new'] > 0 ) {
			$this->logger->info( 'bank', 'Bank movements downloaded.', array_intersect_key( $result, array_flip( array( 'new', 'duplicates', 'matched', 'amount_mismatch', 'unmatched' ) ) ) );
		}
		if ( BankProviderError::RATE_LIMITED !== $result['reason'] && BankProviderError::BUSY !== $result['reason'] ) {
			( $this->remember )( array( 'time' => ( $this->clock )() ) + $result );
		}
		return $result;
	}
}
