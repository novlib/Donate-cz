<?php
/**
 * Retries e-mails that could not be sent.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Emails;

use DonateCZ\Core\OptionQueue;

defined( 'ABSPATH' ) || exit;

/**
 * Queue of failed e-mails (spec 15 "fronta s opakováním", OPEN-QUESTIONS 46).
 *
 * When wp_mail() fails, the finished message is kept and sent again after
 * 5 minutes, 30 minutes, 2 hours, 6 hours and 24 hours. After the last
 * attempt it is dropped and the log keeps the error, so personal data in
 * the message are stored for at most about 33 hours. The queue holds at
 * most 50 messages of at most 2 MB of attachments each.
 */
final class MailQueue {

	public const OPTION = 'dcz_mail_queue';

	public const MAX = 50;

	public const MAX_ATTACHMENTS = 2097152;

	/**
	 * Delay before each retry, in seconds.
	 */
	public const DELAYS = array( 300, 1800, 7200, 21600, 86400 );

	/**
	 * Constructor.
	 *
	 * @param OptionQueue $queue Storage.
	 */
	public function __construct( private OptionQueue $queue ) {
	}

	/**
	 * Keeps a message that could not be sent.
	 *
	 * @param string                $to          Recipient.
	 * @param string                $subject     Subject.
	 * @param string                $html        HTML body.
	 * @param string                $text        Text body.
	 * @param string                $template    Template ID (for the log).
	 * @param array<string, string> $attachments File name => bytes.
	 * @param int                   $now         Unix time.
	 */
	public function push( string $to, string $subject, string $html, string $text, string $template, array $attachments, int $now ): bool {
		$size    = 0;
		$encoded = array();
		foreach ( $attachments as $name => $bytes ) {
			$size            += strlen( $bytes );
			$encoded[ $name ] = base64_encode( $bytes ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary attachment stored in an option.
		}
		if ( $size > self::MAX_ATTACHMENTS ) {
			return false;
		}
		return $this->queue->push(
			array(
				'id'          => bin2hex( random_bytes( 12 ) ),
				'to'          => $to,
				'subject'     => $subject,
				'html'        => $html,
				'text'        => $text,
				'template'    => $template,
				'attachments' => $encoded,
				'attempts'    => 0,
				'next_at'     => $now + self::DELAYS[0],
			)
		);
	}

	/**
	 * Sends due messages again through the mailer.
	 *
	 * @param Mailer $mailer Mailer.
	 * @param int    $now    Unix time.
	 * @return array{sent: int, failed: int, dropped: int}
	 */
	public function retry_with( Mailer $mailer, int $now ): array {
		return $this->retry(
			static fn( string $to, string $subject, string $html, string $text, string $template, array $attachments ): bool => $mailer->send( $to, $subject, $html, $text, $template, $attachments, false ),
			$now
		);
	}

	/**
	 * Number of waiting messages.
	 */
	public function count(): int {
		return $this->queue->count();
	}

	/**
	 * Sends due messages again.
	 *
	 * @param \Closure(string, string, string, string, string, array<string, string>): bool $send Sends without queueing again.
	 * @param int                                                                           $now  Unix time.
	 * @return array{sent: int, failed: int, dropped: int}
	 */
	public function retry( \Closure $send, int $now ): array {
		$counts = array(
			'sent'    => 0,
			'failed'  => 0,
			'dropped' => 0,
		);
		$this->queue->process(
			static function ( array $item ) use ( $send, $now, &$counts ): ?array {
				if ( (int) ( $item['next_at'] ?? 0 ) > $now ) {
					return $item;
				}
				$attachments = array();
				foreach ( is_array( $item['attachments'] ?? null ) ? $item['attachments'] : array() as $name => $data ) {
					$bytes = is_string( $data ) ? base64_decode( $data, true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Stored attachment.
					if ( is_string( $name ) && false !== $bytes ) {
						$attachments[ $name ] = $bytes;
					}
				}
				$sent = $send(
					(string) ( $item['to'] ?? '' ),
					(string) ( $item['subject'] ?? '' ),
					(string) ( $item['html'] ?? '' ),
					(string) ( $item['text'] ?? '' ),
					(string) ( $item['template'] ?? '' ),
					$attachments
				);
				if ( $sent ) {
					++$counts['sent'];
					return null;
				}
				$attempts = (int) ( $item['attempts'] ?? 0 ) + 1;
				if ( $attempts >= count( self::DELAYS ) ) {
					++$counts['dropped'];
					return null;
				}
				++$counts['failed'];
				$item['attempts'] = $attempts;
				$item['next_at']  = $now + self::DELAYS[ $attempts ];
				return $item;
			},
			self::MAX
		);
		return $counts;
	}
}
