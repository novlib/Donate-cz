<?php
/**
 * Donation status and its state machine.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Donation states (spec 3.2). All allowed transitions live in transitions().
 */
enum DonationStatus: string {

	case Pending           = 'pending';
	case AwaitingTransfer  = 'awaiting_transfer';
	case Paid              = 'paid';
	case Failed            = 'failed';
	case Cancelled         = 'cancelled';
	case Abandoned         = 'abandoned';
	case Refunded          = 'refunded';
	case PartiallyRefunded = 'partially_refunded';

	/**
	 * The single table of allowed transitions.
	 *
	 * Late confirmations are allowed: a payment that the gateway confirms
	 * (or a bank transfer that arrives) after the donation was marked failed
	 * or abandoned still becomes paid, so that no received money is lost.
	 * Cancelled (by the donor or an administrator) and refunded are final.
	 *
	 * @return array<string, list<self>>
	 */
	public static function transitions(): array {
		return array(
			self::Pending->value           => array( self::Paid, self::Failed, self::Cancelled, self::Abandoned ),
			self::AwaitingTransfer->value  => array( self::Paid, self::Cancelled, self::Abandoned ),
			self::Failed->value            => array( self::Paid ),
			self::Abandoned->value         => array( self::Paid ),
			self::Paid->value              => array( self::Refunded, self::PartiallyRefunded ),
			self::PartiallyRefunded->value => array( self::Refunded ),
			self::Cancelled->value         => array(),
			self::Refunded->value          => array(),
		);
	}

	/**
	 * Whether the donation may move to the given state.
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
			throw new InvalidTransition( sprintf( 'Donation cannot move from %s to %s.', $this->value, $target->value ) );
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
	 * Whether the money was received (counts towards totals and goals).
	 */
	public function counts_as_income(): bool {
		return self::Paid === $this || self::PartiallyRefunded === $this;
	}

	/**
	 * Whether the donation still waits for a payment result.
	 */
	public function is_open(): bool {
		return self::Pending === $this || self::AwaitingTransfer === $this;
	}

	/**
	 * Translated label for the administration.
	 */
	public function label(): string {
		return match ( $this ) {
			self::Pending           => __( 'Pending', 'donate-cz' ),
			self::AwaitingTransfer  => __( 'Awaiting transfer', 'donate-cz' ),
			self::Paid              => __( 'Paid', 'donate-cz' ),
			self::Failed            => __( 'Failed', 'donate-cz' ),
			self::Cancelled         => __( 'Cancelled', 'donate-cz' ),
			self::Abandoned         => __( 'Abandoned', 'donate-cz' ),
			self::Refunded          => __( 'Refunded', 'donate-cz' ),
			self::PartiallyRefunded => __( 'Partially refunded', 'donate-cz' ),
		};
	}
}
