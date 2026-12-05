<?php
/**
 * Booking's part of the suite privacy export / erase (member lifecycle spec
 * §3.4, phase A6, audit ID-5 / ID-14; core 0.88.0 `Identity\MemberPrivacy`,
 * rule 229, 1.256.0).
 *
 * Booking had no exporter or eraser: WordPress's Tools → Export / Erase
 * Personal Data never saw a client's bookings, payments, waivers, documents
 * or desk notes. Core runs ONE "Gather Grove" exporter and eraser and asks
 * each plugin through four hooks (by name — this works on any core, and is
 * inert until core 0.88.0 calls them):
 *
 * - `gather_grove/member/who`: add `client_ids` — the client row of
 *   `user_id`, plus no-account (guest) rows whose email is one of `emails`.
 *   🚨 Never another account's row by a shared address (rule 211), and never
 *   an account looked up by an old address (core gives `user_id` only for
 *   the CURRENT one).
 * - `gather_grove/member/export`: the person's data, ~100 items a page.
 * - `gather_grove/member/erase`: **anonymize** what the books need
 *   (bookings, payments, invoices, memberships, the ledger keep amounts,
 *   dates and statuses — `items_retained`) and **delete** the rest (waiver
 *   personal fields, client documents and their files, notes, emergency
 *   contacts, notification log rows, sign-ahead tokens — `items_removed`).
 *   The client row is anonymized in place ("Erased client", a non-routable
 *   placeholder address), unlinked from the account and sealed
 *   (`member_deleted_at`) so a later sign-up never reclaims it. One page:
 *   once erased the person can no longer be found, so it is done in one go
 *   (and a second run finds nothing — idempotent). A live membership or an
 *   unpaid invoice is NOT cancelled; the request screen says so.
 *   Never touches core's suppression list or Stripe.
 * - `gather_grove/member/erased`: the Stripe customers' name, email, phone
 *   and address are cleared (never deleted — invoices and subscriptions need
 *   them), by customer id from the person's own client rows — never a
 *   customer looked up by a past address. A failure is logged and reported
 *   on the request screen through core's `MemberPrivacy::note()`; on an
 *   older core without it, listed in PrivacyStripeNotice. Never thrown.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\PostTypes\InvoicePostType;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\Logger;

final class MemberPrivacy {

	public const FILTER_WHO    = 'gather_grove/member/who';
	public const FILTER_EXPORT = 'gather_grove/member/export';
	public const FILTER_ERASE  = 'gather_grove/member/erase';
	public const EVENT_ERASED  = 'gather_grove/member/erased';

	/** Export items per page. */
	public const PER_PAGE = 100;

	/** The name an erased client row carries. */
	public const ERASED_NAME = 'Erased client';

	/** Stripe customers whose details could not be cleared (autoload off). */
	public const STRIPE_FAILURES_OPTION = 'gather_grove_booking_privacy_stripe_failures';

	private function __construct() {
	}

	public static function register(): void {
		add_filter( self::FILTER_WHO, [ self::class, 'who' ], 10, 2 );
		add_filter( self::FILTER_EXPORT, [ self::class, 'export' ], 10, 3 );
		add_filter( self::FILTER_ERASE, [ self::class, 'erase' ], 10, 3 );
		add_action( self::EVENT_ERASED, [ self::class, 'erased' ], 10, 2 );
	}

	// ---------------------------------------------------------------------
	// Who
	// ---------------------------------------------------------------------

	/**
	 * `gather_grove/member/who`: add `client_ids`.
	 *
	 * @param mixed $who   `user_id`, `emails`, `email`.
	 * @param mixed $email The requested address (unused; `emails` has it).
	 * @return mixed
	 */
	public static function who( $who, $email = '' ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		if ( ! is_array( $who ) ) {
			return $who;
		}
		$who['client_ids'] = self::client_ids( (int) ( $who['user_id'] ?? 0 ), (array) ( $who['emails'] ?? [] ) );
		return $who;
	}

	/**
	 * The account's client row, plus guest rows (no account) under any of
	 * the addresses. Never an account's row by address.
	 *
	 * @param string[] $emails
	 * @return int[]
	 */
	public static function client_ids( int $user_id, array $emails ): array {
		global $wpdb;
		$ids = [];

		if ( $user_id > 0 ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$ids[] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE user_id = %d LIMIT 1', DbTables::clients(), $user_id ) );
		}

		$emails = self::clean_emails( $emails );
		if ( [] !== $emails ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$rows = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE user_id IS NULL AND LOWER(email) IN ( " . implode( ',', array_fill( 0, count( $emails ), '%s' ) ) . " )", array_merge( [ DbTables::clients() ], $emails ) ) );
			foreach ( (array) $rows as $id ) {
				$ids[] = (int) $id;
			}
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * @param array<int, mixed> $emails
	 * @return string[]
	 */
	private static function clean_emails( array $emails ): array {
		$out = [];
		foreach ( $emails as $e ) {
			$e = strtolower( trim( (string) $e ) );
			if ( '' !== $e && is_email( $e ) ) {
				$out[] = $e;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * @param mixed $who
	 * @return array{0:int[], 1:string[], 2:int}
	 */
	private static function parse_who( $who ): array {
		$who     = is_array( $who ) ? $who : [];
		$user_id = (int) ( $who['user_id'] ?? 0 );
		$emails  = self::clean_emails( (array) ( $who['emails'] ?? [] ) );
		$ids     = isset( $who['client_ids'] ) ? array_values( array_filter( array_map( 'intval', (array) $who['client_ids'] ) ) ) : self::client_ids( $user_id, $emails );
		return [ $ids, $emails, $user_id ];
	}

	// ---------------------------------------------------------------------
	// Export
	// ---------------------------------------------------------------------

	/**
	 * `gather_grove/member/export`.
	 *
	 * @param mixed $result `data`, `done`.
	 * @param mixed $who
	 * @param mixed $page   1-based.
	 * @return array<string, mixed>
	 */
	public static function export( $result, $who, $page = 1 ): array {
		$result = is_array( $result ) ? $result : [ 'data' => [], 'done' => true ];
		$result['data'] = is_array( $result['data'] ?? null ) ? $result['data'] : [];

		try {
			[ $ids, $emails, $user_id ] = self::parse_who( $who );
			$items = self::items( $ids, $emails, $user_id );
		} catch ( \Throwable $e ) {
			Logger::error( 'MemberPrivacy: export failed', [ 'error' => $e->getMessage() ] );
			return $result;
		}

		$page  = max( 1, (int) $page );
		$slice = array_slice( $items, ( $page - 1 ) * self::PER_PAGE, self::PER_PAGE );
		foreach ( $slice as $item ) {
			$result['data'][] = $item;
		}
		if ( count( $items ) > $page * self::PER_PAGE ) {
			$result['done'] = false;
		}
		return $result;
	}

	/**
	 * Every export item, in a stable order.
	 *
	 * @param int[]    $ids
	 * @param string[] $emails
	 * @return list<array<string, mixed>>
	 */
	public static function items( array $ids, array $emails, int $user_id ): array {
		global $wpdb;
		$items = [];

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		foreach ( $ids as $client_id ) {
			$c = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', DbTables::clients(), $client_id ) );
			if ( ! $c ) {
				continue;
			}
			$address = trim( implode( ', ', array_filter( [ $c->address_1, $c->address_2, $c->city, $c->state, $c->zip, $c->country ], static fn( $v ) => '' !== trim( (string) $v ) ) ) );
			$items[] = self::item( 'gather-grove-booking-client', __( 'Client profile', 'gather-grove-booking' ), 'client-' . $client_id, [
				__( 'Name', 'gather-grove-booking' )                    => $c->name,
				__( 'Email', 'gather-grove-booking' )                   => $c->email,
				__( 'Phone', 'gather-grove-booking' )                   => $c->phone,
				__( 'Date of birth', 'gather-grove-booking' )           => $c->date_of_birth,
				__( 'Address', 'gather-grove-booking' )                 => $address,
				__( 'Emergency contact', 'gather-grove-booking' )       => trim( $c->emergency_contact_name . ' ' . $c->emergency_contact_phone ),
				__( 'News and offers by email', 'gather-grove-booking' ) => (int) $c->marketing_opt_in ? __( 'Yes', 'gather-grove-booking' ) : __( 'No', 'gather-grove-booking' ),
				__( 'Text messages', 'gather-grove-booking' )           => (int) $c->sms_opt_in ? __( 'Yes', 'gather-grove-booking' ) : __( 'No', 'gather-grove-booking' ),
				__( 'Studio notes', 'gather-grove-booking' )            => trim( (string) $c->desk_notes . "\n" . (string) $c->internal_notes ),
			] );
		}

		if ( [] !== $ids ) {

			$bookings = $wpdb->get_results( $wpdb->prepare(
				"SELECT b.id, b.status, b.created_at, s.start_datetime, s.class_id, s.service_id FROM %i b LEFT JOIN %i s ON s.id = b.session_id WHERE b.client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) ORDER BY b.id", array_merge( [ DbTables::bookings(), DbTables::sessions() ], $ids )
			) );
			foreach ( (array) $bookings as $b ) {
				$post = (int) ( $b->class_id ?: $b->service_id );
				$items[] = self::item( 'gather-grove-booking-bookings', __( 'Bookings and appointments', 'gather-grove-booking' ), 'booking-' . $b->id, [
					__( 'Date', 'gather-grove-booking' )            => (string) ( $b->start_datetime ?: $b->created_at ),
					__( 'Class or service', 'gather-grove-booking' ) => $post > 0 ? get_the_title( $post ) : '',
					__( 'Status', 'gather-grove-booking' )          => $b->status,
				] );
			}

			$packs = $wpdb->get_results( $wpdb->prepare(
				"SELECT id, package_id, status, sessions_remaining, purchased_at, expires_at FROM %i WHERE client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) ORDER BY id", array_merge( [ DbTables::client_packages() ], $ids )
			) );
			foreach ( (array) $packs as $p ) {
				$items[] = self::item( 'gather-grove-booking-memberships', __( 'Memberships and class packs', 'gather-grove-booking' ), 'pack-' . $p->id, [
					__( 'What', 'gather-grove-booking' )          => get_the_title( (int) $p->package_id ),
					__( 'Status', 'gather-grove-booking' )        => $p->status,
					__( 'Classes left', 'gather-grove-booking' )  => (string) $p->sessions_remaining,
					__( 'Bought', 'gather-grove-booking' )        => (string) $p->purchased_at,
					__( 'Expires', 'gather-grove-booking' )       => (string) $p->expires_at,
				] );
			}

			$credit = $wpdb->get_results( $wpdb->prepare( "SELECT id, studio_credit_balance FROM %i WHERE id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) AND studio_credit_balance <> 0", array_merge( [ DbTables::clients() ], $ids ) ) );
			foreach ( (array) $credit as $cr ) {
				$items[] = self::item( 'gather-grove-booking-memberships', __( 'Memberships and class packs', 'gather-grove-booking' ), 'credit-' . $cr->id, [
					__( 'Studio credit', 'gather-grove-booking' ) => CurrencyHelper::site( (float) $cr->studio_credit_balance ),
				] );
			}

			$money = $wpdb->get_results( $wpdb->prepare(
				"SELECT id, type, amount, currency, description, created_at FROM %i WHERE client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) ORDER BY id", array_merge( [ DbTables::transactions() ], $ids )
			) );
			foreach ( (array) $money as $t ) {
				$items[] = self::item( 'gather-grove-booking-payments', __( 'Payments and invoices', 'gather-grove-booking' ), 'payment-' . $t->id, [
					__( 'Date', 'gather-grove-booking' )   => (string) $t->created_at,
					__( 'Amount', 'gather-grove-booking' ) => CurrencyHelper::format( (float) $t->amount, (string) $t->currency ),
					__( 'For', 'gather-grove-booking' )    => '' !== (string) $t->description ? (string) $t->description : (string) $t->type,
				] );
			}

			foreach ( self::invoice_ids( $ids ) as $invoice_id ) {
				$items[] = self::item( 'gather-grove-booking-payments', __( 'Payments and invoices', 'gather-grove-booking' ), 'invoice-' . $invoice_id, [
					__( 'Invoice', 'gather-grove-booking' ) => get_the_title( $invoice_id ),
					__( 'Date', 'gather-grove-booking' )    => (string) get_post_field( 'post_date_gmt', $invoice_id ),
					__( 'Amount', 'gather-grove-booking' )  => CurrencyHelper::site( (float) get_post_meta( $invoice_id, 'gg_invoice_amount', true ) ),
					__( 'For', 'gather-grove-booking' )     => (string) get_post_field( 'post_content', $invoice_id ),
				] );
			}

			$waivers = $wpdb->get_results( $wpdb->prepare( "SELECT id, waiver_id, signed_at FROM %i WHERE client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) ORDER BY id", array_merge( [ DbTables::waiver_signatures() ], $ids ) ) );
			foreach ( (array) $waivers as $w ) {
				$items[] = self::item( 'gather-grove-booking-waivers', __( 'Waivers signed', 'gather-grove-booking' ), 'waiver-' . $w->id, [
					__( 'Waiver', 'gather-grove-booking' ) => get_the_title( (int) $w->waiver_id ),
					__( 'Signed', 'gather-grove-booking' ) => (string) $w->signed_at,
				] );
			}

			// Optional permissions (rule 247): every answer, with when.
			$opt = $wpdb->get_results( $wpdb->prepare( "SELECT id, consent_id, version, answer, created_at FROM %i WHERE client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) ORDER BY id", array_merge( [ DbTables::opt_consent_answers() ], $ids ) ) );
			foreach ( (array) $opt as $o ) {
				$items[] = self::item( 'gather-grove-booking-permissions', __( 'Permissions', 'gather-grove-booking' ), 'permission-' . $o->id, [
					__( 'Permission', 'gather-grove-booking' ) => get_the_title( (int) $o->consent_id ),
					__( 'Version', 'gather-grove-booking' )    => (string) $o->version,
					__( 'Answer', 'gather-grove-booking' )     => OptionalConsents::status_label( (string) $o->answer ),
					__( 'When', 'gather-grove-booking' )       => (string) $o->created_at,
				] );
			}

			$docs = $wpdb->get_results( $wpdb->prepare( "SELECT id, original_name, label, uploaded_at FROM %i WHERE client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) ORDER BY id", array_merge( [ DbTables::client_documents() ], $ids ) ) );
			foreach ( (array) $docs as $d ) {
				$items[] = self::item( 'gather-grove-booking-documents', __( 'Documents', 'gather-grove-booking' ), 'document-' . $d->id, [
					__( 'File', 'gather-grove-booking' )     => (string) $d->original_name,
					__( 'Label', 'gather-grove-booking' )    => (string) $d->label,
					__( 'Uploaded', 'gather-grove-booking' ) => (string) $d->uploaded_at,
				] );
			}
		}

		foreach ( self::log_rows( $emails, $user_id ) as $l ) {
			$items[] = self::item( 'gather-grove-booking-messages', __( 'Messages sent', 'gather-grove-booking' ), 'message-' . $l->id, [
				__( 'Sent', 'gather-grove-booking' )    => (string) $l->sent_at,
				__( 'Message', 'gather-grove-booking' ) => (string) $l->notification_type,
				__( 'To', 'gather-grove-booking' )      => (string) $l->recipient_email,
				__( 'Status', 'gather-grove-booking' )  => (string) $l->status,
			] );
		}
		// phpcs:enable

		return $items;
	}

	/**
	 * @param array<string, mixed> $fields label → value
	 * @return array<string, mixed>
	 */
	private static function item( string $group, string $label, string $id, array $fields ): array {
		$data = [];
		foreach ( $fields as $name => $value ) {
			$value = trim( (string) $value );
			if ( '' !== $value ) {
				$data[] = [ 'name' => (string) $name, 'value' => $value ];
			}
		}
		return [ 'group_id' => $group, 'group_label' => $label, 'item_id' => $id, 'data' => $data ];
	}

	/**
	 * @param int[] $ids
	 * @return int[]
	 */
	private static function invoice_ids( array $ids ): array {
		if ( [] === $ids || ! class_exists( InvoicePostType::class ) ) {
			return [];
		}
		return array_map( 'intval', (array) get_posts( [
			'post_type'      => InvoicePostType::POST_TYPE,
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'meta_query'     => [ [ 'key' => 'gg_invoice_client_id', 'value' => array_map( 'strval', $ids ), 'compare' => 'IN' ] ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		] ) );
	}

	/**
	 * @param string[] $emails
	 * @return list<object>
	 */
	private static function log_rows( array $emails, int $user_id ): array {
		global $wpdb;
		if ( [] === $emails && $user_id <= 0 ) {
			return [];
		}
		$rows = [];
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( [] !== $emails ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT id, recipient_email, notification_type, status, sent_at FROM %i WHERE LOWER(recipient_email) IN ( " . implode( ',', array_fill( 0, count( $emails ), '%s' ) ) . " ) ORDER BY id", array_merge( [ DbTables::notifications_log() ], $emails ) ) ) as $row ) {
				$rows[ (int) $row->id ] = $row;
			}
		}
		if ( $user_id > 0 ) {
			foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT id, recipient_email, notification_type, status, sent_at FROM %i WHERE recipient_user_id = %d ORDER BY id', DbTables::notifications_log(), $user_id ) ) as $row ) {
				$rows[ (int) $row->id ] = $row;
			}
		}
		// phpcs:enable
		ksort( $rows );
		return array_values( $rows );
	}

	// ---------------------------------------------------------------------
	// Erase
	// ---------------------------------------------------------------------

	/**
	 * `gather_grove/member/erase`.
	 *
	 * @param mixed $result
	 * @param mixed $who
	 * @param mixed $context
	 * @return array<string, mixed>
	 */
	public static function erase( $result, $who, $context = [] ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		$result = is_array( $result ) ? $result : [];
		try {
			[ $ids, $emails, $user_id ] = self::parse_who( $who );
			$outcome = self::erase_people( $ids, $emails, $user_id );
		} catch ( \Throwable $e ) {
			Logger::error( 'MemberPrivacy: erase failed', [ 'error' => $e->getMessage() ] );
			$outcome = [ 'removed' => 0, 'retained' => 0, 'messages' => [ __( 'Booking could not finish erasing this person. Try again, or contact support.', 'gather-grove-booking' ) ] ];
		}

		$result['items_removed']  = ! empty( $result['items_removed'] ) || $outcome['removed'] > 0;
		$result['items_retained'] = ! empty( $result['items_retained'] ) || $outcome['retained'] > 0;
		$result['messages']       = array_merge( (array) ( $result['messages'] ?? [] ), $outcome['messages'] );
		$result['done']           = false !== ( $result['done'] ?? true );
		return $result;
	}

	/**
	 * Does the work. Public for tests.
	 *
	 * @param int[]    $ids
	 * @param string[] $emails
	 * @return array{removed:int, retained:int, messages:string[]}
	 */
	public static function erase_people( array $ids, array $emails, int $user_id ): array {
		global $wpdb;
		$removed  = 0;
		$retained = 0;
		$messages = [];

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

		// Warn first: Booking does not cancel billing on its own.
		foreach ( $ids as $client_id ) {
			if ( [] !== MemberDeletionGuard::billing_rows( $client_id ) ) {
				$messages[] = __( 'This client still has an active membership or payment plan — cancel it in Booking first, or it will keep billing an anonymous customer. It was not cancelled.', 'gather-grove-booking' );
				break;
			}
		}
		foreach ( self::invoice_ids( $ids ) as $invoice_id ) {
			if ( InvoicePostType::STATUS_SENT === get_post_status( $invoice_id ) ) {
				$messages[] = __( 'This client has an unpaid invoice. It was kept, without their name, and can still be paid or voided in Booking.', 'gather-grove-booking' );
				break;
			}
		}

		if ( [] !== $ids ) {

			// Delete: documents (and their files) — through DocumentService.
			$docs = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " )", array_merge( [ DbTables::client_documents() ], $ids ) ) );
			foreach ( (array) $docs as $doc_id ) {
				if ( DocumentService::delete( (int) $doc_id ) ) {
					++$removed;
				}
			}
			// …and who opened them (rule 240): it names the files.
			$removed += DocumentAccessLog::erase_for_clients( $ids );

			// Delete: the waiver signatures' personal fields (who signed
			// stays as "a client signed version N on date", for liability).
			$removed += (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET ip_address = '', entry_uuid = NULL WHERE client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) AND ( ip_address <> '' OR entry_uuid IS NOT NULL )", array_merge( [ DbTables::waiver_signatures() ], $ids ) ) );
			$removed += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " )", array_merge( [ DbTables::waiver_reminders() ], $ids ) ) );
			// Optional permissions (rule 247): the answers are about the
			// person, so they go with them.
			$removed += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " )", array_merge( [ DbTables::opt_consent_answers() ], $ids ) ) );

			// Delete: waiver sign-ahead tokens (transients holding the client id).
			foreach ( $ids as $client_id ) {
				$names = (array) $wpdb->get_col( $wpdb->prepare(
					"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value = %s",
					$wpdb->esc_like( '_transient_gather_grove_waiver_sign_' ) . '%',
					(string) $client_id
				) );
				foreach ( $names as $name ) {
					if ( delete_transient( substr( (string) $name, strlen( '_transient_' ) ) ) ) {
						++$removed;
					}
				}
			}

			// Anonymize, keep: the books.
			$retained += (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET guest_name = '', guest_email = '', guest_phone = '', notes = '', cancellation_reason = '' WHERE client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) AND ( guest_name <> '' OR guest_email <> '' OR guest_phone <> '' OR notes <> '' OR cancellation_reason <> '' )", array_merge( [ DbTables::bookings() ], $ids ) ) );
			$retained += (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET notes = '', cancellation_reason = '' WHERE client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) AND ( notes <> '' OR cancellation_reason <> '' )", array_merge( [ DbTables::client_packages() ], $ids ) ) );
			$retained += (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET notes = '', cancellation_reason = '' WHERE client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) AND ( notes <> '' OR cancellation_reason <> '' )", array_merge( [ DbTables::enrollments() ], $ids ) ) );
			$removed  += (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET notes = '' WHERE client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) AND notes <> ''", array_merge( [ DbTables::attendance() ], $ids ) ) );
			$retained += (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET guest_email = '', guest_name = '' WHERE client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) AND ( guest_email <> '' OR guest_name <> '' )", array_merge( [ DbTables::waitlist() ], $ids ) ) );
			$retained += (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET customer_note = '', studio_note = '' WHERE ( client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) OR requested_by_client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) ) AND ( customer_note <> '' OR studio_note <> '' )", array_merge( [ DbTables::membership_requests() ], $ids, $ids ) ) );
			$retained += (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET note = '' WHERE client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) AND note <> ''", array_merge( [ DbTables::refund_requests() ], $ids ) ) );
			$retained += (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET recipient_email = '', recipient_name = '', gift_message = '' WHERE recipient_client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) AND ( recipient_email <> '' OR recipient_name <> '' OR gift_message <> '' )", array_merge( [ DbTables::gift_cards() ], $ids ) ) );
			$retained += (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET gift_message = '' WHERE purchaser_client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) AND gift_message <> ''", array_merge( [ DbTables::gift_cards() ], $ids ) ) );
			$retained += (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET email = '' WHERE client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) AND email <> ''", array_merge( [ DbTables::promo_redemptions() ], $ids ) ) );
			$retained += (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET email = '', name = '' WHERE client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " ) AND ( email <> '' OR name <> '' )", array_merge( [ DbTables::course_claims() ], $ids ) ) );

			// The client row itself: anonymized in place, unlinked, sealed.
			foreach ( $ids as $client_id ) {
				$photo = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT photo_id FROM %i WHERE id = %d', DbTables::clients(), $client_id ) );
				if ( $photo > 0 && wp_delete_attachment( $photo, true ) ) {
					++$removed;
				}
				$ok = $wpdb->update(
					DbTables::clients(),
					[
						'name'                    => self::ERASED_NAME,
						'email'                   => self::placeholder_email( $client_id ),
						'phone'                   => '',
						'date_of_birth'           => null,
						'birth_month'             => null,
						'birthday'                => null,
						'emergency_contact_name'  => '',
						'emergency_contact_phone' => '',
						'internal_notes'          => '',
						'internal_tags'           => '',
						'desk_notes'              => '',
						'desk_notes_updated_by'   => null,
						'desk_notes_updated_at'   => null,
						'guest_token'             => null,
						'custom_fields'           => null,
						'notification_prefs'      => null,
						'bio'                     => '',
						'photo_id'                => 0,
						'address_1'               => '',
						'address_2'               => '',
						'city'                    => '',
						'state'                   => '',
						'zip'                     => '',
						'country'                 => '',
						'marketing_opt_in'        => 0,
						'sms_opt_in'              => 0,
						'user_id'                 => null,
						'household_parent_id'     => null,
						'household_manager'       => 0,
						'member_deleted_at'       => current_time( 'mysql', true ),
					],
					[ 'id' => $client_id ]
				);
				if ( false !== $ok ) {
					++$retained;
				}
			}
		}

		// Addresses alone: invites to them, promo uses, notification log rows.
		if ( [] !== $emails ) {
			$removed += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE LOWER(email) IN ( " . implode( ',', array_fill( 0, count( $emails ), '%s' ) ) . " ) AND status <> 'accepted'", array_merge( [ DbTables::household_invites() ], $emails ) ) );
			$retained += (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET guest_name = '', guest_email = '', guest_phone = '' WHERE LOWER(guest_email) IN ( " . implode( ',', array_fill( 0, count( $emails ), '%s' ) ) . " )", array_merge( [ DbTables::bookings() ], $emails ) ) );
			$retained += (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET guest_name = '', guest_email = '' WHERE LOWER(guest_email) IN ( " . implode( ',', array_fill( 0, count( $emails ), '%s' ) ) . " )", array_merge( [ DbTables::waitlist() ], $emails ) ) );
			$removed += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE LOWER(recipient_email) IN ( " . implode( ',', array_fill( 0, count( $emails ), '%s' ) ) . " )", array_merge( [ DbTables::waiver_reminders() ], $emails ) ) );
		}
		foreach ( self::log_rows( $emails, $user_id ) as $l ) {
			$removed += (int) $wpdb->delete( DbTables::notifications_log(), [ 'id' => (int) $l->id ], [ '%d' ] );
		}
		if ( $user_id > 0 ) {
			$removed += (int) $wpdb->delete( DbTables::notifications(), [ 'recipient_user_id' => $user_id ], [ '%d' ] );
		}
		// phpcs:enable

		return [ 'removed' => $removed, 'retained' => $retained, 'messages' => $messages ];
	}

	/**
	 * An address that can never route or collide: `.invalid` is reserved
	 * (RFC 2606), and the id makes it unique.
	 */
	public static function placeholder_email( int $client_id ): string {
		return 'erased-client-' . $client_id . '@erased.invalid';
	}

	// ---------------------------------------------------------------------
	// After: the copies outside the site
	// ---------------------------------------------------------------------

	/**
	 * `gather_grove/member/erased`: clear the Stripe customers' details.
	 *
	 * @param mixed $who
	 * @param mixed $context
	 */
	public static function erased( $who, $context = [] ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
		try {
			[ $ids ] = self::parse_who( $who );
			$customers = self::stripe_customers( $ids );
			$key       = (string) SettingsManager::get( 'payments.stripe_secret_key', '' );
			if ( [] === $customers || '' === $key ) {
				return;
			}

			$stripe = new \Stripe\StripeClient( $key );
			foreach ( $customers as $customer ) {
				try {
					$stripe->customers->update( $customer, [
						'name'     => '',
						'email'    => '',
						'phone'    => '',
						'address'  => '',
						'shipping' => '',
					] );
				} catch ( \Throwable $e ) {
					Logger::error( 'MemberPrivacy: could not clear a Stripe customer', [ 'customer' => $customer, 'error' => $e->getMessage() ] );
					self::report_stripe_failure( $customer );
				}
			}
		} catch ( \Throwable $e ) {
			Logger::error( 'MemberPrivacy: Stripe step failed', [ 'error' => $e->getMessage() ] );
		}
	}

	/**
	 * Stripe customers of these client rows (the row's own and its
	 * memberships').
	 *
	 * @param int[] $ids
	 * @return string[]
	 */
	public static function stripe_customers( array $ids ): array {
		global $wpdb;
		if ( [] === $ids ) {
			return [];
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$own  = (array) $wpdb->get_col( $wpdb->prepare( "SELECT stripe_customer_id FROM %i WHERE id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " )", array_merge( [ DbTables::clients() ], $ids ) ) );
		$subs = (array) $wpdb->get_col( $wpdb->prepare( "SELECT stripe_customer_id FROM %i WHERE client_id IN ( " . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . " )", array_merge( [ DbTables::client_packages() ], $ids ) ) );
		// phpcs:enable
		$all = [];
		foreach ( array_merge( $own, $subs ) as $c ) {
			$c = trim( (string) $c );
			if ( str_starts_with( $c, 'cus_' ) ) {
				$all[] = $c;
			}
		}
		return array_values( array_unique( $all ) );
	}

	/** Core's privacy runner, by name (feature-detected). */
	public const CORE_PRIVACY = 'GatherGrove\\Core\\Identity\\MemberPrivacy';

	/**
	 * Tells the person running the erase. Core 0.88.0's `note()` puts the
	 * line on WordPress's request screen; an older core has no way to, so
	 * the customer is listed in PrivacyStripeNotice instead.
	 */
	private static function report_stripe_failure( string $customer ): void {
		$message = sprintf(
			/* translators: %s: a Stripe customer id */
			__( 'Stripe could not be updated: remove the name, email, phone and address from customer %s in your Stripe Dashboard.', 'gather-grove-booking' ),
			$customer
		);
		if ( class_exists( self::CORE_PRIVACY ) && method_exists( self::CORE_PRIVACY, 'note' ) ) {
			$core = self::CORE_PRIVACY;
			$core::note( $message );
			return;
		}
		self::record_stripe_failure( $customer );
	}

	private static function record_stripe_failure( string $customer ): void {
		$list   = self::stripe_failures();
		$list[] = $customer;
		update_option( self::STRIPE_FAILURES_OPTION, array_values( array_unique( $list ) ), false );
	}

	/**
	 * Stripe customers still holding an erased client's details.
	 *
	 * @return string[]
	 */
	public static function stripe_failures(): array {
		$list = get_option( self::STRIPE_FAILURES_OPTION, [] );
		return is_array( $list ) ? array_values( array_map( 'strval', $list ) ) : [];
	}

	public static function clear_stripe_failures(): void {
		delete_option( self::STRIPE_FAILURES_OPTION );
	}
}
