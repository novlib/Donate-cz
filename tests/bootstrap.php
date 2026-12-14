<?php
/**
 * PHPUnit bootstrap for unit tests (no WordPress loaded).
 *
 * Plugin classes load through the plugin's own autoloader, exactly as in
 * production; WordPress functions come from tests/support/wp-shims.php.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

require dirname( __DIR__ ) . '/vendor/autoload.php';
require __DIR__ . '/support/wp-test-state.php';
require __DIR__ . '/support/wp-shims.php';
require dirname( __DIR__ ) . '/includes/Core/Autoloader.php';

\DonateCZ\Core\Autoloader::register( dirname( __DIR__ ) . '/includes' );

require __DIR__ . '/support/ArrayOptionStore.php';
require __DIR__ . '/support/MemoryTableWriter.php';
require __DIR__ . '/support/FakeLock.php';
require __DIR__ . '/support/MemoryDonationStore.php';
require __DIR__ . '/support/MemoryCounterStore.php';
require __DIR__ . '/support/ArrayCampaignSource.php';
require __DIR__ . '/support/WpTestCase.php';
require __DIR__ . '/support/TestKeys.php';
require __DIR__ . '/support/MemoryOrderNumbers.php';
require __DIR__ . '/support/FakeHttpClient.php';
require __DIR__ . '/support/MemoryBankTransactionStore.php';
require __DIR__ . '/support/MemoryReceiptStore.php';
require __DIR__ . '/support/MemoryDonorStore.php';
require __DIR__ . '/support/MemoryReportStore.php';
require __DIR__ . '/support/MemoryLock.php';
require __DIR__ . '/support/ArrayTokenCache.php';
require __DIR__ . '/support/FakeLanguage.php';
require __DIR__ . '/support/MemoryTokenStore.php';
require __DIR__ . '/support/ReminderGateway.php';
require __DIR__ . '/support/DonationFlow.php';
