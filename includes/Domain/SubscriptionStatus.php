<?php
/**
 * Subscription status and its state machine.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Monthly donation (subscription) states (spec 3.2 and 8.1).
 */
enum SubscriptionStatus: string {

	case Pending   = 'pending';
	case Active    = 'active';
	case PastDue   = 'past_due';
	case Cancelled = 'cancelled';
	case Expired   = 'expired';
	case Completed = 'completed';

	/**
	 * The single table of allowed transitions.
	 *
	 * Expired = end date reached, completed = all installments paid.
	 *
	 * @return array<string, list<self>>
	 */
	public static function transitions(): array {
		return array(
			self::Pending->value   => array( self::Active, self::Cancelled, self::Expired ),
			self::Active->value    => array( self::PastDue, self::Cancelled, self::Expired, self::Completed ),
			self::PastDue->value   => array( self::Active, self::Cancelled, self::Expired ),
			self::Cancelled->value => array(),
			self::Expired->value   => array(),
			self::Completed->value => array(),
		);
	}

	/**
	 * Whether the subscription may move to the given state.
	 *
	 * @param self $target Target state.
	 */
	public function can_transition_to( self $target ): bool {
		return in_array( $target, self::transitions()[ $this->value ], true );
	}

	/**
	 * Returns the target state or throws when the move is not allowed.
	 *
	 * @param self $target Target state.
	 * @throws InvalidTransition When the transition is not allowed.
	 */
	public function transition_to( self $target ): self {
		if ( ! $this->can_transition_to( $target ) ) {
			throw new InvalidTransition( sprintf( 'Subscription cannot move from %s to %s.', $this->value, $target->value ) );
		}
		return $target;
	}

	/**
	 * Whether no further transition is possible.
	 */
	public function is_final(): bool {
		return array() === self::transitions()[ $this->value ];
	}

	/**
	 * Whether the subscription still expects payments.
	 */
	public function is_running(): bool {
		return self::Active === $this || self::PastDue === $this;
	}

	/**
	 * Translated label for the administration.
	 */
	public function label(): string {
		return match ( $this ) {
			self::Pending   => __( 'Pending', 'donate-cz' ),
			self::Active    => __( 'Active', 'donate-cz' ),
			self::PastDue   => __( 'Past due', 'donate-cz' ),
			self::Cancelled => __( 'Cancelled', 'donate-cz' ),
			self::Expired   => __( 'Expired', 'donate-cz' ),
			self::Completed => __( 'Completed', 'donate-cz' ),
		};
	}
}
