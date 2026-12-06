<?php
/**
 * Shortcodes [donate_campaign], [donate_campaigns], [donate_donors],
 * [donate_stats], [donate_share], [donate_thankyou] and the blocks (M8).
 *
 * Threat model rows (spec 23.1): XSS (campaign title and excerpt, donor
 * names, attributes, block attributes, editor configuration), personal
 * data on public pages (OPEN-QUESTIONS 110: first name and initial only,
 * anonymous and no longer active donors hidden, test donations never
 * shown), open redirect / script URLs (share and link attributes), cache
 * safety (no personal data or nonce in cached HTML, status endpoint
 * without donor data).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Frontend;

use DonateCZ\Banking\TransferInstructions;
use DonateCZ\Banking\VariableSymbols;
use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Core\ClientIp;
use DonateCZ\Domain\Campaign;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Frontend\Assets;
use DonateCZ\Frontend\Blocks;
use DonateCZ\Frontend\CampaignShortcodes;
use DonateCZ\Frontend\FormRenderer;
use DonateCZ\Frontend\ProgressRenderer;
use DonateCZ\Frontend\Shortcodes;
use DonateCZ\Payments\Gateways\TransferGateway;
use DonateCZ\Rest\RestApi;
use DonateCZ\Security\RedirectGuard;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\WpTestCase;

final class CampaignShortcodesTest extends WpTestCase {

	private const XSS = '"><script>alert(1)</script><img src=x onerror=alert(2)>';
	private const API = 'https://example.org/wp-json/donate-cz/v1/';

	private DonationFlow $f;

	/** @var array<string, mixed> */
	private array $cache = array();

	protected function setUp(): void {
		parent::setUp();
		$this->f     = new DonationFlow();
		$this->cache = array();
	}

	private function base(): Shortcodes {
		$progress = new ProgressRenderer( new ProgressService( $this->f->store, Mode::Test ), self::API );
		$form     = new FormRenderer( $this->f->settings, $this->f->routing, $this->f->gateways, $progress, self::API, false );
		return new Shortcodes( $this->f->settings, $this->f->campaigns, $form, $progress, new Assets( $this->f->settings ), static fn(): int => DonationFlow::NOW );
	}

	private function shortcodes( Mode $mode = Mode::Test ): CampaignShortcodes {
		$service = new ProgressService( $this->f->store, $mode );
		return new CampaignShortcodes(
			$this->f->settings,
			$this->f->campaigns,
			$this->base(),
			$service,
			new ProgressRenderer( $service, self::API ),
			$this->f->store,
			new Assets( $this->f->settings ),
			self::API,
			$mode,
			new \DateTimeZone( 'Europe/Prague' ),
			static fn(): int => DonationFlow::NOW,
			static fn(): string => 'https://example.org/darujte/',
			fn( string $key ): mixed => $this->cache[ $key ] ?? false,
			function ( string $key, mixed $value ): void {
				$this->cache[ $key ] = $value;
			}
		);
	}

	/**
	 * A paid donation of a donor.
	 *
	 * @param array<string, string> $donor Donor fields.
	 * @param array<string, mixed>  $set   Donation fields.
	 */
	private function paid( array $donor, array $set = array() ): void {
		$donor_id = count( $this->f->store->donors ) + 1;

		$this->f->store->donors[ $donor_id ] = $donor + array(
			'email'      => 'd' . $donor_id . '@example.org',
			'first_name' => '',
			'last_name'  => '',
			'company'    => '',
			'status'     => 'active',
		);

		$d                  = new Donation( Money::of( (int) ( $set['amount'] ?? 50000 ) ) );
		$d->public_id       = 'p-' . $donor_id;
		$d->donor_id        = $donor_id;
		$d->campaign_id     = (int) ( $set['campaign'] ?? 7 );
		$d->status          = $set['status'] ?? DonationStatus::Paid;
		$d->type            = $set['type'] ?? DonationType::OneTime;
		$d->mode            = $set['mode'] ?? Mode::Test;
		$d->is_anonymous    = (bool) ( $set['anonymous'] ?? false );
		$d->refunded_amount = (int) ( $set['refunded'] ?? 0 );
		$d->created_at      = (string) ( $set['paid'] ?? '2027-03-01 10:00:00' );
		$d->paid_at         = (string) ( $set['paid'] ?? '2027-03-01 10:00:00' );
		$this->f->store->insert_donation( $d );
	}

	public function test_public_name_shows_only_the_first_name_and_initial(): void {
		$row = array(
			'first_name'   => 'Jana',
			'last_name'    => 'nováková',
			'company'      => '',
			'donor_status' => 'active',
			'anonymous'    => false,
		);
		$this->assertSame( 'Jana N.', CampaignShortcodes::public_name( $row ) );
		$this->assertSame( 'Stavby, s.r.o.', CampaignShortcodes::public_name( array( 'company' => 'Stavby, s.r.o.' ) + $row ) );
		$this->assertSame( 'Anonymous donor', CampaignShortcodes::public_name( array( 'anonymous' => true ) + $row ) );
		$this->assertSame( 'Anonymous donor', CampaignShortcodes::public_name( array( 'company' => 'Stavby' ) + array( 'anonymous' => true ) + $row ) );
		foreach ( array( 'restricted', 'anonymized', 'merged', '' ) as $status ) {
			$this->assertSame( 'Anonymous donor', CampaignShortcodes::public_name( array( 'donor_status' => $status ) + $row ), $status );
		}
		$this->assertSame( 'Anonymous donor', CampaignShortcodes::public_name( array( 'first_name' => ' ' ) + $row ) );
		$this->assertSame( 'Jana', CampaignShortcodes::public_name( array( 'last_name' => '' ) + $row ) );
	}

	public function test_donor_list_respects_anonymity_mode_and_renewals(): void {
		$this->f->campaigns->add( 7 );
		$this->paid(
			array(
				'first_name' => 'Jana',
				'last_name'  => 'Nováková',
			),
			array( 'paid' => '2027-03-01 10:00:00' )
		);
		$this->paid(
			array(
				'first_name' => 'Petr',
				'last_name'  => 'Svoboda',
			),
			array(
				'anonymous' => true,
				'paid'      => '2027-03-02 10:00:00',
			)
		);
		$this->paid( array( 'first_name' => 'Live' ), array( 'mode' => Mode::Live ) );
		$this->paid( array( 'first_name' => 'Renewal' ), array( 'type' => DonationType::RecurringRenewal ) );
		$this->paid( array( 'first_name' => 'Pending' ), array( 'status' => DonationStatus::Pending ) );
		$this->paid( array( 'first_name' => 'Other' ), array( 'campaign' => 8 ) );
		$this->paid(
			array(
				'first_name' => 'Gone',
				'last_name'  => 'Away',
				'status'     => 'restricted',
			),
			array( 'paid' => '2027-02-01 10:00:00' )
		);
		$this->paid( array( 'first_name' => self::XSS ), array( 'paid' => '2027-01-01 10:00:00' ) );

		$html = $this->shortcodes()->donors( array( 'id' => '7' ) );
		$this->assertStringContainsString( 'Jana N.', $html );
		$this->assertStringNotContainsString( 'Nováková', $html, 'Never the full last name.' );
		$this->assertStringNotContainsString( 'Petr', $html );
		$this->assertStringNotContainsString( 'Gone', $html );
		$this->assertSame( 2, substr_count( $html, 'Anonymous donor' ) );
		foreach ( array( 'Live', 'Renewal', 'Pending', 'Other', '@' ) as $hidden ) {
			$this->assertStringNotContainsString( $hidden, $html );
		}
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringNotContainsString( 'Kč', $html, 'Amounts are hidden by default.' );
		$this->assertStringContainsString( '<time class="dcz-donors__date" datetime="2027-03-02">2. 3. 2027</time>', $html );
		// Newest first.
		$this->assertLessThan( strpos( $html, 'Jana N.' ), strpos( $html, 'Anonymous donor' ) );

		$all = $this->shortcodes()->donors( array( 'show_amount' => 'true' ) );
		$this->assertStringContainsString( 'Other', $all, 'Without an id the list covers every campaign.' );
		$this->assertStringContainsString( '500', $all );
		$this->assertSame(
			2,
			substr_count(
				$this->shortcodes()->donors(
					array(
						'id'    => '7',
						'limit' => '2',
					)
				),
				'<li'
			)
		);
	}

	public function test_donor_list_cache_is_dropped_on_changes(): void {
		$this->f->campaigns->add( 7 );
		$this->paid(
			array(
				'first_name' => 'Jana',
				'last_name'  => 'Nováková',
			)
		);
		$this->assertStringContainsString( 'Jana N.', $this->shortcodes()->donors() );
		$this->f->store->donors[1]['status'] = 'anonymized';
		$this->assertStringContainsString( 'Jana N.', $this->shortcodes()->donors(), 'Served from the cache.' );

		CampaignShortcodes::register_invalidation();
		do_action( 'dcz_donor_anonymized', 1 );
		$this->assertStringNotContainsString( 'Jana', $this->shortcodes()->donors() );
		$this->assertSame( '<p class="dcz-root dcz-donors dcz-donors--list dcz-empty">Be the first to donate.</p>', $this->shortcodes( Mode::Live )->donors() );
	}

	public function test_campaign_list_filters_and_orders(): void {
		$this->f->campaigns->campaigns = array();
		$a                             = $this->f->campaigns->add( 1, array( 'end_at' => '2030-01-01' ) );
		$b                             = $this->f->campaigns->add( 2, array( 'type' => 'emergency' ) );
		$c                             = $this->f->campaigns->add( 3, array( 'end_at' => '2029-01-01' ) );
		$this->f->campaigns->add( 4, array( 'status' => 'draft' ) )->published = false; // Draft post with the old stored state.
		$this->f->campaigns->add( 5, array( 'status' => 'archived' ) );
		$this->f->campaigns->add( 6, array( 'status' => 'completed' ) );
		$this->f->campaigns->add( 9 )->published = false;
		$a->title                                = 'Zahrada';
		$b->title                                = 'Auto';
		$c->title                                = 'Most';

		$list = fn( array $atts ): array => array_map( static fn( Campaign $x ): int => $x->id, CampaignShortcodes::select( $this->f->campaigns->published( 100 ), CampaignShortcodes::list_args( $atts ), DonationFlow::NOW ) );
		$this->assertSame( array( 3, 2, 1 ), $list( array() ) );
		$this->assertSame( array( 1, 2, 3 ), $list( array( 'order' => 'oldest' ) ) );
		$this->assertSame( array( 2, 3, 1 ), $list( array( 'order' => 'title' ) ) );
		$this->assertSame( array( 3, 1, 2 ), $list( array( 'order' => 'ending' ) ) );
		$this->assertSame( array( 2 ), $list( array( 'type' => 'emergency' ) ) );
		$this->assertSame( array( 6 ), $list( array( 'status' => 'completed' ) ) );
		$this->assertSame( array( 6, 3, 2, 1 ), $list( array( 'status' => 'all' ) ), 'Unpublished and archived never.' );
		$this->assertSame( array( 3 ), $list( array( 'limit' => '1' ) ) );
		$this->assertSame( 24, CampaignShortcodes::list_args( array( 'limit' => '999' ) )['limit'] );
		$this->assertSame( 4, CampaignShortcodes::list_args( array( 'columns' => '9' ) )['columns'] );

		$html = $this->shortcodes()->campaigns( array( 'columns' => '2' ) );
		$this->assertStringContainsString( 'dcz-campaigns--cols-2', $html );
		$this->assertSame( 3, substr_count( $html, '<article' ) );
		$this->assertStringContainsString( 'There are no campaigns to show.', $this->shortcodes()->campaigns( array( 'type' => 'tribute' ) ) );
	}

	public function test_campaign_card_escapes_and_offers_a_safe_way_to_donate(): void {
		$campaign           = $this->f->campaigns->add( 7 );
		$campaign->title    = self::XSS;
		$campaign->excerpt  = '<b>Pomozte</b> ' . self::XSS . ' [donate_form]';
		$campaign->image_id = 33;

		$html = $this->shortcodes()->campaign( array( 'id' => '7' ) );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringNotContainsString( 'onerror=alert(2)>', $html );
		$this->assertStringNotContainsString( '[donate_form]', $html );
		$this->assertStringContainsString( 'image-33.jpg', $html );
		$this->assertStringContainsString( 'data-dcz-open=', $html, 'Modal button by default.' );
		$this->assertStringContainsString( '<h3 class="dcz-card__title">', $html );

		$link = $this->shortcodes()->campaign(
			array(
				'id'        => '7',
				'show_form' => 'link',
				'url'       => 'https://example.org/darujte/',
				'heading'   => 'h2',
			)
		);
		$this->assertStringContainsString( 'href="https://example.org/darujte/"', $link );
		$this->assertStringContainsString( '<h2 class="dcz-card__title">', $link );
		$script = $this->shortcodes()->campaign(
			array(
				'id'        => '7',
				'show_form' => 'link',
				'url'       => 'javascript:alert(1)',
				'heading'   => 'script',
			)
		);
		$this->assertStringNotContainsString( 'javascript:', $script );
		$this->assertStringContainsString( 'data-dcz-open=', $script, 'An unsafe link falls back to the modal.' );
		$this->assertStringContainsString( '<h3', $script );

		$inline = $this->shortcodes()->campaign(
			array(
				'id'        => '7',
				'show_form' => 'inline',
			)
		);
		$this->assertStringContainsString( 'data-dcz-form', $inline );

		$this->f->campaigns->add( 8, array( 'status' => 'completed' ) );
		$closed = $this->shortcodes()->campaign( array( 'id' => '8' ) );
		$this->assertStringContainsString( 'no longer accepting donations', $closed );
		$this->assertStringNotContainsString( 'data-dcz-open', $closed );

		$this->f->campaigns->add( 9 )->published = false;
		$this->assertSame( '', $this->shortcodes()->campaign( array( 'id' => '9' ) ) );
	}

	public function test_stats_show_one_figure(): void {
		$data = array(
			'raised'    => 1230000,
			'donations' => 12,
			'donors'    => 10,
			'goal_type' => 'amount',
			'goal'      => 5000000,
			'percent'   => 24,
			'days_left' => 5,
		);
		$this->assertSame( "12\u{00A0}300\u{00A0}Kč", CampaignShortcodes::stat( $data, 'raised', 'text' ) );
		$this->assertSame( '12300', CampaignShortcodes::stat( $data, 'raised', 'number' ) );
		$this->assertSame( "37\u{00A0}700\u{00A0}Kč", CampaignShortcodes::stat( $data, 'remaining', 'text' ) );
		$this->assertSame( "24\u{00A0}%", CampaignShortcodes::stat( $data, 'percent', 'text' ) );
		$this->assertSame( '24', CampaignShortcodes::stat( $data, 'percent', 'number' ) );
		$this->assertSame( '10', CampaignShortcodes::stat( $data, 'donors', 'text' ) );
		$this->assertSame( '5', CampaignShortcodes::stat( $data, 'days_left', 'text' ) );
		$this->assertSame(
			'38',
			CampaignShortcodes::stat(
				array(
					'goal_type' => 'donations_count',
					'goal'      => 50,
				) + $data,
				'remaining',
				'text'
			)
		);
		$this->assertSame( '', CampaignShortcodes::stat( array( 'goal_type' => 'none' ) + $data, 'goal', 'text' ) );
		$this->assertSame( '', CampaignShortcodes::stat( array( 'days_left' => null ) + $data, 'days_left', 'text' ) );

		$this->f->campaigns->add( 7 );
		$this->paid( array( 'first_name' => 'Jana' ) );
		$this->assertSame(
			'<span class="dcz-root dcz-stat dcz-stat--donors">1</span>',
			$this->shortcodes()->stats(
				array(
					'id'   => '7',
					'show' => 'donors',
				)
			)
		);
		$this->assertStringContainsString( 'dcz-stat--raised', $this->shortcodes()->stats( array( 'show' => 'evil' ) + array( 'id' => '7' ) ) );
		$this->assertSame( '', $this->shortcodes()->stats( array( 'id' => '99' ) ) );
	}

	public function test_share_links_are_encoded_and_have_no_trackers(): void {
		$this->f->campaigns->add( 7 )->title = 'Střecha & "okna"';
		$html                                = $this->shortcodes()->share(
			array(
				'id'       => '7',
				'networks' => 'facebook, x, evil, email',
			)
		);
		$this->assertStringContainsString( 'href="https://www.facebook.com/sharer/sharer.php?u=https%3A%2F%2Fexample.org%2Fdarujte%2F"', $html );
		$this->assertStringContainsString( 'x.com/intent/tweet?url=https%3A%2F%2Fexample.org%2Fdarujte%2F&amp;text=St%C5%99echa%20%26%20%22okna%22', $html );
		$this->assertStringContainsString( 'mailto:?subject=', $html );
		$this->assertStringNotContainsString( 'evil', $html );
		$this->assertStringNotContainsString( 'whatsapp', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringContainsString( 'rel="noopener noreferrer"', $html );
		$this->assertStringContainsString( 'data-dcz-title="Střecha &amp; &quot;okna&quot;"', $html );

		$own = $this->shortcodes()->share( array( 'url' => 'javascript:alert(1)' ) );
		$this->assertStringNotContainsString( 'javascript', $own );
		$this->assertStringContainsString( 'data-dcz-url="https://example.org/darujte/"', $own, 'An invalid URL falls back to this page.' );
	}

	public function test_thank_you_page_is_cacheable_and_personal_data_free(): void {
		$html = $this->shortcodes()->thankyou();
		$this->assertStringContainsString( 'data-dcz-thankyou', $html );
		$this->assertStringContainsString( 'Thank you for your support!', $html );
		$this->assertStringNotContainsString( 'nonce', strtolower( $html ) );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringContainsString( '&quot;portal&quot;:&quot;&quot;', $html );

		\DczWpState::add_post( 50, 'page', 'publish', 'Portál' );
		$this->f->settings->update( array( 'portal_page' => 50 ) );
		$this->assertStringContainsString( 'https:\/\/example.org\/?p=50', html_entity_decode( $this->shortcodes()->thankyou() ) );
		$this->assertStringContainsString( '&quot;portal&quot;:&quot;&quot;', $this->shortcodes()->thankyou( array( 'show_receipt_link' => 'false' ) ) );
	}

	public function test_status_endpoint_gives_transfer_details_without_donor_data(): void {
		$this->f->settings->update(
			array(
				'organization_name' => 'Spolek Střecha',
				'bank_account'      => '19-2000145399/0800',
			)
		);
		$instructions = new TransferInstructions( $this->f->settings, $this->f->campaigns );
		$this->f->gateways->register( new TransferGateway( $instructions, new VariableSymbols( $this->f->store ) ) );
		$api     = new RestApi(
			$this->f->settings,
			$this->f->service,
			$this->f->store,
			$this->f->campaigns,
			new ProgressService( $this->f->store, Mode::Test ),
			$this->f->gateways,
			$this->f->processor,
			$this->f->tokens,
			$this->f->limiter,
			new ClientIp( str_repeat( 'i', 64 ) ),
			static fn(): int => DonationFlow::NOW,
			static fn(): RedirectGuard => new RedirectGuard( array( 'example.org' ) ),
			$instructions
		);
		$outcome = $this->f->service->create( $this->f->input( array( 'method' => 'transfer' ) ), 'ip', 'cs', DonationFlow::NOW );
		$this->assertSame( 200, $outcome->status );
		$donation = $this->f->store->only();

		$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/donations/' . $donation->public_id . '/status' );
		$request->set_param( 'id', $donation->public_id );
		$data = (array) $api->donation_status( $request )->get_data();
		$this->assertSame( 'pending', $data['status'] );
		$this->assertSame( 'Campaign 7', $data['campaign'] );
		$this->assertFalse( $data['monthly'] );
		$transfer = (array) $data['transfer'];
		$this->assertSame( $donation->variable_symbol, $transfer['variable_symbol'] );
		$this->assertSame( '19-2000145399/0800', $transfer['account'] );
		$this->assertArrayNotHasKey( 'spayd', $transfer );
		$json = strtolower( (string) json_encode( $data, JSON_UNESCAPED_UNICODE ) );
		foreach ( array( 'jana', 'nov', '@example' ) as $personal ) {
			$this->assertStringNotContainsString( $personal, $json );
		}

		// Once paid, the bank details are gone.
		$paid         = $this->f->store->only();
		$paid->status = DonationStatus::Paid;
		$this->f->store->update_donation( $paid );
		$this->assertNull( ( (array) $api->donation_status( $request )->get_data() )['transfer'] );
	}

	public function test_blocks_call_the_shortcode_renderers(): void {
		$calls  = array();
		$blocks = new Blocks(
			array(
				'form'  => function ( array $atts ) use ( &$calls ): string {
					$calls[] = $atts;
					return '<form>';
				},
				'share' => static fn( array $atts ): string => 'share:' . ( $atts['networks'] ?? '' ),
			),
			$this->f->campaigns
		);
		$blocks->register_blocks();
		$this->assertCount( 9, \DczWpState::$blocks );
		foreach ( \DczWpState::$blocks as $name => $block ) {
			$this->assertStringStartsWith( 'donate-cz/', $name );
			$this->assertIsCallable( $block['render_callback'] );
			$this->assertSame( Blocks::HANDLE, $block['editor_script'] );
		}

		$this->assertSame(
			'<form>',
			$blocks->render(
				'form',
				array(
					'id'         => '7',
					'show_title' => false,
					'amounts'    => '  ',
					'evil'       => 'x',
					'class'      => array( 'not', 'a', 'string' ),
				)
			)
		);
		$this->assertSame(
			array(
				'id'               => '7',
				'show_title'       => 'false',
				'show_goal'        => 'true',
				'show_description' => 'false',
			),
			$calls[0],
			'Only known attributes, as strings; empty values keep the shortcode defaults.'
		);
		$this->assertSame( 'share:x', $blocks->render( 'share', array( 'networks' => 'x' ) ) );
		$this->assertSame( '', $blocks->render( 'unknown', array() ) );
		$this->assertSame( '', $blocks->render( 'donors', array() ), 'A block without a renderer renders nothing.' );
	}

	public function test_editor_configuration_cannot_break_out_of_the_script(): void {
		$this->f->campaigns->add( 7 )->title = '</script><script>alert(1)</script>';
		( new Blocks( array(), $this->f->campaigns ) )->editor_config();
		$script = implode( '', \DczWpState::$inline_scripts[ Blocks::HANDLE ] ?? array() );
		$this->assertStringStartsWith( 'window.dczBlocks = ', $script );
		$this->assertStringNotContainsString( '</script>', $script );
		$this->assertStringNotContainsString( '<script', $script );
		$config = json_decode( substr( $script, strlen( 'window.dczBlocks = ' ), -1 ), true );
		$this->assertIsArray( $config );
		$this->assertSame( '</script><script>alert(1)</script>', $config['campaigns']['7'] );
		$this->assertArrayHasKey( 'thankyou', $config['blocks'] );
	}
}
