<?php
/**
 * Shortcode attributes and form / progress / modal markup.
 *
 * Threat model rows (spec 23.1): XSS (campaign title, labels, settings
 * texts, attributes), cache safety (no nonce or token in the HTML).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Frontend;

use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Domain\Mode;
use DonateCZ\Frontend\Assets;
use DonateCZ\Frontend\FormRenderer;
use DonateCZ\Frontend\ProgressRenderer;
use DonateCZ\Frontend\ShortcodeAtts;
use DonateCZ\Frontend\Shortcodes;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\ReminderGateway;
use DonateCZ\Tests\Support\WpTestCase;

final class FrontendRenderingTest extends WpTestCase {

	private const XSS = '"><script>alert(1)</script><img src=x onerror=alert(2)>';

	private DonationFlow $f;

	protected function setUp(): void {
		parent::setUp();
		$this->f = new DonationFlow();
	}

	private function renderer( bool $preview = false ): FormRenderer {
		$progress = new ProgressRenderer( new ProgressService( $this->f->store, Mode::Test ), 'https://example.org/wp-json/donate-cz/v1/' );
		return new FormRenderer( $this->f->settings, $this->f->routing, $this->f->gateways, $progress, 'https://example.org/wp-json/donate-cz/v1/', $preview );
	}

	private function shortcodes(): Shortcodes {
		$progress = new ProgressRenderer( new ProgressService( $this->f->store, Mode::Test ), 'https://example.org/wp-json/donate-cz/v1/' );
		return new Shortcodes( $this->f->settings, $this->f->campaigns, $this->renderer(), $progress, new Assets( $this->f->settings ), static fn(): int => DonationFlow::NOW );
	}

	public function test_typographic_quotes_from_builders_are_repaired(): void {
		// What WordPress passes for [donate_button id=“12” text=“Darovat teď” amount=„500“].
		$atts = ShortcodeAtts::repair(
			array(
				'id'     => '“12”',
				0        => 'text=“Darovat',
				1        => 'teď”',
				'amount' => '„500“',
			)
		);
		$this->assertSame( '12', $atts['id'] );
		$this->assertSame( 'Darovat teď', $atts['text'] );
		$this->assertSame( '500', $atts['amount'] );
		$this->assertSame( array(), ShortcodeAtts::repair( '' ) );
	}

	public function test_attribute_helpers_validate(): void {
		$atts = array(
			'id'     => '12abc',
			'layout' => 'STEPPER',
			'class'  => 'good-class "><script> 9bad also_good',
			'show'   => 'percent, donors, evil, percent',
		);
		$this->assertSame( 0, ShortcodeAtts::int( $atts, 'id' ) );
		$this->assertSame( 'stepper', ShortcodeAtts::enum( $atts, 'layout', array( 'stepper', 'single' ), 'single' ) );
		$this->assertSame( 'good-class also_good', ShortcodeAtts::classes( $atts ) );
		$this->assertSame( array( 'percent', 'donors' ), ShortcodeAtts::list( $atts, 'show', ProgressRenderer::SHOW ) );
	}

	public function test_form_contains_no_nonce_token_or_personal_data(): void {
		$html = $this->shortcodes()->form( array( 'id' => '7' ) );
		$this->assertStringContainsString( 'data-dcz-form', $html );
		$this->assertStringNotContainsString( 'nonce', strtolower( $html ) );
		$this->assertStringNotContainsString( 'v1.', $html, 'No session token in cached HTML.' );
		$this->assertStringNotContainsString( '<script', $html, 'No inline script (strict CSP).' );
		$this->assertContains( 'script:' . Assets::HANDLE, \DczWpState::$enqueued );
		$this->assertContains( 'style:' . Assets::HANDLE, \DczWpState::$enqueued );
	}

	public function test_form_is_accessible(): void {
		$html = $this->shortcodes()->form( array( 'id' => '7' ) );
		$this->assertMatchesRegularExpression( '/<label for="dcz-\d+-email">/', $html );
		$this->assertMatchesRegularExpression( '/type="email" id="dcz-\d+-email" name="email" autocomplete="email"/', $html );
		$this->assertStringContainsString( 'autocomplete="given-name"', $html );
		$this->assertStringContainsString( 'autocomplete="family-name"', $html );
		$this->assertStringContainsString( 'role="alert"', $html );
		$this->assertStringContainsString( 'aria-live="polite"', $html );
		$this->assertMatchesRegularExpression( '/aria-describedby="dcz-\d+-email-error"/', $html );
		$this->assertStringContainsString( 'inputmode="numeric"', $html );
		$this->assertStringContainsString( '<fieldset class="dcz-step" data-dcz-step="1"><legend', $html );
		// The honeypot is hidden from assistive technology and keyboard users.
		$this->assertMatchesRegularExpression( '/<div class="dcz-hp" aria-hidden="true">.*tabindex="-1"/', $html );
	}

	public function test_two_forms_on_one_page_have_unique_ids(): void {
		$html = $this->shortcodes()->form( array( 'id' => '7' ) ) . $this->shortcodes()->form( array( 'id' => '7' ) );
		preg_match_all( '/\sid="([^"]+)"/', $html, $m );
		$this->assertNotEmpty( $m[1] );
		$this->assertSame( count( $m[1] ), count( array_unique( $m[1] ) ), 'Duplicate IDs: ' . implode( ', ', array_diff_assoc( $m[1], array_unique( $m[1] ) ) ) );
	}

	public function test_the_receipt_option_needs_an_eligible_recipient_and_its_info_is_escaped(): void {
		$campaign = $this->f->campaigns->add( 21, array( 'tax_receipt_enabled' => true ) );
		$args     = $this->renderer()->parse_args( array() );
		$this->f->settings->update( array( 'receipts_eligible' => false ) );
		$this->assertStringNotContainsString( 'name="tax_receipt"', $this->renderer()->render( $campaign, $args, DonationFlow::NOW ) );

		$this->f->settings->update( array( 'receipts_eligible' => true ) );
		\DczWpState::$options['dcz_settings']['receipt_form_info'] = self::XSS;
		$this->f->settings->flush();
		$html = $this->renderer()->render( $campaign, $args, DonationFlow::NOW );
		$this->assertStringContainsString( 'name="tax_receipt"', $html );
		$this->assertStringNotContainsString( self::XSS, $html );
		$this->assertStringNotContainsString( 'name="birth_date"', $html, 'Off by default.' );

		$this->f->settings->update( array( 'receipt_birth_date' => true ) );
		$html = $this->renderer()->render( $campaign, $args, DonationFlow::NOW );
		$this->assertStringContainsString( 'type="date" id="', $html );
		$this->assertMatchesRegularExpression( '/name="birth_date" autocomplete="bday" maxlength="10" aria-describedby/', $html, 'Optional: no required attribute.' );
	}

	public function test_campaign_and_settings_texts_are_escaped(): void {
		$campaign        = $this->f->campaigns->add( 20, array( 'tax_receipt_enabled' => true ) );
		$campaign->title = self::XSS;
		$this->f->settings->update(
			array(
				'consent_text'      => 'OK',
				'marketing_consent' => true,
			)
		);
		// Settings sanitize strips tags; bypass to prove output escaping still holds.
		\DczWpState::$options['dcz_settings']['marketing_text'] = self::XSS;
		$this->f->settings->flush();
		$this->f->routing->save( array( 'card' => array( 'label' => 'Karta' ) ) );

		$html = $this->renderer()->render(
			$campaign,
			$this->renderer()->parse_args(
				array(
					'button_text' => self::XSS,
					'class'       => self::XSS,
				)
			),
			DonationFlow::NOW
		);
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<img', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	public function test_amounts_attribute_cannot_bypass_campaign_limits(): void {
		$campaign = $this->f->campaigns->add(
			21,
			array(
				'min_amount' => 10000,
				'max_amount' => 100000,
			)
		);
		$html     = $this->renderer()->render( $campaign, $this->renderer()->parse_args( array( 'amounts' => '1, 300, 5000000' ) ), DonationFlow::NOW );
		$this->assertStringContainsString( 'value="30000"', $html );
		$this->assertStringNotContainsString( 'value="100"', $html );
		$this->assertStringNotContainsString( 'value="500000000"', $html );
	}

	public function test_inactive_campaign_and_missing_methods_show_a_notice(): void {
		$paused = $this->f->campaigns->add( 22, array( 'status' => 'paused' ) );
		$html   = $this->renderer()->render( $paused, $this->renderer()->parse_args( array() ), DonationFlow::NOW );
		$this->assertStringContainsString( 'does not accept donations', $html );
		$this->assertStringNotContainsString( '<form', $html );

		$this->f->routing->save( array( 'card' => array( 'enabled' => '0' ) ) );
		$html = $this->renderer()->render( $this->f->campaigns->find( 7 ), $this->renderer()->parse_args( array() ), DonationFlow::NOW );
		$this->assertStringContainsString( 'not available', $html );
		$this->assertStringNotContainsString( '<form', $html );
	}

	public function test_monthly_option_needs_a_recurring_method(): void {
		$campaign = $this->f->campaigns->add(
			23,
			array(
				'recurring'         => 'optional',
				'default_frequency' => 'monthly',
			)
		);
		$html     = $this->renderer()->render( $campaign, $this->renderer()->parse_args( array() ), DonationFlow::NOW );
		$this->assertStringContainsString( 'value="monthly"', $html, 'The mock gateway supports subscriptions.' );
		$this->assertStringContainsString( 'data-dcz-monthly', $html );

		$this->f->without_monthly();
		$html = $this->renderer()->render( $campaign, $this->renderer()->parse_args( array() ), DonationFlow::NOW );
		$this->assertStringContainsString( 'name="frequency" value="once"', $html );
		$this->assertStringNotContainsString( 'value="monthly"', $html );
	}

	public function test_reminder_methods_tell_the_donor_before_choosing(): void {
		$campaign = $this->f->campaigns->add( 24, array( 'recurring' => 'optional' ) );
		$html     = $this->renderer()->render( $campaign, $this->renderer()->parse_args( array() ), DonationFlow::NOW );
		$this->assertStringNotContainsString( 'data-dcz-reminder', $html, 'The mock gateway charges monthly donations itself.' );

		$this->f->with_gateway( new ReminderGateway(), array( 'card', 'bank_button' ) );
		$html = $this->renderer()->render( $campaign, $this->renderer()->parse_args( array() ), DonationFlow::NOW );
		$this->assertStringContainsString( 'value="monthly"', $html );
		$this->assertStringContainsString( '<small class="dcz-method__note" data-dcz-reminder hidden>', $html );
		$this->assertStringContainsString( 'e-mail with a payment link', $html );
	}

	public function test_preview_mode_disables_submission(): void {
		$html = $this->renderer( true )->render( $this->f->campaigns->find( 7 ), $this->renderer( true )->parse_args( array() ), DonationFlow::NOW );
		$this->assertMatchesRegularExpression( '/data-dcz-submit disabled/', $html );
		$this->assertStringContainsString( '&quot;preview&quot;:true', $html );
	}

	public function test_missing_campaign_renders_nothing_for_visitors(): void {
		$this->assertSame( '', $this->shortcodes()->form( array( 'id' => '999' ) ) );
		\DczWpState::$user_caps['edit_posts'] = true;
		$this->assertStringContainsString( 'choose a campaign', $this->shortcodes()->form( array( 'id' => '999' ) ) );
	}

	public function test_default_campaign_from_settings(): void {
		$this->f->settings->update( array( 'default_campaign' => 7 ) );
		$this->assertStringContainsString( '&quot;campaign&quot;:7', $this->shortcodes()->form( array() ) );
	}

	public function test_button_renders_a_modal_dialog(): void {
		$html = $this->shortcodes()->button(
			array(
				'id'     => '7',
				'text'   => 'Darovat',
				'amount' => '200',
			)
		);
		$this->assertMatchesRegularExpression( '/<button type="button" class="dcz-button dcz-button--primary" data-dcz-open="(dcz-\d+-modal)" aria-haspopup="dialog">Darovat<\/button>/', $html );
		$this->assertMatchesRegularExpression( '/<dialog class="dcz-root dcz-modal" id="dcz-\d+-modal" aria-labelledby="dcz-\d+-modal-label">/', $html );
		$this->assertStringContainsString( 'data-dcz-close', $html );
		$this->assertMatchesRegularExpression( '/value="20000" checked/', $html, 'Preset amount.' );
	}

	public function test_progress_renders_server_values_and_live_endpoint(): void {
		$campaign = $this->f->campaigns->add(
			24,
			array(
				'goal_type'  => 'amount',
				'goal_value' => 200000,
				'end_at'     => '2027-01-20',
			)
		);
		$progress = new ProgressRenderer( new ProgressService( $this->f->store, Mode::Test ), 'https://example.org/wp-json/donate-cz/v1/' );
		$html     = $progress->render( $campaign, ProgressRenderer::parse_args( array( 'live' => 'true' ) ), DonationFlow::NOW );
		$this->assertStringContainsString( 'role="progressbar"', $html );
		$this->assertStringContainsString( 'aria-valuenow="0"', $html );
		$this->assertStringContainsString( 'data-dcz-progress-live="https://example.org/wp-json/donate-cz/v1/campaigns/24/progress"', $html );
		$this->assertStringContainsString( 'days left', $html );
	}

	public function test_progress_shortcode_ignores_unpublished_campaigns(): void {
		$this->f->campaigns->add( 25 )->published = false;
		$this->assertSame( '', $this->shortcodes()->progress( array( 'id' => '25' ) ) );
	}

	public function test_attribute_filter_cannot_inject_non_scalars(): void {
		add_filter(
			'dcz_shortcode_atts_donate_form',
			static fn(): array => array(
				'id'    => '7',
				'class' => array( 'x' ),
			)
		);
		$html = $this->shortcodes()->form( array() );
		$this->assertStringContainsString( '&quot;campaign&quot;:7', $html );
	}
}
