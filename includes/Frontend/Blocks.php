<?php
/**
 * Dynamic Gutenberg blocks.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Frontend;

use DonateCZ\Core\AssetUrl;
use DonateCZ\Admin\CampaignEditor;
use DonateCZ\Campaigns\CampaignSource;

defined( 'ABSPATH' ) || exit;

/**
 * Thin dynamic blocks (spec 12.2): each block only turns its attributes
 * into shortcode attributes and calls the same PHP renderer, so there is
 * no duplicated logic and every value is validated the same way. The
 * editor script is plain JavaScript without a build step; its texts and
 * the attribute definitions come from PHP (translated in the .po file).
 */
final class Blocks {

	public const HANDLE          = 'dcz-blocks';
	public const BLOCK_NAMESPACE = 'donate-cz';

	/**
	 * Constructor.
	 *
	 * @param array<string, callable(array<string, string>): string> $renderers Shortcode callbacks by block slug.
	 * @param CampaignSource                                         $campaigns Campaigns (editor choices).
	 * @param (\Closure(): array<string, string>)|null               $presets   Appearance presets (ID => name).
	 */
	public function __construct(
		private array $renderers,
		private CampaignSource $campaigns,
		private ?\Closure $presets = null
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_blocks' ), 20 );
		add_action( 'enqueue_block_editor_assets', array( $this, 'editor_config' ) );
	}

	/**
	 * Block definitions: shortcode attributes with their editor controls.
	 *
	 * @return array<string, array{title: string, description: string, icon: string, attributes: array<string, array{type: string, default: string|bool, control: string, label: string, options?: array<string, string>, empty?: string}>}>
	 */
	public static function definitions(): array {
		$campaign  = array(
			'type'    => 'string',
			'default' => '',
			'control' => 'campaign',
			'label'   => __( 'Campaign', 'donate-cz' ),
		);
		$classes   = array(
			'type'    => 'string',
			'default' => '',
			'control' => 'text',
			'label'   => __( 'Extra CSS classes', 'donate-cz' ),
		);
		$theme     = array(
			'type'    => 'string',
			'default' => '',
			'control' => 'theme',
			'label'   => __( 'Appearance preset', 'donate-cz' ),
		);
		$text      = static fn( string $label ): array => array(
			'type'    => 'string',
			'default' => '',
			'control' => 'text',
			'label'   => $label,
		);
		$select    = static fn( string $label, array $options ): array => array(
			'type'    => 'string',
			'default' => '',
			'control' => 'select',
			'label'   => $label,
			'options' => array( '' => __( 'Default', 'donate-cz' ) ) + $options,
		);
		$toggle    = static fn( string $label, bool $initial ): array => array(
			'type'    => 'boolean',
			'default' => $initial,
			'control' => 'toggle',
			'label'   => $label,
		);
		$show_form = $select(
			__( 'How to donate', 'donate-cz' ),
			array(
				'modal'  => __( 'Button with a pop-up form', 'donate-cz' ),
				'inline' => __( 'Form in the card', 'donate-cz' ),
				'link'   => __( 'Link to a page', 'donate-cz' ),
			)
		);

		return array(
			'form'      => array(
				'title'       => __( 'Donation form', 'donate-cz' ),
				'description' => __( 'Donation form of a campaign.', 'donate-cz' ),
				'icon'        => 'heart',
				'attributes'  => array(
					'id'               => $campaign,
					'layout'           => $select(
						__( 'Layout', 'donate-cz' ),
						array(
							'stepper' => __( 'Steps', 'donate-cz' ),
							'single'  => __( 'One page', 'donate-cz' ),
						)
					),
					'amounts'          => $text( __( 'Amounts (e.g. 200, 500, 1000)', 'donate-cz' ) ),
					'default_amount'   => $text( __( 'Preselected amount', 'donate-cz' ) ),
					'frequency'        => $select(
						__( 'Frequency', 'donate-cz' ),
						array(
							'both'            => __( 'One-time and monthly', 'donate-cz' ),
							'monthly_default' => __( 'Monthly preselected', 'donate-cz' ),
							'once'            => __( 'One-time only', 'donate-cz' ),
							'monthly'         => __( 'Monthly only', 'donate-cz' ),
						)
					),
					'show_title'       => $toggle( __( 'Show the title', 'donate-cz' ), true ),
					'show_goal'        => $toggle( __( 'Show the goal', 'donate-cz' ), true ),
					'show_description' => $toggle( __( 'Show the description', 'donate-cz' ), false ),
					'button_text'      => $text( __( 'Button text', 'donate-cz' ) ),
					'theme'            => $theme,
					'class'            => $classes,
				),
			),
			'button'    => array(
				'title'       => __( 'Donate button', 'donate-cz' ),
				'description' => __( 'Button that opens the donation form in a pop-up window.', 'donate-cz' ),
				'icon'        => 'button',
				'attributes'  => array(
					'id'        => $campaign,
					'text'      => $text( __( 'Button text', 'donate-cz' ) ),
					'style'     => $select(
						__( 'Style', 'donate-cz' ),
						array(
							'primary' => __( 'Filled', 'donate-cz' ),
							'outline' => __( 'Outline', 'donate-cz' ),
							'link'    => __( 'Link', 'donate-cz' ),
						)
					),
					'amount'    => $text( __( 'Preselected amount', 'donate-cz' ) ),
					'frequency' => $select(
						__( 'Frequency', 'donate-cz' ),
						array(
							'both'            => __( 'One-time and monthly', 'donate-cz' ),
							'monthly_default' => __( 'Monthly preselected', 'donate-cz' ),
							'once'            => __( 'One-time only', 'donate-cz' ),
							'monthly'         => __( 'Monthly only', 'donate-cz' ),
						)
					),
					'theme'     => $theme,
					'class'     => $classes,
				),
			),
			'progress'  => array(
				'title'       => __( 'Campaign progress', 'donate-cz' ),
				'description' => __( 'How much of the goal has been raised.', 'donate-cz' ),
				'icon'        => 'chart-bar',
				'attributes'  => array(
					'id'    => $campaign,
					'style' => $select(
						__( 'Style', 'donate-cz' ),
						array(
							'bar'    => __( 'Bar', 'donate-cz' ),
							'circle' => __( 'Circle', 'donate-cz' ),
						)
					),
					'live'  => $toggle( __( 'Update without reloading the page', 'donate-cz' ), false ),
					'theme' => $theme,
					'class' => $classes,
				),
			),
			'campaign'  => array(
				'title'       => __( 'Campaign card', 'donate-cz' ),
				'description' => __( 'Image, summary, progress and a way to donate.', 'donate-cz' ),
				'icon'        => 'id-alt',
				'attributes'  => array(
					'id'        => $campaign,
					'layout'    => $select(
						__( 'Layout', 'donate-cz' ),
						array(
							'vertical'   => __( 'Image above', 'donate-cz' ),
							'horizontal' => __( 'Image beside', 'donate-cz' ),
						)
					),
					'show_form' => $show_form,
					'url'       => $text( __( 'Page with the form (for a link)', 'donate-cz' ) ),
					'theme'     => $theme,
					'class'     => $classes,
				),
			),
			'campaigns' => array(
				'title'       => __( 'Campaign list', 'donate-cz' ),
				'description' => __( 'Grid of campaign cards.', 'donate-cz' ),
				'icon'        => 'grid-view',
				'attributes'  => array(
					'type'      => $select( __( 'Type', 'donate-cz' ), CampaignEditor::type_labels() ),
					'status'    => $select(
						__( 'Campaigns', 'donate-cz' ),
						array(
							'active'    => __( 'Running', 'donate-cz' ),
							'completed' => __( 'Finished', 'donate-cz' ),
							'all'       => __( 'All', 'donate-cz' ),
						)
					),
					'limit'     => $text( __( 'Number of campaigns (max. 24)', 'donate-cz' ) ),
					'columns'   => $select(
						__( 'Columns', 'donate-cz' ),
						array(
							'1' => '1',
							'2' => '2',
							'3' => '3',
							'4' => '4',
						)
					),
					'order'     => $select(
						__( 'Order', 'donate-cz' ),
						array(
							'newest' => __( 'Newest first', 'donate-cz' ),
							'oldest' => __( 'Oldest first', 'donate-cz' ),
							'title'  => __( 'By title', 'donate-cz' ),
							'ending' => __( 'Ending soonest', 'donate-cz' ),
						)
					),
					'show_form' => $show_form,
					'theme'     => $theme,
					'class'     => $classes,
				),
			),
			'donors'    => array(
				'title'       => __( 'Latest donors', 'donate-cz' ),
				'description' => __( 'Thanks to the latest donors (first name and initial, anonymous donors hidden).', 'donate-cz' ),
				'icon'        => 'groups',
				'attributes'  => array(
					'id'          => array( 'empty' => __( 'All campaigns', 'donate-cz' ) ) + $campaign,
					'limit'       => $text( __( 'Number of donors (max. 50)', 'donate-cz' ) ),
					'show_amount' => $toggle( __( 'Show amounts', 'donate-cz' ), false ),
					'show_date'   => $toggle( __( 'Show dates', 'donate-cz' ), true ),
					'style'       => $select(
						__( 'Style', 'donate-cz' ),
						array(
							'list' => __( 'List', 'donate-cz' ),
							'wall' => __( 'Wall', 'donate-cz' ),
						)
					),
					'theme'       => $theme,
					'class'       => $classes,
				),
			),
			'stats'     => array(
				'title'       => __( 'Campaign figure', 'donate-cz' ),
				'description' => __( 'One number of a campaign for your own layout.', 'donate-cz' ),
				'icon'        => 'performance',
				'attributes'  => array(
					'id'     => $campaign,
					'show'   => $select(
						__( 'Figure', 'donate-cz' ),
						array(
							'raised'    => __( 'Raised', 'donate-cz' ),
							'donors'    => __( 'Donors', 'donate-cz' ),
							'donations' => __( 'Donations', 'donate-cz' ),
							'goal'      => __( 'Goal', 'donate-cz' ),
							'percent'   => __( 'Percent of the goal', 'donate-cz' ),
							'remaining' => __( 'Left to the goal', 'donate-cz' ),
							'days_left' => __( 'Days left', 'donate-cz' ),
						)
					),
					'format' => $select(
						__( 'Format', 'donate-cz' ),
						array(
							'text'   => __( 'With units', 'donate-cz' ),
							'number' => __( 'Number only', 'donate-cz' ),
						)
					),
					'class'  => $classes,
				),
			),
			'share'     => array(
				'title'       => __( 'Share campaign', 'donate-cz' ),
				'description' => __( 'Share links without third-party scripts.', 'donate-cz' ),
				'icon'        => 'share',
				'attributes'  => array(
					'id'       => array( 'empty' => __( 'None (no campaign title)', 'donate-cz' ) ) + $campaign,
					'networks' => $text( __( 'Networks (facebook, x, linkedin, whatsapp, telegram, email)', 'donate-cz' ) ),
					'text'     => $text( __( 'Text to share', 'donate-cz' ) ),
					'url'      => $text( __( 'Address to share (empty = this page)', 'donate-cz' ) ),
					'theme'    => $theme,
					'class'    => $classes,
				),
			),
			'thankyou'  => array(
				'title'       => __( 'Thank-you message', 'donate-cz' ),
				'description' => __( 'Result of the donation on the thank-you page, with the bank details for transfers.', 'donate-cz' ),
				'icon'        => 'smiley',
				'attributes'  => array(
					'show_receipt_link' => $toggle( __( 'Link to the donor portal', 'donate-cz' ), true ),
					'theme'             => $theme,
					'class'             => $classes,
				),
			),
		);
	}

	/**
	 * Registers the editor script and the blocks.
	 */
	public function register_blocks(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		wp_register_script(
			self::HANDLE,
			AssetUrl::url( 'assets/js/blocks.js' ),
			array( 'wp-blocks', 'wp-element', 'wp-block-editor', 'wp-components', 'wp-server-side-render' ),
			DCZ_VERSION,
			true
		);
		foreach ( self::definitions() as $slug => $definition ) {
			$attributes = array();
			foreach ( $definition['attributes'] as $name => $attribute ) {
				$attributes[ $name ] = array(
					'type'    => $attribute['type'],
					'default' => $attribute['default'],
				);
			}
			register_block_type(
				self::BLOCK_NAMESPACE . '/' . $slug,
				array(
					'api_version'     => '3',
					'title'           => $definition['title'],
					'description'     => $definition['description'],
					'category'        => 'widgets',
					'icon'            => $definition['icon'],
					'editor_script'   => self::HANDLE,
					'attributes'      => $attributes,
					'supports'        => array(
						'html'      => false,
						'className' => false,
					),
					'render_callback' => fn( array $attrs ): string => $this->render( $slug, $attrs ),
				)
			);
		}
	}

	/**
	 * Server rendering: block attributes become shortcode attributes.
	 *
	 * @param string               $slug  Block slug.
	 * @param array<string, mixed> $attrs Block attributes.
	 */
	public function render( string $slug, array $attrs ): string {
		$renderer = $this->renderers[ $slug ] ?? null;
		if ( null === $renderer ) {
			return '';
		}
		return (string) $renderer( self::to_atts( $slug, $attrs ) );
	}

	/**
	 * Known attributes as strings; empty values are left out so the
	 * shortcode defaults apply.
	 *
	 * @param string               $slug  Block slug.
	 * @param array<string, mixed> $attrs Block attributes.
	 * @return array<string, string>
	 */
	public static function to_atts( string $slug, array $attrs ): array {
		$known = self::definitions()[ $slug ]['attributes'] ?? array();
		$out   = array();
		foreach ( $known as $name => $definition ) {
			$value = $attrs[ $name ] ?? $definition['default'];
			if ( is_bool( $value ) ) {
				$out[ $name ] = $value ? 'true' : 'false';
			} elseif ( ( is_string( $value ) || is_int( $value ) ) && '' !== trim( (string) $value ) ) {
				$out[ $name ] = trim( (string) $value );
			}
		}
		return $out;
	}

	/**
	 * Definitions, texts and campaign choices for the editor script.
	 */
	public function editor_config(): void {
		$campaigns = array( '' => __( 'Default campaign', 'donate-cz' ) );
		foreach ( $this->campaigns->published( 100 ) as $campaign ) {
			$campaigns[ (string) $campaign->id ] = '' !== $campaign->title ? $campaign->title : '#' . $campaign->id;
		}
		$config = array(
			'namespace' => self::BLOCK_NAMESPACE,
			'blocks'    => self::definitions(),
			'campaigns' => $campaigns,
			'themes'    => array( '' => __( 'Default', 'donate-cz' ) ) + ( null === $this->presets ? array() : ( $this->presets )() ),
			'i18n'      => array(
				'settings' => __( 'Settings', 'donate-cz' ),
			),
		);
		wp_add_inline_script( self::HANDLE, 'window.dczBlocks = ' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ) . ';', 'before' );
	}
}
