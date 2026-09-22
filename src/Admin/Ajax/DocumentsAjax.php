<?php
declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Ajax;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\WaiverSignature;
use GatherGrove\Booking\Services\DocumentService;

final class DocumentsAjax {

	public function register_ajax_hooks(): void {
		add_action( 'wp_ajax_gather_grove_upload_client_document', [ $this, 'handle_upload' ] );
		add_action( 'wp_ajax_gather_grove_delete_client_document', [ $this, 'handle_delete' ] );
		add_action( 'wp_ajax_gather_grove_manual_waiver_sign',     [ $this, 'handle_manual_sign' ] );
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
			get_current_user_id()
		);

		if ( ! $result['success'] ) {
			wp_send_json_error( [ 'message' => $result['message'] ] );
		}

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

		$deleted = DocumentService::delete( $doc_id );
		if ( ! $deleted ) {
			wp_send_json_error( [ 'message' => __( 'Could not delete the document.', 'gather-grove-booking' ) ] );
		}

		wp_send_json_success( [ 'message' => __( 'Document deleted.', 'gather-grove-booking' ) ] );
	}

	// -------------------------------------------------------------------------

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
