<?php
/**
 * InstructorWriter — handles `instructor` records.
 *
 * Writes a `gg_instructor` CPT post and adds the `gg_instructor` role to the
 * linked WP user. The instructor record points at a `client` record (same
 * human, different role); the linked client must have been migrated FIRST
 * in the same pipeline pass.
 *
 * @package GatherGrove\Booking\Integrations\Migration\Writers
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Migration\Writers;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Core\Migration\MigrationContext;
use GatherGrove\Core\Migration\MigrationRecord;
use GatherGrove\Migrate\Pipeline\TargetPlan;
use GatherGrove\Migrate\Pipeline\TargetResult;

defined( 'ABSPATH' ) || exit;

/**
 * Writes `instructor` records from any Source into Booking's ggrove_instructor CPT.
 *
 * Normalized record schema (migration-contract.md §3.3):
 *   source_id, client_source_id (required), headline?, bio?,
 *   qualifications?, specialties?, is_active
 *
 * Cross-record dependency: the `client_source_id` field MUST point at a
 * client record already migrated in this run. The Source's
 * supported_record_types() must return 'client' before 'instructor' to make
 * this work — flagged as a hard requirement in the contract.
 */
final class InstructorWriter {

	private const TARGET_ID   = 'booking';
	private const ENTITY_TYPE = 'instructor';

	public function plan( MigrationRecord $record, MigrationContext $context ): TargetPlan {
		$existing_id = $this->already_migrated_id( $record, $context );
		if ( null !== $existing_id ) {
			return new TargetPlan(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetPlan::ACTION_SKIP,
				array(),
				sprintf( 'Already migrated as ggrove_instructor #%d', $existing_id ),
				$existing_id
			);
		}

		$client_source_id = (string) ( $record->data['client_source_id'] ?? '' );
		if ( '' === $client_source_id ) {
			return new TargetPlan(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetPlan::ACTION_SKIP,
				array(),
				'Instructor record has no client_source_id — cannot link to a WP user.'
			);
		}

		$client_id = $this->resolve_client_id( $record, $context, $client_source_id );
		if ( null === $client_id ) {
			return new TargetPlan(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetPlan::ACTION_SKIP,
				array(),
				sprintf( 'Linked client (source_id=%s) not yet migrated.', $client_source_id )
			);
		}

		return new TargetPlan(
			self::TARGET_ID,
			self::ENTITY_TYPE,
			TargetPlan::ACTION_CREATE,
			array(
				'linked_client_id' => $client_id,
				'headline'         => (string) ( $record->data['headline'] ?? '' ),
				'is_active'        => (bool) ( $record->data['is_active'] ?? true ),
			)
		);
	}

	public function commit( MigrationRecord $record, MigrationContext $context ): TargetResult {
		$existing_id = $this->already_migrated_id( $record, $context );
		if ( null !== $existing_id ) {
			return new TargetResult(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetResult::STATUS_SKIPPED,
				$existing_id,
				'Already migrated'
			);
		}

		$client_source_id = (string) ( $record->data['client_source_id'] ?? '' );
		if ( '' === $client_source_id ) {
			return new TargetResult(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetResult::STATUS_SKIPPED,
				null,
				'Instructor record has no client_source_id.'
			);
		}

		$client_id = $this->resolve_client_id( $record, $context, $client_source_id );
		if ( null === $client_id ) {
			return new TargetResult(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetResult::STATUS_SKIPPED,
				null,
				sprintf( 'Linked client (source_id=%s) not yet migrated.', $client_source_id )
			);
		}

		// Look up the WP user for the linked client.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$user_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT user_id FROM %i WHERE id = %d",
				DbTables::clients(),
				$client_id
			)
		);

		if ( $user_id <= 0 ) {
			return new TargetResult(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetResult::STATUS_FAILED,
				null,
				sprintf( 'gg_clients #%d has no user_id (orphan row).', $client_id )
			);
		}

		// Add the gg_instructor role to the existing user (do not remove gg_client).
		$user = get_userdata( $user_id );
		if ( $user instanceof \WP_User ) {
			$user->add_role( 'gg_instructor' );
		}

		// Build the ggrove_instructor CPT post.
		$is_active = (bool) ( $record->data['is_active'] ?? true );
		$title     = $user instanceof \WP_User ? $user->display_name : ( 'Instructor ' . $record->source_id );

		$post_id = wp_insert_post(
			array(
				'post_type'     => 'ggrove_instructor',
				'post_title'    => $title,
				'post_status'   => $is_active ? 'publish' : 'draft',
				'post_date'     => current_time( 'mysql', false ),
				'post_date_gmt' => current_time( 'mysql', true ),
			),
			true
		);

		if ( is_wp_error( $post_id ) || 0 === (int) $post_id ) {
			return new TargetResult(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetResult::STATUS_FAILED,
				null,
				is_wp_error( $post_id ) ? $post_id->get_error_message() : 'wp_insert_post returned 0'
			);
		}

		$post_id = (int) $post_id;

		// Meta: link to the WP user + bio + specialties + email.
		update_post_meta( $post_id, 'gg_instructor_user_id', $user_id );

		$bio_parts = array();
		if ( ! empty( $record->data['headline'] ) ) {
			$bio_parts[] = (string) $record->data['headline'];
		}
		if ( ! empty( $record->data['bio'] ) ) {
			$bio_parts[] = (string) $record->data['bio'];
		}
		if ( ! empty( $bio_parts ) ) {
			update_post_meta( $post_id, 'gg_instructor_bio', wp_kses_post( implode( "\n\n", $bio_parts ) ) );
		}

		if ( ! empty( $record->data['specialties'] ) && is_array( $record->data['specialties'] ) ) {
			update_post_meta( $post_id, 'gg_instructor_specialties', array_map( 'sanitize_text_field', $record->data['specialties'] ) );
		}

		if ( $user instanceof \WP_User ) {
			update_post_meta( $post_id, 'gg_instructor_email', sanitize_email( $user->user_email ) );
		}

		if ( ! empty( $record->data['qualifications'] ) && is_array( $record->data['qualifications'] ) ) {
			update_post_meta( $post_id, 'gg_migrate_extra_qualifications', $record->data['qualifications'] );
		}

		$context->record_commit( self::TARGET_ID, self::ENTITY_TYPE, $record, $post_id );

		return new TargetResult(
			self::TARGET_ID,
			self::ENTITY_TYPE,
			TargetResult::STATUS_COMMITTED,
			$post_id
		);
	}

	private function resolve_client_id( MigrationRecord $record, MigrationContext $context, string $client_source_id ): ?int {
		$resolved = $context->log->previously_migrated( $record->source_platform, 'client', $client_source_id );
		return isset( $resolved[ self::TARGET_ID ] ) ? (int) $resolved[ self::TARGET_ID ] : null;
	}

	private function already_migrated_id( MigrationRecord $record, MigrationContext $context ): ?int {
		$existing = $context->previously_migrated( $record );
		return isset( $existing[ self::TARGET_ID ] ) ? (int) $existing[ self::TARGET_ID ] : null;
	}
}
