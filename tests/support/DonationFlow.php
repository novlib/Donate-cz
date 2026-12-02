<?php
/**
 * Wires the donation flow with in-memory dependencies.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\Core\Crypto;
use DonateCZ\Core\Logger;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\Mode;
use DonateCZ\Donations\DonationService;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\Gateways\MockGateway;
use DonateCZ\Payments\MethodRouting;
use DonateCZ\Payments\PaymentContext;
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

	public function __construct( Mode $mode = Mode::Test ) {
		$this->options  = new ArrayOptionStore();
		$this->settings = new Settings( $this->options, new Crypto( 'test-key', array() ), static fn(): ?string => null );
		$this->settings->update( array( 'mode' => $mode->value ) );
		$this->campaigns = new ArrayCampaignSource();
		$this->campaigns->add( 7 );
		$this->routing  = new MethodRouting( $this->options );
		$this->gateways = new GatewayRegistry();
		$this->mock     = new MockGateway( str_repeat( 's', 64 ), 'https://example.org/?dcz_mock_checkout=1', $mode );
		$this->gateways->register( $this->mock );
		$this->store     = new MemoryDonationStore();
		$this->tokens    = new SessionToken( str_repeat( 'k', 32 ) );
		$this->counters  = new MemoryCounterStore();
		$this->limiter   = new RateLimiter( $this->counters, 'salt' );
		$this->log       = new MemoryTableWriter();
		$this->logger    = new Logger( $this->log, Logger::DEBUG, static fn(): int => self::NOW );
		$this->processor = new PaymentProcessor( $this->store, $this->logger, static fn(): int => self::NOW );
		$this->service   = new DonationService(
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
				(string) $data['email']
			)
		);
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
}
