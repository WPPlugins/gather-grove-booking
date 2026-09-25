<?php
/**
 * Data-access model for the ggrove_invoice custom post type.
 *
 * No business logic lives here — that belongs in InvoiceService.
 * All finders return stdClass objects (or arrays of them) for consistency
 * with the custom-table models, even though invoices are stored as posts.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Models;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\PostTypes\InvoicePostType;
use GatherGrove\Booking\Utilities\RowCachePrimer;

final class Invoice {

	/**
	 * All custom post statuses for invoices.
	 *
	 * @var string[]
	 */
	private const VALID_STATUSES = [
		InvoicePostType::STATUS_DRAFT,
		InvoicePostType::STATUS_SENT,
		InvoicePostType::STATUS_PAID,
		InvoicePostType::STATUS_EXPIRED,
		InvoicePostType::STATUS_VOID,
		InvoicePostType::STATUS_SEND_FAILED,
	];

	/**
	 * Meta keys stored on each ggrove_invoice post.
	 *
	 * @var string[]
	 */
	private const META_KEYS = [
		'gg_invoice_number',
		'gg_invoice_amount',
		'gg_invoice_client_id',
		'gg_invoice_stripe_price_id',
		'gg_invoice_stripe_link_id',
		'gg_invoice_stripe_link_url',
		'gg_invoice_linked_type',
		'gg_invoice_linked_id',
		'gg_invoice_expires_at',
		'gg_invoice_sent_at',
		'gg_invoice_paid_at',
	];

	// ---------------------------------------------------------------------------
	// Lookups
	// ---------------------------------------------------------------------------

	/**
	 * Returns a single invoice by post ID, or null if not found / wrong type.
	 *
	 * @param int $invoice_id  Post ID.
	 * @return object|null  stdClass with post fields + all meta merged in.
	 */
	public static function find( int $invoice_id ): ?object {
		if ( $invoice_id <= 0 ) {
			return null;
		}

		$post = get_post( $invoice_id );

		if ( ! $post || InvoicePostType::POST_TYPE !== $post->post_type ) {
			return null;
		}

		return self::hydrate( $post );
	}

	/**
	 * Finds an invoice by its Stripe Payment Link ID.
	 *
	 * @param string $stripe_link_id  Stripe Payment Link ID (plink_...).
	 * @return object|null
	 */
	public static function find_by_stripe_link_id( string $stripe_link_id ): ?object {
		if ( '' === $stripe_link_id ) {
			return null;
		}

		$posts = get_posts( [
			'post_type'      => InvoicePostType::POST_TYPE,
			'post_status'    => self::VALID_STATUSES,
			'meta_key'       => 'gg_invoice_stripe_link_id',
			'meta_value'     => $stripe_link_id,
			'posts_per_page' => 1,
			'fields'         => 'ids',
		] );

		if ( empty( $posts ) ) {
			return null;
		}

		return self::find( (int) $posts[0] );
	}

	/**
	 * Finds an invoice by its invoice number string.
	 *
	 * @param string $invoice_number  e.g. INV-2026-0001.
	 * @return object|null
	 */
	public static function find_by_number( string $invoice_number ): ?object {
		$invoice_number = sanitize_text_field( $invoice_number );

		if ( '' === $invoice_number ) {
			return null;
		}

		$posts = get_posts( [
			'post_type'      => InvoicePostType::POST_TYPE,
			'post_status'    => self::VALID_STATUSES,
			'meta_key'       => 'gg_invoice_number',
			'meta_value'     => $invoice_number,
			'posts_per_page' => 1,
			'fields'         => 'ids',
		] );

		if ( empty( $posts ) ) {
			return null;
		}

		return self::find( (int) $posts[0] );
	}

	/**
	 * Returns all invoices for a given client (WP user ID).
	 *
	 * @param int    $client_id  WP user ID.
	 * @param string $status     Optional status filter (custom post status slug).
	 * @return object[]
	 */
	public static function find_by_client( int $client_id, string $status = '' ): array {
		if ( $client_id <= 0 ) {
			return [];
		}

		$args = [
			'post_type'      => InvoicePostType::POST_TYPE,
			'post_status'    => self::VALID_STATUSES,
			'meta_key'       => 'gg_invoice_client_id',
			'meta_value'     => $client_id,
			'meta_type'      => 'NUMERIC',
			'posts_per_page' => 200,
			'orderby'        => 'date',
			'order'          => 'DESC',
		];

		if ( '' !== $status && in_array( $status, self::VALID_STATUSES, true ) ) {
			$args['post_status'] = $status;
		}

		$posts = get_posts( $args );

		return array_map( [ self::class, 'hydrate' ], $posts );
	}

	/**
	 * Returns all sent (unpaid) invoices past their expiry date.
	 *
	 * @return object[]
	 */
	public static function find_expired_pending(): array {
		$now = gmdate( 'Y-m-d H:i:s' );

		$posts = get_posts( [
			'post_type'      => InvoicePostType::POST_TYPE,
			'post_status'    => InvoicePostType::STATUS_SENT,
			'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				[
					'key'     => 'gg_invoice_expires_at',
					'value'   => $now,
					'compare' => '<',
					'type'    => 'DATETIME',
				],
			],
			'posts_per_page' => 500,
			'fields'         => 'ids',
		] );

		if ( empty( $posts ) ) {
			return [];
		}

		return array_filter( array_map( [ self::class, 'find' ], array_map( 'intval', $posts ) ) );
	}

	/**
	 * Returns the live (non-terminal) invoices raised against one linked object.
	 *
	 * Used to retire an invoice when the thing it bills for goes away — see
	 * {@see \GatherGrove\Booking\Services\InvoiceService::void_for_booking()}.
	 * Terminal invoices are deliberately excluded: a paid invoice is history,
	 * not something to void.
	 *
	 * @param string $linked_type  'booking', 'package', or 'membership'.
	 * @param int    $linked_id    ID of the linked object.
	 * @return object[]
	 */
	public static function find_live_by_linked( string $linked_type, int $linked_id ): array {
		if ( '' === $linked_type || $linked_id <= 0 ) {
			return [];
		}

		$posts = get_posts( [
			'post_type'      => InvoicePostType::POST_TYPE,
			'post_status'    => [
				InvoicePostType::STATUS_DRAFT,
				InvoicePostType::STATUS_SENT,
				InvoicePostType::STATUS_SEND_FAILED,
			],
			'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				'relation' => 'AND',
				[
					'key'   => 'gg_invoice_linked_type',
					'value' => $linked_type,
				],
				[
					'key'   => 'gg_invoice_linked_id',
					'value' => $linked_id,
					'type'  => 'NUMERIC',
				],
			],
			'posts_per_page' => 50,
			'fields'         => 'ids',
		] );

		if ( empty( $posts ) ) {
			return [];
		}

		return array_values( array_filter( array_map( [ self::class, 'find' ], array_map( 'intval', $posts ) ) ) );
	}

	/**
	 * Returns paginated invoices for the admin list table.
	 *
	 * @param array $args {
	 *     @type string $status     Post status slug or 'any'.
	 *     @type int    $client_id  Filter by client WP user ID.
	 *     @type int    $per_page   Results per page.
	 *     @type int    $paged      Page number.
	 *     @type string $orderby    Column to sort by.
	 *     @type string $order      ASC or DESC.
	 *     @type string $search     Search term.
	 * }
	 * @return array{ items: object[], total: int }
	 */
	public static function query( array $args = [] ): array {
		global $wpdb;

		$defaults = [
			'status'    => 'any',
			'client_id' => 0,
			'per_page'  => 20,
			'paged'     => 1,
			'orderby'   => 'date',
			'order'     => 'DESC',
			'search'    => '',
		];

		$args = wp_parse_args( $args, $defaults );

		// Every filter is a bound flag inside one fixed statement (wp.org Round 12):
		//  - status: 'any' expands to the full VALID_STATUSES list; FIND_IN_SET()
		//    over a one-element list is plain equality (status slugs hold no commas).
		//  - client: the postmeta join is always present and %d = 0 switches the
		//    filter off (gg_invoice_client_id is registered single-valued).
		//  - search: '' switches the LIKE pair off.
		$status_list = 'any' === $args['status']
			? implode( ',', self::VALID_STATUSES )
			: (string) $args['status'];
		$client_id   = absint( $args['client_id'] );
		$search      = sanitize_text_field( (string) $args['search'] );
		$like        = '%' . $wpdb->esc_like( $search ) . '%';

		// Orderby whitelist: [ alias, column ] pairs bound as %i.%i.
		$orderby_map = [
			'date'  => [ 'p', 'post_date' ],
			'title' => [ 'p', 'post_title' ],
		];
		$orderby   = $orderby_map[ $args['orderby'] ] ?? $orderby_map['date'];
		$ascending = 'ASC' === strtoupper( (string) $args['order'] );

		// COUNT query.
		$total = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				 FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} pm_client
				   ON pm_client.post_id = p.ID
				   AND pm_client.meta_key = 'gg_invoice_client_id'
				 WHERE p.post_type = %s
				   AND FIND_IN_SET( p.post_status, %s )
				   AND ( %d = 0 OR pm_client.meta_value = %d )
				   AND ( %s = '' OR ( p.post_title LIKE %s OR p.post_content LIKE %s ) )",
				InvoicePostType::POST_TYPE,
				$status_list,
				$client_id,
				$client_id,
				$search,
				$like,
				$like
			)
		);

		// Paged items query.
		$per_page = max( 1, absint( $args['per_page'] ) );
		$offset   = max( 0, ( absint( $args['paged'] ) - 1 ) * $per_page );

		// The sort direction cannot be bound, so each direction is a complete
		// literal statement — identical but for the direction word.
		if ( $ascending ) {
			$posts = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.*
					 FROM {$wpdb->posts} p
					 LEFT JOIN {$wpdb->postmeta} pm_client
					   ON pm_client.post_id = p.ID
					   AND pm_client.meta_key = 'gg_invoice_client_id'
					 WHERE p.post_type = %s
					   AND FIND_IN_SET( p.post_status, %s )
					   AND ( %d = 0 OR pm_client.meta_value = %d )
					   AND ( %s = '' OR ( p.post_title LIKE %s OR p.post_content LIKE %s ) )
					 ORDER BY %i.%i ASC
					 LIMIT %d OFFSET %d",
					InvoicePostType::POST_TYPE,
					$status_list,
					$client_id,
					$client_id,
					$search,
					$like,
					$like,
					$orderby[0],
					$orderby[1],
					$per_page,
					$offset
				)
			);
		} else {
			$posts = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.*
					 FROM {$wpdb->posts} p
					 LEFT JOIN {$wpdb->postmeta} pm_client
					   ON pm_client.post_id = p.ID
					   AND pm_client.meta_key = 'gg_invoice_client_id'
					 WHERE p.post_type = %s
					   AND FIND_IN_SET( p.post_status, %s )
					   AND ( %d = 0 OR pm_client.meta_value = %d )
					   AND ( %s = '' OR ( p.post_title LIKE %s OR p.post_content LIKE %s ) )
					 ORDER BY %i.%i DESC
					 LIMIT %d OFFSET %d",
					InvoicePostType::POST_TYPE,
					$status_list,
					$client_id,
					$client_id,
					$search,
					$like,
					$like,
					$orderby[0],
					$orderby[1],
					$per_page,
					$offset
				)
			);
		}

		// One post + meta prime for the page: get_post() below is then a cache
		// hit and hydrate()'s META_KEYS reads cost nothing per row (they were
		// one meta-cache fill per invoice).
		RowCachePrimer::prime_posts( array_map( static fn( $row ): int => (int) $row->ID, $posts ?: [] ) );

		$items = array_map(
			static function ( $row ) {
				$post = get_post( (int) $row->ID );
				if ( ! $post instanceof \WP_Post ) {
					return null;
				}
				return self::hydrate( $post );
			},
			$posts ?: []
		);

		$items = array_values( array_filter( $items ) );

		return [
			'items' => $items,
			'total' => $total,
		];
	}

	// ---------------------------------------------------------------------------
	// Status helpers
	// ---------------------------------------------------------------------------

	/**
	 * "Enrollment #12: Course Title" for an invoice linked to an enrollment
	 * (1.187.0). An enrollment id is a gg_enrollments row, not a post, so the
	 * generic get_post( linked_id ) label would name an unrelated post.
	 *
	 * @param int  $enrollment_id gg_enrollments.id.
	 * @param bool $with_number   False for the client-facing course title alone.
	 */
	public static function enrollment_link_label( int $enrollment_id, bool $with_number = true ): string {
		global $wpdb;

		$class_id = (int) $wpdb->get_var(
			$wpdb->prepare( 'SELECT class_id FROM %i WHERE id = %d', DbTables::enrollments(), $enrollment_id )
		);
		$title = $class_id > 0 ? html_entity_decode( (string) get_the_title( $class_id ), ENT_QUOTES ) : '';

		if ( '' !== $title && ! $with_number ) {
			return $title;
		}
		if ( '' === $title ) {
			return sprintf(
				/* translators: %d: enrollment ID number */
				__( 'Enrollment #%d', 'gather-grove-booking' ),
				$enrollment_id
			);
		}

		return sprintf(
			/* translators: 1: enrollment ID number, 2: course (class) name */
			__( 'Enrollment #%1$d: %2$s', 'gather-grove-booking' ),
			$enrollment_id,
			$title
		);
	}

	/**
	 * Returns a human-readable label for the given invoice status slug.
	 *
	 * @param string $status  Custom post status slug.
	 * @return string
	 */
	public static function status_label( string $status ): string {
		$labels = [
			InvoicePostType::STATUS_DRAFT       => __( 'Draft', 'gather-grove-booking' ),
			InvoicePostType::STATUS_SENT        => __( 'Sent', 'gather-grove-booking' ),
			InvoicePostType::STATUS_PAID        => __( 'Paid', 'gather-grove-booking' ),
			InvoicePostType::STATUS_EXPIRED     => __( 'Expired', 'gather-grove-booking' ),
			InvoicePostType::STATUS_VOID        => __( 'Void', 'gather-grove-booking' ),
			InvoicePostType::STATUS_SEND_FAILED => __( 'Send Failed', 'gather-grove-booking' ),
		];

		return $labels[ $status ] ?? $status;
	}

	/**
	 * Returns true if the given status allows the invoice to be sent.
	 *
	 * @param string $status  Custom post status slug.
	 * @return bool
	 */
	public static function can_send( string $status ): bool {
		return in_array( $status, [
			InvoicePostType::STATUS_DRAFT,
			InvoicePostType::STATUS_SEND_FAILED,
		], true );
	}

	/**
	 * Returns true if the given status allows the invoice to be voided.
	 *
	 * @param string $status  Custom post status slug.
	 * @return bool
	 */
	public static function can_void( string $status ): bool {
		return in_array( $status, [
			InvoicePostType::STATUS_DRAFT,
			InvoicePostType::STATUS_SENT,
			InvoicePostType::STATUS_SEND_FAILED,
		], true );
	}

	/**
	 * Returns true if the given status means the invoice is terminal (no further action).
	 *
	 * @param string $status  Custom post status slug.
	 * @return bool
	 */
	public static function is_terminal( string $status ): bool {
		return in_array( $status, [
			InvoicePostType::STATUS_PAID,
			InvoicePostType::STATUS_EXPIRED,
			InvoicePostType::STATUS_VOID,
		], true );
	}

	// ---------------------------------------------------------------------------
	// Internal
	// ---------------------------------------------------------------------------

	/**
	 * Converts a WP_Post into a flat stdClass with all meta merged in.
	 *
	 * @param \WP_Post $post  The invoice post object.
	 * @return object  stdClass with: id, post_status, post_title, post_content,
	 *                 post_date, post_date_gmt, plus all gg_invoice_* meta keys
	 *                 (without the gg_invoice_ prefix on the property name would
	 *                 be confusing — we keep the full meta key as the property).
	 */
	private static function hydrate( \WP_Post $post ): object {
		$obj = (object) [
			'id'           => $post->ID,
			'post_status'  => $post->post_status,
			'post_title'   => $post->post_title,
			'post_content' => $post->post_content,
			'post_date'    => $post->post_date,
		];

		foreach ( self::META_KEYS as $key ) {
			$obj->$key = get_post_meta( $post->ID, $key, true );
		}

		// Cast numeric fields.
		$obj->gg_invoice_amount    = (float) ( $obj->gg_invoice_amount ?: 0 );
		$obj->gg_invoice_client_id = (int) ( $obj->gg_invoice_client_id ?: 0 );
		$obj->gg_invoice_linked_id = (int) ( $obj->gg_invoice_linked_id ?: 0 );

		return $obj;
	}
}
