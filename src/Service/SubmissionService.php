<?php
/**
 * Central submission flow (P4-01, P4-02, P4-03, P4-16, P3-10, P3-15, P3-17, P8-13).
 *
 * Order: form status → token/idempotency → limits → rate limit → signed context → spam pre-checks
 * without values (honeypot, minimum time, proof of work; SET-FC-P4-09) → validation
 * → spam → transaction (entry, values, context nonce, outbox) → COMMIT → event + worker nudge.
 *
 * @package FormCaptain
 */

declare(strict_types=1);

namespace FormCaptain\Service;

use FormCaptain\Domain\SubmissionValidator;
use FormCaptain\Jobs\Scheduler;
use FormCaptain\Repository\EntryRepository;
use FormCaptain\Security\PowCaptcha;
use FormCaptain\Security\RateLimiter;
use FormCaptain\Security\SignedContext;
use FormCaptain\Security\SpamGuard;
use FormCaptain\Security\SubmissionToken;
use FormCaptain\Support\Clock;
use FormCaptain\Support\Errors;
use FormCaptain\Support\Limits;
use FormCaptain\Support\Logger;
use FormCaptain\Translation\Translations;

final class SubmissionService {

	public const CODE_CREATED   = 'created';
	public const CODE_DUPLICATE = 'duplicate_request';

	/** Top-level request keys that are never field values. */
	private const RESERVED = array( '_fc_form', '_fc_token', '_fc_ctx', '_fc_src', '_fc_locale', '_fc_lang', '_fc_pow', 'action', 'fields', 'fc' );

	public function __construct(
		private EntryRepository $entries,
		private FormSchemaLoader $loader,
		private OutboxPlanner $planner,
		private SubmissionToken $tokens,
		private RateLimiter $limiter,
		private SpamGuard $spam,
		private SignedContext $contexts,
		private SubmissionValidator $validator
	) {}

	/**
	 * @param array<string,mixed> $form form row
	 * @param array<string,mixed> $raw  request data: `fields` (field_id => value) plus `_fc_token`, `_fc_ctx`,
	 *                                  honeypot; or a flat field_id/key => value map for trusted callers.
	 * @param array<string,mixed> $meta trusted, plugin, idempotency_key, request_key, signed_context, ip,
	 *                                  source_url, source_post_id, user_id, request_id, body_bytes,
	 *                                  files (field_id => list of uploaded files or one file,
	 *                                  Support\UploadedFiles::lists_by_field())
	 * @return array<string,mixed> result object (api-v1.md)
	 */
	public function submit( array $form, array $raw, array $meta = array() ): array {
		$request_id = isset( $meta['request_id'] ) && is_string( $meta['request_id'] ) ? $meta['request_id'] : Logger::correlation_id();
		$form_id    = (int) ( $form['id'] ?? 0 );
		$trusted    = ! empty( $meta['trusted'] );
		$fail       = static function ( string $code, array $extra = array() ) use ( $form_id, $request_id ): array {
			return array_merge(
				array(
					'success'    => false,
					'code'       => $code,
					'message'    => Errors::public_message( $code ),
					'form_id'    => $form_id ?: null,
					'entry_id'   => null,
					'request_id' => $request_id,
					'errors'     => array(),
				),
				$extra
			);
		};

		// 0. Never write entries while the schema is being migrated (P6-11).
		if ( ( new \FormCaptain\Database\Migrator() )->is_running() ) {
			return $fail( Errors::STORAGE_FAILED );
		}

		// Texts of the form in the language of the request (SET-FC-36): paused and closed messages,
		// error summary, confirmation. Validation works on IDs and option values only.
		$source = $form;
		$form   = Translations::localize_form( $form );

		// 1. Form must be published (T-SUB-05: no existence oracle for drafts/archived).
		$status = (string) ( $form['status'] ?? '' );
		if ( 'paused' === $status ) {
			$message = (string) ( $form['settings']['paused_message'] ?? '' );
			return $fail( Errors::FORM_NOT_ACCEPTING, '' !== $message ? array( 'message' => $message ) : array() );
		}
		$version = 'published' === $status ? $this->loader->published( $form ) : null;
		if ( null === $version ) {
			return $fail( Errors::FORM_NOT_FOUND );
		}
		$fields = Translations::localize_fields( $form, $version['fields'] );

		// 2. Request size (P3-17).
		if ( isset( $meta['body_bytes'] ) && (int) $meta['body_bytes'] > Limits::get( 'request_bytes' ) ) {
			return $fail( Errors::PAYLOAD_TOO_LARGE );
		}
		$input = $this->field_input( $raw, $trusted );
		if ( count( $input ) > Limits::get( 'fields_per_form' ) ) {
			return $fail( Errors::TOO_MANY_FIELDS );
		}

		// 3. Token + idempotency reference (P3-11, P4-03).
		$issued_at = null;
		if ( $trusted ) {
			$request_key = $this->trusted_request_key( $form_id, $meta );
		} else {
			$token = $this->tokens->verify( $raw['_fc_token'] ?? null, (string) $form['public_id'] );
			if ( ! $token['ok'] ) {
				return $fail( Errors::INVALID_TOKEN );
			}
			$issued_at = (int) $token['issued_at'];
			// A cached page can hand the same token to several visitors. The key therefore
			// also covers the submitted values: an identical retry is deduplicated (P4-03),
			// a different visitor's submission with the shared token is stored (P3-14).
			$request_key = SubmissionToken::request_key( $form_id, (string) $token['random'] . '|' . self::fingerprint( $input ) );
		}
		$existing = $this->entries->find_by_request_key( $request_key );
		if ( $existing ) {
			return $this->duplicate( $form, $existing, $request_id );
		}

		// 3b. Submission period and maximum number of entries (SET-FC-18), after the idempotency check
		// so a retry of an accepted submission still gets its original answer.
		$limits = FormLimits::state( $form, $this->entries );
		if ( ! $limits['open'] ) {
			return $fail( Errors::FORM_NOT_ACCEPTING, array( 'message' => $limits['message'] ) );
		}

		// 4. Rate limits (P3-09).
		$rate = $trusted
			? $this->limiter->check_api( $form_id, (string) ( $meta['plugin'] ?? $meta['source'] ?? 'contract' ) )
			: $this->limiter->check_submission( $form_id, isset( $meta['ip'] ) ? (string) $meta['ip'] : RateLimiter::client_ip() );
		if ( ! $rate['allowed'] ) {
			return $fail( Errors::RATE_LIMITED, array( 'retry_after' => (int) $rate['retry_after'] ) );
		}

		// 5. Signed suite context (suite-kontext.md 4).
		$context    = null;
		$ctx_result = null;
		if ( SignedContext::accepted_purposes( $form ) ) {
			$ctx_value = $trusted ? (string) ( $meta['signed_context'] ?? '' ) : ( $raw['_fc_ctx'] ?? '' );
			if ( is_array( $ctx_value ) ) {
				$ctx_result = array( 'ok' => false, 'code' => 'context_malformed', 'public_code' => Errors::INVALID_CONTEXT );
			} elseif ( '' === (string) $ctx_value ) {
				if ( ! empty( $form['settings']['context_required'] ) ) {
					$ctx_result = array( 'ok' => false, 'code' => 'context_missing', 'public_code' => Errors::INVALID_CONTEXT );
				}
			} else {
				$ctx_result = $this->contexts->verify( (string) $ctx_value, $form );
			}
			if ( null !== $ctx_result && ! $ctx_result['ok'] ) {
				$extra = array( 'message' => SignedContext::public_message( $ctx_result['public_code'] ) );
				if ( $trusted ) {
					$extra['detail_code'] = $ctx_result['code'];
				}
				return $fail( $ctx_result['public_code'], $extra );
			}
			$context = $ctx_result['context'] ?? null;
			// The purpose may bind the context to the version it was given for (e.g. bought with).
			$pin = is_array( $context ) ? $this->contexts->pinned_version( $context, (int) $form['id'] ) : 0;
			if ( $pin > 0 && $pin !== (int) $version['version_no'] ) {
				$pinned = $this->loader->version( $form, $pin );
				if ( null === $pinned ) {
					return $fail( Errors::INVALID_CONTEXT, array( 'message' => SignedContext::public_message( Errors::INVALID_CONTEXT ) ) );
				}
				$version = $pinned;
				$fields  = Translations::localize_fields( $form, $version['fields'] );
			}
		}

		// 6. Field validation (P3-05, P3-07). Checks without field values run first: an already spammy
		// submission does not hand its files to an extension, which would store them (SET-FC-P4-09).
		$spam_meta = array(
			'trusted'   => $trusted,
			'issued_at' => $issued_at,
			'now'       => Clock::timestamp(),
			'js'        => ! empty( $meta['js'] ),
		);
		$early     = $this->spam->precheck( $form, $raw, $spam_meta );
		$checked   = $this->validator->validate(
			$fields,
			$input,
			array(
				'today'           => wp_date( 'Y-m-d' ),
				'accept_keys'     => $trusted,
				'files'           => is_array( $meta['files'] ?? null ) ? $meta['files'] : array(),
				'form'            => $form,
				'skip_extensions' => null !== $early,
			)
		);
		if ( $checked['errors'] ) {
			$summary = trim( (string) ( $form['settings']['texts']['error_summary'] ?? '' ) );
			return $fail(
				Errors::VALIDATION_FAILED,
				array(
					'errors'      => $checked['errors'],
					'error_codes' => $checked['codes'],
				) + ( '' !== $summary ? array( 'message' => $summary ) : array() )
			);
		}
		$values = $checked['values'];

		// 7. Spam (P3-08, T-SUB-09/10).
		$spam_reason = $this->spam->check( $form, $raw, $values, $fields, $spam_meta );

		// 7b. No JavaScript, no proof-of-work solution (mode "global"): accepted, but with a much
		// stricter sending limit and a mark on the entry, never dropped silently (SET-FC-P4-08).
		$spam_note = null;
		if ( null === $spam_reason && ! $trusted && PowCaptcha::unsolved_without_js( $form, $raw, ! empty( $meta['js'] ) ) ) {
			$strict = $this->limiter->check_without_pow( $form_id, isset( $meta['ip'] ) ? (string) $meta['ip'] : RateLimiter::client_ip() );
			if ( ! $strict['allowed'] ) {
				return $fail( Errors::RATE_LIMITED, array( 'retry_after' => (int) $strict['retry_after'] ) );
			}
			$spam_note = PowCaptcha::NOTE_WITHOUT_POW;
		}

		// Double opt-in (SET-FC-10): public, non-spam submissions wait for the visitor's confirmation.
		$doi = null === $spam_reason && ! $trusted ? DoubleOptIn::required_for( $form, $fields ) : null;

		// 8. Transactional write (Outbox pattern).
		$now   = Clock::now();
		$entry = array(
			'form_id'         => $form_id,
			'form_version_id' => (int) $version['version_id'],
			'status'          => null !== $spam_reason ? 'spam' : 'new',
			'request_key'     => $request_key,
			'spam_reason'     => $spam_reason ?? $spam_note,
			'source_url'      => self::source_url( $meta['source_url'] ?? null ),
			'source_post_id'  => self::source_post_id( $meta['source_post_id'] ?? null ),
			'user_id'         => ! empty( $meta['user_id'] ) ? (int) $meta['user_id'] : null,
			'expires_gmt'     => self::expires_gmt( $form, $now ),
			'locale'          => self::locale( $meta['locale'] ?? ( $trusted ? null : ( Translations::request_locale() ?? $raw['_fc_locale'] ?? null ) ) ),
		);
		if ( null !== $doi ) {
			$entry['confirmation_status']   = DoubleOptIn::STATUS_PENDING;
			$entry['unconfirmed_until_gmt'] = DoubleOptIn::unconfirmed_until( (int) $doi['delete_after_days'], $now );
		}
		if ( null !== $context ) {
			$entry['context'] = $context;
		}
		$consent = $this->consent_proof( $source, $version['fields'], $fields, $checked['consent'], (int) $version['version_no'], $now, $entry['locale'] );
		if ( $consent ) {
			$entry['consent'] = $consent;
		}

		$entry_id = 0;
		$tx       = $this->begin();
		try {
			// Maximum number of entries again, under a lock on the form row: parallel submissions
			// passed the check in 3b at the same time and would otherwise exceed it (SET-FC-P2-1).
			if ( (int) ( $form['settings']['limits']['max_entries'] ?? 0 ) > 0 ) {
				$this->entries->lock_form( $form_id );
				$limits = FormLimits::state( $form, $this->entries );
				if ( ! $limits['open'] ) {
					$this->abort( $tx, 0, null );
					return $fail( Errors::FORM_NOT_ACCEPTING, array( 'message' => $limits['message'] ) );
				}
			}
			if ( null === $spam_reason ) {
				// Reference number (SET-FC-29); drawn inside the transaction so a rollback returns it.
				$entry['entry_number'] = EntryNumbers::next( $form );
			}
			$entry_id = $this->entries->insert( $entry );
			if ( $entry_id <= 0 ) {
				$this->abort( $tx, 0, null );
				$race = $this->entries->find_by_request_key( $request_key );
				return $race ? $this->duplicate( $form, $race, $request_id ) : $fail( Errors::STORAGE_FAILED );
			}
			if ( ! $this->entries->insert_values( $entry_id, $values ) ) {
				throw new \RuntimeException( 'values_insert_failed' );
			}
			if ( ! empty( $ctx_result['single_use'] ) && ! $this->contexts->consume_nonce( (string) $ctx_result['nonce'], (int) $ctx_result['exp'], $form_id ) ) {
				$this->abort( $tx, $entry_id, null );
				return $fail( Errors::CONTEXT_REPLAYED, array( 'message' => SignedContext::public_message( Errors::CONTEXT_REPLAYED ) ) + ( $trusted ? array( 'detail_code' => 'context_replayed' ) : array() ) );
			}
			if ( null !== $doi ) {
				$this->planner->plan_double_opt_in( $form, $entry_id );
			} elseif ( null === $spam_reason ) {
				$this->planner->plan( $form, $entry_id );
			}
			if ( $tx ) {
				$this->commit();
			}
		} catch ( \Throwable $e ) {
			$this->abort( $tx, $entry_id, ! empty( $ctx_result['single_use'] ) ? (string) $ctx_result['nonce'] : null );
			Logger::log( 'error', 'submission_storage_failed', get_class( $e ), array( 'form_id' => $form_id ) );
			return $fail( Errors::STORAGE_FAILED );
		}

		// 9. After commit: link event for every stored public entry (spam included, REV-FC-01),
		// then the public event and worker nudge. Never the public event for spam.
		if ( ! $trusted ) {
			$this->fire_stored( $entry_id, $form_id, (string) $entry['status'] );
		}
		if ( null !== $spam_reason ) {
			Logger::log( 'info', 'submission_spam', 'Submission classified as spam: ' . $spam_reason, array( 'form_id' => $form_id, 'entry_id' => $entry_id ) );
			if ( $trusted ) {
				return $fail( Errors::SPAM_SUSPECTED, array( 'entry_id' => $entry_id ) );
			}
			return $this->success( $form, $entry_id, $request_id, self::CODE_CREATED, $values );
		}
		if ( null !== $doi ) {
			// Notifications, actions and the public event follow the confirmation (DoubleOptIn::confirm()).
			try {
				/**
				 * A public entry was stored and waits for the double opt-in confirmation (SET-FC-P4-04).
				 * Extensions that keep data of this request (e.g. uploaded files) link it to the entry
				 * here; form_captain_entry_created_v1 only fires in the later confirmation request.
				 * No values are passed: the entry is not confirmed yet.
				 *
				 * @param int $entry_id
				 * @param int $form_id
				 */
				do_action( 'form_captain_entry_pending_v1', $entry_id, $form_id );
			} catch ( \Throwable $e ) {
				Logger::log( 'error', 'event_listener_failed', get_class( $e ), array( 'form_id' => $form_id, 'entry_id' => $entry_id ) );
			}
			Scheduler::nudge();
			return $this->success( $form, $entry_id, $request_id, self::CODE_CREATED, $values, true );
		}
		$this->dispatch_event( $form, $fields, $entry_id, (int) $version['version_no'], $values, $context, $request_id, $now );
		Scheduler::nudge();
		return $this->success( $form, $entry_id, $request_id, self::CODE_CREATED, $values );
	}

	/**
	 * Fires form_captain_entry_stored_v1 once after the COMMIT of a stored public submission
	 * (REV-FC-01): new, waiting for the double opt-in, or spam. Never for imports or trusted calls.
	 *
	 * @param int    $entry_id Stored entry.
	 * @param int    $form_id  Form.
	 * @param string $status   Entry status at storage time (`new` or `spam`).
	 */
	private function fire_stored( int $entry_id, int $form_id, string $status ): void {
		try {
			/**
			 * A public submission was stored (contract 1.6.0, REV-FC-01). Fires exactly once per entry,
			 * also for entries classified as spam and entries waiting for the double opt-in, so
			 * extensions can link data of this request (e.g. uploaded files) to the entry. No values.
			 *
			 * @param int    $entry_id
			 * @param int    $form_id
			 * @param string $status   `new` or `spam`.
			 */
			do_action( 'form_captain_entry_stored_v1', $entry_id, $form_id, $status );
		} catch ( \Throwable $e ) {
			Logger::log( 'error', 'event_listener_failed', get_class( $e ), array( 'form_id' => $form_id, 'entry_id' => $entry_id ) );
		}
	}

	/**
	 * Language of the page that showed the form (SET-FC-21). Only installed languages are kept.
	 */
	public static function locale( mixed $locale ): ?string {
		if ( ! is_string( $locale ) || ! preg_match( '/^[a-z]{2,3}(_[A-Z]{2})?(_[a-z0-9]{1,12})?$/', $locale ) ) {
			return null;
		}
		$known = array_merge( array( 'en_US', get_locale() ), function_exists( 'get_available_languages' ) ? get_available_languages() : array() );
		$known = (array) apply_filters( 'form_captain_entry_locales_v1', $known );
		return in_array( $locale, $known, true ) ? $locale : null;
	}

	/**
	 * Extracts field_id => value from the request.
	 *
	 * @param array<string,mixed> $raw
	 * @return array<mixed,mixed>
	 */
	private function field_input( array $raw, bool $trusted ): array {
		if ( isset( $raw['fields'] ) && is_array( $raw['fields'] ) ) {
			return $raw['fields'];
		}
		if ( isset( $raw['fc'] ) && is_array( $raw['fc'] ) ) {
			return $raw['fc'];
		}
		if ( ! $trusted ) {
			return array();
		}
		return array_diff_key( $raw, array_flip( self::RESERVED ) );
	}

	/**
	 * @param array<string,mixed> $meta
	 */
	/**
	 * Order-independent hash of the submitted field values.
	 *
	 * @param array<string,mixed> $input
	 */
	private static function fingerprint( array $input ): string {
		ksort( $input );
		return hash( 'sha256', (string) wp_json_encode( $input ) );
	}

	/**
	 * @param array<string,mixed> $meta
	 */
	private function trusted_request_key( int $form_id, array $meta ): string {
		if ( isset( $meta['request_key'] ) && is_string( $meta['request_key'] ) && preg_match( '/^[0-9a-f]{64}$/', $meta['request_key'] ) ) {
			return $meta['request_key'];
		}
		$key = isset( $meta['idempotency_key'] ) && is_string( $meta['idempotency_key'] ) ? $meta['idempotency_key'] : '';
		if ( '' === $key ) {
			return hash( 'sha256', $form_id . '|contract|' . bin2hex( random_bytes( 16 ) ) );
		}
		return hash( 'sha256', $form_id . '|contract|' . (string) ( $meta['plugin'] ?? '' ) . '|' . $key );
	}

	/**
	 * Same answer as the original request, without new entries/jobs (T-SUB-12).
	 *
	 * @param array<string,mixed> $form
	 * @param array<string,mixed> $entry
	 * @return array<string,mixed>
	 */
	private function duplicate( array $form, array $entry, string $request_id ): array {
		if ( (int) $entry['form_id'] !== (int) $form['id'] ) {
			return array(
				'success'    => false,
				'code'       => Errors::INVALID_TOKEN,
				'message'    => Errors::public_message( Errors::INVALID_TOKEN ),
				'form_id'    => (int) $form['id'],
				'entry_id'   => null,
				'request_id' => $request_id,
				'errors'     => array(),
			);
		}
		return $this->success( $form, (int) $entry['id'], $request_id, self::CODE_DUPLICATE, $this->entries->values_for( (int) $entry['id'] ), DoubleOptIn::STATUS_PENDING === ( $entry['confirmation_status'] ?? null ) );
	}

	/**
	 * @param array<string,mixed>                     $form
	 * @param array<string,string|array<int,string>> $values validated values (for conditional confirmations)
	 * @return array<string,mixed>
	 */
	private function success( array $form, int $entry_id, string $request_id, string $code, array $values = array(), bool $pending = false ): array {
		$out = array(
			'success'    => true,
			'code'       => $code,
			'message'    => '',
			'form_id'    => (int) $form['id'],
			'entry_id'   => $entry_id,
			'request_id' => $request_id,
			'errors'     => array(),
		);
		if ( $pending ) {
			// Waiting for the double opt-in: no redirect, the visitor is asked to check the inbox.
			$out = array_merge( $out, array( 'message' => DoubleOptIn::pending_message( $form ) ) );
		} else {
			$out = array_merge( $out, self::confirmation( $form, $entry_id, $values ) );
		}
		if ( str_contains( (string) $out['message'], '{entry_number}' ) ) {
			$out['message'] = str_replace( '{entry_number}', EntryNumbers::display( $this->entries->find( $entry_id ) ?? array( 'id' => $entry_id ) ), (string) $out['message'] );
		}
		return $out;
	}

	/**
	 * Confirmation: message or internal, published page (P3-10, P3-15). Never taken from the request;
	 * an extension may choose another message or page for the saved entry (P7-10).
	 *
	 * @param array<string,mixed>                    $form
	 * @param array<string,string|array<int,string>> $values
	 * @return array{message:string,redirect_url?:string}
	 */
	public static function confirmation( array $form, int $entry_id = 0, array $values = array() ): array {
		$conf = is_array( $form['settings']['confirmation'] ?? null ) ? $form['settings']['confirmation'] : array();
		if ( $entry_id > 0 ) {
			// Conditional confirmation (contract 1.1.0): same shape as settings.confirmation, same checks below.
			// $values: validated values of the entry (field_id => value), never shown to the visitor.
			$filtered = apply_filters( 'form_captain_confirmation_v1', $conf, $form, $entry_id, $values );
			$conf     = is_array( $filtered ) ? $filtered : $conf;
		}
		$message = trim( wp_strip_all_tags( (string) ( $conf['message'] ?? '' ) ) );
		$message = '' !== $message ? $message : __( 'Thank you! Your submission has been received.', 'form-captain' );
		if ( 'page' === ( $conf['type'] ?? '' ) ) {
			// The page in the language of the request (SET-FC-36), otherwise the original page.
			$page_id = (int) ( $conf['page_id'] ?? 0 );
			foreach ( array_unique( array( Translations::post_id( $page_id ), $page_id ) ) as $candidate ) {
				$page = get_post( $candidate );
				if ( $page instanceof \WP_Post && 'publish' === $page->post_status && '' === (string) $page->post_password && is_post_type_viewable( $page->post_type ) ) {
					$url = (string) get_permalink( $page );
					if ( '' !== $url && '' !== wp_validate_redirect( $url, '' ) ) {
						return array(
							'message'      => $message,
							'redirect_url' => $url,
						);
					}
				}
			}
		}
		return array( 'message' => $message );
	}

	/** @var bool true while a savepoint inside a caller-managed transaction replaces our own transaction */
	private bool $nested = false;

	/**
	 * Starts the entry transaction. When the connection already runs inside a caller-managed
	 * transaction (autocommit off), a savepoint is used so the caller's transaction is not
	 * implicitly committed.
	 */
	private function begin(): bool {
		global $wpdb;
		$this->nested = '0' === (string) $wpdb->get_var( 'SELECT @@autocommit' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( $this->nested ) {
			return false !== $wpdb->query( 'SAVEPOINT fc_submission' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $this->entries->begin();
	}

	private function commit(): void {
		global $wpdb;
		if ( $this->nested ) {
			$wpdb->query( 'RELEASE SAVEPOINT fc_submission' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}
		$this->entries->commit();
	}

	private function rollback(): void {
		global $wpdb;
		if ( $this->nested ) {
			$wpdb->query( 'ROLLBACK TO SAVEPOINT fc_submission' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}
		$this->entries->rollback();
	}

	private function abort( bool $tx, int $entry_id, ?string $nonce ): void {
		if ( $tx ) {
			$this->rollback();
		}
		if ( $entry_id > 0 && null !== $this->entries->find( $entry_id ) ) {
			// Compensation for engines without transaction support.
			$this->entries->purge( $entry_id );
		}
		if ( null !== $nonce && ! $tx ) {
			$this->contexts->release_nonce( $nonce );
		}
	}

	/**
	 * Consent proof per consent field (datenschutz.md 5.2): hash of the text as it was shown (in the
	 * language of the submission, SET-FC-36), the language and the consent revision.
	 *
	 * @param array<string,mixed>            $form    form row (source language)
	 * @param array<int,array<string,mixed>> $sources fields of the version in the source language
	 * @param array<int,array<string,mixed>> $fields  fields as shown
	 * @param array<string,bool>             $given
	 * @return array<string,array<string,mixed>>
	 */
	private function consent_proof( array $form, array $sources, array $fields, array $given, int $version_no, string $now, ?string $locale ): array {
		$by_id = array();
		foreach ( $sources as $source ) {
			$by_id[ (string) $source['id'] ] = $source;
		}
		$lang = Translations::language();
		$out  = array();
		foreach ( $fields as $field ) {
			$id = (string) $field['id'];
			if ( 'consent' !== ( $field['type'] ?? '' ) || ! array_key_exists( $id, $given ) ) {
				continue;
			}
			$hash       = Translations::consent_hash( (string) ( $field['consent_text'] ?? '' ) );
			$out[ $id ] = array(
				'given'        => $given[ $id ],
				'text_hash'    => $hash,
				'revision'     => Translations::consent_revision( $form, $by_id[ $id ] ?? $field, $hash, $lang ),
				'form_version' => $version_no,
				'given_at'     => str_replace( ' ', 'T', $now ) . 'Z',
				'locale'       => $locale,
			);
		}
		return $out;
	}

	public static function normalize_consent_text( string $text ): string {
		$text = str_replace( '{privacy_policy_url}', (string) get_privacy_policy_url(), $text );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );
		if ( class_exists( \Normalizer::class ) ) {
			$norm = \Normalizer::normalize( $text, \Normalizer::FORM_C );
			$text = false !== $norm ? $norm : $text;
		}
		return $text;
	}

	/**
	 * @param array<string,mixed> $form
	 */
	public static function expires_gmt( array $form, ?string $created_gmt = null ): ?string {
		return RetentionService::expires_for( RetentionService::mode_for_form( $form ), $created_gmt ?? Clock::now() );
	}

	private static function source_url( mixed $url ): ?string {
		if ( ! is_string( $url ) || '' === $url ) {
			return null;
		}
		$parts = wp_parse_url( $url );
		$home  = wp_parse_url( home_url() );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || strtolower( $parts['host'] ) !== strtolower( (string) ( $home['host'] ?? '' ) ) ) {
			return null;
		}
		$clean = ( $parts['scheme'] ?? 'https' ) . '://' . $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . ( $parts['path'] ?? '/' );
		return mb_substr( esc_url_raw( $clean ), 0, 2048 );
	}

	private static function source_post_id( mixed $id ): ?int {
		$id = is_numeric( $id ) ? (int) $id : 0;
		return $id > 0 && get_post( $id ) ? $id : null;
	}

	/**
	 * Fires form_captain_entry_created_v1 after COMMIT (api-v1.md). Values only via allowlist, never sensitive.
	 * With double opt-in it fires after the confirmation (DoubleOptIn::confirm()).
	 *
	 * @param array<string,mixed>                     $form
	 * @param array<int,array<string,mixed>>          $fields
	 * @param array<string,string|array<int,string>> $values
	 * @param array<string,mixed>|null                $context
	 */
	public function dispatch_event( array $form, array $fields, int $entry_id, int $version_no, array $values, ?array $context, string $request_id, string $now ): void {
		$allow = apply_filters( 'form_captain_event_value_allowlist_v1', array(), (int) $form['id'] );
		$allow = is_array( $allow ) ? array_map( 'strval', $allow ) : array();
		$out   = array();
		foreach ( $fields as $field ) {
			$id  = (string) $field['id'];
			$key = (string) ( $field['key'] ?? '' );
			if ( '' !== $key && in_array( $key, $allow, true ) && empty( $field['sensitive'] ) && array_key_exists( $id, $values ) ) {
				$out[ $key ] = $values[ $id ];
			}
		}
		$event = array(
			'contract'       => FORM_CAPTAIN_CONTRACT_VERSION,
			'entry_id'       => $entry_id,
			'form_id'        => (int) $form['id'],
			'form_public_id' => (string) $form['public_id'],
			'form_version'   => $version_no,
			'status'         => 'new',
			'created_gmt'    => str_replace( ' ', 'T', $now ) . 'Z',
			'request_id'     => $request_id,
			'context'        => $context,
			'values'         => $out,
		);
		try {
			do_action( 'form_captain_entry_created_v1', $event );
		} catch ( \Throwable $e ) {
			Logger::log( 'error', 'event_listener_failed', get_class( $e ), array( 'form_id' => (int) $form['id'], 'entry_id' => $entry_id ) );
		}
	}
}
