<?php
/**
 * REST routes of the lists in the administration.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Rest\Admin;

use DonateCZ\Admin\CsvExport;
use DonateCZ\Admin\DonationsPage;
use DonateCZ\Admin\DonorsPage;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\PaymentMethod;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Domain\TotalsScope;
use DonateCZ\Donors\DonorService;
use DonateCZ\Payments\SubscriptionService;
use DonateCZ\Repositories\DonationList;
use DonateCZ\Repositories\DonationStore;
use DonateCZ\Repositories\DonorList;

defined( 'ABSPATH' ) || exit;

/**
 * Lists of donations, monthly donations and donors (spec 11, 13, M11b).
 *
 * The GET routes are read-only and need dcz_view_donations; cancelling a
 * monthly donation needs dcz_manage_donations and an explicit confirmation.
 * Every route needs the REST nonce (AdminAuth). Filters go through the same
 * whitelists as the former PHP screens (DonationList::filters(),
 * DonorList::filters()), values are plain text and the screen renders them
 * as text. The CSV export stays the existing admin-post form; its nonce is
 * returned only to users with dcz_export.
 */
final class ListsController {

	public const DONATIONS     = AdminAuth::PREFIX . '/donations';
	public const SUBSCRIPTIONS = AdminAuth::PREFIX . '/subscriptions';
	public const CANCEL        = AdminAuth::PREFIX . '/subscriptions/(?P<id>[0-9a-f-]{36})/cancel';
	public const DONORS        = AdminAuth::PREFIX . '/donors';

	public const SUBSCRIPTIONS_PER_PAGE = 30;

	/**
	 * Constructor.
	 *
	 * @param \Closure(array<string, mixed>): array{rows: list<array<string, string|null>>, total: int} $donations     One page of DonationList.
	 * @param \Closure(array<string, mixed>): array{rows: list<array<string, mixed>>, total: int}       $donors        One page of DonorList.
	 * @param DonationStore                                                                             $store         Monthly donations and donors.
	 * @param SubscriptionService                                                                       $subscriptions Cancellation and attention.
	 * @param \Closure(int): string                                                                     $campaign      Campaign title ('' when none).
	 * @param \Closure(string, bool): string                                                            $date          Local date (with time) of a UTC datetime.
	 * @param \Closure(): int                                                                           $due           Donors whose anonymization is due.
	 * @param Mode                                                                                      $mode          Payment mode of the site (default of "Include test donations").
	 */
	public function __construct(
		private \Closure $donations,
		private \Closure $donors,
		private DonationStore $store,
		private SubscriptionService $subscriptions,
		private \Closure $campaign,
		private \Closure $date,
		private \Closure $due,
		private Mode $mode = Mode::Live,
	) {
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		$text = array( 'type' => 'string' );
		register_rest_route(
			AdminAuth::NAMESPACE,
			self::DONATIONS,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'donations' ),
				'permission_callback' => AdminAuth::requires( Capabilities::VIEW_DONATIONS ),
				'args'                => array(
					's'        => $text,
					'status'   => $text,
					'mode'     => $text,
					'campaign' => $text,
					'orderby'  => $text,
					'order'    => $text,
					'paged'    => $text,
				),
			)
		);
		register_rest_route(
			AdminAuth::NAMESPACE,
			self::SUBSCRIPTIONS,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'subscriptions' ),
				'permission_callback' => AdminAuth::requires( Capabilities::VIEW_DONATIONS ),
				'args'                => array(
					'status' => $text,
					'paged'  => $text,
				),
			)
		);
		register_rest_route(
			AdminAuth::NAMESPACE,
			self::CANCEL,
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'cancel' ),
				'permission_callback' => AdminAuth::requires( Capabilities::MANAGE_DONATIONS ),
				'args'                => array(
					'confirm' => array(
						'type'     => 'boolean',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			AdminAuth::NAMESPACE,
			self::DONORS,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'donors' ),
				'permission_callback' => AdminAuth::requires( Capabilities::VIEW_DONATIONS ),
				'args'                => array(
					's'       => $text,
					'status'  => $text,
					'tag'     => $text,
					'due'     => $text,
					'test'    => $text,
					'orderby' => $text,
					'order'   => $text,
					'paged'   => $text,
				),
			)
		);
	}

	/**
	 * One-time donations and payments.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function donations( \WP_REST_Request $request ): \WP_REST_Response {
		$filters = DonationList::filters( self::params( $request ) );
		$page    = ( $this->donations )( $filters );
		$rows    = array();
		foreach ( $page['rows'] as $row ) {
			$status   = DonationStatus::tryFrom( (string) $row['status'] );
			$currency = (string) ( $row['currency'] ?? Money::DEFAULT_CURRENCY );
			$refunded = (int) ( $row['refunded_amount'] ?? 0 );
			$method   = (string) ( $row['gateway_method'] ?? '' );
			$gateway  = (string) ( $row['gateway'] ?? '' );
			$rows[]   = array(
				'id'           => (int) $row['id'],
				'url'          => DonationsPage::detail_url( (int) $row['id'] ),
				'date'         => ( $this->date )( (string) $row['created_at'], true ),
				'test'         => Mode::Test->value === $row['mode'],
				'donor'        => trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) ),
				'email'        => (string) ( $row['email'] ?? '' ),
				'amount'       => Money::of( (int) $row['amount'] + (int) ( $row['fee_covered_amount'] ?? 0 ), $currency )->format(),
				'refunded'     => $refunded > 0 ? Money::of( $refunded, $currency )->format() : '',
				'campaign'     => ( $this->campaign )( (int) ( $row['campaign_id'] ?? 0 ) ),
				'status'       => null === $status ? 'unknown' : $status->value,
				'status_label' => null === $status ? (string) $row['status'] : $status->label(),
				'method'       => trim( ( '' === $method ? '' : PaymentMethod::label( $method ) ) . ( '' !== $gateway ? ' (' . $gateway . ')' : '' ) ),
			);
		}
		$statuses = array();
		foreach ( DonationStatus::cases() as $case ) {
			$statuses[] = array(
				'value' => $case->value,
				'label' => $case->label(),
			);
		}
		return self::response(
			array(
				'rows'     => $rows,
				'total'    => $page['total'],
				'per_page' => DonationList::PER_PAGE,
				'filters'  => $filters,
				'statuses' => $statuses,
				'export'   => self::export( 'donations', $filters ),
			)
		);
	}

	/**
	 * Monthly donations.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function subscriptions( \WP_REST_Request $request ): \WP_REST_Response {
		$params = self::params( $request );
		$status = is_string( $params['status'] ?? null ) && null !== SubscriptionStatus::tryFrom( $params['status'] ) ? $params['status'] : '';
		$paged  = isset( $params['paged'] ) && is_scalar( $params['paged'] ) ? max( 1, min( 100000, (int) $params['paged'] ) ) : 1;
		$page   = $this->store->subscription_page( $status, $paged, self::SUBSCRIPTIONS_PER_PAGE );
		$manage = current_user_can( Capabilities::MANAGE_DONATIONS );
		$rows   = array();
		foreach ( $page['items'] as $subscription ) {
			$donor  = $this->store->find_donor( $subscription->donor_id );
			$rows[] = array(
				'id'           => $subscription->public_id,
				'donor'        => trim( (string) ( $donor['first_name'] ?? '' ) . ' ' . (string) ( $donor['last_name'] ?? '' ) ),
				'email'        => (string) ( $donor['email'] ?? '' ),
				'amount'       => $subscription->amount->format(),
				'campaign'     => ( $this->campaign )( $subscription->campaign_id ),
				'gateway'      => $subscription->gateway,
				'gateway_id'   => (string) $subscription->gateway_subscription_id,
				'status'       => $subscription->status->value,
				'status_label' => $subscription->status->label(),
				'reason'       => $subscription->cancel_reason,
				'attention'    => $this->subscriptions->needs_attention( $subscription ),
				'payments'     => $subscription->installments_paid . ( null === $subscription->installments_total ? '' : ' / ' . $subscription->installments_total ),
				'failed'       => $subscription->failed_attempts,
				'next'         => null === $subscription->next_payment_at ? '' : ( $this->date )( $subscription->next_payment_at, false ),
				'created'      => ( $this->date )( $subscription->created_at, false ),
				'can_cancel'   => $manage && ! $subscription->status->is_final(),
			);
		}
		$statuses = array();
		foreach ( SubscriptionStatus::cases() as $case ) {
			$statuses[] = array(
				'value' => $case->value,
				'label' => $case->label(),
			);
		}
		return self::response(
			array(
				'rows'     => $rows,
				'total'    => $page['total'],
				'per_page' => self::SUBSCRIPTIONS_PER_PAGE,
				'filters'  => array(
					'status' => $status,
					'page'   => $paged,
				),
				'statuses' => $statuses,
			)
		);
	}

	/**
	 * Cancels a monthly donation (dcz_manage_donations, confirmed).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function cancel( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( true !== $request->get_param( 'confirm' ) ) {
			return new \WP_Error( 'dcz_confirm', __( 'Please confirm the cancellation.', 'donate-cz' ), array( 'status' => 400 ) );
		}
		$id           = $request->get_param( 'id' );
		$subscription = is_string( $id ) ? $this->store->find_subscription( $id ) : null;
		if ( null === $subscription ) {
			return new \WP_Error( 'dcz_not_found', __( 'The monthly donation does not exist.', 'donate-cz' ), array( 'status' => 404 ) );
		}
		if ( $subscription->status->is_final() ) {
			return new \WP_Error( 'dcz_final', __( 'The monthly donation has already ended.', 'donate-cz' ), array( 'status' => 409 ) );
		}
		if ( ! $this->subscriptions->cancel( $subscription, SubscriptionService::REASON_ADMIN ) ) {
			return new \WP_Error( 'dcz_cancel_failed', __( 'The gateway did not cancel the monthly donation. Please try again or cancel it in the gateway administration.', 'donate-cz' ), array( 'status' => 502 ) );
		}
		return self::response(
			array(
				'ok'      => true,
				'message' => __( 'The monthly donation has been cancelled.', 'donate-cz' ),
			)
		);
	}

	/**
	 * Donors.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function donors( \WP_REST_Request $request ): \WP_REST_Response {
		$filters = DonorList::filters( self::params( $request ), $this->mode );
		$page    = ( $this->donors )( $filters );
		$rows    = array();
		foreach ( $page['rows'] as $row ) {
			$name   = trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) );
			$rows[] = array(
				'id'           => (string) $row['public_id'],
				'url'          => add_query_arg( TotalsScope::QUERY_ARG, $filters['test'], DonorsPage::detail_url( (string) $row['public_id'] ) ),
				'name'         => '' !== $name ? $name : (string) ( $row['company'] ?? '' ),
				'email'        => (string) ( $row['email'] ?? '' ),
				'donations'    => (int) ( $row['donations'] ?? 0 ),
				'total'        => Money::of( (int) ( $row['total'] ?? 0 ) )->format(),
				'last'         => null === ( $row['last_paid'] ?? null ) ? '' : ( $this->date )( (string) $row['last_paid'], true ),
				'tags'         => DonorService::column_to_tags( (string) ( $row['tags'] ?? '' ) ),
				'status'       => (string) ( $row['status'] ?? '' ),
				'status_label' => DonorsPage::status_label( (string) ( $row['status'] ?? '' ) ),
				'test'         => (int) ( $row['test_donations'] ?? 0 ) > 0,
			);
		}
		$statuses = array();
		foreach ( DonorList::STATUSES as $status ) {
			$statuses[] = array(
				'value' => $status,
				'label' => DonorsPage::status_label( $status ),
			);
		}
		$export = $filters;
		unset( $export['due'] );
		return self::response(
			array(
				'rows'     => $rows,
				'total'    => $page['total'],
				'per_page' => DonorList::PER_PAGE,
				'filters'  => $filters,
				'statuses' => $statuses,
				'due'      => ( $this->due )(),
				'test'     => '1' === $filters['test'],
				'export'   => self::export( 'donors', $export ),
			)
		);
	}

	/**
	 * Fields of the existing CSV export form, only for users with dcz_export.
	 *
	 * @param string               $type    donations or donors.
	 * @param array<string, mixed> $filters Validated filters.
	 * @return array{url: string, fields: array<string, string>}|null
	 */
	public static function export( string $type, array $filters ): ?array {
		if ( ! current_user_can( Capabilities::EXPORT ) ) {
			return null;
		}
		$fields = array(
			'action'   => CsvExport::ACTION,
			'type'     => $type,
			'_wpnonce' => wp_create_nonce( CsvExport::ACTION ),
		);
		foreach ( $filters as $key => $value ) {
			if ( 'page' !== $key && is_scalar( $value ) ) {
				$fields[ 'search' === $key ? 's' : (string) $key ] = is_bool( $value ) ? ( $value ? '1' : '' ) : (string) $value;
			}
		}
		return array(
			'url'    => admin_url( 'admin-post.php' ),
			'fields' => $fields,
		);
	}

	/**
	 * Request parameters (validated by the list filters, not here).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @return array<string, mixed>
	 */
	private static function params( \WP_REST_Request $request ): array {
		return $request->get_params();
	}

	/**
	 * Uncached JSON response.
	 *
	 * @param array<string, mixed> $data Data.
	 */
	private static function response( array $data ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data );
		$response->header( 'Cache-Control', 'no-store, max-age=0' );
		return $response;
	}
}
