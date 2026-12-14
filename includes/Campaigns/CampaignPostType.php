<?php
/**
 * The dcz_campaign post type.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Campaigns;

use DonateCZ\Admin\Admin;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Campaign;
use DonateCZ\Forms\FormDefaults;

defined( 'ABSPATH' ) || exit;

/**
 * Campaigns are not public (spec 3.1): no archive, no single pages, shown
 * only through shortcodes. Every capability maps to dcz_manage_campaigns.
 */
final class CampaignPostType {

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'init', array( self::class, 'register_post_type' ) );
	}

	/**
	 * Capability map: all primitive capabilities require dcz_manage_campaigns.
	 *
	 * @return array<string, string>
	 */
	public static function capabilities(): array {
		$caps = array();
		foreach ( array( 'edit_posts', 'edit_others_posts', 'edit_private_posts', 'edit_published_posts', 'publish_posts', 'read_private_posts', 'delete_posts', 'delete_others_posts', 'delete_private_posts', 'delete_published_posts', 'create_posts' ) as $cap ) {
			$caps[ $cap ] = Capabilities::MANAGE_CAMPAIGNS;
		}
		$caps['edit_post']   = 'edit_dcz_campaign';
		$caps['read_post']   = 'read_dcz_campaign';
		$caps['delete_post'] = 'delete_dcz_campaign';
		return $caps;
	}

	/**
	 * Registers the post type.
	 */
	public static function register_post_type(): void {
		register_post_type(
			Campaign::POST_TYPE,
			array(
				'labels'              => array(
					'name'               => __( 'Campaigns', 'donate-cz' ),
					'singular_name'      => __( 'Campaign', 'donate-cz' ),
					'add_new'            => __( 'Add campaign', 'donate-cz' ),
					'add_new_item'       => __( 'Add new campaign', 'donate-cz' ),
					'edit_item'          => __( 'Edit campaign', 'donate-cz' ),
					'new_item'           => __( 'New campaign', 'donate-cz' ),
					'view_item'          => __( 'View campaign', 'donate-cz' ),
					'search_items'       => __( 'Search campaigns', 'donate-cz' ),
					'not_found'          => __( 'No campaigns found.', 'donate-cz' ),
					'not_found_in_trash' => __( 'No campaigns found in the trash.', 'donate-cz' ),
					'all_items'          => __( 'Campaigns', 'donate-cz' ),
					'menu_name'          => __( 'Campaigns', 'donate-cz' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => Admin::MENU_SLUG,
				'show_in_nav_menus'   => false,
				'show_in_rest'        => true,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'hierarchical'        => false,
				'supports'            => array( 'title', 'editor', 'excerpt', 'thumbnail', 'revisions' ),
				// The content is the donation form (M12 F7).
				'template'            => FormDefaults::template(),
				'capability_type'     => array( 'dcz_campaign', 'dcz_campaigns' ),
				'capabilities'        => self::capabilities(),
				'map_meta_cap'        => true,
			)
		);
	}
}
