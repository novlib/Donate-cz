<?php
/**
 * Donor portal: magic links, sessions, CSRF, management links, cancel.
 *
 * Threat model rows (spec 23.1): account takeover by a guessed or reused
 * link, token leakage from the database (hashes only), e-mail enumeration
 * (neutral answer), e-mail bombing (rate limits), CSRF, IDOR (foreign
 * subscription), XSS in the portal, forged management links.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Portal;

use DonateCZ\Core\AuditLog;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Emails\EmailSettings;
use DonateCZ\Emails\Mailer;
use DonateCZ\Emails\Notifications;
use DonateCZ\Payments\SubscriptionService;
use DonateCZ\Portal\DonorPortal;
use DonateCZ\Portal\PortalAuth;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryLock;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\MemoryTokenStore;
use DonateCZ\Tests\Support\WpTestCase;

final class PortalTest extends WpTestCase {

	private const PORTAL = 'https://example.org/portal/';

	private DonationFlow $f;
	private MemoryTokenStore $tokens;
	private PortalAuth $auth;
	private DonorPortal $portal;
	private int $now = DonationFlow::NOW;

	/** @var list<array{to: string, subject: string, text: string}> */
	private array $sent = array();

	protected function setUp(): void {
		parent::setUp();
		$this->f       = new DonationFlow();
		$this->tokens  = new MemoryTokenStore();
		$this->auth    = new PortalAuth( $this->tokens, $this->f->store, $this->f->limiter, str_repeat( 'k', 32 ), fn(): int => $this->now );
		$emails        = new EmailSettings( $this->f->options );
		$transport     = function ( string $to, string $subject, string $html, array $headers, string $text ): bool {
			$this->sent[] = array(
				'to'      => $to,
				'subject' => $subject,
				'text'    => $text,
			);
			return true;
		};
		$notifications = new Notifications(
			$emails,
			new Mailer( $emails, $this->f->logger, $transport, 'Example' ),
			$this->f->store,
			$this->f->campaigns,
			$this->f->settings,
			static fn( string $utc ): string => substr( $utc, 0, 10 ),
			static fn( int $id ): string => 'https://example.org/wp-admin/?d=' . $id,
			'Example',
			fn( Subscription $s ): string => add_query_arg( $this->auth->manage_args( $s ), self::PORTAL )
		);
		$service       = new SubscriptionService(
			$this->f->gateways,
			$this->f->processor,
			$this->f->store,
			new AuditLog( new MemoryTableWriter(), static fn(): int => 0, static fn(): string => 'ip' ),
			$this->f->logger,
			static fn( string $name ): MemoryLock => new MemoryLock( $name ),
			static fn(): int => DonationFlow::NOW
		);
		$this->portal  = new DonorPortal(
			$this->auth,
			$this->f->store,
			$service,
			$notifications,
			$this->f->campaigns,
			static fn(): string => 'iphash',
			static fn(): string => self::PORTAL,
			static fn( string $utc ): string => substr( $utc, 0, 10 )
		);
	}

	/**
	 * Creates a monthly donation of jana@example.org and returns it.
	 */
	private function subscription( string $email = 'jana@example.org' ): Subscription {
		$out = $this->f->service->create(
			$this->f->input(
				array(
					'frequency' => 'monthly',
					'email'     => $email,
				)
			),
			str_repeat( 'a', 64 ),
			'cs_CZ',
			DonationFlow::NOW
		);
		$this->assertSame( 200, $out->status );
		$subs = $this->f->store->subscriptions;
		$row  = end( $subs );
		$this->assertIsArray( $row );
		$sub         = Subscription::from_row( $row );
		$sub->status = SubscriptionStatus::Active;
		$this->f->store->update_subscription( $sub );
		return $sub;
	}

	private function clear_sent(): void {
		$this->sent = array();
	}

	/**
	 * Requests a link and returns the token from the e-mail.
	 */
	private function link_from_email( string $email = 'jana@example.org' ): string {
		$this->clear_sent();
		$this->portal->process(
			array(
				'dcz_do' => 'request',
				'email'  => $email,
			),
			null
		);
		$this->assertCount( 1, $this->sent );
		$this->assertSame( $email, $this->sent[0]['to'] );
		$this->assertSame( 1, preg_match( '/dcz_login=([0-9a-f]{64})/', $this->sent[0]['text'], $m ) );
		return $m[1];
	}

	public function test_link_is_stored_only_as_a_hash_and_works_once(): void {
		$this->subscription();
		$token = $this->link_from_email();
		$this->assertArrayHasKey( hash( 'sha256', $token ), $this->tokens->rows );
		$this->assertStringNotContainsString( $token, (string) json_encode( $this->tokens->rows ) );

		$session = $this->auth->login( $token );
		$this->assertNotNull( $session );
		$this->assertSame( 1, $this->auth->donor( $session ) );
		$this->assertNull( $this->auth->login( $token ), 'Second use.' );
	}

	public function test_link_expires_after_30_minutes(): void {
		$this->subscription();
		$token      = $this->link_from_email();
		$this->now += PortalAuth::LINK_TTL;
		$this->assertNull( $this->auth->login( $token ) );
	}

	public function test_session_expires_and_ends_on_logout(): void {
		$this->subscription();
		$session = (string) $this->auth->login( $this->link_from_email() );
		$this->assertSame(
			array(
				'notice'       => 'denied',
				'clear_cookie' => false,
			),
			$this->portal->process(
				array(
					'dcz_do'   => 'logout',
					'dcz_csrf' => 'forged',
				),
				$session
			),
			'Logout needs the CSRF token.'
		);
		$result = $this->portal->process(
			array(
				'dcz_do'   => 'logout',
				'dcz_csrf' => $this->auth->csrf( $session, 'logout' ),
			),
			$session
		);
		$this->assertSame( 'logged_out', $result['notice'] );
		$this->assertTrue( $result['clear_cookie'] );
		$this->assertNull( $this->auth->donor( $session ) );

		$other      = (string) $this->auth->login( $this->link_from_email() );
		$this->now += PortalAuth::SESSION_TTL;
		$this->assertNull( $this->auth->donor( $other ) );
	}

	/**
	 * @return array<string, array{0: mixed}>
	 */
	public static function bad_tokens(): array {
		return array(
			'short'     => array( 'abc' ),
			'uppercase' => array( str_repeat( 'A', 64 ) ),
			'array'     => array( array( 'x' ) ),
			'null'      => array( null ),
			'random'    => array( str_repeat( 'a', 64 ) ),
		);
	}

	/**
	 * @dataProvider bad_tokens
	 */
	public function test_guessed_tokens_are_refused( mixed $token ): void {
		$this->assertNull( $this->auth->login( $token ) );
		$this->assertNull( $this->auth->donor( $token ) );
	}

	public function test_unknown_address_gets_the_same_answer_and_no_email(): void {
		$this->subscription();
		$known = $this->portal->process(
			array(
				'dcz_do' => 'request',
				'email'  => 'jana@example.org',
			),
			null
		);
		$this->clear_sent();
		$unknown = $this->portal->process(
			array(
				'dcz_do' => 'request',
				'email'  => 'nobody@example.org',
			),
			null
		);
		$this->assertSame( $known, $unknown );
		$this->assertSame( array(), $this->sent );
	}

	public function test_link_requests_are_rate_limited(): void {
		$this->subscription();
		for ( $i = 0; $i < 5; $i++ ) {
			$this->portal->process(
				array(
					'dcz_do' => 'request',
					'email'  => 'jana@example.org',
				),
				null
			);
		}
		$this->assertCount( PortalAuth::LIMIT_MAIL, $this->sent, 'At most three e-mails per address and hour.' );

		$this->clear_sent();
		for ( $i = 0; $i < 10; $i++ ) {
			$this->portal->process(
				array(
					'dcz_do' => 'request',
					'email'  => 'user' . $i . '@example.org',
				),
				null
			);
		}
		$this->assertSame( array(), $this->sent, 'IP limit reached: no more e-mails to any address.' );
		$this->assertNull( $this->auth->request_link( 'petr@example.org', 'another-ip' ), 'Unknown address from another IP.' );
	}

	public function test_honeypot_sends_nothing(): void {
		$this->subscription();
		$result = $this->portal->process(
			array(
				'dcz_do'      => 'request',
				'email'       => 'jana@example.org',
				'dcz_website' => 'http://spam.example',
			),
			null
		);
		$this->assertSame( 'sent', $result['notice'] );
		$this->assertSame( array(), $this->sent );
	}

	public function test_donor_cancels_own_subscription_with_csrf_token(): void {
		$sub     = $this->subscription();
		$session = (string) $this->auth->login( $this->link_from_email() );

		$forged = $this->portal->process(
			array(
				'dcz_do'       => 'cancel',
				'subscription' => $sub->public_id,
				'dcz_csrf'     => $this->auth->csrf( $session, 'logout' ),
			),
			$session
		);
		$this->assertSame( 'denied', $forged['notice'], 'Token of another action.' );
		$this->assertSame( SubscriptionStatus::Active, $this->f->store->find_subscription( $sub->public_id )?->status );

		$result = $this->portal->process(
			array(
				'dcz_do'       => 'cancel',
				'subscription' => $sub->public_id,
				'dcz_csrf'     => $this->auth->csrf( $session, 'cancel|' . $sub->public_id ),
			),
			$session
		);
		$this->assertSame( 'cancelled', $result['notice'] );
		$cancelled = $this->f->store->find_subscription( $sub->public_id );
		$this->assertSame( SubscriptionStatus::Cancelled, $cancelled?->status );
		$this->assertSame( 'donor', $cancelled->cancel_reason );
	}

	public function test_donor_cannot_cancel_a_foreign_subscription(): void {
		$foreign = $this->subscription( 'petr@example.org' );
		$this->subscription();
		$session = (string) $this->auth->login( $this->link_from_email() );
		$result  = $this->portal->process(
			array(
				'dcz_do'       => 'cancel',
				'subscription' => $foreign->public_id,
				'dcz_csrf'     => $this->auth->csrf( $session, 'cancel|' . $foreign->public_id ),
			),
			$session
		);
		$this->assertSame( 'denied', $result['notice'] );
		$this->assertSame( SubscriptionStatus::Active, $this->f->store->find_subscription( $foreign->public_id )?->status );
	}

	public function test_actions_without_a_session_are_refused(): void {
		$sub    = $this->subscription();
		$result = $this->portal->process(
			array(
				'dcz_do'       => 'cancel',
				'subscription' => $sub->public_id,
				'dcz_csrf'     => 'x',
			),
			str_repeat( 'b', 64 )
		);
		$this->assertSame( 'expired', $result['notice'] );
		$this->assertTrue( $result['clear_cookie'] );
		$this->assertSame( SubscriptionStatus::Active, $this->f->store->find_subscription( $sub->public_id )?->status );
	}

	public function test_management_link_is_signed_expires_and_can_be_revoked(): void {
		$sub  = $this->subscription();
		$args = $this->auth->manage_args( $sub );
		$this->assertNotNull( $this->auth->login_with_manage_link( $args['dcz_manage'], $args['dcz_exp'], $args['dcz_sig'] ) );

		$this->assertNull( $this->auth->login_with_manage_link( $args['dcz_manage'], (string) ( (int) $args['dcz_exp'] + 1 ), $args['dcz_sig'] ), 'Extended expiry.' );
		$this->assertNull( $this->auth->login_with_manage_link( $args['dcz_manage'], $args['dcz_exp'], str_repeat( '0', 64 ) ), 'Forged signature.' );
		$other = $this->subscription( 'petr@example.org' );
		$this->assertNull( $this->auth->login_with_manage_link( $other->public_id, $args['dcz_exp'], $args['dcz_sig'] ), 'Signature of another subscription.' );

		$this->now = (int) $args['dcz_exp'] + 1;
		$this->assertNull( $this->auth->login_with_manage_link( $args['dcz_manage'], $args['dcz_exp'], $args['dcz_sig'] ), 'Expired.' );

		$this->now              = DonationFlow::NOW;
		$sub->manage_token_hash = PortalAuth::new_manage_nonce();
		$this->f->store->update_subscription( $sub );
		$this->assertNull( $this->auth->login_with_manage_link( $args['dcz_manage'], $args['dcz_exp'], $args['dcz_sig'] ), 'Revoked by a new nonce.' );
	}

	public function test_portal_lists_only_own_data_and_escapes_it(): void {
		$this->subscription( 'petr@example.org' );
		$this->subscription();
		$session  = (string) $this->auth->login( $this->link_from_email() );
		$campaign = $this->f->campaigns->find( 7 );
		$this->assertNotNull( $campaign );
		$campaign->title = '<script>alert(1)</script>';
		$html            = $this->portal->render( $session, 'cancelled' );

		$this->assertStringContainsString( '&lt;script&gt;alert(1)&lt;/script&gt;', $html );

		$this->assertStringContainsString( 'The monthly donation has been cancelled.', $html );
		$this->assertSame( 1, substr_count( $html, 'Cancel monthly donation' ), 'Only the own subscription.' );
		$this->assertStringContainsString( $this->auth->csrf( $session, 'logout' ), $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( 'petr@example.org', $html );
	}

	public function test_signed_out_portal_shows_the_form_and_only_known_notices(): void {
		$html = $this->portal->render( null, '<b>x</b>' );
		$this->assertStringContainsString( 'name="email"', $html );
		$this->assertStringContainsString( 'name="dcz_website"', $html );
		$this->assertStringNotContainsString( '<b>x</b>', $html );
		$this->assertStringNotContainsString( 'dcz-notice', $html );
	}

	public function test_short_key_is_refused(): void {
		$this->expectException( \InvalidArgumentException::class );
		new PortalAuth( $this->tokens, $this->f->store, $this->f->limiter, 'short', static fn(): int => 0 );
	}

	public function test_prune_removes_used_and_expired_tokens(): void {
		$this->subscription();
		$token = $this->link_from_email();
		$this->auth->login( $token );
		$this->link_from_email();
		$this->assertSame( 1, $this->tokens->prune( gmdate( 'Y-m-d H:i:s', $this->now ) ), 'The used link.' );
		$this->assertSame( 2, $this->tokens->prune( gmdate( 'Y-m-d H:i:s', $this->now + PortalAuth::SESSION_TTL ) ) );
	}
}
