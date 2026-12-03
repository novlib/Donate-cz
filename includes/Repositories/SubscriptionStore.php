<?php
/**
 * Storage of monthly donations.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Repositories;

use DonateCZ\Domain\Donation;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;

defined( 'ABSPATH' ) || exit;

/**
 * Subscriptions (spec 3.2, 8). Every payment of a subscription is a row in
 * dcz_donations with subscription_id set.
 */
interface SubscriptionStore {

	/**
	 * Inserts a subscription and returns its ID.
	 *
	 * @param Subscription $subscription Subscription.
	 */
	public function insert_subscription( Subscription $subscription ): int;

	/**
	 * Saves a subscription.
	 *
	 * @param Subscription $subscription Subscription with an ID.
	 */
	public function update_subscription( Subscription $subscription ): void;

	/**
	 * Finds a subscription by public ID.
	 *
	 * @param string $public_id UUID.
	 */
	public function find_subscription( string $public_id ): ?Subscription;

	/**
	 * Finds a subscription by internal ID.
	 *
	 * @param int $id ID.
	 */
	public function find_subscription_by_id( int $id ): ?Subscription;

	/**
	 * Finds a subscription by the gateway's subscription ID.
	 *
	 * @param string $gateway         Gateway ID.
	 * @param string $subscription_id Gateway subscription ID.
	 */
	public function find_subscription_by_gateway_id( string $gateway, string $subscription_id ): ?Subscription;

	/**
	 * Payments of a subscription, newest first.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @return list<Donation>
	 */
	public function subscription_donations( int $subscription_id ): array;

	/**
	 * Running subscriptions of a renewal mode whose next payment is due.
	 *
	 * @param RenewalMode $mode  Renewal mode.
	 * @param string      $now   UTC datetime.
	 * @param int         $limit Batch size.
	 * @return list<Subscription>
	 */
	public function due_subscriptions( RenewalMode $mode, string $now, int $limit ): array;

	/**
	 * Subscriptions of a donor, newest first.
	 *
	 * @param int $donor_id Donor ID.
	 * @return list<Subscription>
	 */
	public function donor_subscriptions( int $donor_id ): array;

	/**
	 * One page of subscriptions for the administration, newest first.
	 *
	 * @param string $status   Status filter ('' = all).
	 * @param int    $page     Page (1-based).
	 * @param int    $per_page Rows per page.
	 * @return array{items: list<Subscription>, total: int}
	 */
	public function subscription_page( string $status, int $page, int $per_page ): array;
}
