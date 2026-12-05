<?php
/**
 * Registers the ggrove_class custom post type.
 *
 * The ggrove_class CPT is the master class definition. Individual occurrences are
 * pre-generated into the gg_sessions table by the cron engine.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\PostTypes;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\ClassColorHelper;
use GatherGrove\Booking\Utilities\Logger;

final class ClassPostType {

	public const POST_TYPE = 'ggrove_class';

	/**
	 * Registers hooks. Called by Plugin::init().
	 */
	public function init(): void {
		add_action( 'init', [ $this, 'register' ], 10 );

		// Remove WordPress empty title check — we use our own title field in the meta box.
		add_filter( 'wp_insert_post_empty_content', [ $this, 'allow_empty_title' ], 10, 2 );

		// Lifecycle hooks — keep sessions in sync when a class is trashed,
		// restored, or permanently deleted from WP Admin.
		add_action( 'wp_trash_post',     [ $this, 'on_class_trashed' ] );
		add_action( 'untrashed_post',    [ $this, 'on_class_untrashed' ] );
		add_action( 'before_delete_post', [ $this, 'on_class_deleted' ] );

		// Renders the deferred restore notice queued by on_class_untrashed().
		add_action( 'admin_notices', [ $this, 'maybe_show_restore_notice' ] );

		// Custom columns in the list table.
		add_filter( 'manage_ggrove_class_posts_columns',        [ $this, 'add_custom_columns' ] );
		add_action( 'manage_ggrove_class_posts_custom_column',  [ $this, 'render_custom_column' ], 10, 2 );

		// Private-listing filter on public archives (v0.7.63). Excludes
		// gg_class_is_private=1 from the ggrove_class CPT archive and its three
		// taxonomy archives (type/category/level). Admin queries are untouched.
		add_action( 'pre_get_posts', [ $this, 'filter_private_from_public_archives' ] );

		// …and from every Elementor-built class listing (Loop Grid, Posts),
		// which runs its own query (1.276.1). A no-op without Elementor.
		add_filter( 'elementor/query/query_args', [ $this, 'filter_private_from_elementor_queries' ], 20 );

		// Admin list-table "Private" label after the title (v0.7.63).
		add_filter( 'display_post_states', [ $this, 'add_private_post_state' ], 10, 2 );
	}

	// ---------------------------------------------------------------------------
	// Private-listing filter (v0.7.63)
	// ---------------------------------------------------------------------------

	/**
	 * Excludes classes flagged gg_class_is_private=1 from public archive and
	 * taxonomy-archive queries. Direct URL access (is_singular) is unaffected.
	 * Admin and non-main queries are untouched so list tables, widgets, and
	 * REST endpoints with their own meta_query stay consistent.
	 */
	public function filter_private_from_public_archives( \WP_Query $query ): void {
		if ( is_admin() || ! $query->is_main_query() ) {
			return;
		}

		$applies = $query->is_post_type_archive( self::POST_TYPE )
			|| $query->is_tax( [ 'ggrove_class_type', 'ggrove_class_category', 'ggrove_class_level' ] );

		if ( ! $applies ) {
			return;
		}

		$existing_meta = $query->get( 'meta_query' );
		$existing_meta = is_array( $existing_meta ) ? $existing_meta : [];

		$existing_meta[] = self::not_private_clause();

		$query->set( 'meta_query', $existing_meta );
	}

	/**
	 * Keeps private classes out of Elementor class listings (rule 128,
	 * 1.276.1).
	 *
	 * 🐛 HVIA 2026-11-02: a private pop-up class was hidden from the calendar
	 * but listed on /classes/, an Elementor Theme Builder archive whose Loop
	 * Grid runs its own WP_Query — filter_private_from_public_archives() only
	 * sees the main query. Every Elementor Posts / Loop query passes through
	 * `elementor/query/query_args`. It runs on admin-ajax too (load more,
	 * taxonomy filter), only real wp-admin screens are skipped. A grid the
	 * studio filled by hand (`post__in`) is left alone, as the Class Card
	 * widget shows the one class it was given.
	 *
	 * @param mixed $args WP_Query args.
	 * @return mixed
	 */
	public function filter_private_from_elementor_queries( $args ) {
		if ( ! is_array( $args ) || ( is_admin() && ! wp_doing_ajax() ) ) {
			return $args;
		}

		$types = (array) ( $args['post_type'] ?? [] );
		if ( ! in_array( self::POST_TYPE, $types, true ) && ! in_array( 'any', $types, true ) ) {
			return $args;
		}

		if ( ! empty( $args['post__in'] ) ) {
			return $args;
		}

		$meta               = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? $args['meta_query'] : [];
		$meta[]             = self::not_private_clause();
		$args['meta_query'] = $meta; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query

		return $args;
	}

	/**
	 * The meta_query clause "not a private class": no flag, or a flag other
	 * than '1'.
	 *
	 * @return array<string, mixed>
	 */
	private static function not_private_clause(): array {
		return [
			'relation' => 'OR',
			[
				'key'     => 'gg_class_is_private',
				'compare' => 'NOT EXISTS',
			],
			[
				'key'     => 'gg_class_is_private',
				'value'   => '1',
				'compare' => '!=',
			],
		];
	}

	/**
	 * Surfaces a "Private" badge after the title in the Classes admin list
	 * table when gg_class_is_private=1. Same surface WP uses for "Draft",
	 * "Pending", "Password protected" etc.
	 *
	 * @param array<int|string, string> $post_states
	 * @return array<int|string, string>
	 */
	public function add_private_post_state( array $post_states, \WP_Post $post ): array {
		if ( self::POST_TYPE !== $post->post_type ) {
			return $post_states;
		}

		if ( '1' === (string) get_post_meta( $post->ID, 'gg_class_is_private', true ) ) {
			$post_states['gg_private'] = esc_html__( 'Private', 'gather-grove-booking' );
		}

		return $post_states;
	}

	// ---------------------------------------------------------------------------
	// List table columns
	// ---------------------------------------------------------------------------

	/**
	 * Inserts a Color column after the Title column.
	 *
	 * @param array $columns Existing columns.
	 * @return array Modified columns.
	 */
	public function add_custom_columns( array $columns ): array {
		$new = [];
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'title' === $key ) {
				$new['gg_class_color'] = esc_html__( 'Color', 'gather-grove-booking' );
			}
		}
		return $new;
	}

	/**
	 * Renders a swatch + hex code for the Color column.
	 *
	 * Shows the resolved color via ClassColorHelper so inherited category colors
	 * surface correctly. A subtle "(inherited)" hint is appended when the class
	 * itself has no override set (or has the 'inherit' sentinel).
	 *
	 * @param string $column  Column name.
	 * @param int    $post_id Post ID.
	 */
	public function render_custom_column( string $column, int $post_id ): void {
		if ( 'gg_class_color' !== $column ) {
			return;
		}

		$override    = (string) get_post_meta( $post_id, 'gg_class_color', true );
		$has_override = '' !== $override && 'inherit' !== $override && sanitize_hex_color( $override );
		$resolved    = ClassColorHelper::resolve( $post_id );

		// Stack the swatch + hex code on the first line and the "(inherited)"
		// hint on a second line so the cell stays inside its column. The
		// previous inline-flex layout overflowed into the Class Categories
		// column on narrow viewports.
		$swatch_title = $has_override
			? __( 'Class color override', 'gather-grove-booking' )
			: __( 'Inherited from category', 'gather-grove-booking' );

		printf(
			'<span class="gg-booking-class-color-cell" style="display:flex;flex-direction:column;align-items:flex-start;gap:2px;line-height:1.3;">'
				. '<span style="display:inline-flex;align-items:center;gap:6px;">'
					. '<span aria-hidden="true" title="%3$s" style="display:inline-block;width:16px;height:16px;border-radius:3px;border:1px solid #c3c4c7;background:%1$s;flex-shrink:0;"></span>'
					. '<code style="background:transparent;padding:0;font-size:12px;">%2$s</code>'
				. '</span>',
			esc_attr( $resolved ),
			esc_html( strtoupper( $resolved ) ),
			esc_attr( $swatch_title )
		);

		if ( ! $has_override ) {
			echo '<span style="color:#777;font-size:11px;">'
				. esc_html__( '(inherited)', 'gather-grove-booking' )
				. '</span>';
		}

		echo '</span>';
	}

	/**
	 * Registers the post type and all associated meta fields.
	 */
	public function register(): void {
		register_post_type(
			self::POST_TYPE,
			[
				'labels'              => $this->labels(),
				'public'              => true,
				'show_in_menu'        => false,
				'show_in_rest'        => true,
				'has_archive'         => true,
				'supports'            => [ 'title', 'thumbnail', 'custom-fields' ],
				'menu_icon'           => 'dashicons-calendar-alt',
				'rewrite'             => [
					'slug'       => 'classes',
					'with_front' => false,
				],
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
				// Rule 169: one GG cap owns editing, not core edit_posts.
				'capabilities'        => \GatherGrove\Booking\Capabilities::post_type_capabilities( self::POST_TYPE ),
			]
		);

		$this->register_meta();
	}

	// ---------------------------------------------------------------------------
	// Lifecycle handlers
	// ---------------------------------------------------------------------------

	/**
	 * Archives future scheduled sessions when a ggrove_class post is moved to trash.
	 *
	 * For each affected session: runs SessionService::cancel_session() with
	 * final_status 'archived' (so it disappears from the default Sessions
	 * admin view but remains queryable via the Show Archived toggle) — every
	 * booking is retired and refunded, the waitlist closed, and clients,
	 * instructors and the waitlist emailed (rule 172). The class
	 * itself is also flipped to 'archived' so the session generator stops
	 * producing occurrences.
	 *
	 * Note: the distinction is intentional — sessions become 'archived'
	 * (a session-level housekeeping state), but bookings on those sessions are
	 * still 'cancelled' (the booking-level outcome the client experiences).
	 *
	 * Past sessions are intentionally left alone — they represent attendance
	 * history that must remain immutable.
	 *
	 * @param int $post_id The post being trashed.
	 */
	public function on_class_trashed( int $post_id ): void {
		if ( get_post_type( $post_id ) !== self::POST_TYPE ) {
			return;
		}

		// Mark the class archived so the session generator stops creating new
		// occurrences while the class sits in the trash.
		update_post_meta( $post_id, 'gg_class_status', 'archived' );

		global $wpdb;
		$sessions_t = DbTables::sessions();

		// Find every future scheduled session for this class.
		$session_ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM %i
				 WHERE class_id = %d
				   AND status = %s
				   AND start_datetime > UTC_TIMESTAMP()",
				$sessions_t,
				$post_id,
				'scheduled'
			)
		);

		$session_ids = array_values( array_filter( array_map( 'absint', (array) $session_ids ) ) );

		if ( empty( $session_ids ) ) {
			Logger::info(
				'Class trashed — no future sessions to cancel',
				[ 'class_id' => $post_id ]
			);
			return;
		}

		$reason  = __( 'Class was removed.', 'gather-grove-booking' );
		$service = new \GatherGrove\Booking\Services\SessionService();

		// Each session through the canonical cancel (rule 172) — refunds,
		// credit, packs, waitlist, sub requests, then the mail — with the
		// session left `archived` (housekeeping state) rather than
		// `cancelled`. Clients hear per session; the teaching team and the
		// waitlist get ONE digest for the whole class.
		$results = [];
		foreach ( $session_ids as $session_id ) {
			$one = $service->cancel_session( $session_id, $reason, [
				'source'       => 'class_removed',
				'final_status' => 'archived',
				'notify'       => [ 'clients' => true, 'instructors' => false, 'waitlist' => false ],
			] );
			if ( $one['cancelled'] ) {
				$results[] = $one;
			}
		}

		if ( [] !== $results ) {
			\GatherGrove\Booking\Services\SessionCancelNotifier::notify_instructors( $results, $reason, (int) get_current_user_id() );
			\GatherGrove\Booking\Services\SessionCancelNotifier::notify_waitlist( $results, $reason );
		}

		Logger::info(
			'Class trashed — sessions archived, bookings cancelled',
			[
				'class_id'           => $post_id,
				'sessions_archived'  => count( $results ),
				'bookings_cancelled' => array_sum( array_map( static fn( array $r ): int => count( $r['bookings'] ), $results ) ),
			]
		);
	}

	/**
	 * Handles a ggrove_class post being restored from the trash.
	 *
	 * The class is flipped to 'paused' (not 'active') so an admin must
	 * explicitly reactivate it before the session generator resumes producing
	 * new occurrences. Cancelled sessions are NOT auto-restored — clients have
	 * already been notified that their bookings were cancelled, and silently
	 * un-cancelling those would be confusing.
	 *
	 * @param int $post_id The post being restored.
	 */
	public function on_class_untrashed( int $post_id ): void {
		if ( get_post_type( $post_id ) !== self::POST_TYPE ) {
			return;
		}

		update_post_meta( $post_id, 'gg_class_status', 'paused' );

		$class    = get_post( $post_id );
		$edit_url = get_edit_post_link( $post_id );

		// Stash the notice payload in a transient keyed to the current user so
		// it survives the post-action redirect and renders on the next request.
		set_transient(
			'gather_grove_class_restored_notice_' . get_current_user_id(),
			[
				'class_name' => $class ? $class->post_title : '',
				'edit_url'   => $edit_url ?: admin_url( 'edit.php?post_type=ggrove_class' ),
			],
			60
		);

		Logger::info(
			'Class restored from trash — set to paused',
			[ 'class_id' => $post_id ]
		);
	}

	/**
	 * Renders the deferred restore notice queued by on_class_untrashed().
	 *
	 * The untrashed_post hook fires during a redirect, so any admin_notices
	 * action registered inside it never reaches the next page load. We stash
	 * the payload in a per-user transient and consume it here.
	 */
	public function maybe_show_restore_notice(): void {
		$user_id = get_current_user_id();
		$notice  = get_transient( 'gather_grove_class_restored_notice_' . $user_id );

		if ( ! $notice ) {
			return;
		}

		delete_transient( 'gather_grove_class_restored_notice_' . $user_id );

		$class_name = $notice['class_name'];
		$edit_url   = $notice['edit_url'];

		echo '<div class="notice notice-warning is-dismissible"><p>';
		printf(
			wp_kses(
				/* translators: 1: class name, 2: edit class URL */
				__(
					'<strong>"%1$s"</strong> has been restored but sessions were not automatically restored. Set the class status to <strong>Active</strong> to generate new sessions going forward. <a href="%2$s">Edit Class →</a>',
					'gather-grove-booking'
				),
				[ 'strong' => [], 'a' => [ 'href' => [] ] ]
			),
			esc_html( $class_name ),
			esc_url( $edit_url )
		);
		echo '</p></div>';
	}

	/**
	 * Handles permanent deletion of a ggrove_class post.
	 *
	 * All sessions for the class are flipped to 'archived' so they disappear
	 * from active listings, but rows in {prefix}gg_bookings are deliberately
	 * left untouched — booking records are financial history and must never
	 * be deleted alongside the parent post.
	 *
	 * @param int $post_id The post being deleted.
	 */
	public function on_class_deleted( int $post_id ): void {
		if ( get_post_type( $post_id ) !== self::POST_TYPE ) {
			return;
		}

		global $wpdb;
		$sessions_t = DbTables::sessions();

		$wpdb->update(
			$sessions_t,
			[ 'status' => 'archived' ],
			[ 'class_id' => $post_id ],
			[ '%s' ],
			[ '%d' ]
		);

		Logger::info(
			'Class permanently deleted — sessions archived; bookings preserved',
			[ 'class_id' => $post_id ]
		);
	}

	// ---------------------------------------------------------------------------
	// Private helpers
	// ---------------------------------------------------------------------------

	private function labels(): array {
		return [
			'name'                  => esc_html_x( 'Classes', 'post type general name', 'gather-grove-booking' ),
			'singular_name'         => esc_html_x( 'Class', 'post type singular name', 'gather-grove-booking' ),
			'add_new'               => esc_html__( 'Add New', 'gather-grove-booking' ),
			'add_new_item'          => esc_html__( 'Add New Class', 'gather-grove-booking' ),
			'edit_item'             => esc_html__( 'Edit Class', 'gather-grove-booking' ),
			'new_item'              => esc_html__( 'New Class', 'gather-grove-booking' ),
			'view_item'             => esc_html__( 'View Class', 'gather-grove-booking' ),
			'search_items'          => esc_html__( 'Search Classes', 'gather-grove-booking' ),
			'not_found'             => esc_html__( 'No classes found.', 'gather-grove-booking' ),
			'not_found_in_trash'    => esc_html__( 'No classes found in Trash.', 'gather-grove-booking' ),
			'all_items'             => esc_html__( 'All Classes', 'gather-grove-booking' ),
			'menu_name'             => esc_html__( 'Classes', 'gather-grove-booking' ),
			'name_admin_bar'        => esc_html__( 'Class', 'gather-grove-booking' ),
		];
	}

	private function register_meta(): void {
		$post_type  = self::POST_TYPE;
		$auth_cb    = [ $this, 'auth_callback' ];
		$common     = [
			'single'       => true,
			'show_in_rest' => true,
			'auth_callback' => $auth_cb,
		];

		register_post_meta( $post_type, 'gg_class_description', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Public class description. Shown on the class page and in the Class Description dynamic tag.', 'gather-grove-booking' ),
			// Rich text (wp_editor, v1.24.0) — keep safe HTML; sanitize_textarea_field
			// stripped it on every save and reverted to plain text. v1.25.0 fix.
			'sanitize_callback' => 'wp_kses_post',
		] ) );

		register_post_meta( $post_type, 'gg_class_capacity', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Maximum seats per session.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_class_min_enrollment', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Minimum enrollments required to run the session. 0 = no minimum.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_class_duration_minutes', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Class duration in minutes.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_class_price_dropin', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Drop-in price as a decimal string.', 'gather-grove-booking' ),
			'sanitize_callback' => [ $this, 'sanitize_price' ],
		] ) );

		register_post_meta( $post_type, 'gg_class_price_guest', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Guest price as a decimal string.', 'gather-grove-booking' ),
			'sanitize_callback' => [ $this, 'sanitize_price' ],
		] ) );

		// Sliding scale (rule 135, 1.259.0). Suggested amount: blank = fall
		// back to the drop-in / course price at read time (ClassPrice::
		// suggested()), so blank must survive sanitising — a "0.00" would read
		// as a deliberate $0 suggestion. Note: plain text, {min} / {max} /
		// {suggested} filled in at render (SlidingBand::note_text()).
		register_post_meta( $post_type, 'gg_class_pwyw_suggested', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Sliding scale: the suggested amount as a decimal string; empty = the drop-in (or course) price.', 'gather-grove-booking' ),
			'sanitize_callback' => [ $this, 'sanitize_optional_price' ],
		] ) );

		register_post_meta( $post_type, 'gg_class_pwyw_note', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Sliding scale: the note shown under the amount; empty = the default wording.', 'gather-grove-booking' ),
			'sanitize_callback' => 'sanitize_textarea_field',
		] ) );

		register_post_meta( $post_type, 'gg_class_location_id', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Post ID of the associated location.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_class_instructor_id', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Post ID of the primary (lead) instructor.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		// Team Teaching (co-instructors). JSON-encoded array of ggrove_instructor
		// post IDs — the class-level default co-instructor team. Stored as a
		// JSON string (not a serialized array, not REST-exposed) like
		// gg_class_schedule_blocks; read via SessionInstructors::class_co_ids().
		register_post_meta( $post_type, 'gg_class_co_instructor_ids', array_merge( $common, [
			'show_in_rest'      => false,
			'type'              => 'string',
			'description'       => __( 'JSON array of co-instructor post IDs (Team Teaching).', 'gather-grove-booking' ),
			'sanitize_callback' => 'sanitize_text_field',
		] ) );

		register_post_meta( $post_type, 'gg_class_color', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Hex color string for calendar display.', 'gather-grove-booking' ),
			'sanitize_callback' => 'sanitize_hex_color',
		] ) );

		register_post_meta( $post_type, 'gg_class_is_virtual', array_merge( $common, [
			'type'              => 'boolean',
			'description'       => __( 'Whether the class is held virtually.', 'gather-grove-booking' ),
			'sanitize_callback' => 'rest_sanitize_boolean',
		] ) );

		register_post_meta( $post_type, 'gg_class_recurrence_rule', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Recurrence rule JSON (freq, byday, byhour, byminute, duration_minutes, until).', 'gather-grove-booking' ),
			'sanitize_callback' => [ $this, 'sanitize_recurrence_rule' ],
		] ) );

		register_post_meta( $post_type, 'gg_class_session_horizon', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Days ahead to pre-generate sessions. Default 180.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_class_status', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Class status: active, paused, or archived.', 'gather-grove-booking' ),
			'sanitize_callback' => [ $this, 'sanitize_class_status' ],
		] ) );

		// ── Class mode + enrollment-only fields ──────────────────────────────
		// gg_class_mode = 'dropin' (default) or 'enrollment'. Drop-in classes
		// use schedule blocks; enrollment classes use the course design fields
		// below.
		register_post_meta( $post_type, 'gg_class_mode', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Class mode: dropin (default) or enrollment.', 'gather-grove-booking' ),
			'sanitize_callback' => [ $this, 'sanitize_class_mode' ],
		] ) );

		register_post_meta( $post_type, 'gg_class_total_sessions', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Number of sessions in the enrollment course.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_class_course_price', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Total price for the enrollment course (one charge).', 'gather-grove-booking' ),
			'sanitize_callback' => [ $this, 'sanitize_price' ],
		] ) );

		register_post_meta( $post_type, 'gg_class_is_open_enrollment', array_merge( $common, [
			'type'              => 'boolean',
			'description'       => __( 'When true, clients can enroll mid-course.', 'gather-grove-booking' ),
			'sanitize_callback' => 'rest_sanitize_boolean',
		] ) );

		register_post_meta( $post_type, 'gg_class_cancellation_refund_policy', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Refund policy on enrollment cancellation: full, prorated, or none.', 'gather-grove-booking' ),
			'sanitize_callback' => [ $this, 'sanitize_refund_policy' ],
		] ) );

		// Per-class refund terms (rule 184). Strings: '' = the studio's.
		// RefundTerms is the only reader; ClassMetaBox the writer.
		register_post_meta( $post_type, 'gg_class_refund_terms_override', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( "'1' when this class has its own refund terms.", 'gather-grove-booking' ),
			'sanitize_callback' => static fn ( $v ): string => '1' === (string) $v ? '1' : '',
		] ) );
		register_post_meta( $post_type, 'gg_class_refund_window_hours', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( "This class's cancellation window in hours ('' = the studio's).", 'gather-grove-booking' ),
			'sanitize_callback' => static fn ( $v ): string => '' !== trim( (string) $v ) && is_numeric( $v ) ? (string) absint( $v ) : '',
		] ) );
		register_post_meta( $post_type, 'gg_class_refund_to', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( "Where a cancel's money goes: credit, card or choice ('' = the studio's).", 'gather-grove-booking' ),
			'sanitize_callback' => static fn ( $v ): string => in_array( (string) $v, [ 'credit', 'card', 'choice' ], true ) ? (string) $v : '',
		] ) );
		register_post_meta( $post_type, 'gg_class_late_cancel_fee_percent', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( "Late-cancel fee percent 0-100 ('' = the studio's; 0 = nothing back).", 'gather-grove-booking' ),
			'sanitize_callback' => static fn ( $v ): string => '' !== trim( (string) $v ) && is_numeric( $v ) ? (string) max( 0, min( 100, (int) round( (float) $v ) ) ) : '',
		] ) );

		// Registration-close override (per-class). See RegistrationWindow.
		register_post_meta( $post_type, 'gg_class_registration_close_mode', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Registration close mode: inherit, relative, or absolute.', 'gather-grove-booking' ),
			'sanitize_callback' => static function ( $v ) {
				return in_array( $v, [ 'relative', 'absolute' ], true ) ? $v : 'inherit';
			},
		] ) );

		register_post_meta( $post_type, 'gg_class_registration_close_value', array_merge( $common, [
			'type'              => 'integer',
			'description'       => __( 'Relative registration-close amount (with unit) before the anchor.', 'gather-grove-booking' ),
			'sanitize_callback' => 'absint',
		] ) );

		register_post_meta( $post_type, 'gg_class_registration_close_unit', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Relative registration-close unit: minutes, hours, or days.', 'gather-grove-booking' ),
			'sanitize_callback' => static function ( $v ) {
				return in_array( $v, [ 'minutes', 'hours', 'days' ], true ) ? $v : 'hours';
			},
		] ) );

		register_post_meta( $post_type, 'gg_class_registration_close_datetime', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Absolute registration-close datetime (site timezone).', 'gather-grove-booking' ),
			'sanitize_callback' => 'sanitize_text_field',
		] ) );

		register_post_meta( $post_type, 'gg_class_allow_dropin_alongside_enrollment', array_merge( $common, [
			'type'              => 'boolean',
			'description'       => __( 'When true, drop-in bookings are allowed alongside enrollments on the same sessions.', 'gather-grove-booking' ),
			'sanitize_callback' => 'rest_sanitize_boolean',
		] ) );

		register_post_meta( $post_type, 'gg_class_course_recurrence', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Course recurrence JSON (freq, byday, byhour, byminute, duration_minutes, until).', 'gather-grove-booking' ),
			'sanitize_callback' => [ $this, 'sanitize_recurrence_rule' ],
		] ) );

		register_post_meta( $post_type, 'gg_class_course_start_date', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Y-m-d course start date.', 'gather-grove-booking' ),
			'sanitize_callback' => 'sanitize_text_field',
		] ) );

		register_post_meta( $post_type, 'gg_class_course_schedule_style', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'Enrollment scheduling style: "recurring" (rrule-driven) or "custom" (explicit per-session dates).', 'gather-grove-booking' ),
			'sanitize_callback' => static function ( $value ): string {
				$value = is_string( $value ) ? $value : '';
				return in_array( $value, [ 'recurring', 'custom' ], true ) ? $value : 'recurring';
			},
		] ) );

		register_post_meta( $post_type, 'gg_class_course_custom_dates', array_merge( $common, [
			'type'              => 'string',
			'description'       => __( 'JSON array of explicit custom course dates: [{date, start_time, end_time, instructor_id?, location_id?, room_id?}].', 'gather-grove-booking' ),
			'sanitize_callback' => 'sanitize_text_field',
		] ) );
	}

	// ---------------------------------------------------------------------------
	// Sanitization callbacks
	// ---------------------------------------------------------------------------

	/**
	 * Casts to float and rounds to 2 decimal places, returned as a string.
	 *
	 * @param mixed $value Raw input.
	 * @return string e.g. "15.00"
	 */
	public function sanitize_price( mixed $value ): string {
		return number_format( (float) $value, 2, '.', '' );
	}

	/**
	 * Like sanitize_price(), but a blank stays blank — for prices whose
	 * absence means "use the fallback" (1.259.0, gg_class_pwyw_suggested).
	 * Negative amounts are stored as 0.00.
	 *
	 * @param mixed $value Raw input.
	 */
	public function sanitize_optional_price( mixed $value ): string {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( '' === $value || ! is_numeric( $value ) ) {
			return '';
		}

		return number_format( max( 0.0, (float) $value ), 2, '.', '' );
	}

	/**
	 * Ensures the stored value is valid JSON by round-tripping through json_decode.
	 *
	 * @param mixed $value Raw input.
	 * @return string Valid JSON string; falls back to an empty JSON object.
	 */
	public function sanitize_recurrence_rule( mixed $value ): string {
		$decoded = json_decode( (string) $value, true );
		$encoded = wp_json_encode( is_array( $decoded ) ? $decoded : [] );
		return $encoded !== false ? $encoded : '{}';
	}

	/**
	 * Validates class status against the allowed enum values.
	 *
	 * @param mixed $value Raw input.
	 * @return string One of: active, paused, archived.
	 */
	public function sanitize_class_status( mixed $value ): string {
		$allowed = [ 'active', 'paused', 'archived' ];
		$value   = sanitize_text_field( (string) $value );
		return in_array( $value, $allowed, true ) ? $value : 'active';
	}

	/**
	 * Validates class mode. 'dropin' is the default — every existing class
	 * (no meta set) reads as drop-in.
	 *
	 * @return string 'dropin' or 'enrollment'.
	 */
	public function sanitize_class_mode( mixed $value ): string {
		$value = sanitize_text_field( (string) $value );
		return 'enrollment' === $value ? 'enrollment' : 'dropin';
	}

	/**
	 * Validates the per-class enrollment refund policy.
	 *
	 * @return string 'full', 'prorated', or 'none'.
	 */
	public function sanitize_refund_policy( mixed $value ): string {
		$allowed = [ 'full', 'prorated', 'none' ];
		$value   = sanitize_text_field( (string) $value );
		return in_array( $value, $allowed, true ) ? $value : 'full';
	}

	// ---------------------------------------------------------------------------
	// Auth callback
	// ---------------------------------------------------------------------------

	/**
	 * @param bool   $allowed  Whether the user can edit meta.
	 * @param string $meta_key The meta key being checked.
	 * @param int    $post_id  The post ID.
	 */
	public function auth_callback( bool $allowed, string $meta_key, int $post_id ): bool {
		return current_user_can( \GatherGrove\Booking\Capabilities::MANAGE_CATALOG, $post_id );
	}

	/**
	 * Tells WordPress to never block publishing for this post type due to empty content/title.
	 *
	 * @param bool  $maybe_empty Whether WP considers the post empty.
	 * @param array $postarr     Array of post data.
	 */
	public function allow_empty_title( bool $maybe_empty, array $postarr ): bool {
		if ( isset( $postarr['post_type'] ) && $postarr['post_type'] === self::POST_TYPE ) {
			return false;
		}
		return $maybe_empty;
	}
}
