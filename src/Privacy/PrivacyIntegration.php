<?php
/**
 * WordPress personal data exporter/eraser and privacy policy text (docs/spec/datenschutz.md 6, 11;
 * P5-01, P5-02).
 *
 * @package FormCaptain
 */

declare(strict_types=1);

namespace FormCaptain\Privacy;

use FormCaptain\Domain\Fields\FieldTypes;
use FormCaptain\Integrations\ConnectorEvents;
use FormCaptain\Network\Network;
use FormCaptain\Network\NetworkSettings;
use FormCaptain\Plugin;
use FormCaptain\Repository\EntryRepository;
use FormCaptain\Repository\FormRepository;
use FormCaptain\Repository\JobRepository;
use FormCaptain\Settings\Settings;
use FormCaptain\Support\Clock;
use FormCaptain\Support\Logger;

final class PrivacyIntegration {

	public const KEY      = 'form-captain';
	public const PER_PAGE = 50;

	private const DELETION_SERVICE = 'FormCaptain\\Service\\EntryDeletionService';

	/** Field types whose values are replaced on anonymization (null = value removed). */
	private const ANONYMIZE = array(
		'text'     => '[deleted]',
		'textarea' => '[deleted]',
		'email'    => '[deleted]',
		'tel'      => '[deleted]',
		'phone'    => '[deleted]',
		'hidden'   => '[deleted]',
		'date'     => null,
		'number'   => null,
	);

	/** @var array<int,array<string,mixed>> form cache */
	private array $form_cache = array();

	/** @var array<int,array<string,mixed>|null> version cache */
	private array $version_cache = array();

	public function __construct(
		private Plugin $plugin,
		private EntryRepository $entries,
		private FormRepository $forms,
		private JobRepository $jobs
	) {}

	public function register( Plugin $plugin ): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add_eraser' ) );
		add_action( 'admin_init', array( $this, 'add_policy_content' ) );
	}

	/**
	 * @param array<string,mixed> $exporters
	 * @return array<string,mixed>
	 */
	public function add_exporter( array $exporters ): array {
		$exporters[ self::KEY ] = array(
			'exporter_friendly_name' => __( 'Form Captain – form submissions', 'form-captain' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * @param array<string,mixed> $erasers
	 * @return array<string,mixed>
	 */
	public function add_eraser( array $erasers ): array {
		$erasers[ self::KEY ] = array(
			'eraser_friendly_name' => __( 'Form Captain – form submissions', 'form-captain' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	public function add_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( __( 'Form Captain', 'form-captain' ), wp_kses_post( wpautop( self::policy_text(), false ) ) );
	}

	/** Suggested privacy policy text (DS-T-70) with the configured retention period. */
	public static function policy_text(): string {
		$mode   = (string) Settings::get( 'privacy.retention' );
		$period = null !== \FormCaptain\Settings\RetentionPeriod::parts( $mode ) ? \FormCaptain\Settings\RetentionPeriod::label( $mode ) : __( '[retention period]', 'form-captain' );
		return sprintf(
			/* translators: %s: retention period */
			__( 'This website uses forms to receive inquiries. The data you enter is stored in our website database and used to process your request. It is deleted after %s unless longer storage is required. Form data is not passed to third parties unless stated in the form.', 'form-captain' ),
			$period
		);
	}

	/**
	 * E-mail field IDs used for privacy lookups across all forms and versions (privacy_lookup default true).
	 *
	 * @return string[]
	 */
	public function lookup_field_ids(): array {
		$ids = array();
		foreach ( $this->forms->all_schemas() as $schema ) {
			foreach ( (array) ( $schema['fields'] ?? array() ) as $field ) {
				if ( is_array( $field ) && 'email' === ( $field['type'] ?? '' ) && false !== ( $field['privacy_lookup'] ?? true ) && isset( $field['id'] ) ) {
					$ids[ (string) $field['id'] ] = true;
				}
			}
		}
		return array_keys( $ids );
	}

	private static function normalize_email( string $email ): string {
		$email = strtolower( trim( $email ) );
		return is_email( $email ) ? $email : '';
	}

	/** @return int[] */
	private function matching_ids( string $email, int $limit, int $offset ): array {
		$this->form_cache    = array();
		$this->version_cache = array();
		$email               = self::normalize_email( $email );
		if ( '' === $email ) {
			return array();
		}
		$user = get_user_by( 'email', $email );
		return $this->entries->ids_for_privacy( $this->lookup_field_ids(), $email, $user ? (int) $user->ID : 0, $limit, $offset );
	}

	/**
	 * Exporter callback.
	 *
	 * @return array{data:array<int,array<string,mixed>>,done:bool}
	 */
	public function export( string $email, int $page = 1 ): array {
		if ( ! self::network_request_allowed( $email, 'export_personal_data' ) ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$page = max( 1, $page );
		$ids  = $this->matching_ids( $email, self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE );
		$data = array();
		foreach ( $ids as $id ) {
			$entry = $this->entries->find( $id );
			if ( ! $entry ) {
				continue;
			}
			$data[] = array(
				'group_id'          => 'form-captain-entries',
				'group_label'       => __( 'Form submissions', 'form-captain' ),
				'group_description' => __( 'Submissions you sent through forms on this website.', 'form-captain' ),
				'item_id'           => 'form-captain-entry-' . $id,
				'data'              => $this->export_item( $entry ),
			);
		}
		return array(
			'data' => $data,
			'done' => count( $ids ) < self::PER_PAGE,
		);
	}

	/**
	 * Readable name/value pairs for one entry.
	 *
	 * @param array<string,mixed> $entry
	 * @return array<int,array{name:string,value:string}>
	 */
	public function export_item( array $entry ): array {
		$form    = $this->form( (int) $entry['form_id'] );
		$version = $this->version( (int) $entry['form_version_id'] );
		$schema  = $version['schema'] ?? ( $form['schema'] ?? array() );
		$values  = $this->entries->values_for( (int) $entry['id'] );
		$items   = array(
			array(
				'name'  => __( 'Form', 'form-captain' ),
				'value' => (string) ( $form['title'] ?? '#' . $entry['form_id'] ),
			),
			array(
				'name'  => __( 'Received on', 'form-captain' ),
				'value' => (string) get_date_from_gmt( (string) $entry['created_gmt'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
			),
			array(
				'name'  => __( 'Status', 'form-captain' ),
				'value' => self::status_label( (string) $entry['status'] ),
			),
		);
		// Double opt-in proof (SET-FC-10): time of the confirmation only, no IP address.
		if ( ! empty( $entry['confirmation_status'] ) ) {
			$items[] = array(
				'name'  => __( 'Email confirmation (double opt-in)', 'form-captain' ),
				'value' => 'confirmed' === $entry['confirmation_status'] && ! empty( $entry['confirmed_gmt'] )
					/* translators: %s: date and time */
					? sprintf( __( 'Confirmed on %s', 'form-captain' ), (string) get_date_from_gmt( (string) $entry['confirmed_gmt'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ) )
					: __( 'Not confirmed', 'form-captain' ),
			);
		}
		// Art. 15 (1) (d) GDPR: how long the data is kept (SET-FC-P4-02); plus reference number and
		// a withdrawn consent, both part of what is stored about the person.
		if ( ! empty( $entry['entry_number'] ) ) {
			$items[] = array(
				'name'  => __( 'Reference number', 'form-captain' ),
				'value' => (string) $entry['entry_number'],
			);
		}
		$deletion = self::scheduled_deletion( $entry );
		$items[]  = array(
			'name'  => __( 'Scheduled deletion', 'form-captain' ),
			'value' => null !== $deletion
				? (string) get_date_from_gmt( $deletion, get_option( 'date_format' ) )
				: __( 'No automatic deletion; the submission is deleted manually by the website operator.', 'form-captain' ),
		);
		if ( ! empty( $entry['consent_withdrawn_gmt'] ) ) {
			$items[] = array(
				'name'  => __( 'Consent withdrawn', 'form-captain' ),
				'value' => (string) get_date_from_gmt( (string) $entry['consent_withdrawn_gmt'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) ),
			);
		}
		if ( ! empty( $entry['locale'] ) ) {
			$items[] = array(
				'name'  => __( 'Language', 'form-captain' ),
				'value' => (string) $entry['locale'],
			);
		}
		$known = array();
		foreach ( (array) ( $schema['fields'] ?? array() ) as $field ) {
			$id = (string) ( $field['id'] ?? '' );
			if ( '' === $id || 'html' === ( $field['type'] ?? '' ) ) {
				continue;
			}
			$known[ $id ] = true;
			if ( ! array_key_exists( $id, $values ) ) {
				continue;
			}
			$items[] = array(
				'name'  => (string) ( $field['label'] ?? $field['key'] ?? $id ),
				'value' => $this->display_value( $field, $values[ $id ], $entry ),
			);
		}
		foreach ( $values as $id => $value ) {
			if ( ! isset( $known[ $id ] ) ) {
				$items[] = array(
					'name'  => __( 'Removed field', 'form-captain' ),
					'value' => is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value,
				);
			}
		}
		// Internal notes are personal data about the person and part of the Art. 15 GDPR
		// access request (product decision 2026-11-16). Audit entries contain no personal data.
		foreach ( $this->entries->notes_for( (int) $entry['id'] ) as $note ) {
			if ( 'note' !== ( $note['type'] ?? 'note' ) ) {
				continue;
			}
			$items[] = array(
				'name'  => sprintf(
					/* translators: %s: date and time of the note */
					__( 'Internal note (%s)', 'form-captain' ),
					(string) get_date_from_gmt( (string) $note['created_gmt'], get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) )
				),
				'value' => (string) $note['message'],
			);
		}
		return $items;
	}

	/**
	 * Earliest automatic deletion of an entry (UTC), or null when it is only deleted manually.
	 * Unconfirmed double opt-in entries are deleted at the end of their confirmation period.
	 *
	 * @param array<string,mixed> $entry
	 */
	public static function scheduled_deletion( array $entry ): ?string {
		$dates = array();
		if ( ! empty( $entry['expires_gmt'] ) ) {
			$dates[] = (string) $entry['expires_gmt'];
		}
		if ( 'pending' === ( $entry['confirmation_status'] ?? '' ) && ! empty( $entry['unconfirmed_until_gmt'] ) ) {
			$dates[] = (string) $entry['unconfirmed_until_gmt'];
		}
		return $dates ? min( $dates ) : null;
	}

	/**
	 * @param array<string,mixed>         $field
	 * @param string|array<int,string>    $value
	 * @param array<string,mixed>         $entry
	 */
	private function display_value( array $field, string|array $value, array $entry ): string {
		$type = (string) ( $field['type'] ?? '' );
		if ( 'consent' === $type ) {
			$proof = (array) ( $entry['consent'][ $field['id'] ] ?? array() );
			if ( '1' === (string) ( is_array( $value ) ? '' : $value ) || ! empty( $proof['given'] ) ) {
				return sprintf(
					/* translators: 1: date, 2: revision */
					__( 'Given on %1$s, revision %2$s', 'form-captain' ),
					(string) get_date_from_gmt( (string) $entry['created_gmt'], get_option( 'date_format' ) ),
					(string) ( $proof['revision'] ?? ( $field['consent_revision'] ?? 1 ) )
				);
			}
			return __( 'Not given', 'form-captain' );
		}
		if ( 'date' === $type && is_string( $value ) ) {
			return \FormCaptain\Mail\MailBuilder::local_date( $value );
		}
		$labels = array();
		foreach ( (array) ( $field['options'] ?? array() ) as $opt ) {
			if ( is_array( $opt ) && isset( $opt['value'] ) ) {
				$labels[ (string) $opt['value'] ] = (string) ( $opt['label'] ?? $opt['value'] );
			}
		}
		$list    = is_array( $value ) ? $value : array( $value );
		$list    = array_map( static fn( $v ) => $labels[ (string) $v ] ?? (string) $v, $list );
		$display = implode( ', ', $list );
		if ( empty( FieldTypes::all()[ $type ]['core'] ) ) {
			// Extension field types describe their value as plain text (contract 1.1.0), e.g. a file
			// name instead of an internal file reference – as in e-mails and the entry screen.
			$custom  = apply_filters( 'form_captain_display_value_v1', $display, $field, $value );
			$display = is_string( $custom ) ? wp_strip_all_tags( $custom ) : $display;
		}
		return $display;
	}

	private static function status_label( string $status ): string {
		return match ( $status ) {
			'new' => __( 'New', 'form-captain' ),
			'read' => __( 'Read', 'form-captain' ),
			'archived' => __( 'Archived', 'form-captain' ),
			'spam' => __( 'Spam', 'form-captain' ),
			'trash' => __( 'Trash', 'form-captain' ),
			default => $status,
		};
	}

	/**
	 * Eraser callback. Processed entries no longer match, therefore each page reads from offset 0.
	 *
	 * @return array{items_removed:bool,items_retained:bool,messages:string[],done:bool}
	 */
	public function erase( string $email, int $page = 1 ): array {
		if ( ! self::network_request_allowed( $email, 'remove_personal_data' ) ) {
			return array(
				'items_removed'  => false,
				'items_retained' => false,
				'messages'       => array( __( 'Form Captain data was skipped: a network super admin without a role on this site may only process requests that the person confirmed by email. Ask an administrator of this site to process the request, or have the person confirm it by email.', 'form-captain' ) ),
				'done'           => true,
			);
		}
		$mode      = 'anonymize' === Settings::get( 'privacy.erasure_mode' ) ? 'anonymize' : 'delete';
		$ids       = $this->matching_ids( $email, self::PER_PAGE, 0 );
		$removed   = 0;
		$failed    = array();
		$messages  = array();
		$connected = false;
		foreach ( $ids as $id ) {
			foreach ( $this->jobs->for_entry( $id ) as $job ) {
				if ( str_starts_with( (string) $job['type'], 'connector.' ) && 'succeeded' === $job['status'] ) {
					$connected = true;
				}
			}
			$ok = 'anonymize' === $mode ? $this->anonymize( $id ) : $this->delete( $id );
			if ( $ok ) {
				++$removed;
			} else {
				$failed[] = $id;
				/* translators: %s: entry ID */
				$messages[] = sprintf( __( 'Submission #%s could not be erased. Please try again or delete it manually.', 'form-captain' ), (string) $id );
			}
		}
		if ( $removed && 'anonymize' === $mode ) {
			/* translators: %s: number of submissions */
			$messages[] = sprintf( _n( '%s form submission was anonymized.', '%s form submissions were anonymized.', $removed, 'form-captain' ), number_format_i18n( $removed ) );
		}
		if ( $connected ) {
			$messages[] = __( 'Some submissions were sent to connected integrations. Data in those systems is not deleted automatically unless the integration supports it.', 'form-captain' );
		}
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => (bool) $failed,
			'messages'       => $messages,
			'done'           => count( $ids ) < self::PER_PAGE || count( $failed ) === count( $ids ),
		);
	}

	/**
	 * REV-FC-03 (decision 23 (5)): in a network, a super admin without a role of their own on the
	 * site, with `form_captain_network.super_admin_entries` off, may only process WordPress
	 * privacy requests that the data subject confirmed by email. Everyone else (single site,
	 * site roles, switch on, no current user as in WP-CLI or cron) is unaffected.
	 *
	 * The request ID is the one WordPress core's AJAX handlers (`wp_ajax_wp_privacy_export_personal_data`,
	 * `wp_ajax_wp_privacy_erase_personal_data`) read from `$_POST['id']` after their own nonce check;
	 * the nonce is checked again here, without dying, so no other request can borrow the ID.
	 * `_wp_user_request_confirmed_timestamp` is only set by `_wp_privacy_account_request_confirmed()`
	 * when the person clicks the confirmation link; requests an admin creates as already confirmed
	 * (`wp_create_user_request( …, 'confirmed' )`) do not have it.
	 */
	private static function network_request_allowed( string $email, string $action ): bool {
		if ( ! is_multisite() ) {
			return true;
		}
		$user_id = get_current_user_id();
		if ( $user_id <= 0 || ! is_super_admin( $user_id ) || NetworkSettings::super_admin_entries() || Network::has_own_role( $user_id ) ) {
			return true;
		}
		if ( self::email_confirmed_request( $email, $action ) ) {
			return true;
		}
		Logger::log( 'warning', 'privacy_request_skipped_network', 'export_personal_data' === $action ? 'export' : 'erasure' );
		return false;
	}

	/** True when the current AJAX request processes a matching, email-confirmed WordPress user request. */
	private static function email_confirmed_request( string $email, string $action ): bool {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- nonce verified below (and by core before).
		$request_id = isset( $_POST['id'] ) && is_scalar( $_POST['id'] ) ? absint( wp_unslash( $_POST['id'] ) ) : 0;
		$nonce      = isset( $_POST['security'] ) && is_scalar( $_POST['security'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['security'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( $request_id <= 0 || '' === $nonce || ! function_exists( 'wp_get_user_request' ) ) {
			return false;
		}
		$nonce_action = 'export_personal_data' === $action ? 'wp-privacy-export-personal-data-' : 'wp-privacy-erase-personal-data-';
		if ( ! wp_verify_nonce( $nonce, $nonce_action . $request_id ) ) {
			return false;
		}
		$request = wp_get_user_request( $request_id );
		if ( ! $request || $action !== $request->action_name ) {
			return false;
		}
		if ( '' === trim( $email ) || strtolower( trim( (string) $request->email ) ) !== strtolower( trim( $email ) ) ) {
			return false;
		}
		if ( ! in_array( $request->status, array( 'request-confirmed', 'request-completed' ), true ) ) {
			return false;
		}
		return (int) get_post_meta( $request_id, '_wp_user_request_confirmed_timestamp', true ) > 0;
	}

	/** Hard delete via EntryDeletionService (reason erasure), with an equivalent fallback. */
	public function delete( int $entry_id ): bool {
		try {
			if ( class_exists( self::DELETION_SERVICE ) ) {
				$res = $this->plugin->get( self::DELETION_SERVICE )->delete( $entry_id, 'erasure' );
				return false !== $res && ! is_wp_error( $res ) && null === $this->entries->find( $entry_id );
			}
			$entry = $this->entries->find( $entry_id );
			if ( ! $entry ) {
				return false;
			}
			ConnectorEvents::remember( $entry );
			$this->jobs->cancel_for_entry( $entry_id, 'entry_deleted' );
			apply_filters( 'form_captain_delete_entry_files_v1', $entry_id );
			$this->entries->delete_file_rows( $entry_id );
			$this->entries->purge( $entry_id );
			do_action( 'form_captain_entry_deleted_v1', $entry_id, (int) $entry['form_id'], 'erasure' );
			Logger::log( 'info', 'entry_erased', '', array( 'entry_id' => $entry_id, 'form_id' => (int) $entry['form_id'] ) );
			return true;
		} catch ( \Throwable $e ) {
			Logger::log( 'error', 'entry_erase_failed', get_class( $e ), array( 'entry_id' => $entry_id ) );
			return false;
		}
	}

	/**
	 * Anonymization (datenschutz.md 6.4): personal values replaced, choices and consent proof kept.
	 */
	public function anonymize( int $entry_id ): bool {
		try {
			$entry = $this->entries->find( $entry_id );
			if ( ! $entry ) {
				return false;
			}
			ConnectorEvents::remember( $entry ); // state before anonymization for the deletion event (SET-FC-40)
			$version = $this->version( (int) $entry['form_version_id'] );
			$types   = array();
			foreach ( (array) ( $version['schema']['fields'] ?? array() ) as $field ) {
				if ( isset( $field['id'] ) ) {
					$types[ (string) $field['id'] ] = (string) ( $field['type'] ?? '' );
				}
			}
			$replace = array();
			foreach ( $this->entries->values_for( $entry_id ) as $field_id => $value ) {
				$type = $types[ $field_id ] ?? 'text'; // Unknown fields are treated as personal.
				if ( array_key_exists( $type, self::ANONYMIZE ) ) {
					$replace[ $field_id ] = self::ANONYMIZE[ $type ];
				} elseif ( ! in_array( $type, array( 'select', 'radio', 'checkbox', 'consent' ), true ) ) {
					$replace[ $field_id ] = '[deleted]';
				}
			}
			$this->jobs->cancel_for_entry( $entry_id, 'entry_anonymized' );
			$this->entries->replace_values( $entry_id, $replace );
			$this->entries->delete_notes( $entry_id );
			apply_filters( 'form_captain_delete_entry_files_v1', $entry_id );
			$this->entries->delete_file_rows( $entry_id );
			$this->entries->update(
				$entry_id,
				array(
					'user_id'        => null,
					'source_url'     => null,
					'source_post_id' => null,
					'anonymized_gmt' => Clock::now(),
				)
			);
			do_action( 'form_captain_entry_deleted_v1', $entry_id, (int) $entry['form_id'], 'anonymized' );
			Logger::log( 'info', 'entry_anonymized', '', array( 'entry_id' => $entry_id, 'form_id' => (int) $entry['form_id'] ) );
			return true;
		} catch ( \Throwable $e ) {
			Logger::log( 'error', 'entry_anonymize_failed', get_class( $e ), array( 'entry_id' => $entry_id ) );
			return false;
		}
	}

	/** @return array<string,mixed>|null */
	private function form( int $id ): ?array {
		if ( ! array_key_exists( $id, $this->form_cache ) ) {
			$this->form_cache[ $id ] = $this->forms->find( $id );
		}
		return $this->form_cache[ $id ];
	}

	/** @return array<string,mixed>|null */
	private function version( int $id ): ?array {
		if ( ! array_key_exists( $id, $this->version_cache ) ) {
			$this->version_cache[ $id ] = $this->forms->find_version( $id );
		}
		return $this->version_cache[ $id ];
	}
}
