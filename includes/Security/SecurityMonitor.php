<?php
/**
 * Audit entries and administrator alerts for security events.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Security;

use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Completes the audit log and the e-mail alerts of spec 23.10:
 *
 * - portal sign-in (action dcz_portal_login),
 * - role changes of WordPress users, and an alert when a user gets a role
 *   that can manage the plugin or the site,
 * - refused webhooks (first one per gateway and 10 minutes, so an attack
 *   cannot flood the log) and an alert when the invalid limit is reached,
 * - an alert when gateway credentials change.
 *
 * Alerts go out at most once an hour per kind; their texts are fixed and
 * contain no visitor input.
 */
final class SecurityMonitor {

	/**
	 * Capabilities that make a role privileged for the plugin.
	 */
	public const PRIVILEGED = array( 'manage_options', Capabilities::MANAGE_SETTINGS, Capabilities::MANAGE_DONATIONS );

	/**
	 * Constructor.
	 *
	 * @param AuditLog                       $audit      Audit log.
	 * @param RateLimiter                    $limiter    Throttling.
	 * @param \Closure(string, string): void $send       Sends an alert (reason, admin link).
	 * @param \Closure(string): list<string> $role_caps  Capabilities of a role.
	 * @param \Closure(): int                $clock      Unix time.
	 */
	public function __construct(
		private AuditLog $audit,
		private RateLimiter $limiter,
		private \Closure $send,
		private \Closure $role_caps,
		private \Closure $clock
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'dcz_portal_login', array( $this, 'portal_login' ), 10, 2 );
		add_action( 'dcz_webhook_invalid', array( $this, 'webhook_invalid' ), 10, 2 );
		add_action( 'dcz_gateway_settings_changed', array( $this, 'gateway_changed' ) );
		add_action( 'set_user_role', array( $this, 'role_set' ), 10, 3 );
		add_action( 'add_user_role', array( $this, 'role_added' ), 10, 2 );
		add_action( 'remove_user_role', array( $this, 'role_removed' ), 10, 2 );
		add_action( 'granted_super_admin', array( $this, 'super_admin' ) );
	}

	/**
	 * A donor signed in to the portal.
	 *
	 * @param mixed $donor_id Donor.
	 * @param mixed $method   "link" or "code".
	 */
	public function portal_login( $donor_id, $method ): void {
		$this->audit->record( 'portal.login', 'donor', (string) (int) $donor_id, array( 'method' => 'code' === $method ? 'code' : 'link' ), AuditLog::ACTOR_DONOR );
	}

	/**
	 * A webhook failed verification.
	 *
	 * @param mixed $gateway  Gateway ID.
	 * @param mixed $exceeded The invalid limit is reached.
	 */
	public function webhook_invalid( $gateway, $exceeded ): void {
		$gateway = is_string( $gateway ) ? substr( (string) preg_replace( '/[^a-z0-9_]/', '', $gateway ), 0, 32 ) : '';
		$now     = ( $this->clock )();
		if ( $this->limiter->hit( 'audit:webhook_invalid', $gateway, 1, 600, $now ) ) {
			$this->audit->record( 'webhook.invalid', 'gateway', $gateway, array(), AuditLog::ACTOR_SYSTEM );
		}
		if ( true === $exceeded ) {
			$this->alert(
				'webhook_invalid',
				/* translators: %s: payment gateway ID. */
				sprintf( __( 'Many payment notifications for the gateway "%s" failed verification. Somebody may be trying to fake payments. Check the log and the gateway settings.', 'donate-cz' ), $gateway ),
				admin_url( 'admin.php?page=donate-cz-tools' )
			);
		}
	}

	/**
	 * Gateway credentials changed.
	 *
	 * @param mixed $changed Changed keys (never values).
	 */
	public function gateway_changed( $changed ): void {
		$keys = is_array( $changed ) ? array_filter( $changed, 'is_string' ) : array();
		$this->alert(
			'gateway_changed',
			/* translators: %s: list of changed setting names. */
			sprintf( __( 'The payment gateway credentials were changed (%s). If you did not do this, check the administrator accounts at once.', 'donate-cz' ), implode( ', ', array_map( 'sanitize_key', $keys ) ) ),
			admin_url( 'admin.php?page=donate-cz-gateways' ),
			false
		);
	}

	/**
	 * A user's role was set.
	 *
	 * @param mixed $user_id   User.
	 * @param mixed $role      New role.
	 * @param mixed $old_roles Previous roles.
	 */
	public function role_set( $user_id, $role, $old_roles = array() ): void {
		$old = is_array( $old_roles ) ? array_values( array_filter( $old_roles, 'is_string' ) ) : array();
		$this->role_change( (int) $user_id, is_string( $role ) ? $role : '', $old, 'set' );
	}

	/**
	 * A role was added to a user.
	 *
	 * @param mixed $user_id User.
	 * @param mixed $role    Role.
	 */
	public function role_added( $user_id, $role ): void {
		$this->role_change( (int) $user_id, is_string( $role ) ? $role : '', array(), 'added' );
	}

	/**
	 * A role was removed from a user.
	 *
	 * @param mixed $user_id User.
	 * @param mixed $role    Role.
	 */
	public function role_removed( $user_id, $role ): void {
		$this->audit->record( 'user.role_removed', 'user', (string) (int) $user_id, array( 'role' => is_string( $role ) ? sanitize_key( $role ) : '' ) );
	}

	/**
	 * A network user became super admin.
	 *
	 * @param mixed $user_id User.
	 */
	public function super_admin( $user_id ): void {
		$this->audit->record( 'user.super_admin', 'user', (string) (int) $user_id );
		$this->privileged_alert( (int) $user_id );
	}

	/**
	 * Whether a role can manage the plugin or the site.
	 *
	 * @param string $role Role.
	 */
	public function privileged( string $role ): bool {
		return array() !== array_intersect( self::PRIVILEGED, ( $this->role_caps )( $role ) );
	}

	/**
	 * Audits a role change and alerts on a new privileged user.
	 *
	 * @param int          $user_id User.
	 * @param string       $role    New role ('' when all roles were removed).
	 * @param list<string> $old     Previous roles.
	 * @param string       $how     "set" or "added".
	 */
	private function role_change( int $user_id, string $role, array $old, string $how ): void {
		if ( '' === $role || in_array( $role, $old, true ) ) {
			return;
		}
		$this->audit->record(
			'user.role_' . $how,
			'user',
			(string) $user_id,
			array(
				'role' => sanitize_key( $role ),
				'old'  => array_map( 'sanitize_key', $old ),
			)
		);
		$was_privileged = array() !== array_filter( $old, fn( string $r ): bool => $this->privileged( $r ) );
		if ( $this->privileged( $role ) && ! $was_privileged ) {
			$this->privileged_alert( $user_id );
		}
	}

	/**
	 * Alert about a new privileged account.
	 *
	 * @param int $user_id User.
	 */
	private function privileged_alert( int $user_id ): void {
		$this->alert(
			'privileged_user',
			/* translators: %d: user ID. */
			sprintf( __( 'A user account (ID %d) has just received a role that can manage donations or the site. If you did not expect this, check the account at once.', 'donate-cz' ), $user_id ),
			admin_url( 'user-edit.php?user_id=' . $user_id ),
			false
		);
	}

	/**
	 * Audits and sends an alert, at most once an hour per kind.
	 *
	 * @param string $kind     Alert kind.
	 * @param string $reason   Text.
	 * @param string $link     Admin link.
	 * @param bool   $throttle Limit to one an hour (off for rare, important events).
	 */
	private function alert( string $kind, string $reason, string $link, bool $throttle = true ): void {
		if ( $throttle && ! $this->limiter->hit( 'alert:' . $kind, 'site', 1, HOUR_IN_SECONDS, ( $this->clock )() ) ) {
			return;
		}
		$this->audit->record( 'alert.' . $kind, '', '', array(), AuditLog::ACTOR_SYSTEM );
		( $this->send )( $reason, $link );
	}
}
