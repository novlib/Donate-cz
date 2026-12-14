<?php
/**
 * Multilingual sites: Polylang/WPML texts, campaigns, pages, donor
 * language and the role name (M9, spec 16, OPEN-QUESTIONS 21).
 *
 * Threat model rows (spec 23.1): input validation of the donor locale
 * (only the site's languages; no path or arbitrary string reaches
 * switch_to_locale()), integrity of campaign totals across translations.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\I18n;

use DonateCZ\Campaigns\CampaignRepository;
use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Core\Capabilities;
use DonateCZ\Core\ClientIp;
use DonateCZ\Core\Crypto;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Campaign;
use DonateCZ\Domain\Mode;
use DonateCZ\Emails\EmailSettings;
use DonateCZ\Emails\Mailer;
use DonateCZ\Emails\Notifications;
use DonateCZ\I18n\Multilingual;
use DonateCZ\I18n\NoLanguagePlugin;
use DonateCZ\I18n\WpmlLanguage;
use DonateCZ\Rest\RestApi;
use DonateCZ\Security\RedirectGuard;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\FakeLanguage;
use DonateCZ\Tests\Support\WpTestCase;

final class MultilingualTest extends WpTestCase {

	private FakeLanguage $lang;
	private Multilingual $ml;

	protected function setUp(): void {
		parent::setUp();
		$this->lang = new FakeLanguage();
		$this->ml   = new Multilingual( $this->lang );
	}

	private static function last_locale( DonationFlow $f ): string {
		$list = array_values( $f->store->donations );
		return (string) ( $list[ count( $list ) - 1 ]['locale'] ?? '' );
	}

	public function test_only_site_languages_are_accepted_as_donor_locale(): void {
		$this->assertSame( 'en_US', $this->ml->valid_locale( 'en_US', 'cs_CZ' ) );
		foreach ( array( 'de_DE', '../../wp-config', 'en_US ', array( 'en_US' ), null, 42 ) as $bad ) {
			$this->assertSame( 'cs_CZ', $this->ml->valid_locale( $bad, 'cs_CZ' ) );
		}

		// Without a language plugin: installed languages, the site locale and en_US.
		\DczWpState::$available_languages = array( 'sk_SK', 'bad locale' );
		$plain                            = new Multilingual( new NoLanguagePlugin() );
		$this->assertSame( array( 'sk_SK', 'cs_CZ', 'en_US' ), $plain->locales() );
	}

	public function test_with_locale_switches_and_always_restores(): void {
		$this->assertSame( 'en_US', Multilingual::with_locale( 'en_US', static fn(): string => determine_locale() ) );
		$this->assertSame( 'cs_CZ', determine_locale() );

		try {
			Multilingual::with_locale(
				'en_US',
				static function (): void {
					throw new \RuntimeException( 'x' );
				}
			);
		} catch ( \RuntimeException $e ) {
			unset( $e );
		}
		$this->assertSame( 'cs_CZ', determine_locale(), 'Restored after an exception.' );

		Multilingual::with_locale( 'cs_CZ', static fn(): int => 1 );
		Multilingual::with_locale( '', static fn(): int => 1 );
		$this->assertSame( array( 'en_US', 'en_US' ), \DczWpState::$switch_log, 'No switch to the current or an empty locale.' );
	}

	public function test_settings_texts_and_pages_follow_the_current_language(): void {
		$f        = new DonationFlow();
		$settings = new Settings( $f->options, new Crypto( 'test-key', array() ), static fn(): ?string => null, $this->ml );
		$settings->update(
			array(
				'consent_text'   => 'Souhlasím se zpracováním údajů.',
				'portal_page'    => 20,
				'thank_you_page' => 30,
			)
		);
		$this->lang->strings['en_US']['consent_text'] = 'I agree to the processing of my data.';
		$this->lang->link(
			array(
				'cs_CZ' => 20,
				'en_US' => 21,
			)
		);

		$this->assertSame( 'Souhlasím se zpracováním údajů.', $settings->text( 'consent_text' ) );
		$this->assertSame( 20, $settings->page( 'portal_page' ) );
		Multilingual::with_locale(
			'en_US',
			function () use ( $settings ): void {
				$this->assertSame( 'I agree to the processing of my data.', $settings->text( 'consent_text' ) );
				$this->assertSame( 21, $settings->page( 'portal_page' ) );
				$this->assertSame( 30, $settings->page( 'thank_you_page' ), 'Untranslated page: the original.' );
			}
		);
		$this->assertSame( 'Souhlasím se zpracováním údajů.', $settings->get( 'consent_text' ), 'Stored value unchanged (settings page).' );

		$this->ml->register_strings( $settings->translatable_strings() );
		$this->assertSame( array( 'Souhlasím se zpracováním údajů.', false ), $this->lang->registered['consent_text'] );
		$this->assertArrayNotHasKey( 'marketing_text', $this->lang->registered, 'Empty texts are not registered.' );
	}

	public function test_campaign_translations_share_the_original_settings_and_totals(): void {
		\DczWpState::add_post( 10, Campaign::POST_TYPE, 'publish', 'Nová střecha', 'Popis' );
		\DczWpState::add_post( 11, Campaign::POST_TYPE, 'publish', 'New roof', 'Description' );
		// Since 1.0.8 the description has its own field (the content holds the form).
		\DczWpState::$meta[10][ Campaign::DESCRIPTION_META ] = 'Popis';
		\DczWpState::$meta[11][ Campaign::DESCRIPTION_META ] = 'Description';
		$this->lang->link(
			array(
				'cs_CZ' => 10,
				'en_US' => 11,
			)
		);
		$repo = new CampaignRepository( $this->ml );
		$repo->save_settings( 11, array( 'goal_amount' => 1000000 ) );
		$this->assertSame( '', get_post_meta( 11, Campaign::META_KEY, true ), 'Saved to the original.' );
		$this->assertNotSame( '', get_post_meta( 10, Campaign::META_KEY, true ) );

		$cs = $repo->find( 11 );
		$this->assertNotNull( $cs );
		$this->assertSame( 10, $cs->id, 'Donations and totals use the original ID.' );
		$this->assertSame( 'Nová střecha', $cs->title );

		Multilingual::with_locale(
			'en_US',
			function () use ( $repo, $cs ): void {
				$en = $repo->find( 10 );
				$this->assertNotNull( $en );
				$this->assertSame( 10, $en->id );
				$this->assertSame( 'New roof', $en->title );
				$this->assertSame( 'Description', $en->description );
				$this->assertSame( $cs->get( 'goal_amount' ), $en->get( 'goal_amount' ) );
				$this->assertSame( array( 10 ), array_map( static fn( Campaign $c ): int => $c->id, $repo->published( 10 ) ), 'Each campaign listed once.' );
			}
		);

		// A draft translation is not shown.
		\DczWpState::add_post( 11, Campaign::POST_TYPE, 'draft', 'Draft', '' );
		$en = Multilingual::with_locale( 'en_US', static fn() => $repo->find( 10 ) );
		$this->assertSame( 'Nová střecha', $en?->title );
	}

	public function test_donation_stores_the_form_language_only_if_the_site_has_it(): void {
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		$f                      = new DonationFlow();
		$api                    = new RestApi(
			$f->settings,
			$f->service,
			$f->store,
			$f->campaigns,
			new ProgressService( $f->store, Mode::Test ),
			$f->gateways,
			$f->processor,
			$f->tokens,
			$f->limiter,
			new ClientIp( str_repeat( 'i', 64 ) ),
			static fn(): int => DonationFlow::NOW,
			static fn(): RedirectGuard => new RedirectGuard( array( 'example.org' ) ),
			null,
			$this->ml
		);
		$post                   = static function ( array $body ) use ( $api ): int {
			$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/donations' );
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) json_encode( $body ) );
			return $api->create_donation( $request )->get_status();
		};

		$this->assertSame( 200, $post( $f->input( array( 'locale' => 'en_US' ) ) ) );
		$this->assertSame( 'en_US', self::last_locale( $f ) );
		$this->assertSame( 'cs_CZ', determine_locale(), 'Locale restored after the request.' );

		$this->assertSame(
			200,
			$post(
				$f->input(
					array(
						'locale' => 'de_DE',
						'email'  => 'b@example.org',
					)
				)
			)
		);
		$this->assertSame( 'cs_CZ', self::last_locale( $f ) );
		$this->assertSame( array( 'en_US' ), \DczWpState::$switch_log );
	}

	public function test_donor_e_mails_use_the_donor_language_and_admin_e_mails_the_site_language(): void {
		$f      = new DonationFlow();
		$emails = new EmailSettings( $f->options, $this->ml );
		$sent   = array();
		$emails->save(
			array(
				'templates' => array(
					EmailSettings::DONOR_RECEIVED => array(
						'enabled' => true,
						'subject' => 'Děkujeme za dar',
						'body'    => 'Děkujeme, {donor_first_name}.',
					),
				),
				'look'      => array( 'footer_text' => 'Patička' ),
			)
		);
		$this->lang->strings['en_US'] = array(
			'email_' . EmailSettings::DONOR_RECEIVED . '_subject' => 'Thank you for your gift',
			'email_' . EmailSettings::DONOR_RECEIVED . '_body' => 'Thank you, {donor_first_name}.',
			'email_footer_text' => 'Footer',
		);
		$f->settings->update( array( 'contact_email' => 'office@example.org' ) );
		$notifications = new Notifications(
			$emails,
			new Mailer(
				$emails,
				$f->logger,
				function ( string $to, string $subject, string $html ) use ( &$sent ): bool {
					$sent[] = array(
						'to'      => $to,
						'subject' => $subject,
						'html'    => $html,
						'locale'  => determine_locale(),
					);
					return true;
				},
				'Example'
			),
			$f->store,
			$f->campaigns,
			$f->settings,
			static fn( string $utc ): string => substr( $utc, 0, 10 ),
			static fn( int $id ): string => 'https://example.org/wp-admin/?d=' . $id,
			'Example'
		);

		$f->service->create( $f->input(), 'ip', 'en_US', DonationFlow::NOW );
		$donation = $f->store->only();
		$notifications->donation_paid( $donation );

		$this->assertCount( 2, $sent );
		$this->assertSame( 'Thank you for your gift', $sent[0]['subject'] );
		$this->assertSame( 'en_US', $sent[0]['locale'] );
		$this->assertStringContainsString( 'Thank you, Jana.', $sent[0]['html'] );
		$this->assertStringContainsString( 'Footer', $sent[0]['html'] );
		$this->assertStringContainsString( '<html lang="en">', $sent[0]['html'] );
		$this->assertSame( 'office@example.org', $sent[1]['to'] );
		$this->assertSame( 'cs_CZ', $sent[1]['locale'], 'Administrator e-mail in the site language.' );
		$this->assertSame( 'cs_CZ', determine_locale() );

		$names = array_keys( $emails->translatable_strings() );
		$this->assertContains( 'email_' . EmailSettings::DONOR_RECEIVED . '_body', $names );
		$this->assertContains( 'email_footer_text', $names );
	}

	public function test_polylang_makes_campaigns_translatable(): void {
		$this->ml->register( static fn(): array => array() );
		$types = apply_filters( 'pll_get_post_types', array( 'post' => 'post' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Polylang hook.
		$this->assertSame(
			array(
				'post'              => 'post',
				Campaign::POST_TYPE => Campaign::POST_TYPE,
			),
			$types
		);
		$xml = (string) file_get_contents( dirname( __DIR__, 3 ) . '/wpml-config.xml' );
		$this->assertStringContainsString( '<custom-type translate="1">' . Campaign::POST_TYPE . '</custom-type>', $xml );
		$this->assertStringContainsString( Campaign::META_KEY, $xml );
	}

	public function test_wpml_adapter_uses_the_wpml_hooks(): void {
		add_filter(
			'wpml_active_languages',
			static fn(): array => array(
				'cs' => array(
					'code'           => 'cs',
					'default_locale' => 'cs_CZ',
				),
				'en' => array(
					'code'           => 'en',
					'default_locale' => 'en_US',
				),
			)
		);
		add_filter( 'wpml_default_language', static fn(): string => 'cs' );
		add_filter( 'wpml_translate_single_string', static fn( string $value, string $domain, string $name, string $code ): string => 'en' === $code ? $name . ':en' : $value, 10, 4 );
		add_filter( 'wpml_object_id', static fn( int $id, string $type, bool $original, string $code ): int => 'en' === $code ? $id + 1 : $id, 10, 4 );
		$registered = array();
		add_action(
			'wpml_register_single_string',
			static function ( string $domain, string $name, string $value ) use ( &$registered ): void {
				$registered[] = array( $domain, $name, $value );
			},
			10,
			3
		);

		$wpml = new WpmlLanguage();
		$this->assertSame( array( 'cs_CZ', 'en_US' ), $wpml->locales() );
		$this->assertSame( 'cs_CZ', $wpml->default_locale() );
		$this->assertSame( 'consent:en', $wpml->translate_string( 'consent', 'Souhlas', 'en_US' ) );
		$this->assertSame( 'Souhlas', $wpml->translate_string( 'consent', 'Souhlas', 'de_DE' ) );
		$this->assertSame( 6, $wpml->post_in( 5, 'page', 'en_US' ) );
		$this->assertSame( 5, $wpml->post_in( 5, 'page', '' ) );
		$wpml->register_string( 'consent', 'Souhlas', false );
		$this->assertSame( array( array( WpmlLanguage::DOMAIN, 'consent', 'Souhlas' ) ), $registered );
	}

	public function test_role_name_is_translated_in_the_user_screens(): void {
		Capabilities::register_role_label();
		$this->assertSame( 'Donation manager', apply_filters( 'gettext_with_context_default', 'Donation manager', 'Donation manager', 'User role', 'default' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		$this->assertSame( 'x', Capabilities::translate_role_name( 'x', 'Editor', 'User role' ) );
		$this->assertSame( 'x', Capabilities::translate_role_name( 'x', 'Donation manager', 'other context' ) );
	}
}
