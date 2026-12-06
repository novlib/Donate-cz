<?php
/**
 * Shortcodes [donate_campaign], [donate_campaigns], [donate_donors],
 * [donate_stats], [donate_share] and [donate_thankyou].
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Frontend;

use DonateCZ\Appearance\Appearance;
use DonateCZ\Campaigns\CampaignSource;
use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Campaign;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Repositories\DonationStore;
use DonateCZ\Repositories\WpdbDonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * The remaining public shortcodes (spec 12.1). Like the form, they return
 * HTML, validate every attribute and work from any context. They reuse
 * the form, button and progress renderers; the blocks call them too.
 */
final class CampaignShortcodes {

	public const VERSION_OPTION = 'dcz_public_donors_version';
	public const DONORS_TTL     = 600;
	public const STATS          = array( 'raised', 'donors', 'donations', 'goal', 'percent', 'days_left', 'remaining' );
	public const NETWORKS       = array( 'facebook', 'x', 'linkedin', 'whatsapp', 'telegram', 'email' );
	public const ORDERS         = array( 'newest', 'oldest', 'title', 'ending' );

	/**
	 * Rows kept in the donor list cache (the largest allowed limit).
	 */
	private const DONORS_CACHED = 50;

	/**
	 * Constructor.
	 *
	 * @param Settings                           $settings  Settings.
	 * @param CampaignSource                     $campaigns Campaigns.
	 * @param Shortcodes                         $base      Form, button and progress shortcodes.
	 * @param ProgressService                    $progress  Campaign totals.
	 * @param ProgressRenderer                   $bar       Progress bar.
	 * @param DonationStore                      $store     Donations (public donor list).
	 * @param Assets                             $assets    Assets.
	 * @param string                             $api_base  REST base URL.
	 * @param Mode                               $mode      Payment mode.
	 * @param \DateTimeZone                      $zone      Site time zone.
	 * @param \Closure(): int                    $clock     Unix time.
	 * @param \Closure(): string                 $page_url  URL of the current page (sharing).
	 * @param \Closure(string): mixed|null       $cache_get Cache reader.
	 * @param \Closure(string, mixed): void|null $cache_set Cache writer.
	 * @param Appearance|null                    $appearance Appearance presets (theme attribute).
	 * @param Templates|null                     $templates  Output templates (default: the plugin's own).
	 */
	public function __construct(
		private Settings $settings,
		private CampaignSource $campaigns,
		private Shortcodes $base,
		private ProgressService $progress,
		private ProgressRenderer $bar,
		private DonationStore $store,
		private Assets $assets,
		private string $api_base,
		private Mode $mode,
		private \DateTimeZone $zone,
		private \Closure $clock,
		private \Closure $page_url,
		private ?\Closure $cache_get = null,
		private ?\Closure $cache_set = null,
		private ?Appearance $appearance = null,
		?Templates $templates = null,
	) {
		$this->templates = $templates ?? new Templates( dirname( __DIR__, 2 ) . '/templates', static fn(): array => array() );
	}

	/**
	 * Output templates.
	 *
	 * @var Templates
	 */
	private Templates $templates;

	/**
	 * Root classes of the preset named by the theme attribute.
	 *
	 * @param array<string, string> $atts Attributes.
	 */
	private function theme( array $atts ): string {
		return null === $this->appearance ? '' : $this->appearance->classes( sanitize_key( $atts['theme'] ?? '' ) );
	}

	/**
	 * Registers the shortcodes and cache invalidation.
	 */
	public function register(): void {
		add_shortcode( 'donate_campaign', array( $this, 'campaign' ) );
		add_shortcode( 'donate_campaigns', array( $this, 'campaigns' ) );
		add_shortcode( 'donate_donors', array( $this, 'donors' ) );
		add_shortcode( 'donate_stats', array( $this, 'stats' ) );
		add_shortcode( 'donate_share', array( $this, 'share' ) );
		add_shortcode( 'donate_thankyou', array( $this, 'thankyou' ) );
	}

	/**
	 * Hooks that make the public donor list stale.
	 */
	public static function register_invalidation(): void {
		foreach ( array( 'dcz_donation_status_changed', 'dcz_donor_anonymized', 'dcz_donor_restricted', 'dcz_donor_updated', 'dcz_donors_merged' ) as $hook ) {
			add_action( $hook, array( self::class, 'invalidate' ) );
		}
	}

	/**
	 * Drops every cached donor list (a new version makes old keys unused).
	 */
	public static function invalidate(): void {
		update_option( self::VERSION_OPTION, (string) wp_rand( 1, PHP_INT_MAX ), false );
	}

	/**
	 * Repaired and filtered attributes.
	 *
	 * @param string $tag  Shortcode.
	 * @param mixed  $atts Raw attributes.
	 * @return array<string, string>
	 */
	private static function atts( string $tag, mixed $atts ): array {
		$repaired = ShortcodeAtts::repair( $atts );
		/** This filter is documented in includes/Frontend/Shortcodes.php */
		$filtered = apply_filters( 'dcz_shortcode_atts_' . $tag, $repaired );
		if ( ! is_array( $filtered ) ) {
			return $repaired;
		}
		$out = array();
		foreach ( $filtered as $key => $value ) {
			if ( is_string( $key ) && is_scalar( $value ) ) {
				$out[ $key ] = (string) $value;
			}
		}
		return $out;
	}

	/**
	 * Campaign of the "id" attribute, else the default campaign; only published.
	 *
	 * @param array<string, string> $atts Attributes.
	 */
	private function campaign_of( array $atts ): ?Campaign {
		$id       = ShortcodeAtts::int( $atts, 'id' );
		$campaign = $this->campaigns->find( $id > 0 ? $id : (int) $this->settings->get( 'default_campaign' ) );
		return null !== $campaign && $campaign->published ? $campaign : null;
	}

	/**
	 * [donate_campaign]: card with image, excerpt, progress and the way to donate.
	 *
	 * @param mixed $atts Attributes.
	 */
	public function campaign( mixed $atts = array() ): string {
		$atts     = self::atts( 'donate_campaign', $atts );
		$campaign = $this->campaign_of( $atts );
		if ( null === $campaign ) {
			return '';
		}
		$this->assets->enqueue();
		return $this->card( $campaign, self::card_args( $atts ) );
	}

	/**
	 * Card arguments.
	 *
	 * @param array<string, string> $atts Attributes.
	 * @return array{layout: string, show_form: string, url: string, heading: string, class: string, theme: string}
	 */
	public static function card_args( array $atts ): array {
		return array(
			'layout'    => ShortcodeAtts::enum( $atts, 'layout', array( 'vertical', 'horizontal' ), 'vertical' ),
			'show_form' => ShortcodeAtts::enum( $atts, 'show_form', array( 'modal', 'inline', 'link' ), 'modal' ),
			'url'       => self::http_url( $atts['url'] ?? '' ),
			'heading'   => ShortcodeAtts::enum( $atts, 'heading', array( 'h2', 'h3', 'h4' ), 'h3' ),
			'class'     => ShortcodeAtts::classes( $atts ),
			'theme'     => sanitize_key( $atts['theme'] ?? '' ),
		);
	}

	/**
	 * One campaign card.
	 *
	 * @param Campaign                                                                                             $campaign Campaign.
	 * @param array{layout: string, show_form: string, url: string, heading: string, class: string, theme: string} $args     Arguments.
	 */
	private function card( Campaign $campaign, array $args ): string {
		$now = ( $this->clock )();
		return $this->templates->render(
			'campaign-card',
			array(
				'campaign' => $campaign,
				'classes'  => self::classes( 'dcz-root dcz-card dcz-card--' . $args['layout'], $this->theme( array( 'theme' => $args['theme'] ) ), $args['class'] ),
				'heading'  => $args['heading'],
				'title'    => $campaign->title,
				'summary'  => self::summary( $campaign ),
				'image'    => $campaign->image_id > 0 ? wp_get_attachment_image(
					$campaign->image_id,
					'medium_large',
					false,
					array(
						'class'   => 'dcz-card__image',
						'loading' => 'lazy',
					)
				) : '',
				'progress' => $campaign->get( 'show_progress' ) ? $this->bar->render( $campaign, array( 'theme' => $args['theme'] ), $now ) : '',
				'action'   => $this->card_action( $campaign, $args, $now ),
			)
		);
	}

	/**
	 * Class list without empty parts.
	 *
	 * @param string ...$parts Space-separated classes.
	 */
	private static function classes( string ...$parts ): string {
		return implode( ' ', array_filter( array_map( 'trim', $parts ), static fn( string $p ): bool => '' !== $p ) );
	}

	/**
	 * Plain-text summary: the excerpt, else the start of the description.
	 *
	 * @param Campaign $campaign Campaign.
	 */
	public static function summary( Campaign $campaign ): string {
		$text = '' !== trim( $campaign->excerpt ) ? $campaign->excerpt : $campaign->description;
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( strip_shortcodes( $text ) ) ) );
		return mb_strlen( $text ) > 220 ? rtrim( mb_substr( $text, 0, 217 ) ) . '…' : $text;
	}

	/**
	 * Inline form, modal button or link; a note when donations are closed.
	 *
	 * @param Campaign                                                                                             $campaign Campaign.
	 * @param array{layout: string, show_form: string, url: string, heading: string, class: string, theme: string} $args     Arguments.
	 * @param int                                                                                                  $now      Unix time.
	 */
	private function card_action( Campaign $campaign, array $args, int $now ): string {
		if ( ! $campaign->accepts_donations( $now ) ) {
			$text = 'scheduled' === $campaign->effective_status( $now ) ? __( 'This campaign has not started yet.', 'donate-cz' ) : __( 'This campaign is no longer accepting donations.', 'donate-cz' );
			return '<p class="dcz-card__closed">' . esc_html( $text ) . '</p>';
		}
		$id = array(
			'id'    => (string) $campaign->id,
			'theme' => $args['theme'],
		);
		if ( 'inline' === $args['show_form'] ) {
			return $this->base->form( $id + array( 'show_title' => 'false' ) );
		}
		if ( 'link' === $args['show_form'] && '' !== $args['url'] ) {
			return '<p class="dcz-card__action"><a class="dcz-button dcz-button--primary" href="' . esc_url( $args['url'] ) . '">' . esc_html__( 'Donate', 'donate-cz' ) . '</a></p>';
		}
		return '<div class="dcz-card__action">' . $this->base->button( $id ) . '</div>';
	}

	/**
	 * [donate_campaigns]: grid of campaign cards.
	 *
	 * @param mixed $atts Attributes.
	 */
	public function campaigns( mixed $atts = array() ): string {
		$atts = self::atts( 'donate_campaigns', $atts );
		$args = self::list_args( $atts );
		$list = self::select( $this->campaigns->published( 100 ), $args, ( $this->clock )() );
		$this->assets->enqueue();
		$classes = self::classes( 'dcz-root dcz-campaigns dcz-campaigns--cols-' . $args['columns'], $this->theme( $atts ), $args['class'] );
		if ( array() === $list ) {
			return Templates::wrap( 'campaigns', '<p class="' . esc_attr( $classes ) . ' dcz-empty">' . esc_html__( 'There are no campaigns to show.', 'donate-cz' ) . '</p>', $args );
		}
		$card = self::card_args( $atts );
		$html = '<div class="' . esc_attr( $classes ) . '">';
		foreach ( $list as $campaign ) {
			$html .= $this->card( $campaign, array( 'class' => '' ) + $card );
		}
		return Templates::wrap( 'campaigns', $html . '</div>', $args + array( 'campaigns' => $list ) );
	}

	/**
	 * List arguments.
	 *
	 * @param array<string, string> $atts Attributes.
	 * @return array{type: string, status: string, limit: int, columns: int, order: string, class: string}
	 */
	public static function list_args( array $atts ): array {
		$limit   = ShortcodeAtts::int( $atts, 'limit' );
		$columns = ShortcodeAtts::int( $atts, 'columns' );
		return array(
			'type'    => ShortcodeAtts::enum( $atts, 'type', Campaign::TYPES, '' ),
			'status'  => ShortcodeAtts::enum( $atts, 'status', array( 'active', 'completed', 'all' ), 'active' ),
			'limit'   => 0 === $limit ? 6 : min( 24, $limit ),
			'columns' => 0 === $columns ? 3 : min( 4, $columns ),
			'order'   => ShortcodeAtts::enum( $atts, 'order', self::ORDERS, 'newest' ),
			'class'   => ShortcodeAtts::classes( $atts ),
		);
	}

	/**
	 * Filters and orders campaigns (newest-first input). Unpublished posts
	 * (the post status decides) and archived campaigns are never listed.
	 *
	 * @param list<Campaign>                                                                              $campaigns Published campaigns, newest first.
	 * @param array{type: string, status: string, limit: int, columns: int, order: string, class: string} $args      Arguments.
	 * @param int                                                                                         $now       Unix time.
	 * @return list<Campaign>
	 */
	public static function select( array $campaigns, array $args, int $now ): array {
		$out = array();
		foreach ( $campaigns as $campaign ) {
			$status = $campaign->effective_status( $now );
			if ( ! $campaign->published || 'archived' === $status || ( '' !== $args['type'] && $campaign->get( 'type' ) !== $args['type'] ) ) {
				continue;
			}
			if ( 'all' !== $args['status'] && $status !== $args['status'] ) {
				continue;
			}
			$out[] = $campaign;
		}
		if ( 'oldest' === $args['order'] ) {
			$out = array_reverse( $out );
		} elseif ( 'title' === $args['order'] ) {
			usort( $out, static fn( Campaign $a, Campaign $b ): int => strcasecmp( $a->title, $b->title ) );
		} elseif ( 'ending' === $args['order'] ) {
			// Soonest end first, campaigns without an end last (stable for equal ends).
			$keys = array();
			foreach ( $out as $i => $campaign ) {
				$end        = (string) $campaign->get( 'end_at' );
				$keys[ $i ] = array( '' === $end ? 1 : 0, $end, $i );
			}
			uksort( $keys, static fn( int $a, int $b ): int => $keys[ $a ] <=> $keys[ $b ] );
			$out = array_map( static fn( int $i ): Campaign => $out[ $i ], array_keys( $keys ) );
		}
		return array_slice( $out, 0, $args['limit'] );
	}

	/**
	 * [donate_donors]: latest donors (OPEN-QUESTIONS 110).
	 *
	 * @param mixed $atts Attributes.
	 */
	public function donors( mixed $atts = array() ): string {
		$atts        = self::atts( 'donate_donors', $atts );
		$campaign_id = ShortcodeAtts::int( $atts, 'id' );
		if ( $campaign_id > 0 && null === $this->campaign_of( $atts ) ) {
			return '';
		}
		$limit       = ShortcodeAtts::int( $atts, 'limit' );
		$limit       = 0 === $limit ? 10 : min( self::DONORS_CACHED, $limit );
		$show_amount = ShortcodeAtts::bool( $atts, 'show_amount', false );
		$show_date   = ShortcodeAtts::bool( $atts, 'show_date', true );
		$style       = ShortcodeAtts::enum( $atts, 'style', array( 'list', 'wall' ), 'list' );
		$rows        = array_slice( $this->recent( $campaign_id ), 0, $limit );
		$this->assets->enqueue();

		$donors = array();
		foreach ( $rows as $row ) {
			$date     = $show_date && '' !== $row['paid_at'] ? ( new \DateTimeImmutable( $row['paid_at'], new \DateTimeZone( 'UTC' ) ) )->setTimezone( $this->zone ) : null;
			$donors[] = array(
				'name'     => self::public_name( $row ),
				'amount'   => $show_amount && $row['amount'] > 0 ? Money::of( $row['amount'], $row['currency'] )->format() : '',
				'date'     => null === $date ? '' : $date->format( 'j. n. Y' ),
				'datetime' => null === $date ? '' : $date->format( 'Y-m-d' ),
			);
		}
		return $this->templates->render(
			'donors',
			array(
				'classes' => self::classes( 'dcz-root dcz-donors dcz-donors--' . $style, $this->theme( $atts ), ShortcodeAtts::classes( $atts ) ),
				'empty'   => __( 'Be the first to donate.', 'donate-cz' ),
				'donors'  => $donors,
			)
		);
	}

	/**
	 * Cached latest donations of a campaign (0 = all).
	 *
	 * @param int $campaign_id Campaign.
	 * @return list<array{first_name: string, last_name: string, company: string, donor_status: string, anonymous: bool, amount: int, currency: string, paid_at: string}>
	 */
	private function recent( int $campaign_id ): array {
		$key    = 'dcz_donors_' . md5( $this->mode->value . '|' . $campaign_id . '|' . (string) get_option( self::VERSION_OPTION, '0' ) );
		$cached = null === $this->cache_get ? null : ( $this->cache_get )( $key );
		if ( is_array( $cached ) && array_is_list( $cached ) ) {
			// Normalized again: the cache is outside the plugin's control.
			return array_map( static fn( mixed $row ): array => WpdbDonationStore::public_row( is_array( $row ) ? $row + array( 'is_anonymous' => $row['anonymous'] ?? true ) : array( 'is_anonymous' => true ) ), $cached );
		}
		$rows = $this->store->recent_public_donations( $campaign_id, $this->mode, self::DONORS_CACHED );
		if ( null !== $this->cache_set ) {
			( $this->cache_set )( $key, $rows );
		}
		return $rows;
	}

	/**
	 * Public name (OPEN-QUESTIONS 110): "Jana N.", the company name, or
	 * "Anonymous donor" for anonymous donations and for donors who are no
	 * longer active (anonymized, restricted, merged).
	 *
	 * @param array{first_name: string, last_name: string, company: string, donor_status: string, anonymous: bool} $row Row.
	 */
	public static function public_name( array $row ): string {
		$anonymous = __( 'Anonymous donor', 'donate-cz' );
		if ( $row['anonymous'] || 'active' !== $row['donor_status'] ) {
			return $anonymous;
		}
		$company = trim( $row['company'] );
		if ( '' !== $company ) {
			return mb_substr( $company, 0, 80 );
		}
		$first = trim( $row['first_name'] );
		$last  = trim( $row['last_name'] );
		if ( '' === $first ) {
			return $anonymous;
		}
		return mb_substr( $first, 0, 50 ) . ( '' === $last ? '' : ' ' . mb_strtoupper( mb_substr( $last, 0, 1 ) ) . '.' );
	}

	/**
	 * [donate_stats]: one figure for custom layouts.
	 *
	 * @param mixed $atts Attributes.
	 */
	public function stats( mixed $atts = array() ): string {
		$atts     = self::atts( 'donate_stats', $atts );
		$campaign = $this->campaign_of( $atts );
		if ( null === $campaign ) {
			return '';
		}
		$show  = ShortcodeAtts::enum( $atts, 'show', self::STATS, 'raised' );
		$value = self::stat( $this->progress->progress( $campaign, ( $this->clock )() ), $show, ShortcodeAtts::enum( $atts, 'format', array( 'text', 'number' ), 'text' ) );
		if ( '' === $value ) {
			return '';
		}
		$this->assets->enqueue();
		return Templates::wrap(
			'stats',
			'<span class="' . esc_attr( self::classes( 'dcz-root dcz-stat dcz-stat--' . str_replace( '_', '-', $show ), ShortcodeAtts::classes( $atts ) ) ) . '">' . esc_html( $value ) . '</span>',
			array(
				'campaign' => $campaign,
				'show'     => $show,
				'value'    => $value,
			)
		);
	}

	/**
	 * One figure as text ("12 300 Kč", "45 %") or a bare number ("12300", "45").
	 *
	 * @param array{raised: int, donations: int, donors: int, goal_type: string, goal: int, percent: int, days_left: int|null} $data   Progress.
	 * @param string                                                                                                           $show   One of STATS.
	 * @param string                                                                                                           $format text or number.
	 */
	public static function stat( array $data, string $show, string $format ): string {
		$by_count = 'donations_count' === $data['goal_type'];
		$has_goal = 'none' !== $data['goal_type'] && $data['goal'] > 0;
		$money    = static fn( int $halere ): string => 'number' === $format ? (string) intdiv( $halere, 100 ) : Money::of( $halere )->format();
		$count    = static fn( int $n ): string => (string) $n;
		switch ( $show ) {
			case 'raised':
				return $money( $data['raised'] );
			case 'donors':
				return $count( $data['donors'] );
			case 'donations':
				return $count( $data['donations'] );
			case 'goal':
				if ( ! $has_goal ) {
					return '';
				}
				return $by_count ? $count( $data['goal'] ) : $money( $data['goal'] );
			case 'percent':
				if ( ! $has_goal ) {
					return '';
				}
				return 'number' === $format ? (string) $data['percent'] : $data['percent'] . "\u{00A0}%";
			case 'days_left':
				return null === $data['days_left'] ? '' : $count( $data['days_left'] );
			case 'remaining':
				if ( ! $has_goal ) {
					return '';
				}
				$left = max( 0, $data['goal'] - ( $by_count ? $data['donations'] : $data['raised'] ) );
				return $by_count ? $count( $left ) : $money( $left );
		}
		return '';
	}

	/**
	 * [donate_share]: plain share links (no third-party scripts or trackers),
	 * copy link and the Web Share API.
	 *
	 * @param mixed $atts Attributes.
	 */
	public function share( mixed $atts = array() ): string {
		$atts     = self::atts( 'donate_share', $atts );
		$url      = self::http_url( $atts['url'] ?? '' );
		$url      = '' !== $url ? $url : self::http_url( ( $this->page_url )() );
		$campaign = ShortcodeAtts::int( $atts, 'id' ) > 0 ? $this->campaign_of( $atts ) : null;
		$text     = ShortcodeAtts::text( $atts, 'text', 120 );
		$text     = '' !== $text ? $text : ( null === $campaign ? '' : $campaign->title );
		$networks = ShortcodeAtts::list( $atts, 'networks', self::NETWORKS );
		$networks = array() === $networks ? array( 'facebook', 'x', 'whatsapp', 'email' ) : $networks;
		if ( '' === $url ) {
			return '';
		}
		$this->assets->enqueue();

		$links = array();
		foreach ( $networks as $network ) {
			$links[] = array( 'network' => $network ) + self::share_link( $network, $url, $text ) + array( 'external' => 'email' !== $network );
		}
		return $this->templates->render(
			'share',
			array(
				'classes' => self::classes( 'dcz-root dcz-share', $this->theme( $atts ), ShortcodeAtts::classes( $atts ) ),
				'url'     => $url,
				'title'   => $text,
				'links'   => $links,
			)
		);
	}

	/**
	 * Share URL and label of a network.
	 *
	 * @param string $network One of NETWORKS.
	 * @param string $url     Shared URL.
	 * @param string $text    Text.
	 * @return array{href: string, label: string}
	 */
	public static function share_link( string $network, string $url, string $text ): array {
		$u = rawurlencode( $url );
		$t = rawurlencode( $text );
		return match ( $network ) {
			'facebook' => array(
				'href'  => 'https://www.facebook.com/sharer/sharer.php?u=' . $u,
				'label' => 'Facebook',
			),
			'x'        => array(
				'href'  => 'https://x.com/intent/tweet?url=' . $u . ( '' === $text ? '' : '&text=' . $t ),
				'label' => 'X',
			),
			'linkedin' => array(
				'href'  => 'https://www.linkedin.com/sharing/share-offsite/?url=' . $u,
				'label' => 'LinkedIn',
			),
			'whatsapp' => array(
				'href'  => 'https://wa.me/?text=' . rawurlencode( trim( $text . ' ' . $url ) ),
				'label' => 'WhatsApp',
			),
			'telegram' => array(
				'href'  => 'https://t.me/share/url?url=' . $u . ( '' === $text ? '' : '&text=' . $t ),
				'label' => 'Telegram',
			),
			default    => array(
				'href'  => 'mailto:?subject=' . $t . '&body=' . rawurlencode( trim( $text . "\n" . $url ) ),
				'label' => __( 'E-mail', 'donate-cz' ),
			),
		};
	}

	/**
	 * [donate_thankyou]: result of the donation on the thank-you page. The
	 * HTML is the same for everyone (cacheable); the script reads the
	 * donation from ?dcz_donation and asks the status endpoint, which
	 * returns no personal data.
	 *
	 * @param mixed $atts Attributes.
	 */
	public function thankyou( mixed $atts = array() ): string {
		$atts   = self::atts( 'donate_thankyou', $atts );
		$portal = $this->settings->page( 'portal_page' );
		$link   = ShortcodeAtts::bool( $atts, 'show_receipt_link', true ) && $portal > 0 && 'publish' === get_post_status( $portal ) ? (string) get_permalink( $portal ) : '';
		$this->assets->enqueue();

		$config = array(
			'portal' => esc_url_raw( $link ),
			'i18n'   => array_merge(
				FormRenderer::transfer_strings(),
				array(
					'checking'  => __( 'Checking the payment…', 'donate-cz' ),
					'amount'    => __( 'Amount', 'donate-cz' ),
					'campaign'  => __( 'Campaign', 'donate-cz' ),
					'frequency' => __( 'Frequency', 'donate-cz' ),
					'once'      => __( 'One-time', 'donate-cz' ),
					'monthly'   => __( 'Monthly', 'donate-cz' ),
					'receipt'   => __( 'We will send the donation receipt by e-mail.', 'donate-cz' ),
					'portal'    => __( 'Your donations and receipts are in the donor portal.', 'donate-cz' ),
					'notFound'  => __( 'We could not find this donation.', 'donate-cz' ),
				)
			),
		);
		return $this->templates->render(
			'thankyou',
			array(
				'classes' => self::classes( 'dcz-root dcz-thankyou', $this->theme( $atts ), ShortcodeAtts::classes( $atts ) ),
				'api'     => $this->api_base,
				'config'  => (string) wp_json_encode( $config ),
				'message' => __( 'Thank you for your support!', 'donate-cz' ),
			)
		);
	}

	/**
	 * A http(s) URL or ''.
	 *
	 * @param string $url Candidate.
	 */
	private static function http_url( string $url ): string {
		$url = trim( $url );
		return 1 === preg_match( '#^https?://[^\s<>"\'`]+$#i', $url ) ? esc_url_raw( $url, array( 'http', 'https' ) ) : '';
	}
}
