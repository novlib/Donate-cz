<?php
/**
 * System alerts on the dashboard.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Banking\BankTokenMonitor;
use DonateCZ\Banking\BankTransaction;
use DonateCZ\Core\Capabilities;
use DonateCZ\Core\Container;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\TotalsScope;
use DonateCZ\Donors\DonorPrivacy;
use DonateCZ\Frontend\Templates;
use DonateCZ\Payments\GatewayInterface;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Repositories\BankTransactionStore;
use DonateCZ\Repositories\ReportStore;

defined( 'ABSPATH' ) || exit;

/**
 * Things the site owner should fix or know about. Every alert is shown only
 * to users who may act on it.
 */
final class SystemAlerts {

	/**
	 * Constructor.
	 *
	 * @param Mode                                    $mode         Payment mode.
	 * @param \Closure(): string                      $organization Organization name.
	 * @param \Closure(): bool                        $has_gateway  A real payment gateway is set up.
	 * @param \Closure(): bool                        $bank_token   The bank API token needs attention.
	 * @param \Closure(): int                         $due_donors   Donors whose archiving period is over.
	 * @param \Closure(): int                         $failed       Payments failed in the last 7 days.
	 * @param \Closure(): int                         $unmatched    Unmatched bank movements.
	 * @param \Closure(): array{0: string, 1: string} $receipts     Receipts folder check (status, message).
	 * @param \Closure(): int                         $templates    Outdated template copies in the theme.
	 * @param \Closure(string): string                $page_url     URL of a plugin screen (page slug with query).
	 */
	public function __construct(
		private Mode $mode,
		private \Closure $organization,
		private \Closure $has_gateway,
		private \Closure $bank_token,
		private \Closure $due_donors,
		private \Closure $failed,
		private \Closure $unmatched,
		private \Closure $receipts,
		private \Closure $templates,
		private \Closure $page_url
	) {
	}

	/**
	 * Result of the receipts folder check is cached: it sends an HTTP request.
	 * The cache belongs to one configuration (see receipts_fingerprint()) and
	 * Tools, System status refreshes it.
	 */
	public const RECEIPTS_CACHE = 'dcz_receipts_folder_check';

	/**
	 * What the receipts check depends on: DCZ_RECEIPTS_DIR, open_basedir and
	 * the plugin version. Until 1.0.4 the dashboard kept an old result for
	 * 12 hours after wp-config.php changed.
	 */
	public static function receipts_fingerprint(): string {
		$constant = defined( 'DCZ_RECEIPTS_DIR' ) ? constant( 'DCZ_RECEIPTS_DIR' ) : null;
		return md5( (string) wp_json_encode( array( $constant, (string) ini_get( 'open_basedir' ), DCZ_VERSION ) ) );
	}

	/**
	 * Cache key of the receipts check: the message is translated, one per language.
	 */
	private static function receipts_cache_key(): string {
		return self::RECEIPTS_CACHE . '_' . sanitize_key( get_user_locale() );
	}

	/**
	 * Stores a fresh result of the receipts check (System status computed it).
	 *
	 * @param array{0: string, 1: string} $result Status and message.
	 */
	public static function remember_receipts( array $result ): void {
		set_transient( self::receipts_cache_key(), array( self::receipts_fingerprint(), $result[0], $result[1] ), 12 * HOUR_IN_SECONDS );
	}

	/**
	 * Whether a gateway for card or bank-button payments is set up. The bank
	 * transfer (instructions only) and the development mock do not count:
	 * until 1.0.3 a set bank account hid the "no payment gateway" alert.
	 *
	 * @param array<string, GatewayInterface> $configured Configured gateways.
	 */
	public static function has_online_gateway( array $configured ): bool {
		foreach ( $configured as $gateway ) {
			if ( ! in_array( $gateway->id(), array( 'mock', 'transfer' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Alerts wired to the plugin services.
	 *
	 * @param Container $c Services.
	 */
	public static function for_container( Container $c ): self {
		$settings = $c->get( Settings::class );
		return new self(
			$settings->mode(),
			static fn(): string => (string) $settings->get( 'organization_name' ),
			static fn(): bool => self::has_online_gateway( $c->get( GatewayRegistry::class )->configured() ),
			static fn(): bool => null !== $c->get( BankTokenMonitor::class )->problem(),
			static fn(): int => $c->get( DonorPrivacy::class )->due_count(),
			static function () use ( $c, $settings ): int {
				$failed = 0;
				foreach ( $c->get( ReportStore::class )->created_statuses( gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS ), gmdate( 'Y-m-d H:i:s', time() + 60 ), TotalsScope::default_for( $settings->mode() ) ) as $row ) {
					$failed += DonationStatus::Failed->value === $row['status'] ? $row['count'] : 0;
				}
				return $failed;
			},
			static fn(): int => (int) ( $c->get( BankTransactionStore::class )->counts()[ BankTransaction::STATUS_UNMATCHED ] ?? 0 ),
			static function (): array {
				$cached = get_transient( self::receipts_cache_key() );
				if ( is_array( $cached ) && isset( $cached[0], $cached[1], $cached[2] ) && self::receipts_fingerprint() === $cached[0] && is_string( $cached[1] ) && is_string( $cached[2] ) ) {
					return array( $cached[1], $cached[2] );
				}
				$result = ToolsPage::receipt_storage()->check();
				self::remember_receipts( $result );
				return $result;
			},
			static fn(): int => count( Templates::from_wordpress()->outdated() ),
			static fn( string $page ): string => admin_url( 'admin.php?page=' . $page )
		);
	}

	/**
	 * Alerts for the current user, most serious first.
	 *
	 * @return list<array{type: string, text: string, url: string}>
	 */
	public function all(): array {
		$out      = array();
		$settings = current_user_can( Capabilities::MANAGE_SETTINGS );
		$url      = fn( string $page, bool $allowed ): string => $allowed ? ( $this->page_url )( $page ) : '';

		if ( Mode::Test === $this->mode ) {
			$out[] = $this->alert( 'warning', __( 'Test mode is on. No real payments are processed and the figures are test donations.', 'donate-cz' ), $url( Admin::SETTINGS_SLUG, $settings ) );
		}
		if ( ! ( $this->has_gateway )() ) {
			$out[] = $this->alert( 'error', __( 'No payment gateway is set up, so donors cannot pay by card or bank button.', 'donate-cz' ), $url( GatewaysPage::SLUG, $settings ) );
		}
		if ( $settings ) {
			[ $status, $message ] = ( $this->receipts )();
			if ( 'ok' !== $status ) {
				$out[] = $this->alert( 'error' === $status ? 'error' : 'warning', $message, $url( Admin::TOOLS_SLUG, true ) );
			}
			$templates = ( $this->templates )();
			if ( $templates > 0 ) {
				$out[] = $this->alert(
					'info',
					/* translators: %s: number of template files. */
					sprintf( _n( '%s template copy in the theme is older than the plugin.', '%s template copies in the theme are older than the plugin.', $templates, 'donate-cz' ), (string) $templates ),
					$url( Admin::TOOLS_SLUG, true )
				);
			}
		}
		if ( '' === trim( ( $this->organization )() ) ) {
			$out[] = $this->alert( 'warning', __( 'The organization name is not filled in. It appears in e-mails and on receipts.', 'donate-cz' ), $url( Admin::SETTINGS_SLUG, $settings ) );
		}
		$manage = current_user_can( Capabilities::MANAGE_DONATIONS );
		if ( ( $this->bank_token )() ) {
			$out[] = $this->alert( 'warning', __( 'The bank API token needs attention.', 'donate-cz' ), $url( BankPage::SLUG, $manage ) );
		}
		$unmatched = $manage ? ( $this->unmatched )() : 0;
		if ( $unmatched > 0 ) {
			$out[] = $this->alert(
				'info',
				/* translators: %s: number of bank movements. */
				sprintf( _n( '%s bank movement is not matched to a donation.', '%s bank movements are not matched to a donation.', $unmatched, 'donate-cz' ), (string) $unmatched ),
				$url( BankPage::SLUG, true )
			);
		}
		$due = ( $this->due_donors )();
		if ( $due > 0 ) {
			$out[] = $this->alert(
				'warning',
				/* translators: %s: number of donors. */
				sprintf( _n( 'The archiving period of the receipts is over for %s donor. Review the donor and finish the anonymization.', 'The archiving period of the receipts is over for %s donors. Review them and finish the anonymization.', $due, 'donate-cz' ), (string) $due ),
				$url( DonorsPage::SLUG . '&due=1', current_user_can( Capabilities::MANAGE_DONORS ) )
			);
		}
		$failed = ( $this->failed )();
		if ( $failed > 0 ) {
			$out[] = $this->alert(
				'info',
				/* translators: %s: number of payments. */
				sprintf( _n( '%s payment failed in the last 7 days.', '%s payments failed in the last 7 days.', $failed, 'donate-cz' ), (string) $failed ),
				$url( DonationsPage::SLUG . '&status=failed', true )
			);
		}

		$rank = array(
			'error'   => 0,
			'warning' => 1,
			'info'    => 2,
		);
		usort( $out, static fn( array $a, array $b ): int => $rank[ $a['type'] ] <=> $rank[ $b['type'] ] );
		return $out;
	}

	/**
	 * One alert.
	 *
	 * @param string $type Type (error, warning, info).
	 * @param string $text Plain text.
	 * @param string $url  Link, empty for none.
	 * @return array{type: string, text: string, url: string}
	 */
	private function alert( string $type, string $text, string $url ): array {
		return array(
			'type' => $type,
			'text' => wp_strip_all_tags( $text ),
			'url'  => '' === $url ? '' : esc_url_raw( $url ),
		);
	}
}
