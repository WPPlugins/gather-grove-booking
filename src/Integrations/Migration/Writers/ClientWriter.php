<?php
/**
 * ClientWriter — handles `client` records.
 *
 * Writes a WP user (role `gg_client`) and the corresponding `gg_clients` row
 * via the canonical ClientService::get_or_create() entrypoint. This is the
 * only legitimate path to a gg_clients row (rule 34).
 *
 * @package GatherGrove\Booking\Integrations\Migration\Writers
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Migration\Writers;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\ClientService;
use GatherGrove\Core\Migration\MigrationContext;
use GatherGrove\Core\Migration\MigrationRecord;
use GatherGrove\Migrate\Pipeline\TargetPlan;
use GatherGrove\Migrate\Pipeline\TargetResult;

defined( 'ABSPATH' ) || exit;

/**
 * Writes `client` records from any Source into Booking's user + gg_clients pair.
 *
 * Normalized record schema (migration-contract.md §3.1):
 *   source_id, email, first_name, last_name, phone?, date_of_birth?,
 *   emergency_contact?{name,phone,relationship}, address?{line1,...},
 *   joined_at, status, notes?, avatar_url?, pronouns?, custom_fields?,
 *   waivers?
 *
 * Behaviour notes:
 *   - Avatars are NOT downloaded during migration writes — the URL is
 *     persisted to user_meta `gg_migrate_deferred_avatar_url` for a later
 *     image-import job.
 *   - Waivers in the source are persisted to user_meta `gg_migrate_extra_*`
 *     for Forms / waiver migration when those land in a future session.
 *   - The WP user is created with a random password and the password-set
 *     email is SUPPRESSED — migrated clients receive their welcome flow
 *     separately (or via a wizard-controlled bulk send post-migration).
 */
final class ClientWriter {

	private const TARGET_ID   = 'booking';
	private const ENTITY_TYPE = 'client';

	public function plan( MigrationRecord $record, MigrationContext $context ): TargetPlan {
		$existing_id = $this->already_migrated_id( $record, $context );
		if ( null !== $existing_id ) {
			return new TargetPlan(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetPlan::ACTION_SKIP,
				array(),
				sprintf( 'Already migrated as gg_clients #%d', $existing_id ),
				$existing_id
			);
		}

		$warnings = array();

		$email = (string) ( $record->data['email'] ?? '' );
		if ( '' !== $email && ( $found = get_user_by( 'email', $email ) ) ) {
			$warnings[] = sprintf( 'Existing WP user with email "%s" will be linked (user #%d).', $email, (int) $found->ID );
		}

		if ( ! empty( $record->data['avatar_url'] ) ) {
			$warnings[] = 'Avatar URL will be deferred — image not downloaded in this session.';
		}

		if ( ! empty( $record->data['waivers'] ) ) {
			$warnings[] = 'Source-supplied waivers will be persisted to user_meta for later import.';
		}

		return new TargetPlan(
			self::TARGET_ID,
			self::ENTITY_TYPE,
			TargetPlan::ACTION_CREATE,
			array(
				'email'      => $email,
				'first_name' => (string) ( $record->data['first_name'] ?? '' ),
				'last_name'  => (string) ( $record->data['last_name'] ?? '' ),
				'warnings'   => $warnings,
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

		$email      = sanitize_email( (string) ( $record->data['email'] ?? '' ) );
		$first_name = sanitize_text_field( (string) ( $record->data['first_name'] ?? '' ) );
		$last_name  = sanitize_text_field( (string) ( $record->data['last_name'] ?? '' ) );

		if ( '' === $email ) {
			return new TargetResult(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetResult::STATUS_FAILED,
				null,
				'Client record missing required email field.'
			);
		}

		// 1) Find-or-create the WP user.
		$user_id = $this->find_or_create_wp_user( $email, $first_name, $last_name );
		if ( is_wp_error( $user_id ) ) {
			return new TargetResult(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetResult::STATUS_FAILED,
				null,
				$user_id->get_error_message()
			);
		}

		// 2) Canonical gg_clients.id via ClientService (rule 34).
		$client_id = ClientService::get_or_create( $user_id, false, 'import' );
		if ( 0 === $client_id ) {
			return new TargetResult(
				self::TARGET_ID,
				self::ENTITY_TYPE,
				TargetResult::STATUS_FAILED,
				null,
				sprintf( 'ClientService::get_or_create returned 0 for user #%d', $user_id )
			);
		}

		// 3) Update gg_clients profile columns from the normalized schema.
		$this->update_client_profile( $client_id, $record );

		// 4) Source-system marker for re-import dedup (per booking-contract.md §9.3).
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			DbTables::clients(),
			array(
				'source'     => sanitize_text_field( $record->source_platform ),
				'is_guest'   => 0,
			),
			array( 'id' => $client_id ),
			array( '%s', '%d' ),
			array( '%d' )
		);

		// 5) Defer image + waivers + custom fields to user_meta for follow-up jobs.
		$this->stash_deferred_data( $user_id, $record );

		$context->record_commit( self::TARGET_ID, self::ENTITY_TYPE, $record, $client_id );

		return new TargetResult(
			self::TARGET_ID,
			self::ENTITY_TYPE,
			TargetResult::STATUS_COMMITTED,
			$client_id
		);
	}

	/**
	 * Find an existing WP user by email or create a new one with role gg_client.
	 * Password-set email is suppressed.
	 *
	 * @return int|\WP_Error WP user ID on success.
	 */
	private function find_or_create_wp_user( string $email, string $first_name, string $last_name ) {
		$existing = get_user_by( 'email', $email );
		if ( $existing instanceof \WP_User ) {
			return (int) $existing->ID;
		}

		// Suppress the password-set email by detaching the user_register
		// notification handler for the duration of wp_insert_user().
		add_filter( 'send_password_change_email', '__return_false', PHP_INT_MAX );
		add_filter( 'send_email_change_email',    '__return_false', PHP_INT_MAX );

		// Username derivation: prefer email local-part with disambiguation.
		$username = $this->derive_unique_username( $email );

		$user_id = wp_insert_user(
			array(
				'user_login'           => $username,
				'user_email'           => $email,
				'user_pass'            => wp_generate_password( 32, true, true ),
				'first_name'           => $first_name,
				'last_name'            => $last_name,
				'display_name'         => trim( $first_name . ' ' . $last_name ) ?: $username,
				'role'                 => 'gg_client',
				'show_admin_bar_front' => false,
			)
		);

		remove_filter( 'send_password_change_email', '__return_false', PHP_INT_MAX );
		remove_filter( 'send_email_change_email',    '__return_false', PHP_INT_MAX );

		return $user_id;
	}

	/**
	 * Updates gg_clients profile columns from the normalized schema.
	 * Does NOT touch email/name — those mirror from wp_users via the join.
	 */
	private function update_client_profile( int $client_id, MigrationRecord $record ): void {
		global $wpdb;

		$data    = array();
		$formats = array();

		if ( ! empty( $record->data['phone'] ) ) {
			$data['phone']  = sanitize_text_field( (string) $record->data['phone'] );
			$formats[]      = '%s';
		}

		if ( ! empty( $record->data['date_of_birth'] ) ) {
			$data['date_of_birth'] = sanitize_text_field( (string) $record->data['date_of_birth'] );
			$formats[]             = '%s';
		}

		if ( ! empty( $record->data['emergency_contact']['name'] ) ) {
			$data['emergency_contact_name'] = sanitize_text_field( (string) $record->data['emergency_contact']['name'] );
			$formats[]                      = '%s';
		}
		if ( ! empty( $record->data['emergency_contact']['phone'] ) ) {
			$data['emergency_contact_phone'] = sanitize_text_field( (string) $record->data['emergency_contact']['phone'] );
			$formats[]                       = '%s';
		}

		if ( empty( $data ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			DbTables::clients(),
			$data,
			array( 'id' => $client_id ),
			$formats,
			array( '%d' )
		);
	}

	/**
	 * Persists data that the current normalized schema carries but Booking's
	 * gg_clients schema doesn't accept directly (avatar URL, waivers,
	 * custom_fields, address fields, etc.). Stored as user_meta keyed by
	 * platform so a future import job can read them.
	 */
	private function stash_deferred_data( int $user_id, MigrationRecord $record ): void {
		$platform = $record->source_platform;

		if ( ! empty( $record->data['avatar_url'] ) ) {
			update_user_meta(
				$user_id,
				'gg_migrate_deferred_avatar_url',
				esc_url_raw( (string) $record->data['avatar_url'] )
			);
		}

		if ( ! empty( $record->data['waivers'] ) ) {
			update_user_meta(
				$user_id,
				sprintf( 'gg_migrate_extra_%s_waivers', $platform ),
				$record->data['waivers']
			);
		}

		if ( ! empty( $record->data['custom_fields'] ) ) {
			update_user_meta(
				$user_id,
				sprintf( 'gg_migrate_extra_%s_custom_fields', $platform ),
				$record->data['custom_fields']
			);
		}

		// Address fields — gg_clients doesn't store these today (per
		// booking-contract.md §12 open question), so park on user_meta with
		// canonical WP keys to keep them accessible.
		if ( ! empty( $record->data['address'] ) && is_array( $record->data['address'] ) ) {
			$addr = $record->data['address'];
			foreach ( array( 'line1', 'line2', 'city', 'state', 'postal', 'country' ) as $key ) {
				if ( ! empty( $addr[ $key ] ) ) {
					update_user_meta(
						$user_id,
						sprintf( 'gg_migrate_extra_%s_address_%s', $platform, $key ),
						sanitize_text_field( (string) $addr[ $key ] )
					);
				}
			}
		}

		if ( ! empty( $record->data['pronouns'] ) ) {
			update_user_meta(
				$user_id,
				sprintf( 'gg_migrate_extra_%s_pronouns', $platform ),
				sanitize_text_field( (string) $record->data['pronouns'] )
			);
		}
	}

	/**
	 * Derives a unique user_login from an email, disambiguating with a numeric
	 * suffix when the base is already taken.
	 */
	private function derive_unique_username( string $email ): string {
		$local = strstr( $email, '@', true ) ?: $email;
		$base  = sanitize_user( (string) $local, true );
		if ( '' === $base ) {
			$base = 'gg-booking-client';
		}

		$candidate = $base;
		$i         = 1;
		while ( username_exists( $candidate ) ) {
			$candidate = $base . '-' . $i;
			$i++;
		}
		return $candidate;
	}

	private function already_migrated_id( MigrationRecord $record, MigrationContext $context ): ?int {
		$existing = $context->previously_migrated( $record );
		return isset( $existing[ self::TARGET_ID ] ) ? (int) $existing[ self::TARGET_ID ] : null;
	}
}
