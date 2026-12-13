<?php
/**
 * Campaigns from an array.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\Campaigns\CampaignSource;
use DonateCZ\Domain\Campaign;

/**
 * CampaignSource for tests.
 */
final class ArrayCampaignSource implements CampaignSource {

	/** @var array<int, Campaign> */
	public array $campaigns = array();

	/**
	 * Adds an active, published campaign.
	 *
	 * @param int                  $id       ID.
	 * @param array<string, mixed> $settings Settings (sanitized).
	 */
	public function add( int $id, array $settings = array() ): Campaign {
		$campaign               = new Campaign( Campaign::sanitize( array_merge( array( 'status' => 'active' ), $settings ) ) );
		$campaign->id           = $id;
		$campaign->title        = 'Campaign ' . $id;
		$campaign->published    = true;
		$this->campaigns[ $id ] = $campaign;
		return $campaign;
	}

	public function find( int $id ): ?Campaign {
		return $this->campaigns[ $id ] ?? null;
	}

	public function find_by_form_id( string $form_id ): ?Campaign {
		foreach ( $this->campaigns as $campaign ) {
			if ( '' !== $form_id && $form_id === $campaign->form_id ) {
				return $campaign;
			}
		}
		return null;
	}

	public function published( int $limit ): array {
		$out = array_values( array_filter( array_reverse( $this->campaigns, true ), static fn( Campaign $c ): bool => $c->published ) );
		return array_slice( $out, 0, max( 1, min( 100, $limit ) ) );
	}
}
