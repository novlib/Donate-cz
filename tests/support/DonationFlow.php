<?php
/**
 * Wires the donation flow with in-memory dependencies.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Crypto;
use DonateCZ\Payments\CancellationQueue;
use DonateCZ\Payments\SubscriptionService;
use DonateCZ\Core\Logger;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\PaymentMethod;
use DonateCZ\Donations\DonationService;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\Gateways\ComgateGateway;
use DonateCZ\Payments\Gateways\GoPayGateway;
use DonateCZ\Payments\Gateways\MockGateway;
use DonateCZ\Payments\Gateways\PayPalGateway;
use DonateCZ\Payments\Gateways\PaysGateway;
use DonateCZ\Payments\MethodRouting;
use DonateCZ\Payments\PaymentContext;
use DonateCZ\Payments\Gateways\StripeGateway;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Security\RateLimiter;
use DonateCZ\Security\SessionToken;

/**
 * Everything a donation needs, without WordPress or a database.
 */
final class DonationFlow {

	public const NOW = 1_800_000_000;

	public ArrayOptionStore $options;
	public Settings $settings;
	public ArrayCampaignSource $campaigns;
	public MethodRouting $routing;
	public GatewayRegistry $gateways;
	public MockGateway $mock;
	public MemoryDonationStore $store;
	public SessionToken $tokens;
	public MemoryCounterStore $counters;
	public RateLimiter $limiter;
	public MemoryTableWriter $log;
	public Logger $logger;
	public DonationService $service;
	public PaymentProcessor $processor;
	public FakeHttpClient $http;

	/** Stripe test credentials (fake values, split so secret scanners stay quiet). */
	public const STRIPE_KEY     = 'sk_' . 'test_' . 'abcdefghijklmnop';
	public const STRIPE_WEBHOOK = 'whsec_' . 'testsigningsecret';
	public const GOPAY_GOID     = '8123456789';

	public ArrayTokenCache $token_cache;

	public function __construct( Mode $mode = Mode::Test ) {
		$this->options  = new ArrayOptionStore();
		$this->settings = new Settings( $this->options, new Crypto( 'test-key', array() ), static fn(): ?string => null );
		$this->settings->update(
			array(
				'mode'              => $mode->value,
				'receipts_eligible' => true,
			)
		);
		$this->campaigns = new ArrayCampaignSource();
		$this->campaigns->add( 7 );
		$this->routing  = new MethodRouting( $this->options );
		$this->gateways = new GatewayRegistry();
		$this->mock     = new MockGateway( str_repeat( 's', 64 ), 'https://example.org/?dcz_mock_checkout=1', $mode );
		$this->gateways->register( $this->mock );
		$this->store       = new MemoryDonationStore();
		$this->tokens      = new SessionToken( str_repeat( 'k', 32 ) );
		$this->counters    = new MemoryCounterStore();
		$this->limiter     = new RateLimiter( $this->counters, 'salt' );
		$this->log         = new MemoryTableWriter();
		$this->logger      = new Logger( $this->log, Logger::DEBUG, static fn(): int => self::NOW );
		$this->http        = new FakeHttpClient();
		$this->token_cache = new ArrayTokenCache();
		MemoryLock::$held  = array();
		MemoryLock::$taken = array();
		$this->processor   = new PaymentProcessor( $this->store, $this->logger, static fn(): int => self::NOW, static fn( string $name ): MemoryLock => new MemoryLock( $name ) );
		$this->service     = new DonationService(
			$this->settings,
			$this->campaigns,
			$this->routing,
			$this->gateways,
			$this->store,
			$this->tokens,
			$this->limiter,
			$this->logger,
			static fn( Donation $d, array $data ): PaymentContext => new PaymentContext(
				'https://example.org/wp-json/donate-cz/v1/return/mock?donation=' . $d->public_id,
				'https://example.org/wp-json/donate-cz/v1/return/mock?cancelled=1',
				'https://example.org/wp-json/donate-cz/v1/webhook/mock',
				'Donation',
				(string) $data['email'],
				(string) ( $data['first_name'] ?? '' ),
				(string) ( $data['last_name'] ?? '' )
			)
		);
	}

	/**
	 * Monthly donation service over this flow (audit rows in $audit).
	 *
	 * @param MemoryTableWriter|null $audit Audit log rows.
	 * @param CancellationQueue|null $queue Cancellation queue.
	 */
	public function subscriptions( ?MemoryTableWriter $audit = null, ?CancellationQueue $queue = null ): SubscriptionService {
		return new SubscriptionService(
			$this->gateways,
			$this->processor,
			$this->store,
			new AuditLog( $audit ?? new MemoryTableWriter(), static fn(): int => 1, static fn(): string => 'ip' ),
			$this->logger,
			static fn( string $name ): MemoryLock => new MemoryLock( $name ),
			static fn(): int => self::NOW,
			$queue ?? new CancellationQueue( new ArrayOptionStore() )
		);
	}

	/**
	 * Turns monthly donations off for every method.
	 */
	public function without_monthly(): void {
		$config = array();
		foreach ( PaymentMethod::ids() as $id ) {
			$config[ $id ] = array( 'monthly' => false );
		}
		$this->routing->save( $config );
	}

	/**
	 * A valid request body issued $age seconds ago.
	 *
	 * @param array<string, mixed> $overrides Field overrides.
	 * @param int                  $age       Token age in seconds.
	 * @return array<string, mixed>
	 */
	public function input( array $overrides = array(), int $age = 30 ): array {
		return array_merge(
			array(
				'token'      => $this->tokens->issue( self::NOW - $age ),
				'website'    => '',
				'campaign'   => 7,
				'frequency'  => 'once',
				'amount'     => 50000,
				'method'     => 'card',
				'first_name' => 'Jana',
				'last_name'  => 'Nováková',
				'email'      => 'jana@example.org',
				'consent'    => true,
			),
			$overrides
		);
	}
	/**
	 * Registers a configured Stripe gateway and routes cards to it.
	 *
	 * @param Mode $mode Gateway mode.
	 */
	public function with_stripe( Mode $mode = Mode::Test ): StripeGateway {
		$names = StripeGateway::secret_names( $mode );
		$this->settings->set_secret( $names['key'], Mode::Live === $mode ? str_replace( '_test_', '_live_', self::STRIPE_KEY ) : self::STRIPE_KEY );
		$this->settings->set_secret( $names['webhook'], self::STRIPE_WEBHOOK );
		$settings = $this->settings;
		$stripe   = new StripeGateway( $this->http, $mode, static fn( string $name ): string => $settings->get_secret( $name ), static fn(): int => self::NOW );
		$this->gateways->register( $stripe );
		$this->routing->save( array( 'card' => array( 'gateway' => StripeGateway::ID ) ) );
		return $stripe;
	}

	/**
	 * Registers a configured GoPay gateway and routes cards and bank buttons to it.
	 *
	 * @param Mode $mode Gateway mode.
	 */
	public function with_gopay( Mode $mode = Mode::Test ): GoPayGateway {
		$names = GoPayGateway::secret_names( $mode );
		$this->settings->set_secret( $names['goid'], self::GOPAY_GOID );
		$this->settings->set_secret( $names['client_id'], 'gopay-client' );
		$this->settings->set_secret( $names['client_secret'], 'gopay-' . 'secret' );
		$settings = $this->settings;
		$gopay    = new GoPayGateway( $this->http, $this->token_cache, $mode, static fn( string $name ): string => $settings->get_secret( $name ), static fn(): int => self::NOW );
		$this->gateways->register( $gopay );
		$this->routing->save(
			array(
				'card'        => array( 'gateway' => GoPayGateway::ID ),
				'bank_button' => array( 'gateway' => GoPayGateway::ID ),
			)
		);
		return $gopay;
	}

	public const PAYS_PASSWORD  = 'pays-' . 'api-password';
	public const COMGATE_SECRET = 'comgate-' . 'secret-value';

	public MemoryOrderNumbers $order_numbers;

	/**
	 * Registers a configured Pays gateway for cards and bank buttons.
	 *
	 * @param Mode $mode Gateway mode.
	 */
	public function with_pays( Mode $mode = Mode::Test ): PaysGateway {
		$names = PaysGateway::secret_names( $mode );
		$this->settings->set_secret( $names['merchant'], '111111' );
		$this->settings->set_secret( $names['shop'], '222222' );
		$this->settings->set_secret( $names['password'], self::PAYS_PASSWORD );
		$settings = $this->settings;
		$pays     = new PaysGateway( $mode, static fn( string $name ): string => $settings->get_secret( $name ), 'https://example.org/wp-json/donate-cz/v1/return/pays', 'https://example.org/wp-json/donate-cz/v1/webhook/pays' );
		$this->gateways->register( $pays );
		$this->routing->save(
			array(
				'card'        => array( 'gateway' => PaysGateway::ID ),
				'bank_button' => array( 'gateway' => PaysGateway::ID ),
			)
		);
		return $pays;
	}

	/**
	 * Registers a configured Comgate gateway for cards and bank buttons.
	 *
	 * @param Mode $mode Gateway mode.
	 */
	public function with_comgate( Mode $mode = Mode::Test ): ComgateGateway {
		$names = ComgateGateway::secret_names( $mode );
		$this->settings->set_secret( $names['merchant'], '123456' );
		$this->settings->set_secret( $names['secret'], self::COMGATE_SECRET );
		$settings            = $this->settings;
		$store               = $this->store;
		$this->order_numbers = new MemoryOrderNumbers();
		$comgate             = new ComgateGateway(
			$this->http,
			$this->order_numbers,
			static fn( int $id ): ?string => $store->find_donation_by_id( $id )?->public_id,
			$mode,
			static fn( string $name ): string => $settings->get_secret( $name ),
			static fn(): int => self::NOW
		);
		$this->gateways->register( $comgate );
		$this->routing->save(
			array(
				'card'        => array( 'gateway' => ComgateGateway::ID ),
				'bank_button' => array( 'gateway' => ComgateGateway::ID ),
			)
		);
		return $comgate;
	}

	/**
	 * Registers a configured PayPal gateway.
	 *
	 * @param Mode $mode              Gateway mode.
	 * @param int  $failure_threshold Failed payments before PayPal suspends.
	 * @param bool $price_override    Plan override instead of a plan per amount.
	 */
	public function with_paypal( Mode $mode = Mode::Test, int $failure_threshold = 3, bool $price_override = false ): PayPalGateway {
		$names = PayPalGateway::secret_names( $mode );
		$this->settings->set_secret( $names['client_id'], 'paypal-client' );
		$this->settings->set_secret( $names['client_secret'], 'paypal-' . 'secret' );
		$this->settings->set_secret( $names['webhook_id'], 'WH-1AB23456CD789012E-34F56789GH012345J' );
		$settings = $this->settings;
		$paypal   = new PayPalGateway( $this->http, $this->token_cache, $this->options, $mode, static fn( string $name ): string => $settings->get_secret( $name ), 'Spolek', $failure_threshold, $price_override );
		$this->gateways->register( $paypal );
		$this->routing->save( array( 'paypal' => array( 'gateway' => PayPalGateway::ID ) ) );
		return $paypal;
	}

	/**
	 * A signed Stripe webhook request.
	 *
	 * @param array<string, mixed> $event  Event.
	 * @param string               $secret Signing secret.
	 * @param int|null             $time   Signature time.
	 */
	public static function stripe_request( array $event, string $secret = self::STRIPE_WEBHOOK, ?int $time = null ): \WP_REST_Request {
		$body    = (string) json_encode( $event );
		$time  ??= self::NOW;
		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/webhook/stripe' );
		$request->set_param( 'gateway', 'stripe' );
		$request->set_header( 'content-type', 'application/json; charset=utf-8' );
		$request->set_header( 'stripe-signature', 't=' . $time . ',v1=' . hash_hmac( 'sha256', $time . '.' . $body, $secret ) );
		$request->set_body( $body );
		return $request;
	}

	/**
	 * A Stripe Checkout Session event.
	 *
	 * @param string               $type      Event type.
	 * @param string               $public_id Donation public ID.
	 * @param array<string, mixed> $session   Session field overrides.
	 * @param string               $event_id  Event ID.
	 * @return array<string, mixed>
	 */
	public static function stripe_event( string $type, string $public_id, array $session = array(), string $event_id = 'evt_1' ): array {
		return array(
			'id'       => $event_id,
			'type'     => $type,
			'livemode' => false,
			'data'     => array(
				'object' => array_merge(
					array(
						'id'                  => 'cs_test_abc123',
						'object'              => 'checkout.session',
						'client_reference_id' => $public_id,
						'amount_total'        => 50000,
						'currency'            => 'czk',
						'payment_status'      => 'paid',
						'status'              => 'complete',
						'livemode'            => false,
						'payment_intent'      => 'pi_123',
					),
					$session
				),
			),
		);
	}

	/**
	 * Creates a pending Stripe donation (scripts the Checkout Session reply).
	 *
	 * @param array<string, mixed> $overrides Input overrides.
	 * @throws \LogicException When the donation is refused.
	 */
	public function stripe_donation( array $overrides = array() ): Donation {
		$this->http->reply(
			array(
				'id'       => 'cs_test_abc123',
				'url'      => 'https://checkout.stripe.com/c/pay/cs_test_abc123',
				'livemode' => false,
			)
		);
		$outcome = $this->service->create( $this->input( $overrides ), str_repeat( 'a', 64 ), 'cs_CZ', self::NOW );
		if ( 200 !== $outcome->status ) {
			throw new \LogicException( 'Donation failed: ' . (string) json_encode( $outcome->body ) );
		}
		return $this->store->only();
	}
}
