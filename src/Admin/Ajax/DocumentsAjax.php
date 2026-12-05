<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Ajax;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\ClientDocument;
use GatherGrove\Booking\Models\WaiverSignature;
use GatherGrove\Booking\Services\DocumentAccessLog;
use GatherGrove\Booking\Services\DocumentService;
use GatherGrove\Booking\Services\ExpiringDocuments;

final class DocumentsAjax {

	public function register_ajax_hooks(): void {
		add_action( 'wp_ajax_gather_grove_upload_client_document', [ $this, 'handle_upload' ] );
		add_action( 'wp_ajax_gather_grove_delete_client_document', [ $this, 'handle_delete' ] );
		add_action( 'wp_ajax_gather_grove_manual_waiver_sign',     [ $this, 'handle_manual_sign' ] );
		add_action( 'wp_ajax_gather_grove_set_document_expiry',    [ $this, 'handle_set_expiry' ] );
		add_action( 'wp_ajax_gather_grove_record_opt_consent',     [ $this, 'handle_record_opt_consent' ] );
	}

	// -------------------------------------------------------------------------

	public function handle_upload(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_documents_nonce'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$client_id = absint( $_POST['client_id'] ?? 0 );
		$label     = sanitize_text_field( wp_unslash( $_POST['label'] ?? '' ) );
		$expires   = ExpiringDocuments::sanitize_date( sanitize_text_field( wp_unslash( $_POST['expires_on'] ?? '' ) ) );

		if ( $client_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid client.', 'gather-grove-booking' ) ], 400 );
		}

		if ( empty( $_FILES['document'] ) || ! isset( $_FILES['document']['error'] ) || UPLOAD_ERR_OK !== (int) $_FILES['document']['error'] ) {
			wp_send_json_error( [ 'message' => __( 'No file received or upload error.', 'gather-grove-booking' ) ], 400 );
		}

		$result = DocumentService::upload(
			$client_id,
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- $_FILES upload array validated (MIME/size) inside DocumentService::upload() per rule 75; cannot be string-sanitized.
			wp_unslash( $_FILES['document'] ),
			$label,
			get_current_user_id(),
			$expires
		);

		if ( ! $result['success'] ) {
			wp_send_json_error( [ 'message' => $result['message'] ] );
		}

		$stored = ClientDocument::find( (int) $result['document_id'] );
		DocumentAccessLog::record( DocumentAccessLog::ACTION_UPLOAD, (int) $result['document_id'], $client_id, null !== $stored ? (string) $stored->original_name : '' );

		wp_send_json_success( [
			'message'     => $result['message'],
			'document_id' => $result['document_id'],
		] );
	}

	// -------------------------------------------------------------------------

	public function handle_delete(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_documents_nonce'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$doc_id = absint( $_POST['document_id'] ?? 0 );
		if ( $doc_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid document ID.', 'gather-grove-booking' ) ], 400 );
		}

		$doc     = ClientDocument::find( $doc_id );
		$deleted = DocumentService::delete( $doc_id );
		if ( ! $deleted ) {
			wp_send_json_error( [ 'message' => __( 'Could not delete the document.', 'gather-grove-booking' ) ] );
		}
		if ( null !== $doc ) {
			DocumentAccessLog::record( DocumentAccessLog::ACTION_DELETE, $doc_id, (int) $doc->client_id, (string) $doc->original_name );
		}

		wp_send_json_success( [ 'message' => __( 'Document deleted.', 'gather-grove-booking' ) ] );
	}

	// -------------------------------------------------------------------------

	/**
	 * Sets or clears the date a stored document stops being valid (rule 240).
	 * A blank date clears it: the document then never expires.
	 */
	public function handle_set_expiry(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_documents_nonce'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$doc_id = absint( $_POST['document_id'] ?? 0 );
		$doc    = $doc_id > 0 ? ClientDocument::find( $doc_id ) : null;
		if ( null === $doc ) {
			wp_send_json_error( [ 'message' => __( 'Invalid document ID.', 'gather-grove-booking' ) ], 400 );
		}

		$raw     = sanitize_text_field( wp_unslash( $_POST['expires_on'] ?? '' ) );
		$expires = ExpiringDocuments::sanitize_date( $raw );
		if ( '' !== $raw && null === $expires ) {
			wp_send_json_error( [ 'message' => __( 'Please enter a valid date.', 'gather-grove-booking' ) ], 400 );
		}

		if ( ! ClientDocument::set_expiry( $doc_id, $expires ) ) {
			wp_send_json_error( [ 'message' => __( 'Could not save the date.', 'gather-grove-booking' ) ] );
		}

		DocumentAccessLog::record(
			DocumentAccessLog::ACTION_EXPIRY,
			$doc_id,
			(int) $doc->client_id,
			sprintf( '%1$s → %2$s', (string) $doc->original_name, $expires ?? __( 'none', 'gather-grove-booking' ) )
		);

		$status = ExpiringDocuments::status_for_client( (int) $doc->client_id );
		wp_send_json_success( [
			'message' => null === $expires ? __( 'Expiry date cleared.', 'gather-grove-booking' ) : __( 'Expiry date saved.', 'gather-grove-booking' ),
			'status'  => null === $status ? null : [
				'state' => $status['state'],
				'text'  => ExpiringDocuments::staff_text( $status ),
			],
		] );
	}

	// -------------------------------------------------------------------------

	/**
	 * Staff record an optional-permission answer for a client (rule 247) —
	 * one given on paper or in person. Stored with the staff member as the
	 * one who answered and source "staff", so the history says so.
	 */
	public function handle_record_opt_consent(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_documents_nonce'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}
		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$client_id = absint( $_POST['client_id'] ?? 0 );
		$written   = \GatherGrove\Booking\Services\OptionalConsents::record(
			$client_id,
			[
				[
					'consent_id' => absint( $_POST['consent_id'] ?? 0 ),
					'version'    => sanitize_text_field( wp_unslash( $_POST['version'] ?? '' ) ),
					'answer'     => sanitize_key( wp_unslash( $_POST['answer'] ?? '' ) ),
				],
			],
			\GatherGrove\Booking\Services\OptionalConsents::SOURCE_STAFF,
			get_current_user_id()
		);

		wp_send_json_success(
			[
				'written' => $written,
				'message' => $written > 0
					? __( 'Answer recorded.', 'gather-grove-booking' )
					: __( 'Nothing changed: that is already the answer on file.', 'gather-grove-booking' ),
			]
		);
	}

	public function handle_manual_sign(): void {
		if ( ! wp_verify_nonce(
			sanitize_text_field( wp_unslash( $_POST['nonce'] ?? '' ) ),
			'gather_grove_documents_nonce'
		) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'gather-grove-booking' ) ], 403 );
		}

		if ( ! current_user_can( 'gg_manage_bookings' ) ) {
			wp_send_json_error( [ 'message' => __( 'Permission denied.', 'gather-grove-booking' ) ], 403 );
		}

		$client_id = absint( $_POST['client_id'] ?? 0 );
		$waiver_id = absint( $_POST['waiver_id'] ?? 0 );

		if ( $client_id <= 0 || $waiver_id <= 0 ) {
			wp_send_json_error( [ 'message' => __( 'Invalid client or waiver.', 'gather-grove-booking' ) ], 400 );
		}

		$version = (string) get_post_meta( $waiver_id, 'gg_waiver_version', true );
		if ( '' === $version ) {
			// Fall back to current date if no version was explicitly set.
			$version = gmdate( 'Y-m-d' );
		}

		$ip     = '0.0.0.0'; // Manual — no meaningful IP.
		$row_id = WaiverSignature::create( $client_id, $waiver_id, $version, $ip, 'manual' );

		if ( 0 === $row_id ) {
			wp_send_json_error( [ 'message' => __( 'Could not record signature.', 'gather-grove-booking' ) ] );
		}

		wp_send_json_success( [
			'message'      => __( 'Waiver manually signed.', 'gather-grove-booking' ),
			'signature_id' => $row_id,
		] );
	}
}
