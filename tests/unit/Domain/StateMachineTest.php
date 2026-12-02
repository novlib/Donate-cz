<?php
/**
 * Donation and subscription state machines.
 *
 * Threat 23.1 "Forged or replayed notification": a paid donation cannot be
 * moved back to pending or failed, refunded is final.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Domain;

use DonateCZ\Domain\DonationStatus as D;
use DonateCZ\Domain\InvalidTransition;
use DonateCZ\Domain\SubscriptionStatus as S;
use PHPUnit\Framework\TestCase;

final class StateMachineTest extends TestCase {

	/**
	 * The full expected donation matrix: every pair not listed is forbidden.
	 */
	private const DONATION_ALLOWED = array(
		'pending'            => array( 'paid', 'failed', 'cancelled', 'abandoned' ),
		'awaiting_transfer'  => array( 'paid', 'cancelled', 'abandoned' ),
		'failed'             => array( 'paid' ),
		'abandoned'          => array( 'paid' ),
		'paid'               => array( 'refunded', 'partially_refunded' ),
		'partially_refunded' => array( 'refunded' ),
		'cancelled'          => array(),
		'refunded'           => array(),
	);

	private const SUBSCRIPTION_ALLOWED = array(
		'pending'   => array( 'active', 'cancelled', 'expired' ),
		'active'    => array( 'past_due', 'cancelled', 'expired', 'completed' ),
		'past_due'  => array( 'active', 'cancelled', 'expired' ),
		'cancelled' => array(),
		'expired'   => array(),
		'completed' => array(),
	);

	public function test_donation_transition_matrix_is_exactly_as_specified(): void {
		$this->assertEqualsCanonicalizing( array_keys( self::DONATION_ALLOWED ), array_map( static fn( D $s ): string => $s->value, D::cases() ) );
		foreach ( D::cases() as $from ) {
			foreach ( D::cases() as $to ) {
				$expected = in_array( $to->value, self::DONATION_ALLOWED[ $from->value ], true );
				$this->assertSame( $expected, $from->can_transition_to( $to ), sprintf( '%s → %s', $from->value, $to->value ) );
			}
		}
	}

	public function test_subscription_transition_matrix_is_exactly_as_specified(): void {
		$this->assertEqualsCanonicalizing( array_keys( self::SUBSCRIPTION_ALLOWED ), array_map( static fn( S $s ): string => $s->value, S::cases() ) );
		foreach ( S::cases() as $from ) {
			foreach ( S::cases() as $to ) {
				$expected = in_array( $to->value, self::SUBSCRIPTION_ALLOWED[ $from->value ], true );
				$this->assertSame( $expected, $from->can_transition_to( $to ), sprintf( '%s → %s', $from->value, $to->value ) );
			}
		}
	}

	public function test_no_state_transitions_to_itself(): void {
		foreach ( D::cases() as $s ) {
			$this->assertFalse( $s->can_transition_to( $s ), $s->value );
		}
		foreach ( S::cases() as $s ) {
			$this->assertFalse( $s->can_transition_to( $s ), $s->value );
		}
	}

	public function test_paid_cannot_go_back_to_pending_or_failed(): void {
		$this->expectException( InvalidTransition::class );
		D::Paid->transition_to( D::Failed );
	}

	public function test_transition_to_returns_target(): void {
		$this->assertSame( D::Paid, D::Pending->transition_to( D::Paid ) );
		$this->assertSame( S::Active, S::Pending->transition_to( S::Active ) );
	}

	public function test_invalid_subscription_transition_throws(): void {
		$this->expectException( InvalidTransition::class );
		S::Cancelled->transition_to( S::Active );
	}

	public function test_final_states(): void {
		$this->assertTrue( D::Refunded->is_final() );
		$this->assertTrue( D::Cancelled->is_final() );
		$this->assertFalse( D::Paid->is_final() );
		$this->assertTrue( S::Completed->is_final() );
		$this->assertFalse( S::PastDue->is_final() );
	}

	public function test_only_received_money_counts_as_income(): void {
		$income = array_filter( D::cases(), static fn( D $s ): bool => $s->counts_as_income() );
		$this->assertSame( array( D::Paid, D::PartiallyRefunded ), array_values( $income ) );
	}

	public function test_open_and_running_states(): void {
		$this->assertTrue( D::Pending->is_open() );
		$this->assertTrue( D::AwaitingTransfer->is_open() );
		$this->assertFalse( D::Failed->is_open() );
		$this->assertTrue( S::Active->is_running() );
		$this->assertTrue( S::PastDue->is_running() );
		$this->assertFalse( S::Pending->is_running() );
	}

	public function test_every_state_has_a_label(): void {
		foreach ( D::cases() as $s ) {
			$this->assertNotSame( '', $s->label() );
		}
		foreach ( S::cases() as $s ) {
			$this->assertNotSame( '', $s->label() );
		}
	}
}
