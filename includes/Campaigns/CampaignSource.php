<?php
/**
 * Read access to campaigns.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Campaigns;

use DonateCZ\Domain\Campaign;

defined( 'ABSPATH' ) || exit;

/**
 * Loads campaigns (WordPress posts in production, arrays in tests).
 */
interface CampaignSource {

	/**
	 * Campaign by ID, or null when it does not exist or is not a campaign.
	 *
	 * @param int $id Post ID.
	 */
	public function find( int $id ): ?Campaign;

	/**
	 * Campaign by its form ID ([donate_cz_form id="…"]), or null.
	 *
	 * @param string $form_id Form ID.
	 */
	public function find_by_form_id( string $form_id ): ?Campaign;

	/**
	 * Published campaigns, newest first.
	 *
	 * @param int $limit At most this many (1-100).
	 * @return list<Campaign>
	 */
	public function published( int $limit ): array;
}
