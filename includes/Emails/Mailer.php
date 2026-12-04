<?php
/**
 * Sends e-mails through wp_mail().
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Emails;

use DonateCZ\Core\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Builds safe headers and an HTML message with a plain-text alternative.
 *
 * Every header value is reduced to one line and validated, so no value from
 * a donor can add headers or recipients (spec 23.1, header injection).
 */
final class Mailer {

	/**
	 * Constructor.
	 *
	 * @param EmailSettings                                                                       $settings Sender settings.
	 * @param Logger                                                                              $logger   Log (addresses are masked by the logger).
	 * @param \Closure(string, string, string, list<string>, string, array<string, string>): bool $transport Sends one message: to, subject, html, headers, text, attachments.
	 * @param string                                                                              $site_name Fallback sender name.
	 * @param MailQueue|null                                                                      $queue    Retries failed messages (OPEN-QUESTIONS 46).
	 * @param (\Closure(): int)|null                                                              $clock    Unix time.
	 */
	public function __construct(
		private EmailSettings $settings,
		private Logger $logger,
		private \Closure $transport,
		private string $site_name = '',
		private ?MailQueue $queue = null,
		private ?\Closure $clock = null,
	) {
	}

	/**
	 * Transport over wp_mail() with the text alternative set on PHPMailer.
	 *
	 * Attachments are generated in memory (the QR payment PNG, the receipt PDF) and added
	 * with PHPMailer::addStringAttachment(), so no temporary file is written.
	 *
	 * @return \Closure(string, string, string, list<string>, string, array<string, string>): bool
	 */
	public static function wp_mail_transport(): \Closure {
		return static function ( string $to, string $subject, string $html, array $headers, string $text, array $attachments = array() ): bool {
			$alt = static function ( $phpmailer ) use ( $text, $attachments ): void {
				if ( is_object( $phpmailer ) && property_exists( $phpmailer, 'AltBody' ) ) {
					$phpmailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
				}
				if ( is_object( $phpmailer ) && method_exists( $phpmailer, 'addStringAttachment' ) ) {
					foreach ( $attachments as $name => $bytes ) {
						$phpmailer->addStringAttachment( $bytes, $name, 'base64', (string) self::attachment_type( $name, $bytes ) );
					}
				}
			};
			add_action( 'phpmailer_init', $alt );
			try {
				return wp_mail( $to, $subject, $html, $headers );
			} finally {
				remove_action( 'phpmailer_init', $alt );
			}
		};
	}

	/**
	 * Sends one message.
	 *
	 * @param string                $to       Recipient.
	 * @param string                $subject  Subject (one line).
	 * @param string                $html     Full HTML document.
	 * @param string                $text     Plain-text alternative.
	 * @param string                $template    Template ID (for the log).
	 * @param array<string, string> $attachments PNG or PDF attachments: file name => bytes (others are dropped).
	 * @param bool                  $retry       Keep the message for a later attempt when sending fails.
	 */
	public function send( string $to, string $subject, string $html, string $text, string $template, array $attachments = array(), bool $retry = true ): bool {
		$to = trim( $to );
		if ( false === filter_var( $to, FILTER_VALIDATE_EMAIL ) || 1 === preg_match( '/[\r\n,;]/', $to ) ) {
			$this->logger->warning( 'email', 'E-mail not sent: invalid recipient.', array( 'template' => $template ) );
			return false;
		}

		$safe = array();
		try {
			foreach ( $attachments as $name => $bytes ) {
				if ( null !== self::attachment_type( $name, $bytes ) ) {
					$safe[ $name ] = $bytes;
				}
			}
			$sent = ( $this->transport )( $to, EmailSettings::line( $subject, 250 ), $html, $this->headers(), $text, $safe );
		} catch ( \Throwable $e ) {
			$sent = false;
			unset( $e );
		}

		if ( $sent ) {
			$this->logger->info(
				'email',
				'E-mail sent.',
				array(
					'template' => $template,
					'to'       => $to,
				)
			);
		} else {
			$queued = $retry && null !== $this->queue && $this->queue->push( $to, $subject, $html, $text, $template, $safe, null === $this->clock ? time() : ( $this->clock )() );
			$this->logger->error(
				'email',
				$queued ? 'E-mail could not be sent; it will be tried again.' : 'E-mail could not be sent.',
				array(
					'template' => $template,
					'to'       => $to,
				)
			);
		}
		return $sent;
	}

	/**
	 * Message headers.
	 *
	 * @return list<string>
	 */
	public function headers(): array {
		$settings = $this->settings->all();
		$headers  = array( 'Content-Type: text/html; charset=UTF-8' );
		if ( '' !== $settings['from_email'] ) {
			$name      = EmailSettings::line( '' !== $settings['from_name'] ? $settings['from_name'] : $this->site_name, 100 );
			$name      = str_replace( array( '"', '\\', '<', '>' ), '', $name );
			$headers[] = 'From: ' . ( '' !== $name ? '"' . $name . '" ' : '' ) . '<' . $settings['from_email'] . '>';
		}
		if ( '' !== $settings['reply_to'] ) {
			$headers[] = 'Reply-To: ' . $settings['reply_to'];
		}
		return $headers;
	}

	/**
	 * MIME type of an allowed attachment: a PNG or PDF by name and content.
	 *
	 * @param string $name  File name.
	 * @param string $bytes Content.
	 */
	public static function attachment_type( string $name, string $bytes ): ?string {
		if ( 1 === preg_match( '/^[a-z0-9-]{1,60}\.png$/D', $name ) && str_starts_with( $bytes, "\x89PNG" ) ) {
			return 'image/png';
		}
		if ( 1 === preg_match( '/^[a-z0-9-]{1,60}\.pdf$/D', $name ) && str_starts_with( $bytes, '%PDF-' ) ) {
			return 'application/pdf';
		}
		return null;
	}
}
