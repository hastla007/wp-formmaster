<?php
/**
 * Queue handlers for `mail.admin` and `mail.confirmation` (P4-07, P4-08, P4-18).
 *
 * Entry and values are loaded fresh right before delivery; deleted, trashed, spam or
 * anonymized entries are never mailed. The core always delivers its own mails via
 * wp_mail(); there is no hand-over of mails to a workflow (owner decision F-12 / D10).
 * Duplicate deliveries are prevented by the job's idempotency key and row claim.
 *
 * @package FormCaptain
 */

declare(strict_types=1);

namespace FormCaptain\Mail;

use FormCaptain\Jobs\JobResult;
use FormCaptain\Plugin;
use FormCaptain\Repository\EntryRepository;
use FormCaptain\Repository\FormRepository;
use FormCaptain\Security\SpamLimits;
use FormCaptain\Service\DoubleOptIn;
use FormCaptain\Support\Clock;
use FormCaptain\Support\Logger;
use FormCaptain\Support\Secret;

final class MailJobHandler {

	/** Default of the setting spam.receipts_per_hour (Security\SpamLimits). */
	public const RECEIPTS_PER_HOUR = 3;

	private bool $registered = false;

	public function __construct(
		private EntryRepository $entries,
		private FormRepository $forms,
		private MailBuilder $builder
	) {}

	public function register( Plugin $plugin ): void {
		unset( $plugin );
		if ( $this->registered ) {
			return;
		}
		$this->registered = true;
		add_filter( 'form_captain_job_handlers', array( $this, 'add_handlers' ) );
	}

	/**
	 * @param array<string,callable> $handlers
	 * @return array<string,callable>
	 */
	public function add_handlers( array $handlers ): array {
		$handlers['mail.admin']            = array( $this, 'handle_admin' );
		$handlers['mail.confirmation']     = array( $this, 'handle_confirmation' );
		$handlers[ DoubleOptIn::JOB_TYPE ] = array( $this, 'handle_double_opt_in' );
		return $handlers;
	}

	/**
	 * Readable text and next step for the error codes of mail jobs (REV-FC-24). Codes shared with
	 * connector jobs (entry_deleted, entry_anonymized, consent_withdrawn, lock_expired …) come from
	 * ConnectorRegistry::diagnostic_codes().
	 *
	 * @return array<string,array{label:string,next:string}>
	 */
	public static function error_codes(): array {
		return array(
			'mail_failed'          => array(
				'label' => __( 'Email could not be sent', 'form-captain' ),
				'next'  => __( 'WordPress could not hand the email over for delivery. It is retried automatically; if it keeps failing, send a test email under Settings → Email and consider an SMTP plugin.', 'form-captain' ),
			),
			'no_recipients'        => array(
				'label' => __( 'No recipient', 'form-captain' ),
				'next'  => __( 'Enter at least one valid recipient address in the notification settings of the form, then send the email again.', 'form-captain' ),
			),
			'invalid_recipient'    => array(
				'label' => __( 'No valid recipient address', 'form-captain' ),
				'next'  => __( 'The submission contains no valid email address for this email. Check which field the form uses as recipient.', 'form-captain' ),
			),
			'entry_unconfirmed'    => array(
				'label' => __( 'Waiting for double opt-in', 'form-captain' ),
				'next'  => __( 'No action needed. The emails are sent once the submitter confirms the link in the confirmation email.', 'form-captain' ),
			),
			'receipt_rate_limited' => array(
				'label' => __( 'Too many emails to this address', 'form-captain' ),
				'next'  => __( 'No action needed. The limit protects the address from mass emails; send the email again later if it is still needed.', 'form-captain' ),
			),
			'link_expired'         => array(
				'label' => __( 'Confirmation link expired', 'form-captain' ),
				'next'  => __( 'No action needed. The confirmation link would already have expired when the email was due.', 'form-captain' ),
			),
			'entry_spam'           => array(
				'label' => __( 'Submission marked as spam', 'form-captain' ),
				'next'  => __( 'If the submission is not spam, mark it as not spam and send the email again.', 'form-captain' ),
			),
			'entry_trashed'        => array(
				'label' => __( 'Submission in the trash', 'form-captain' ),
				'next'  => __( 'Restore the submission from the trash and send the email again if it is still needed.', 'form-captain' ),
			),
			'form_not_found'       => array(
				'label' => __( 'Form deleted', 'form-captain' ),
				'next'  => __( 'No action needed. The form was deleted before the email was sent.', 'form-captain' ),
			),
		);
	}

	/** @param array<string,mixed> $job */
	public function handle_double_opt_in( array $job ): JobResult {
		return $this->handle( $job, 'double_opt_in' );
	}

	/** @param array<string,mixed> $job */
	public function handle_admin( array $job ): JobResult {
		return $this->handle( $job, 'admin' );
	}

	/** @param array<string,mixed> $job */
	public function handle_confirmation( array $job ): JobResult {
		return $this->handle( $job, 'confirmation' );
	}

	/** @param array<string,mixed> $job */
	private function handle( array $job, string $kind ): JobResult {
		$entry_id = (int) ( $job['entry_id'] ?? 0 );
		$entry    = $entry_id ? $this->entries->find( $entry_id ) : null;
		if ( ! $entry ) {
			return JobResult::fail( 'entry_deleted', 'Entry no longer exists' );
		}
		if ( 'spam' === $entry['status'] ) {
			return JobResult::fail( 'entry_spam', 'Entry is marked as spam' );
		}
		if ( 'trash' === $entry['status'] ) {
			return JobResult::fail( 'entry_trashed', 'Entry is in the trash' );
		}
		if ( ! empty( $entry['anonymized_gmt'] ) ) {
			return JobResult::fail( 'entry_anonymized', 'Entry was anonymized' );
		}
		if ( ! empty( $entry['consent_withdrawn_gmt'] ) ) {
			return JobResult::fail( 'consent_withdrawn', 'Consent was withdrawn' );
		}
		$form = $this->forms->find( (int) $entry['form_id'] );
		if ( ! $form ) {
			return JobResult::fail( 'form_not_found', 'Form no longer exists' );
		}
		$pending = DoubleOptIn::STATUS_PENDING === ( $entry['confirmation_status'] ?? null );
		if ( 'double_opt_in' === $kind ) {
			if ( ! $pending ) {
				return JobResult::success( array( 'skipped' => 'not_pending' ) );
			}
		} else {
			if ( $pending ) {
				// Nothing leaves the site for an unconfirmed entry (SET-FC-10).
				return JobResult::fail( 'entry_unconfirmed', 'Entry waits for the double opt-in confirmation' );
			}
			$section = 'admin' === $kind ? 'notification' : 'confirmation_mail';
			if ( empty( $form['settings'][ $section ]['enabled'] ) && empty( $job['payload']['manual'] ) ) {
				return JobResult::success( array( 'skipped' => 'disabled' ) );
			}
		}
		// Mails to the visitor use the language of the page with the form (SET-FC-21).
		$switched = 'admin' !== $kind && self::switch_locale( (string) ( $entry['locale'] ?? '' ) );
		if ( 'admin' !== $kind ) {
			// Own texts of the form (subject, body) in the language of the submission (SET-FC-36);
			// the admin email is never translated.
			$lang = \FormCaptain\Translation\Translations::lang_for_locale( (string) ( $entry['locale'] ?? '' ) );
			$form = null !== $lang ? \FormCaptain\Translation\Translations::localize_form( $form, $lang ) : $form;
		}
		try {
			return $this->deliver( $job, $kind, $entry, $form );
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}

	/** Switches to an entry's language; true when the caller has to restore the previous one. */
	public static function switch_locale( string $locale ): bool {
		if ( '' === $locale || ! function_exists( 'switch_to_locale' ) || $locale === determine_locale() ) {
			return false;
		}
		return switch_to_locale( $locale );
	}

	/**
	 * @param array<string,mixed> $job
	 * @param array<string,mixed> $entry
	 * @param array<string,mixed> $form
	 */
	private function deliver( array $job, string $kind, array $entry, array $form ): JobResult {
		$entry_id = (int) $entry['id'];
		$values   = $this->entries->values_for( $entry_id );
		if ( 'double_opt_in' === $kind ) {
			$probe = $this->builder->double_opt_in( $form, $entry, $values, home_url( '/' ) );
			if ( is_wp_error( $probe ) ) {
				return JobResult::fail( $probe->get_error_code(), $probe->get_error_message() );
			}
			if ( Clock::timestamp() > DoubleOptIn::link_expires( $entry, $form ) ) {
				// A late attempt (queue stopped, retries) would only mail a link that no longer works (SET-FC-P2-2).
				return JobResult::fail( 'link_expired', 'The confirmation link would already have expired' );
			}
			if ( ! $this->receipt_allowed( (string) $probe['to'][0] ) ) {
				return JobResult::fail( 'receipt_rate_limited', 'Too many confirmations to this recipient' );
			}
			$link = DoubleOptIn::issue_link( $this->entries, $entry_id );
			if ( null === $link ) {
				return JobResult::success( array( 'skipped' => 'not_pending' ) );
			}
			$mail = $this->builder->double_opt_in( $form, $entry, $values, $link );
		} else {
			$mail = 'admin' === $kind ? $this->builder->admin( $form, $entry, $values ) : $this->builder->confirmation( $form, $entry, $values );
		}
		if ( is_wp_error( $mail ) ) {
			return JobResult::fail( $mail->get_error_code(), $mail->get_error_message() );
		}
		$refs = array(
			'entry_id' => $entry_id,
			'form_id'  => (int) $entry['form_id'],
			'job_id'   => (int) ( $job['id'] ?? 0 ),
		);
		if ( $mail['rejected'] ) {
			Logger::log( 'warning', 'mail_header_rejected', 'headers: ' . implode( ',', $mail['rejected'] ), $refs );
		}

		if ( 'confirmation' === $kind && ! $this->receipt_allowed( (string) $mail['to'][0] ) ) {
			return JobResult::fail( 'receipt_rate_limited', 'Too many confirmations to this recipient' );
		}

		$mail['attachments'] = self::attachments( $kind, $entry, $form, $values );

		$error = '';
		$sent  = $this->send( $mail, $error );
		if ( ! $sent ) {
			return JobResult::retry( 'mail_failed', '' !== $error ? Logger::redact( $error ) : 'wp_mail returned false' );
		}
		if ( 'admin' !== $kind ) {
			$this->count_receipt( (string) $mail['to'][0] );
		}
		return JobResult::success( array( 'recipients' => count( $mail['to'] ) ) );
	}

	/** Most files an extension may attach to one mail. */
	public const MAX_ATTACHMENTS = 10;

	/**
	 * Files for a mail from the filter `form_captain_mail_attachments_v1` (e.g. a PDF of the
	 * submission from an add-on). Context: kind (`admin`, `confirmation`, `double_opt_in`), entry,
	 * form and values. Only readable files inside wp-content or the temp directory are kept.
	 *
	 * @param array<string,mixed>                     $entry
	 * @param array<string,mixed>                     $form
	 * @param array<string,string|array<int,string>> $values
	 * @return string[] absolute file paths
	 */
	public static function attachments( string $kind, array $entry, array $form, array $values ): array {
		$files = apply_filters(
			'form_captain_mail_attachments_v1',
			array(),
			array(
				'kind'   => $kind,
				'entry'  => $entry,
				'form'   => $form,
				'values' => $values,
			)
		);
		$roots = array_filter( array( realpath( WP_CONTENT_DIR ), realpath( get_temp_dir() ) ) );
		$out   = array();
		foreach ( is_array( $files ) ? $files : array() as $file ) {
			$path = is_string( $file ) ? realpath( $file ) : false;
			if ( false === $path || ! is_file( $path ) || ! is_readable( $path ) || in_array( $path, $out, true ) ) {
				continue;
			}
			foreach ( $roots as $root ) {
				if ( str_starts_with( $path, rtrim( (string) $root, '/\\' ) . DIRECTORY_SEPARATOR ) ) {
					$out[] = $path;
					break;
				}
			}
			if ( count( $out ) >= self::MAX_ATTACHMENTS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Sends via wp_mail(); HTML mails get a plain-text alternative (multipart/alternative).
	 *
	 * @param array<string,mixed> $mail
	 * @param-out string $error
	 */
	public function send( array $mail, string &$error = '' ): bool {
		$headers = array();
		$is_html = 'html' === $mail['format'];
		if ( $is_html ) {
			$headers[] = 'Content-Type: text/html; charset=UTF-8';
		}
		if ( ! empty( $mail['reply_to'] ) && ! MailBuilder::header_unsafe( (string) $mail['reply_to'] ) ) {
			$headers[] = 'Reply-To: ' . $mail['reply_to'];
		}
		$from_email = static fn(): string => (string) $mail['from_email'];
		$from_name  = static fn(): string => (string) $mail['from_name'];
		$alt        = static function ( $phpmailer ) use ( $mail, $is_html ): void {
			if ( $is_html && is_object( $phpmailer ) ) {
				$phpmailer->AltBody = (string) $mail['text']; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			}
		};
		$failed     = static function ( $wp_error ) use ( &$error ): void {
			if ( $wp_error instanceof \WP_Error ) {
				$error = (string) $wp_error->get_error_message();
			}
		};
		add_filter( 'wp_mail_from', $from_email, 999 );
		add_filter( 'wp_mail_from_name', $from_name, 999 );
		add_action( 'phpmailer_init', $alt, 999 );
		add_action( 'wp_mail_failed', $failed );
		try {
			$ok = wp_mail( $mail['to'], (string) $mail['subject'], $is_html ? (string) $mail['html'] : (string) $mail['text'], $headers, (array) ( $mail['attachments'] ?? array() ) );
		} finally {
			remove_filter( 'wp_mail_from', $from_email, 999 );
			remove_filter( 'wp_mail_from_name', $from_name, 999 );
			remove_action( 'phpmailer_init', $alt, 999 );
			remove_action( 'wp_mail_failed', $failed );
		}
		return (bool) $ok;
	}

	private function receipt_key( string $email ): string {
		return 'fc_rcpt_' . substr( Secret::sign( 'receipt', strtolower( $email ) ), 0, 32 );
	}

	private function receipt_allowed( string $email ): bool {
		return (int) get_transient( $this->receipt_key( $email ) ) < SpamLimits::get( 'receipts_per_hour' );
	}

	private function count_receipt( string $email ): void {
		$key = $this->receipt_key( $email );
		set_transient( $key, (int) get_transient( $key ) + 1, HOUR_IN_SECONDS );
	}
}
