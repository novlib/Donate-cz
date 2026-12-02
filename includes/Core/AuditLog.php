<?php
/**
 * Audit log of sensitive actions.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Append-only record of who did what and when (spec 14.1, 23.4, 23.10).
 *
 * There is no UI to edit or delete entries; only the retention cron removes
 * old ones. Values of secrets are never recorded, only that they changed.
 */
final class AuditLog {

	public const ACTOR_USER   = 'user';
	public const ACTOR_DONOR  = 'donor';
	public const ACTOR_SYSTEM = 'system';

	/**
	 * Returns the current WordPress user ID (0 = none).
	 *
	 * @var \Closure(): int
	 */
	private \Closure $current_user;

	/**
	 * Returns the current client IP hash.
	 *
	 * @var \Closure(): string
	 */
	private \Closure $ip_hash;

	/**
	 * Clock.
	 *
	 * @var \Closure(): int
	 */
	private \Closure $clock;

	/**
	 * Constructor.
	 *
	 * @param TableWriter            $writer       Storage.
	 * @param \Closure(): int        $current_user Current user ID provider.
	 * @param \Closure(): string     $ip_hash      IP hash provider.
	 * @param (\Closure(): int)|null $clock        Clock.
	 */
	public function __construct( private TableWriter $writer, \Closure $current_user, \Closure $ip_hash, ?\Closure $clock = null ) {
		$this->current_user = $current_user;
		$this->ip_hash      = $ip_hash;
		$this->clock        = $clock ?? static fn(): int => time();
	}

	/**
	 * Records an action.
	 *
	 * @param string       $action      Action, e.g. "settings.updated", "donation.refunded".
	 * @param string       $entity_type Entity type, e.g. "donation".
	 * @param string       $entity_id   Public entity ID.
	 * @param array<mixed> $context     Extra data (redacted).
	 * @param string|null  $actor_type  Actor type; defaults to user when logged in, else system.
	 */
	public function record( string $action, string $entity_type = '', string $entity_id = '', array $context = array(), ?string $actor_type = null ): void {
		try {
			$user_id    = ( $this->current_user )();
			$actor_type = $actor_type ?? ( $user_id > 0 ? self::ACTOR_USER : self::ACTOR_SYSTEM );
			$context    = Redactor::context( $context );
			$this->writer->insert(
				'audit_log',
				array(
					'user_id'     => $user_id > 0 ? $user_id : null,
					'actor_type'  => $actor_type,
					'action'      => substr( (string) preg_replace( '/[^a-z0-9_.-]/', '', strtolower( $action ) ), 0, 64 ),
					'entity_type' => substr( (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $entity_type ) ), 0, 20 ),
					'entity_id'   => substr( Redactor::text( $entity_id ), 0, 64 ),
					'ip_hash'     => ( $this->ip_hash )(),
					'context'     => array() === $context ? null : (string) json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ), // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Works without WordPress in tests.
					'created_at'  => gmdate( 'Y-m-d H:i:s', ( $this->clock )() ),
				)
			);
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Auditing must never break the caller.
		}
	}

	/**
	 * Deletes entries older than the retention period.
	 *
	 * @param int $days Retention in days.
	 */
	public function prune( int $days ): int {
		$before = gmdate( 'Y-m-d H:i:s', ( $this->clock )() - max( 30, $days ) * 86400 );
		return $this->writer->delete_older_than( 'audit_log', $before );
	}
}
