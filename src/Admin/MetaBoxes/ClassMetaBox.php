<?php
/**
 * Meta boxes for the ggrove_class post type.
 *
 * Renders the "Class Settings" meta box on the ggrove_class edit screen and
 * persists the friendly recurrence-rule fields back into the canonical
 * gg_class_recurrence_rule JSON meta value.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\MetaBoxes;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Automations\AutomationConfig;
use GatherGrove\Booking\Automations\AutomationType;
use GatherGrove\Booking\Admin\OnlineRoomAction;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Services\OnlineRoom\OnlineLinkResolver;
use GatherGrove\Booking\Services\OnlineRoom\OnlineRoomService;
use GatherGrove\Booking\Utilities\LabelHelper;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\PublicApi\Sessions;
use GatherGrove\Booking\Services\RoomConflictChecker;
use GatherGrove\Booking\Utilities\ClassColorHelper;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\Logger;
use GatherGrove\Booking\Utilities\SlidingBand;
use WP_Post;

final class ClassMetaBox {

	private const POST_TYPE   = 'ggrove_class';
	private const NONCE_NAME  = 'gather_grove_class_meta_nonce';
	private const NONCE_ACTION = 'gather_grove_save_class_meta';

	/**
	 * Registers the WP hooks. Called once from Admin::init().
	 */
	public function init(): void {
		add_action( 'add_meta_boxes_' . self::POST_TYPE, [ $this, 'register' ] );
		add_action( 'save_post_' . self::POST_TYPE,      [ $this, 'save' ], 10, 2 );
		add_action( 'admin_notices',                     [ $this, 'render_save_notices' ] );
	}

	/**
	 * Renders any deferred admin notices left by the most recent save —
	 * orphan-block cleanup summary and cross-block collision warnings.
	 *
	 * Pattern per CLAUDE.md Rule 17: notices after the post-save redirect
	 * are stored in a transient keyed by user ID, displayed once, then
	 * deleted.
	 */
	public function render_save_notices(): void {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return;
		}

		$key   = 'gather_grove_class_save_notices_' . $user_id;
		$queue = get_transient( $key );
		if ( empty( $queue ) || ! is_array( $queue ) ) {
			return;
		}

		delete_transient( $key );

		foreach ( $queue as $notice ) {
			if ( ! is_array( $notice ) ) {
				continue;
			}
			$type    = isset( $notice['type'] ) && in_array( $notice['type'], [ 'success', 'warning', 'error', 'info' ], true )
				? $notice['type']
				: 'info';
			$message = isset( $notice['message'] ) ? (string) $notice['message'] : '';
			if ( '' === $message ) {
				continue;
			}
			printf(
				'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
				esc_attr( $type ),
				wp_kses_post( $message )
			);
		}
	}

	/**
	 * Pushes a notice onto the per-user save-notice queue. Read on the next
	 * admin page load by render_save_notices().
	 */
	private function queue_save_notice( string $type, string $message ): void {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return;
		}
		$key   = 'gather_grove_class_save_notices_' . $user_id;
		$queue = get_transient( $key );
		if ( ! is_array( $queue ) ) {
			$queue = [];
		}
		$queue[] = [
			'type'    => $type,
			'message' => $message,
		];
		set_transient( $key, $queue, 60 );
	}

	/**
	 * Registers the meta box itself. Called from add_meta_boxes_gg_class.
	 *
	 * Also removes WP's standard "Featured image" sidebar metabox — our
	 * Class Media section inside gg_class_settings is the canonical UI for
	 * featured / flyer / gallery (rule 118). The generic `add_meta_boxes`
	 * action fires before `add_meta_boxes_{cpt}`, so postimagediv has
	 * already been registered by core by the time this method runs.
	 */
	public function register(): void {
		add_meta_box(
			'gg_class_settings',
			esc_html__( 'Class Settings', 'gather-grove-booking' ),
			[ $this, 'render' ],
			self::POST_TYPE,
			'normal',
			'high'
		);

		remove_meta_box( 'postimagediv', self::POST_TYPE, 'side' );
	}

	/**
	 * Renders the meta box markup.
	 *
	 * @param WP_Post $post Current post being edited.
	 */
	public function render( WP_Post $post ): void {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );

		$description       = (string) get_post_meta( $post->ID, 'gg_class_description', true );
		$status            = get_post_meta( $post->ID, 'gg_class_status', true ) ?: 'active';
		$color_raw         = (string) get_post_meta( $post->ID, 'gg_class_color', true );
		$color_is_inherited = ( '' === $color_raw || 'inherit' === $color_raw );
		$color             = $color_is_inherited ? ClassColorHelper::DEFAULT_COLOR : ( sanitize_hex_color( $color_raw ) ?: ClassColorHelper::DEFAULT_COLOR );
		$duration          = (int) ( get_post_meta( $post->ID, 'gg_class_duration_minutes', true ) ?: 60 );
		$capacity          = (int) ( get_post_meta( $post->ID, 'gg_class_capacity', true ) ?: 15 );
		$min_enrollment    = (int) get_post_meta( $post->ID, 'gg_class_min_enrollment', true );
		$price_dropin      = get_post_meta( $post->ID, 'gg_class_price_dropin', true );
		$price_guest       = get_post_meta( $post->ID, 'gg_class_price_guest', true );
		$instructor_id     = (int) get_post_meta( $post->ID, 'gg_class_instructor_id', true );
		// Team Teaching: class-level default co-instructor team (post IDs).
		$co_instructor_ids = \GatherGrove\Booking\Services\SessionInstructors::class_co_ids( $post->ID );
		$location_id       = (int) get_post_meta( $post->ID, 'gg_class_location_id', true );
		// Phase 3 Stage 2: optional room assignment. 0 = unassigned (rule 122).
		$room_id           = (int) get_post_meta( $post->ID, 'gg_class_room_id', true );
		$is_virtual        = (bool) get_post_meta( $post->ID, 'gg_class_is_virtual', true );
		$session_horizon   = (int) ( get_post_meta( $post->ID, 'gg_class_session_horizon', true ) ?: 180 );
		$start_date        = (string) get_post_meta( $post->ID, 'gg_class_start_date', true );

		// Class mode + enrollment fields.
		$class_mode                     = (string) get_post_meta( $post->ID, 'gg_class_mode', true );
		$class_mode                     = 'enrollment' === $class_mode ? 'enrollment' : 'dropin';
		$total_sessions                 = (int) get_post_meta( $post->ID, 'gg_class_total_sessions', true );
		$course_price                   = (string) get_post_meta( $post->ID, 'gg_class_course_price', true );
		$is_open_enrollment             = (bool) get_post_meta( $post->ID, 'gg_class_is_open_enrollment', true );
		$refund_policy                  = (string) get_post_meta( $post->ID, 'gg_class_cancellation_refund_policy', true );
		if ( ! in_array( $refund_policy, [ 'full', 'prorated', 'none' ], true ) ) {
			$refund_policy = 'full';
		}
		$allow_dropin_alongside         = (bool) get_post_meta( $post->ID, 'gg_class_allow_dropin_alongside_enrollment', true );
		$course_recurrence_json         = (string) get_post_meta( $post->ID, 'gg_class_course_recurrence', true );
		$course_recurrence              = json_decode( $course_recurrence_json, true );
		if ( ! is_array( $course_recurrence ) ) {
			$course_recurrence = [];
		}
		$course_freq      = isset( $course_recurrence['freq'] ) && is_string( $course_recurrence['freq'] ) ? $course_recurrence['freq'] : 'WEEKLY';
		$course_byday     = isset( $course_recurrence['byday'] ) && is_array( $course_recurrence['byday'] ) ? $course_recurrence['byday'] : [];
		$course_byhour    = isset( $course_recurrence['byhour'] ) ? (int) ( is_array( $course_recurrence['byhour'] ) ? ( $course_recurrence['byhour'][0] ?? 9 ) : $course_recurrence['byhour'] ) : 9;
		$course_byminute  = isset( $course_recurrence['byminute'] ) ? (int) ( is_array( $course_recurrence['byminute'] ) ? ( $course_recurrence['byminute'][0] ?? 0 ) : $course_recurrence['byminute'] ) : 0;
		$course_start_date = (string) get_post_meta( $post->ID, 'gg_class_course_start_date', true );

		// Enrollment scheduling style: 'recurring' (rrule-driven, default)
		// or 'custom' (explicit per-session dates). When 'custom', the
		// rrule fields stay populated in the DB but are hidden in the
		// UI — flipping back to 'recurring' restores prior config.
		$schedule_style = (string) get_post_meta( $post->ID, 'gg_class_course_schedule_style', true );
		if ( ! in_array( $schedule_style, [ 'recurring', 'custom' ], true ) ) {
			$schedule_style = 'recurring';
		}
		$custom_dates_json = (string) get_post_meta( $post->ID, 'gg_class_course_custom_dates', true );
		$custom_dates      = json_decode( $custom_dates_json, true );
		if ( ! is_array( $custom_dates ) ) {
			$custom_dates = [];
		}

		// Decode recurrence rule into friendly fields.
		$rule_json = (string) get_post_meta( $post->ID, 'gg_class_recurrence_rule', true );
		$rule      = json_decode( $rule_json, true );
		if ( ! is_array( $rule ) ) {
			$rule = [];
		}
		$freq     = isset( $rule['freq'] ) && is_string( $rule['freq'] ) ? $rule['freq'] : 'WEEKLY';
		$byday    = isset( $rule['byday'] ) && is_array( $rule['byday'] ) ? $rule['byday'] : [];
		$byhour   = isset( $rule['byhour'] ) ? (int) ( is_array( $rule['byhour'] ) ? ( $rule['byhour'][0] ?? 9 ) : $rule['byhour'] ) : 9;
		$byminute = isset( $rule['byminute'] ) ? (int) ( is_array( $rule['byminute'] ) ? ( $rule['byminute'][0] ?? 0 ) : $rule['byminute'] ) : 0;
		$until    = isset( $rule['until'] ) && is_string( $rule['until'] ) ? $rule['until'] : '';

		// Membership-restricted class meta. Stored as a JSON-encoded array of
		// ggrove_package post IDs. Empty array = no restriction.
		$required_memberships_raw = get_post_meta( $post->ID, 'gg_class_membership_required', true );
		$required_memberships     = [];
		if ( is_array( $required_memberships_raw ) ) {
			$required_memberships = array_map( 'intval', $required_memberships_raw );
		} elseif ( is_string( $required_memberships_raw ) && '' !== $required_memberships_raw ) {
			$decoded = json_decode( $required_memberships_raw, true );
			if ( is_array( $decoded ) ) {
				$required_memberships = array_map( 'intval', $decoded );
			} else {
				$maybe = maybe_unserialize( $required_memberships_raw );
				if ( is_array( $maybe ) ) {
					$required_memberships = array_map( 'intval', $maybe );
				}
			}
		}

		// Load membership-type packages (those with a billing interval set).
		$all_packages = get_posts( [
			'post_type'      => 'ggrove_package',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		] );
		$membership_packages = array_values( array_filter(
			$all_packages,
			static function ( $pkg ) {
				$type     = get_post_meta( $pkg->ID, 'gg_package_type', true );
				$interval = get_post_meta( $pkg->ID, 'gg_package_billing_interval', true );
				return 'membership' === $type || ! empty( $interval );
			}
		) );

		$instructors = get_posts( [
			'post_type'      => 'ggrove_instructor',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		] );

		$locations = get_posts( [
			'post_type'      => 'ggrove_location',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		] );

		// Phase 3 Stage 2: rooms list with their parent_location attached so
		// the client-side cascade (gather-grove-admin.js) can hide rooms whose
		// parent location doesn't match the currently selected location. All
		// rooms are pre-rendered as <option> tags with data-location-id — no
		// AJAX needed since room counts are small.
		$rooms_raw = get_posts( [
			'post_type'      => 'ggrove_room',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		] );
		$rooms = [];
		foreach ( $rooms_raw as $room_post ) {
			$rooms[] = (object) [
				'ID'           => (int) $room_post->ID,
				'post_title'   => (string) $room_post->post_title,
				'location_id'  => (int) get_post_meta( $room_post->ID, 'gg_room_location_id', true ),
			];
		}

		// Taxonomy terms for Type, Level, and Category dropdowns.
		$types = get_terms( [ 'taxonomy' => 'ggrove_class_type', 'hide_empty' => false ] );
		if ( is_wp_error( $types ) ) {
			$types = [];
		}
		$current_type_terms = wp_get_post_terms( $post->ID, 'ggrove_class_type' );
		$current_type       = ! empty( $current_type_terms ) && ! is_wp_error( $current_type_terms )
			? (int) $current_type_terms[0]->term_id : 0;

		$levels = get_terms( [ 'taxonomy' => 'ggrove_class_level', 'hide_empty' => false ] );
		if ( is_wp_error( $levels ) ) {
			$levels = [];
		}
		$current_level_terms = wp_get_post_terms( $post->ID, 'ggrove_class_level' );
		$current_level       = ! empty( $current_level_terms ) && ! is_wp_error( $current_level_terms )
			? (int) $current_level_terms[0]->term_id : 0;

		$categories = get_terms( [ 'taxonomy' => 'ggrove_class_category', 'hide_empty' => false ] );
		if ( is_wp_error( $categories ) ) {
			$categories = [];
		}
		$current_category_terms = wp_get_post_terms( $post->ID, 'ggrove_class_category' );
		$current_category       = ! empty( $current_category_terms ) && ! is_wp_error( $current_category_terms )
			? (int) $current_category_terms[0]->term_id : 0;

		$status_options = [
			'active'   => __( 'Active', 'gather-grove-booking' ),
			'paused'   => __( 'Paused', 'gather-grove-booking' ),
			'archived' => __( 'Archived', 'gather-grove-booking' ),
		];

		$freq_options = [
			'WEEKLY'        => __( 'Weekly', 'gather-grove-booking' ),
			'DAILY'         => __( 'Daily', 'gather-grove-booking' ),
			'BIWEEKLY'      => __( 'Every Two Weeks', 'gather-grove-booking' ),
			'MONTHLY'       => __( 'Monthly (same date each month)', 'gather-grove-booking' ),
			'MONTHLY_BYDAY' => __( 'Monthly on a day of the week (e.g. 3rd Tuesday)', 'gather-grove-booking' ),
			'ONCE'          => __( 'One-Time Event', 'gather-grove-booking' ),
		];

		$ordinal_options = [
			1  => __( '1st', 'gather-grove-booking' ),
			2  => __( '2nd', 'gather-grove-booking' ),
			3  => __( '3rd', 'gather-grove-booking' ),
			4  => __( '4th', 'gather-grove-booking' ),
			-1 => __( 'Last', 'gather-grove-booking' ),
		];

		$is_once = ( 'ONCE' === $freq );

		$day_options = [
			'MO' => __( 'Mon', 'gather-grove-booking' ),
			'TU' => __( 'Tue', 'gather-grove-booking' ),
			'WE' => __( 'Wed', 'gather-grove-booking' ),
			'TH' => __( 'Thu', 'gather-grove-booking' ),
			'FR' => __( 'Fri', 'gather-grove-booking' ),
			'SA' => __( 'Sat', 'gather-grove-booking' ),
			'SU' => __( 'Sun', 'gather-grove-booking' ),
		];

		// --- Class Media ---
		// Featured image lives at _thumbnail_id (WP-native) so the rest of WP
		// (archives, OG tags, REST) keeps reading it from the standard place.
		// Flyer + gallery are plugin-owned post meta. Per rule 118, this metabox
		// is the canonical writer for all three; postimagediv is removed.
		$featured_id   = (int) get_post_thumbnail_id( $post->ID );
		$featured_url  = $featured_id ? (string) wp_get_attachment_image_url( $featured_id, 'medium' ) : '';
		$flyer_id      = (int) get_post_meta( $post->ID, 'gg_class_flyer_id', true );
		$flyer_url     = $flyer_id ? (string) wp_get_attachment_image_url( $flyer_id, 'medium' ) : '';
		$gallery_raw   = get_post_meta( $post->ID, 'gg_class_gallery_ids', true );
		$gallery_ids   = is_array( $gallery_raw )
			? array_values( array_filter( array_map( 'absint', $gallery_raw ) ) )
			: [];
		$gallery_items = [];
		foreach ( $gallery_ids as $gid ) {
			$gallery_items[] = [
				'id'  => $gid,
				'url' => (string) wp_get_attachment_image_url( $gid, 'thumbnail' ),
			];
		}

		// Count future + overridden sessions for the apply-scope modal.
		global $wpdb;
		$sessions_t       = DbTables::sessions();
		$future_count     = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE class_id = %d
				   AND status = 'scheduled'
				   AND start_datetime > UTC_TIMESTAMP()",
				$sessions_t,
				$post->ID
			)
		);
		$overridden_count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE class_id = %d
				   AND status = 'scheduled'
				   AND start_datetime > UTC_TIMESTAMP()
				   AND is_overridden = 1",
				$sessions_t,
				$post->ID
			)
		);
		?>
		<div class="gg-booking-class-metabox"
		     data-future-sessions="<?php echo esc_attr( (string) $future_count ); ?>"
		     data-overridden-sessions="<?php echo esc_attr( (string) $overridden_count ); ?>">
		<input type="hidden"
		       id="gg-booking-apply-sessions-scope"
		       name="gg_apply_sessions_scope"
		       value="new_only" />
		<details class="gg-booking-meta-section" data-section="class-details" open>
		<summary class="gg-booking-meta-section-title"><?php esc_html_e( 'Class Details', 'gather-grove-booking' ); ?></summary>
		<div class="gg-booking-meta-section__body">
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">
					<label for="gg_class_title"><?php esc_html_e( 'Class Title', 'gather-grove-booking' ); ?></label>
				</th>
				<td>
					<input
						type="text"
						id="gg_class_title"
						name="gg_class_title"
						value="<?php
						$gg_post  = get_post( $post->ID );
						$gg_title = '';
						if ( $gg_post && 'auto-draft' !== $gg_post->post_status && 'Auto Draft' !== $gg_post->post_title ) {
							$gg_title = $gg_post->post_title;
						}
						echo esc_attr( $gg_title );
					?>"
						class="large-text"
						placeholder="<?php esc_attr_e( 'e.g. Tuesday Morning Yoga Flow', 'gather-grove-booking' ); ?>"
					>
					<p class="description">
						<?php esc_html_e( 'The class name shown on the schedule, class page, and all notifications.', 'gather-grove-booking' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="gg_class_description"><?php esc_html_e( 'Description', 'gather-grove-booking' ); ?></label>
				</th>
				<td>
					<?php
					wp_editor(
						$description,
						'gg_class_description',
						[
							'textarea_name' => 'gg_class_description',
							'textarea_rows' => 5,
							'media_buttons' => false,
							'teeny'         => true,
							'quicktags'     => true,
						]
					);
					?>
					<p class="description">
						<?php esc_html_e( 'Shown on the class page and in the Class Description dynamic tag. Basic formatting (bold, lists, links) is supported.', 'gather-grove-booking' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_class_status"><?php esc_html_e( 'Status', 'gather-grove-booking' ); ?></label></th>
				<td>
					<select name="gg_class_status" id="gg_class_status">
						<?php foreach ( $status_options as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $status, $value ); ?>>
								<?php echo esc_html( $label ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<?php if ( \GatherGrove\Booking\Services\DemoMode::is_active() ) : ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Real Bookings', 'gather-grove-booking' ); ?></th>
				<td>
					<?php
					// Presence marker, same reasoning as ServiceMetaBox: the row renders
					// only while Demo Mode is on, and without this the save handler would
					// read the absent checkbox as "unticked" and silently clear the flag
					// on the next unrelated save once Demo Mode was switched off.
					?>
					<input type="hidden" name="gg_class_is_live_present" value="1">
					<label for="gg_class_is_live">
						<input type="checkbox" name="gg_class_is_live" id="gg_class_is_live" value="1" <?php checked( \GatherGrove\Booking\Services\DemoMode::is_live_offering( $post->ID ) ); ?>>
						<?php esc_html_e( 'Take real bookings for this class, even though Demo Mode is on.', 'gather-grove-booking' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'Demo Mode normally makes every booking a throwaway: comped, silent, and deleted overnight. Tick this for a class that must work for real — an open call or a live workshop — on a site that is otherwise a sandbox. Its bookings are charged normally, send their confirmations, and survive the nightly cleanup.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<?php endif; ?>
			<tr>
				<th scope="row"><label for="gg_class_type_id"><?php esc_html_e( 'Class Type', 'gather-grove-booking' ); ?></label></th>
				<td>
					<select name="gg_class_type_id" id="gg_class_type_id">
						<option value="0"><?php esc_html_e( '— Select Type —', 'gather-grove-booking' ); ?></option>
						<?php foreach ( $types as $type ) : ?>
							<option value="<?php echo esc_attr( (string) $type->term_id ); ?>" <?php selected( $current_type, (int) $type->term_id ); ?>>
								<?php echo esc_html( $type->name ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<a href="#" class="gg-booking-quick-add-trigger" data-type="class_type" data-target="gg_class_type_id" data-nonce="<?php echo esc_attr( wp_create_nonce( 'gather_grove_quick_add' ) ); ?>">
						+ <?php esc_html_e( 'Add New Type', 'gather-grove-booking' ); ?>
					</a>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_class_level_id"><?php esc_html_e( 'Class Level', 'gather-grove-booking' ); ?></label></th>
				<td>
					<select name="gg_class_level_id" id="gg_class_level_id">
						<option value="0"><?php esc_html_e( '— Select Level —', 'gather-grove-booking' ); ?></option>
						<?php foreach ( $levels as $level ) : ?>
							<option value="<?php echo esc_attr( (string) $level->term_id ); ?>" <?php selected( $current_level, (int) $level->term_id ); ?>>
								<?php echo esc_html( $level->name ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<a href="#" class="gg-booking-quick-add-trigger" data-type="class_level" data-target="gg_class_level_id" data-nonce="<?php echo esc_attr( wp_create_nonce( 'gather_grove_quick_add' ) ); ?>">
						+ <?php esc_html_e( 'Add New Level', 'gather-grove-booking' ); ?>
					</a>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_class_category_id"><?php esc_html_e( 'Class Category', 'gather-grove-booking' ); ?></label></th>
				<td>
					<select name="gg_class_category_id" id="gg_class_category_id">
						<option value="0"><?php esc_html_e( '— Select Category —', 'gather-grove-booking' ); ?></option>
						<?php foreach ( $categories as $cat ) : ?>
							<option value="<?php echo esc_attr( (string) $cat->term_id ); ?>" <?php selected( $current_category, (int) $cat->term_id ); ?>>
								<?php echo esc_html( $cat->name ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<a href="#" class="gg-booking-quick-add-trigger" data-type="class_category" data-target="gg_class_category_id" data-nonce="<?php echo esc_attr( wp_create_nonce( 'gather_grove_quick_add' ) ); ?>">
						+ <?php esc_html_e( 'Add New Category', 'gather-grove-booking' ); ?>
					</a>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_class_color"><?php esc_html_e( 'Color', 'gather-grove-booking' ); ?></label></th>
				<td>
					<label style="display:inline-flex;align-items:center;gap:6px;margin-bottom:10px;cursor:pointer;">
						<input type="checkbox"
							   name="gg_class_color_inherit"
							   id="gg_class_color_inherit"
							   value="1"
							   <?php checked( $color_is_inherited ); ?> />
						<?php esc_html_e( 'Use category color', 'gather-grove-booking' ); ?>
					</label>
					<div id="gg-booking-class-color-picker-wrap" <?php echo $color_is_inherited ? 'style="display:none;"' : ''; ?>>
						<input type="text"
							   name="gg_class_color"
							   id="gg_class_color"
							   class="gg-booking-class-color-picker"
							   value="<?php echo esc_attr( $color ); ?>" />
					</div>
					<p class="description">
						<?php esc_html_e( 'Shown on the schedule and class cards. Check "Use category color" to inherit automatically.', 'gather-grove-booking' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_class_duration_minutes"><?php esc_html_e( 'Duration (minutes)', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="number" name="gg_class_duration_minutes" id="gg_class_duration_minutes"
						value="<?php echo esc_attr( (string) $duration ); ?>" min="15" max="480" step="1" class="small-text">
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_class_capacity"><?php esc_html_e( 'Capacity (max students)', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="number" name="gg_class_capacity" id="gg_class_capacity"
						value="<?php echo esc_attr( (string) $capacity ); ?>" min="1" max="500" step="1" class="small-text">
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_class_min_enrollment"><?php esc_html_e( 'Minimum Enrollment', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="number" name="gg_class_min_enrollment" id="gg_class_min_enrollment"
						value="<?php echo esc_attr( (string) $min_enrollment ); ?>" min="0" step="1" class="small-text">
					<p class="description"><?php esc_html_e( '0 = no minimum. Class auto-cancels if minimum not met.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
		</table>
		</div>
		</details>

		<details class="gg-booking-meta-section" data-section="class-media" open>
		<summary class="gg-booking-meta-section-title"><?php esc_html_e( 'Class Media', 'gather-grove-booking' ); ?></summary>
		<div class="gg-booking-meta-section__body">
		<p class="description">
			<?php esc_html_e( 'Featured Image is the primary thumbnail used everywhere by default. Flyer is an optional alternative — widgets and dynamic tags can choose between Featured and Flyer per element. Alt Images are additional photos exposed via dynamic tags for use with Elementor\'s Gallery / Image Carousel widgets.', 'gather-grove-booking' ); ?>
		</p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label><?php esc_html_e( 'Featured Image', 'gather-grove-booking' ); ?></label></th>
				<td>
					<div class="gg-booking-media-picker" data-target="gg-booking-class-featured-id">
						<input type="hidden" name="gg_class_featured_id" id="gg-booking-class-featured-id" value="<?php echo esc_attr( (string) $featured_id ); ?>">
						<div class="gg-booking-media-picker__preview">
							<?php if ( '' !== $featured_url ) : ?>
								<img src="<?php echo esc_url( $featured_url ); ?>" alt="">
							<?php endif; ?>
						</div>
						<div class="gg-booking-media-picker__actions">
							<button type="button" class="button gg-booking-media-picker__set">
								<?php echo $featured_id ? esc_html__( 'Replace Image', 'gather-grove-booking' ) : esc_html__( 'Set Featured Image', 'gather-grove-booking' ); ?>
							</button>
							<button type="button" class="button-link gg-booking-media-picker__remove"<?php echo $featured_id ? '' : ' style="display:none;"'; ?>>
								<?php esc_html_e( 'Remove', 'gather-grove-booking' ); ?>
							</button>
						</div>
					</div>
					<p class="description"><?php esc_html_e( 'Default class thumbnail. Used on schedule cards, archives, and OG tags unless a widget chooses a different image source.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label><?php esc_html_e( 'Flyer Image', 'gather-grove-booking' ); ?></label></th>
				<td>
					<div class="gg-booking-media-picker" data-target="gg-booking-class-flyer-id">
						<input type="hidden" name="gg_class_flyer_id" id="gg-booking-class-flyer-id" value="<?php echo esc_attr( (string) $flyer_id ); ?>">
						<div class="gg-booking-media-picker__preview">
							<?php if ( '' !== $flyer_url ) : ?>
								<img src="<?php echo esc_url( $flyer_url ); ?>" alt="">
							<?php endif; ?>
						</div>
						<div class="gg-booking-media-picker__actions">
							<button type="button" class="button gg-booking-media-picker__set">
								<?php echo $flyer_id ? esc_html__( 'Replace Flyer', 'gather-grove-booking' ) : esc_html__( 'Set Flyer', 'gather-grove-booking' ); ?>
							</button>
							<button type="button" class="button-link gg-booking-media-picker__remove"<?php echo $flyer_id ? '' : ' style="display:none;"'; ?>>
								<?php esc_html_e( 'Remove', 'gather-grove-booking' ); ?>
							</button>
						</div>
					</div>
					<p class="description"><?php esc_html_e( 'Optional alternative image, often a portrait/poster-style flyer. Widgets can switch to this via the Image Source control; dynamic tags can target it directly.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label><?php esc_html_e( 'Alt Images', 'gather-grove-booking' ); ?></label></th>
				<td>
					<div class="gg-booking-media-gallery" data-target="gg-booking-class-gallery-ids" data-max="12">
						<input type="hidden" name="gg_class_gallery_ids" id="gg-booking-class-gallery-ids" value="<?php echo esc_attr( implode( ',', array_map( 'absint', $gallery_ids ) ) ); ?>">
						<ul class="gg-booking-media-gallery__list">
							<?php foreach ( $gallery_items as $gallery_item ) : ?>
								<li class="gg-booking-media-gallery__item" data-id="<?php echo esc_attr( (string) $gallery_item['id'] ); ?>">
									<?php if ( '' !== $gallery_item['url'] ) : ?>
										<img src="<?php echo esc_url( $gallery_item['url'] ); ?>" alt="">
									<?php endif; ?>
									<button type="button" class="gg-booking-media-gallery__remove" aria-label="<?php esc_attr_e( 'Remove image', 'gather-grove-booking' ); ?>">&times;</button>
								</li>
							<?php endforeach; ?>
						</ul>
						<button type="button" class="button gg-booking-media-gallery__add">
							<?php esc_html_e( 'Add Images', 'gather-grove-booking' ); ?>
						</button>
					</div>
					<p class="description"><?php esc_html_e( 'Up to 12 additional photos. Drag to reorder. Use with Elementor\'s native Gallery or Image Carousel widgets via the Class: Gallery dynamic tag.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
		</table>
		</div>
		</details>

		<details class="gg-booking-meta-section" data-section="class-mode" open>
		<summary class="gg-booking-meta-section-title"><?php esc_html_e( 'Class Mode', 'gather-grove-booking' ); ?></summary>
		<div class="gg-booking-meta-section__body">
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="gg_class_mode"><?php esc_html_e( 'Mode', 'gather-grove-booking' ); ?></label></th>
				<td>
				<?php
				
				// (and its course-design fields below) are stripped from the
				// free WordPress.org build, so the free build renders a
				
				
				
									$this->render_class_mode_field_free();
				
				?>
				</td>
			</tr>
		</table>
		</div>
		</details>

		<?php
		// Pricing section. The drop-in + guest rows apply when class mode is
		// `dropin`, OR when mode is `enrollment` AND
		// `allow_dropin_alongside_enrollment` is on; hidden otherwise so
		// studios don't have two pricing inputs competing with the Course
		// Price field inside Course Design. The DB values are preserved
		// verbatim regardless of visibility — flipping back to drop-in mode
		// restores the prior pricing UI.
		//
		// The SLIDING SCALE rows (rule 135) sit directly under Drop-in Price
		// and stay visible in every mode (since 1.258.0 — they used to live in
		// Booking Rules, far from the price they replace): on an
		// enrollment-only course the drop-in rows hide and the sliding scale
		// remains, applying to the Course Price. Field names / ids are
		// unchanged, so save() and the booking JS are untouched.
		$show_dropin_pricing_initially = ( 'enrollment' !== $class_mode ) || $allow_dropin_alongside;

		$pwyw_enabled    = (bool) get_post_meta( $post->ID, 'gg_class_pwyw_enabled', true );
		$pwyw_min        = (float) get_post_meta( $post->ID, 'gg_class_pwyw_min', true );
		$pwyw_max        = (float) get_post_meta( $post->ID, 'gg_class_pwyw_max', true );
		$pwyw_allow_free = (bool) get_post_meta( $post->ID, 'gg_class_pwyw_allow_free', true );
		$pwyw_suggested  = (string) get_post_meta( $post->ID, 'gg_class_pwyw_suggested', true );
		$pwyw_note       = (string) get_post_meta( $post->ID, 'gg_class_pwyw_note', true );
		?>
		<details class="gg-booking-meta-section" data-section="pricing" open>
		<summary class="gg-booking-meta-section-title"><?php esc_html_e( 'Pricing', 'gather-grove-booking' ); ?></summary>
		<div class="gg-booking-meta-section__body">
		<table class="form-table" role="presentation">
			<tbody class="gg-booking-dropin-pricing-section"<?php echo $show_dropin_pricing_initially ? '' : ' style="display:none;"'; ?>>
			<tr>
				<th scope="row"><label for="gg_class_price_dropin"><?php esc_html_e( 'Drop-in Price', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="number" name="gg_class_price_dropin" id="gg_class_price_dropin"
						value="<?php echo esc_attr( (string) $price_dropin ); ?>" step="0.01" min="0" placeholder="0.00" class="regular-text">
					<p class="description gg-booking-sliding-scale-on-note"<?php echo $pwyw_enabled ? '' : ' style="display:none;"'; ?>>
						<?php esc_html_e( 'On a sliding scale this is not a fixed price: it is the amount suggested to bookers when Suggested amount (below) is left blank.', 'gather-grove-booking' ); ?>
					</p>
				</td>
			</tr>
			</tbody>
			<tbody class="gg-booking-sliding-scale-section">
			<tr>
				<th scope="row">
					<?php esc_html_e( 'Sliding scale', 'gather-grove-booking' ); ?>
				</th>
				<td>
					<label for="gg_class_pwyw_enabled">
						<input type="checkbox"
							name="gg_class_pwyw_enabled"
							id="gg_class_pwyw_enabled"
							value="1"
							<?php checked( $pwyw_enabled ); ?>>
						<?php esc_html_e( 'Let people choose what to pay within a range', 'gather-grove-booking' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( "Bookers choose an amount between your minimum and maximum (Stripe's $0.50 floor still applies). The Suggested amount below is filled in for them to start from (the Drop-in Price, or the Course Price on a course, when left blank). Promo codes apply to the amount they choose. Booking several seats multiplies the amount by the number of seats, the same as a fixed price. Package, membership and comp bookings are not affected: the package covers the seat. On a course (enrollment mode) the range applies to the Course Price, for the whole course.", 'gather-grove-booking' ); ?>
					</p>
					<p class="description gg-booking-sliding-scale-course-note"<?php echo 'enrollment' === $class_mode ? '' : ' style="display:none;"'; ?>>
						<?php esc_html_e( 'This class is a course: the range applies to the Course Price in Course Design below.', 'gather-grove-booking' ); ?>
					</p>
					<p style="margin-top:10px;">
						<label>
							<?php echo esc_html( sprintf( /* translators: %s: currency symbol */ __( 'Minimum (%s):', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\CurrencyHelper::site_symbol() ) ); ?>
							<input type="number"
								name="gg_class_pwyw_min"
								value="<?php echo esc_attr( number_format( max( 0.0, $pwyw_min ), 2, '.', '' ) ); ?>"
								step="0.01"
								min="0"
								style="width:100px;">
						</label>
						&nbsp;&nbsp;
						<label>
							<?php echo esc_html( sprintf( /* translators: %s: currency symbol */ __( 'Maximum (%s):', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\CurrencyHelper::site_symbol() ) ); ?>
							<input type="number"
								name="gg_class_pwyw_max"
								value="<?php echo esc_attr( number_format( max( 0.0, $pwyw_max ), 2, '.', '' ) ); ?>"
								step="0.01"
								min="0"
								style="width:100px;">
						</label>
					</p>
					<p class="description">
						<?php esc_html_e( 'Leave maximum at 0 for "no cap." Minimum below $0.50 will be clamped server-side to the Stripe floor, unless you tick "Allow $0" below. Both values stored server-side regardless of the toggle state so flipping the toggle off and back on preserves your prior bounds.', 'gather-grove-booking' ); ?>
					</p>
					<p style="margin-top:10px;">
						<label for="gg_class_pwyw_allow_free">
							<input type="checkbox"
								name="gg_class_pwyw_allow_free"
								id="gg_class_pwyw_allow_free"
								value="1"
								<?php checked( $pwyw_allow_free ); ?>>
							<?php esc_html_e( 'Allow $0 — this is a free or donation-based offering', 'gather-grove-booking' ); ?>
						</label>
					</p>
					<p class="description">
						<?php esc_html_e( 'Bookers can pay nothing at all. A $0 booking takes no card and is recorded as free. Anything they DO choose to pay must still clear Stripe\'s $0.50 floor, so the real range is "$0, or $0.50 and up" — a booker cannot give 25 cents. Leave this off and the minimum behaves as it always has.', 'gather-grove-booking' ); ?>
					</p>
					<p style="margin-top:10px;">
						<label for="gg_class_pwyw_suggested">
							<?php echo esc_html( sprintf( /* translators: %s: currency symbol */ __( 'Suggested amount (%s):', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\CurrencyHelper::site_symbol() ) ); ?>
							<input type="number"
								name="gg_class_pwyw_suggested"
								id="gg_class_pwyw_suggested"
								value="<?php echo esc_attr( $pwyw_suggested ); ?>"
								step="0.01"
								min="0"
								placeholder="<?php esc_attr_e( 'Drop-in price', 'gather-grove-booking' ); ?>"
								style="width:120px;">
						</label>
					</p>
					<p class="description">
						<?php esc_html_e( 'Filled in for bookers to start from, and charged when someone books without changing it. It must sit inside your range; an amount outside it is moved to the nearest end when you save. Leave blank to suggest the Drop-in Price (the Course Price on a course), or nothing at all when "Allow $0" is ticked.', 'gather-grove-booking' ); ?>
					</p>
					<p style="margin-top:10px;">
						<label for="gg_class_pwyw_note"><?php esc_html_e( 'Note for bookers', 'gather-grove-booking' ); ?></label><br>
						<textarea name="gg_class_pwyw_note"
							id="gg_class_pwyw_note"
							rows="3"
							class="large-text"
							placeholder="<?php echo esc_attr( SlidingBand::note_text( '', 0.0, 0.0, 0.0 ) ); ?>"><?php echo esc_textarea( $pwyw_note ); ?></textarea>
					</p>
					<p class="description">
						<?php esc_html_e( 'Shown under the amount on the booking form and the course enrollment panel. {min}, {max} and {suggested} are replaced with your amounts. Leave blank for the default wording shown above.', 'gather-grove-booking' ); ?>
					</p>
				</td>
			</tr>
			</tbody>
			<tbody class="gg-booking-dropin-pricing-section"<?php echo $show_dropin_pricing_initially ? '' : ' style="display:none;"'; ?>>
			<tr>
				<th scope="row"><label for="gg_class_price_guest"><?php esc_html_e( 'Guest Price', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="number" name="gg_class_price_guest" id="gg_class_price_guest"
						value="<?php echo esc_attr( (string) $price_guest ); ?>" step="0.01" min="0" placeholder="0.00" class="regular-text">
					<p class="description"><?php esc_html_e( 'Price for non-account bookings. Leave empty to use drop-in price.', 'gather-grove-booking' ); ?></p>
					<p class="description gg-booking-sliding-scale-guest-note"<?php echo $pwyw_enabled ? '' : ' style="display:none;"'; ?>>
						<?php esc_html_e( 'Guest price is ignored on a sliding scale.', 'gather-grove-booking' ); ?>
					</p>
				</td>
			</tr>
			</tbody>
		</table>
		</div>
		</details>

		<details class="gg-booking-meta-section" data-section="assignment" open>
		<summary class="gg-booking-meta-section-title"><?php esc_html_e( 'Assignment', 'gather-grove-booking' ); ?></summary>
		<div class="gg-booking-meta-section__body">
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="gg_class_instructor_id"><?php esc_html_e( 'Instructor', 'gather-grove-booking' ); ?></label></th>
				<td>
					<select name="gg_class_instructor_id" id="gg_class_instructor_id">
						<option value="0"><?php esc_html_e( '— Select Instructor —', 'gather-grove-booking' ); ?></option>
						<?php foreach ( $instructors as $instructor ) : ?>
							<option value="<?php echo esc_attr( (string) $instructor->ID ); ?>" <?php selected( $instructor_id, $instructor->ID ); ?>>
								<?php echo esc_html( $instructor->post_title ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<a href="#" class="gg-booking-quick-add-trigger" data-type="instructor" data-target="gg_class_instructor_id" data-nonce="<?php echo esc_attr( wp_create_nonce( 'gather_grove_quick_add' ) ); ?>">
						+ <?php esc_html_e( 'Add New Instructor', 'gather-grove-booking' ); ?>
					</a>
				</td>
			</tr>
			<?php
			
			// Stripped from the free WordPress.org build entirely; in the
			
			// assignments stick at save (already-saved co-instructors are
			// always preserved — Own-Your-Data). The lead instructor above is
			// excluded client-side at render and again server-side at save.
			 ?>
			<tr>
				<th scope="row"><label for="gg_class_location_id"><?php esc_html_e( 'Location', 'gather-grove-booking' ); ?></label></th>
				<td>
					<select name="gg_class_location_id" id="gg_class_location_id"
						class="gg-booking-room-cascade-trigger"
						data-room-target="gg_class_room_id">
						<option value="0"><?php esc_html_e( '— Select Location —', 'gather-grove-booking' ); ?></option>
						<?php foreach ( $locations as $location ) : ?>
							<option value="<?php echo esc_attr( (string) $location->ID ); ?>" <?php selected( $location_id, $location->ID ); ?>>
								<?php echo esc_html( $location->post_title ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<a href="#" class="gg-booking-quick-add-trigger" data-type="location" data-target="gg_class_location_id" data-nonce="<?php echo esc_attr( wp_create_nonce( 'gather_grove_quick_add' ) ); ?>">
						+ <?php esc_html_e( 'Add New Location', 'gather-grove-booking' ); ?>
					</a>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_class_room_id"><?php esc_html_e( 'Room', 'gather-grove-booking' ); ?></label></th>
				<td>
					<select name="gg_class_room_id" id="gg_class_room_id" class="gg-booking-room-cascade-target">
						<option value="0" data-location-id="0"><?php esc_html_e( '— No room assigned —', 'gather-grove-booking' ); ?></option>
						<?php foreach ( $rooms as $room ) : ?>
							<option
								value="<?php echo esc_attr( (string) $room->ID ); ?>"
								data-location-id="<?php echo esc_attr( (string) $room->location_id ); ?>"
								<?php selected( $room_id, $room->ID ); ?>
							>
								<?php echo esc_html( $room->post_title ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<a href="#" class="gg-booking-quick-add-trigger"
						data-type="room"
						data-target="gg_class_room_id"
						data-location-source="gg_class_location_id"
						data-nonce="<?php echo esc_attr( wp_create_nonce( 'gather_grove_quick_add' ) ); ?>">
						+ <?php esc_html_e( 'Add New Room', 'gather-grove-booking' ); ?>
					</a>
					<p class="description">
						<?php esc_html_e( 'Optional. The dropdown auto-filters to rooms within the chosen location. Leave on "No room assigned" if the location is a single space.', 'gather-grove-booking' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Virtual Class', 'gather-grove-booking' ); ?></th>
				<td>
					<label for="gg_class_is_virtual">
						<input type="checkbox" name="gg_class_is_virtual" id="gg_class_is_virtual" value="1" <?php checked( $is_virtual ); ?>>
						<?php esc_html_e( 'Check if this class is held online', 'gather-grove-booking' ); ?>
					</label>
				</td>
			</tr>
			<?php $this->render_online_link_row( $post, $instructor_id ); ?>
			<?php
			
			// restriction depends on membership packages, which don't exist in
			// the free WordPress.org build, so the whole field is stripped there.
			 ?>
		</table>

		<?php
		// --- Required Waiver ---
		$all_waivers = get_posts( [
			'post_type'      => 'ggrove_waiver',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		] );
		$class_waiver_id          = (int) get_post_meta( $post->ID, 'gg_class_required_waiver', true );
		$requires_approval        = (bool) get_post_meta( $post->ID, 'gg_class_requires_approval', true );
		$allow_balance_overdraft  = (bool) get_post_meta( $post->ID, 'gg_class_allow_balance_overdraft', true );
		$is_private               = (bool) get_post_meta( $post->ID, 'gg_class_is_private', true );
		$pre_class_lobby          = '1' === (string) get_post_meta( $post->ID, Sessions::META_LOBBY_OPT_IN, true );
		$allow_group_booking      = (bool) get_post_meta( $post->ID, 'gg_class_allow_group_booking', true );
		$max_group_size           = (int) get_post_meta( $post->ID, 'gg_class_max_group_size', true );
		if ( $max_group_size < 1 ) {
			$max_group_size = 1;
		}
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">
					<label for="gg_class_required_waiver"><?php esc_html_e( 'Required Waiver', 'gather-grove-booking' ); ?></label>
				</th>
				<td>
					<select id="gg_class_required_waiver" name="gg_class_required_waiver" class="large-text">
						<option value="0"><?php esc_html_e( '— None (use studio default only) —', 'gather-grove-booking' ); ?></option>
						<?php foreach ( $all_waivers as $w ) : ?>
							<option value="<?php echo esc_attr( (string) $w->ID ); ?>"
								<?php selected( $class_waiver_id, $w->ID ); ?>>
								<?php echo esc_html( $w->post_title ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Optional class-specific waiver in addition to the studio-wide waiver.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<?php esc_html_e( 'Requires Approval', 'gather-grove-booking' ); ?>
				</th>
				<td>
					<label for="gg_class_requires_approval">
						<input type="checkbox"
							name="gg_class_requires_approval"
							id="gg_class_requires_approval"
							value="1"
							<?php checked( $requires_approval ); ?>>
						<?php esc_html_e( 'Bookings must be approved before they\'re confirmed', 'gather-grove-booking' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'When enabled, new drop-in bookings land in "Pending Approval" and course enrollments in "Pending" status. The class instructor (or any admin) receives an email with Approve / Reject buttons. Payments are charged at booking time and fully refunded automatically when rejected. Admin manual bookings, walk-ins, and comps bypass this gate.', 'gather-grove-booking' ); ?>
					</p>
				</td>
			</tr>
			<?php
			
			// the gate to an Application: booking/enrolling requires an APPROVED
			// Forms application for this class. Empty = feature off.
			
			
			// application gate above, a set form never approves or rejects —
			// the answers are collected inside the booking flow itself.
			
			?>
			<tr>
				<th scope="row">
					<?php esc_html_e( 'Book Now, Pay Later', 'gather-grove-booking' ); ?>
				</th>
				<td>
					<label for="gg_class_allow_balance_overdraft">
						<input type="checkbox"
							name="gg_class_allow_balance_overdraft"
							id="gg_class_allow_balance_overdraft"
							value="1"
							<?php checked( $allow_balance_overdraft ); ?>>
						<?php esc_html_e( 'Allow clients to book this class with insufficient studio credit balance', 'gather-grove-booking' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'When enabled, logged-in clients may pay with their studio credit balance even when their balance is less than the drop-in price — the balance goes negative and the difference is owed. Studios chase outstanding balances via the client detail page. Leave off to require full balance coverage at booking time.', 'gather-grove-booking' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<?php esc_html_e( 'Private Class', 'gather-grove-booking' ); ?>
				</th>
				<td>
					<label for="gg_class_is_private">
						<input type="checkbox"
							name="gg_class_is_private"
							id="gg_class_is_private"
							value="1"
							<?php checked( $is_private ); ?>>
						<?php esc_html_e( 'Hide this class from the public schedule and archive pages', 'gather-grove-booking' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( "Private classes don't surface on the Schedule widget, class card lists, the Book Now button's session picker, or any class / class-type / category / level archive. The direct URL still works — share the link with the people you want to attend, and bookings via that link work normally. Search engines are told not to index private class pages. Admins see private classes everywhere in wp-admin.", 'gather-grove-booking' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<?php esc_html_e( 'Pre-class Lobby', 'gather-grove-booking' ); ?>
				</th>
				<td>
					<label for="gg_class_pre_class_lobby">
						<input type="checkbox"
							name="gg_class_pre_class_lobby"
							id="gg_class_pre_class_lobby"
							value="1"
							<?php checked( $pre_class_lobby ); ?>>
						<?php esc_html_e( 'Open a private room for everyone booked, half an hour before each session', 'gather-grove-booking' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( 'Needs Gather Grove Communities. Thirty minutes before a session starts, everyone with a confirmed booking — plus the instructor — lands in a private room where they can say hello before class. It closes half an hour after the session ends and is deleted a week later, so nothing accumulates. Off by default: a lobby is worth it for a course cohort or a workshop where people arrive as strangers, and is usually noise for a regular drop-in class. Leaving this off changes nothing for anyone booking.', 'gather-grove-booking' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<?php esc_html_e( 'Group Booking', 'gather-grove-booking' ); ?>
				</th>
				<td>
					<label for="gg_class_allow_group_booking">
						<input type="checkbox"
							name="gg_class_allow_group_booking"
							id="gg_class_allow_group_booking"
							value="1"
							<?php checked( $allow_group_booking ); ?>>
						<?php esc_html_e( 'Allow one person to book multiple seats in a single booking', 'gather-grove-booking' ); ?>
					</label>
					<p class="description">
						<?php esc_html_e( "When enabled, the booking form shows a Seats stepper so a client can book 2+ seats at once (themselves plus friends / family / partner). One booking row covers all seats — the client pays the unit price × the number of seats, package credits debit N sessions at once, refunds restore all seats together. Existing single-seat behaviour for everyone else stays unchanged. Off by default.", 'gather-grove-booking' ); ?>
					</p>
					<p style="margin-top:8px;">
						<label for="gg_class_max_group_size">
							<?php esc_html_e( 'Maximum seats per booking:', 'gather-grove-booking' ); ?>
							<input type="number"
								name="gg_class_max_group_size"
								id="gg_class_max_group_size"
								value="<?php echo esc_attr( (string) max( 1, $max_group_size ) ); ?>"
								min="1"
								max="20"
								style="width:80px;">
						</label>
					</p>
					<p class="description">
						<?php esc_html_e( 'Hard cap on the stepper. Capped at 20 server-side regardless of what you enter here. Capacity per session still applies — a 4-seat group needs 4 contiguous open seats on the chosen session.', 'gather-grove-booking' ); ?>
					</p>
				</td>
			</tr>
		</table>
		</div>
		</details>

		<div class="gg-booking-mode-dropin-section"<?php echo 'enrollment' === $class_mode ? ' style="display:none;"' : ''; ?>>
			<?php
			$this->render_schedule_blocks_section(
				$post,
				$rule_json,
				$start_date,
				$session_horizon,
				$freq_options,
				$day_options,
				$instructors,
				$locations,
				$rooms,
				$capacity,
				$ordinal_options
			);
			?>
		</div>

		<div class="gg-booking-mode-enrollment-section"<?php echo 'enrollment' === $class_mode ? '' : ' style="display:none;"'; ?>>
			<?php
			
			// stripped from the free WordPress.org build. No class can be in
			// enrollment mode there (the mode option above is stripped), so
			// this section never renders.
			
			?>
		</div>

		<?php $this->render_notifications_section( $post ); ?>

		<?php $this->render_registration_window_section( $post ); ?>
		<?php $this->render_refund_terms_section( $post ); ?>

		<!-- Quick-Add Modal (Block 3) -->
		<div id="gg-booking-quick-add-modal" class="gg-booking-admin-modal" style="display:none;">
			<div class="gg-booking-admin-modal__overlay">
				<div class="gg-booking-admin-modal__box" role="dialog" aria-modal="true" aria-labelledby="gg-booking-quick-add-title">
					<div class="gg-booking-admin-modal__header">
						<h2 id="gg-booking-quick-add-title"><?php esc_html_e( 'Add New', 'gather-grove-booking' ); ?></h2>
						<button type="button" class="gg-booking-admin-modal__close" id="gg-booking-quick-add-x" aria-label="<?php esc_attr_e( 'Close', 'gather-grove-booking' ); ?>">&times;</button>
					</div>
					<div class="gg-booking-admin-modal__body">
						<div id="gg-booking-quick-add-fields">
							<!-- Fields injected by JS based on type -->
						</div>

						<p class="description gg-booking-quick-add-hint">
							<?php esc_html_e( 'Creates a stub record. You can add full details later from the dedicated panel.', 'gather-grove-booking' ); ?>
						</p>

						<p id="gg-booking-quick-add-error" class="gg-booking-quick-add-error" style="display:none;"></p>
					</div>
					<div class="gg-booking-admin-modal__footer">
						<button type="button" id="gg-booking-quick-add-dismiss" class="button">
							<?php esc_html_e( 'Cancel', 'gather-grove-booking' ); ?>
						</button>
						<button type="button" id="gg-booking-quick-add-save" class="button button-primary">
							<?php esc_html_e( 'Save & Select', 'gather-grove-booking' ); ?>
						</button>
					</div>
				</div>
			</div>
		</div>

		<?php if ( $future_count > 0 ) : ?>
		<div id="gg-booking-apply-sessions-modal" class="gg-booking-admin-modal" style="display:none;">
			<div class="gg-booking-admin-modal__overlay">
				<div class="gg-booking-admin-modal__box" role="dialog" aria-modal="true" aria-labelledby="gg-booking-apply-sessions-title">
					<div class="gg-booking-admin-modal__header">
						<h2 id="gg-booking-apply-sessions-title"><?php esc_html_e( 'Apply Class Changes', 'gather-grove-booking' ); ?></h2>
						<button type="button" class="gg-booking-admin-modal__close" id="gg-booking-apply-sessions-x" aria-label="<?php esc_attr_e( 'Close', 'gather-grove-booking' ); ?>">&times;</button>
					</div>
					<div class="gg-booking-admin-modal__body">

				<p>
					<?php
					printf(
						/* translators: %s: number of upcoming sessions (HTML) */
						esc_html__( 'This class has %s upcoming sessions. How should this change be applied?', 'gather-grove-booking' ),
						'<strong id="gg-booking-future-count">' . esc_html( (string) $future_count ) . '</strong>'
					);
					?>
				</p>

				<div class="gg-booking-modal__options">

					<label class="gg-booking-modal__option">
						<input type="radio" name="gg_apply_scope" value="new_only" checked />
						<strong><?php esc_html_e( 'New sessions only', 'gather-grove-booking' ); ?></strong>
						<span><?php esc_html_e( "Don't touch existing sessions. Only sessions generated from today forward will use the new settings. Safest option.", 'gather-grove-booking' ); ?></span>
					</label>

					<label class="gg-booking-modal__option">
						<input type="radio" name="gg_apply_scope" value="non_overridden" />
						<strong><?php esc_html_e( 'Apply to non-customized sessions', 'gather-grove-booking' ); ?></strong>
						<span>
							<?php esc_html_e( "Update existing sessions that haven't been individually edited. Preserves substitute instructors and other customizations.", 'gather-grove-booking' ); ?>
							<span id="gg-booking-overridden-note" style="display:none;">
								<?php
								printf(
									/* translators: %s: number of customized sessions (HTML) */
									esc_html__( '(%s customized sessions will be skipped.)', 'gather-grove-booking' ),
									'<span id="gg-booking-overridden-count">' . esc_html( (string) $overridden_count ) . '</span>'
								);
								?>
							</span>
						</span>
					</label>

					<label class="gg-booking-modal__option">
						<input type="radio" name="gg_apply_scope" value="all" />
						<strong><?php esc_html_e( 'Apply to all future sessions', 'gather-grove-booking' ); ?></strong>
						<span>
							<?php esc_html_e( 'Resets all customizations. Every future session will reflect the new class template.', 'gather-grove-booking' ); ?>
							<span class="gg-booking-modal__warning">
								<?php esc_html_e( '⚠ Some of these sessions may have confirmed bookings. Clients will not be notified automatically.', 'gather-grove-booking' ); ?>
							</span>
						</span>
					</label>

				</div>

				</div><!-- /.gg-booking-admin-modal__body -->
				<div class="gg-booking-admin-modal__footer">
					<button type="button" class="button" id="gg-booking-apply-sessions-cancel">
						<?php esc_html_e( 'Go Back', 'gather-grove-booking' ); ?>
					</button>
					<button type="button" class="button button-primary" id="gg-booking-apply-sessions-confirm">
						<?php esc_html_e( 'Save Class', 'gather-grove-booking' ); ?>
					</button>
				</div>

				</div><!-- /.gg-booking-admin-modal__box -->
			</div>
		</div>
		<?php endif; ?>

		</div><!-- .gg-booking-class-metabox -->
		<?php
	}

	/**
	 * Saves all class meta fields. Called by save_post_gg_class.
	 *
	 * @param int     $post_id Post being saved.
	 * @param WP_Post $post    Post object.
	 */
	public function save( int $post_id, WP_Post $post ): void {
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) ) {
			return;
		}
		if ( ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) ), self::NONCE_ACTION ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		// --- Class Title ---
		// Persist the friendly title field back to the WordPress post title.
		// We unhook ourselves around wp_update_post() to avoid an infinite
		// save_post recursion loop.
		$title = sanitize_text_field( wp_unslash( $_POST['gg_class_title'] ?? '' ) );
		if ( '' !== $title ) {
			remove_action( 'save_post_' . self::POST_TYPE, [ $this, 'save' ], 10 );

			wp_update_post( [
				'ID'         => $post_id,
				'post_title' => $title,
				'post_name'  => sanitize_title( $title ),
			] );

			add_action( 'save_post_' . self::POST_TYPE, [ $this, 'save' ], 10, 2 );
		}

		// --- Class Details ---
		$description = wp_kses_post( wp_unslash( $_POST['gg_class_description'] ?? '' ) );
		update_post_meta( $post_id, 'gg_class_description', $description );

		$status_whitelist = [ 'active', 'paused', 'archived' ];
		$status           = sanitize_text_field( wp_unslash( $_POST['gg_class_status'] ?? 'active' ) );
		$status           = in_array( $status, $status_whitelist, true ) ? $status : 'active';
		update_post_meta( $post_id, 'gg_class_status', $status );

		// Only written when the control was actually on screen (it renders only while
		// Demo Mode is on). Saving unconditionally would clear a class's live flag on the
		// next unrelated save once demo mode was switched off — silently re-arming the
		// sandbox behaviour if it were ever switched back.
		if ( ! empty( $_POST['gg_class_is_live_present'] ) ) {
			if ( ! empty( $_POST['gg_class_is_live'] ) ) {
				update_post_meta( $post_id, \GatherGrove\Booking\Services\DemoMode::LIVE_OFFERING_META, 1 );
			} else {
				delete_post_meta( $post_id, \GatherGrove\Booking\Services\DemoMode::LIVE_OFFERING_META );
			}
		}

		// --- Taxonomy assignments ---
		$type_id = absint( $_POST['gg_class_type_id'] ?? 0 );
		if ( $type_id ) {
			wp_set_post_terms( $post_id, [ $type_id ], 'ggrove_class_type' );
		} else {
			wp_set_post_terms( $post_id, [], 'ggrove_class_type' );
		}

		$level_id = absint( $_POST['gg_class_level_id'] ?? 0 );
		if ( $level_id ) {
			wp_set_post_terms( $post_id, [ $level_id ], 'ggrove_class_level' );
		} else {
			wp_set_post_terms( $post_id, [], 'ggrove_class_level' );
		}

		$category_id = absint( $_POST['gg_class_category_id'] ?? 0 );
		if ( $category_id ) {
			wp_set_post_terms( $post_id, [ $category_id ], 'ggrove_class_category' );
		} else {
			wp_set_post_terms( $post_id, [], 'ggrove_class_category' );
		}

		if ( ! empty( $_POST['gg_class_color_inherit'] ) ) {
			// Sentinel value: inherit from category.
			update_post_meta( $post_id, 'gg_class_color', 'inherit' );
		} else {
			$color = sanitize_hex_color( wp_unslash( $_POST['gg_class_color'] ?? '' ) );
			update_post_meta( $post_id, 'gg_class_color', $color ?: ClassColorHelper::DEFAULT_COLOR );
		}

		$duration_minutes = absint( $_POST['gg_class_duration_minutes'] ?? 60 );
		$duration_minutes = max( 15, min( 480, $duration_minutes ) );
		update_post_meta( $post_id, 'gg_class_duration_minutes', $duration_minutes );

		$capacity = absint( $_POST['gg_class_capacity'] ?? 15 );
		$capacity = max( 1, min( 500, $capacity ) );
		update_post_meta( $post_id, 'gg_class_capacity', $capacity );

		$min_enrollment = absint( $_POST['gg_class_min_enrollment'] ?? 0 );
		update_post_meta( $post_id, 'gg_class_min_enrollment', $min_enrollment );

		// --- Class Media ---
		// Featured image: write through set_post_thumbnail() so WP-native code
		// (REST, OG tags, archives) keeps reading _thumbnail_id from the
		// standard place. Validate that the attachment is actually an image.
		$featured_id = absint( $_POST['gg_class_featured_id'] ?? 0 );
		if ( $featured_id && wp_attachment_is_image( $featured_id ) ) {
			set_post_thumbnail( $post_id, $featured_id );
		} else {
			delete_post_thumbnail( $post_id );
		}

		// Flyer image: plugin-owned meta. Same image validation.
		$flyer_id = absint( $_POST['gg_class_flyer_id'] ?? 0 );
		if ( $flyer_id && wp_attachment_is_image( $flyer_id ) ) {
			update_post_meta( $post_id, 'gg_class_flyer_id', $flyer_id );
		} else {
			delete_post_meta( $post_id, 'gg_class_flyer_id' );
		}

		// Gallery: comma-separated attachment IDs from the hidden input. Cap at
		// 12, dedupe while preserving order, validate each ID is an image.
		$gallery_raw = sanitize_text_field( wp_unslash( $_POST['gg_class_gallery_ids'] ?? '' ) );
		$gallery_ids = [];
		if ( '' !== $gallery_raw ) {
			$candidate_ids = array_map( 'absint', array_filter( array_map( 'trim', explode( ',', $gallery_raw ) ) ) );
			foreach ( $candidate_ids as $candidate_id ) {
				if ( $candidate_id <= 0 ) {
					continue;
				}
				if ( in_array( $candidate_id, $gallery_ids, true ) ) {
					continue;
				}
				if ( ! wp_attachment_is_image( $candidate_id ) ) {
					continue;
				}
				$gallery_ids[] = $candidate_id;
				if ( count( $gallery_ids ) >= 12 ) {
					break;
				}
			}
		}
		if ( ! empty( $gallery_ids ) ) {
			update_post_meta( $post_id, 'gg_class_gallery_ids', $gallery_ids );
		} else {
			delete_post_meta( $post_id, 'gg_class_gallery_ids' );
		}

		// --- Pricing ---
		$price_dropin_raw = isset( $_POST['gg_class_price_dropin'] ) ? sanitize_text_field( wp_unslash( $_POST['gg_class_price_dropin'] ) ) : '';
		$price_dropin     = '' !== $price_dropin_raw
			? number_format( round( (float) $price_dropin_raw, 2 ), 2, '.', '' )
			: '0.00';
		update_post_meta( $post_id, 'gg_class_price_dropin', $price_dropin );

		$price_guest_raw = isset( $_POST['gg_class_price_guest'] ) ? sanitize_text_field( wp_unslash( $_POST['gg_class_price_guest'] ) ) : '';
		$price_guest     = '' !== $price_guest_raw
			? number_format( round( (float) $price_guest_raw, 2 ), 2, '.', '' )
			: '';
		update_post_meta( $post_id, 'gg_class_price_guest', $price_guest );

		// --- Assignment ---
		$lead_instructor_id = absint( $_POST['gg_class_instructor_id'] ?? 0 );
		update_post_meta( $post_id, 'gg_class_instructor_id', $lead_instructor_id );

		// --- Co-instructors (Team Teaching) ---
		
		// it's absent ($_POST key unset) leave existing meta untouched. When
		// present: whitelist to published ggrove_instructor posts, dedup, drop the
		
		
		// per-block instructor-override gate below).
		if ( isset( $_POST['gg_class_co_instructor_ids'] ) ) {
			$submitted_co = array_map( 'absint', (array) wp_unslash( $_POST['gg_class_co_instructor_ids'] ) );

			$valid_co = [];
			foreach ( array_unique( array_filter( $submitted_co ) ) as $iid ) {
				if ( $iid === $lead_instructor_id ) {
					continue; // The lead can't also be a co-instructor.
				}
				$inst = get_post( $iid );
				if ( $inst instanceof WP_Post && 'ggrove_instructor' === $inst->post_type && 'publish' === $inst->post_status ) {
					$valid_co[] = (int) $iid;
				}
			}

			
			// wrapper strips it from the free build (the co-instructor UI is
			// stripped there too, so the field never posts).
			

			update_post_meta( $post_id, 'gg_class_co_instructor_ids', wp_json_encode( $valid_co, JSON_UNESCAPED_UNICODE ) );
		}

		update_post_meta( $post_id, 'gg_class_location_id',   absint( $_POST['gg_class_location_id'] ?? 0 ) );
		// Room is optional at every level (rule 122). 0 = no room assigned;
		// flows through SessionGenerator as `room_id = NULL` at INSERT.
		update_post_meta( $post_id, 'gg_class_room_id',       absint( $_POST['gg_class_room_id'] ?? 0 ) );
		update_post_meta( $post_id, 'gg_class_is_virtual',    ! empty( $_POST['gg_class_is_virtual'] ) ? 1 : 0 );
		$this->save_online_link( $post_id );

		// --- Membership restriction ---
		// Whitelist: only IDs that are still published ggrove_package posts with
		// a recurring billing interval (i.e. actual memberships). Deleted,
		// trashed, unpublished, or wrong-type posts are silently stripped so
		// stale meta cannot leak through the booking gate.
		$required_raw  = isset( $_POST['gg_class_membership_required'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['gg_class_membership_required'] ) ) : [];
		$submitted_ids = array_values( array_unique( array_filter( $required_raw ) ) );

		$valid_ids   = [];
		$stripped_ct = 0;
		foreach ( $submitted_ids as $pid ) {
			$pkg = get_post( $pid );
			if ( ! ( $pkg instanceof WP_Post ) || 'ggrove_package' !== $pkg->post_type || 'publish' !== $pkg->post_status ) {
				$stripped_ct++;
				continue;
			}
			$is_membership = 'membership' === get_post_meta( $pid, 'gg_package_type', true )
				|| ! empty( get_post_meta( $pid, 'gg_package_billing_interval', true ) );
			if ( ! $is_membership ) {
				$stripped_ct++;
				continue;
			}
			$valid_ids[] = (int) $pid;
		}

		update_post_meta( $post_id, 'gg_class_membership_required', $valid_ids );

		if ( $stripped_ct > 0 ) {
			\GatherGrove\Booking\Utilities\Logger::info(
				'Class membership restriction: stripped invalid package IDs',
				[
					'class_id'      => $post_id,
					'stripped_count' => $stripped_ct,
					'submitted'     => $submitted_ids,
					'kept'          => $valid_ids,
				]
			);
		}

		// --- Required Waiver ---
		$waiver_id = isset( $_POST['gg_class_required_waiver'] ) ? absint( $_POST['gg_class_required_waiver'] ) : 0;
		update_post_meta( $post_id, 'gg_class_required_waiver', $waiver_id );

		// Approval workflow toggle (Stage 1.A). Stored as 1/0 to match the
		// existing boolean pattern (gg_class_is_virtual etc.). Admin manual
		// bookings bypass this gate via BookingService's bypass_approval_check.
		$requires_approval = ! empty( $_POST['gg_class_requires_approval'] ) ? 1 : 0;
		update_post_meta( $post_id, 'gg_class_requires_approval', $requires_approval );

		
		
		// never clears a previously stored gate on an unrelated save.
		

		
		
		// build never clears a previously stored intake on an unrelated save.
		

		$allow_balance_overdraft = ! empty( $_POST['gg_class_allow_balance_overdraft'] ) ? 1 : 0;
		update_post_meta( $post_id, 'gg_class_allow_balance_overdraft', $allow_balance_overdraft );

		// Private listing toggle (v0.7.63). Hides the class from every public
		// surface (Schedule widget, archive pages, taxonomy archives, REST
		// calendar/fragment endpoints, Book Now session picker). Direct URL
		// access continues to work, and SeoManager noindexes the single view.
		// Admin pages always see private classes — no filter on wp-admin.
		$is_private = ! empty( $_POST['gg_class_is_private'] ) ? 1 : 0;
		update_post_meta( $post_id, 'gg_class_is_private', $is_private );

		// Pre-class lobby opt-in (1.109.0). Communities' spawn sweep reads this
		// through PublicApi\Sessions and starts a lobby only where the studio
		// asked for one; Booking itself does nothing with it. Stored as '1'/''
		// rather than 1/0 so an unopted offering has no truthy row for the
		// facade's INNER JOIN to match — absent and off are the same answer.
		update_post_meta(
			$post_id,
			Sessions::META_LOBBY_OPT_IN,
			! empty( $_POST['gg_class_pre_class_lobby'] ) ? '1' : ''
		);

		// Group booking toggle (v0.7.65). When on, the booking form shows a
		// Seats stepper so one person can book multiple seats. Max is hard-
		// capped at 20 server-side regardless of what the studio types in.
		$allow_group_booking = ! empty( $_POST['gg_class_allow_group_booking'] ) ? 1 : 0;
		update_post_meta( $post_id, 'gg_class_allow_group_booking', $allow_group_booking );

		$max_group_size = isset( $_POST['gg_class_max_group_size'] )
			? absint( $_POST['gg_class_max_group_size'] )
			: 1;
		$max_group_size = max( 1, min( 20, $max_group_size ) );
		update_post_meta( $post_id, 'gg_class_max_group_size', $max_group_size );

		// Pay-What-You-Want pricing (v0.7.70 / rule 135). Min and max are
		// stored regardless of the toggle state so flipping the toggle off
		// and back on preserves the studio's prior bounds. Stripe floor
		// ($0.50) is enforced at booking time inside BookingsController,
		// not here — admin can save lower values and the booking validation
		// will reject them, surfacing the error to the booker rather than
		// silently rewriting the studio's intent.
		$pwyw_enabled = ! empty( $_POST['gg_class_pwyw_enabled'] ) ? 1 : 0;
		update_post_meta( $post_id, 'gg_class_pwyw_enabled', $pwyw_enabled );

		$pwyw_min = isset( $_POST['gg_class_pwyw_min'] )
			? (float) $_POST['gg_class_pwyw_min']
			: 0.0;
		$pwyw_min = max( 0.0, $pwyw_min );
		update_post_meta( $post_id, 'gg_class_pwyw_min', number_format( $pwyw_min, 2, '.', '' ) );

		$pwyw_max = isset( $_POST['gg_class_pwyw_max'] )
			? (float) $_POST['gg_class_pwyw_max']
			: 0.0;
		$pwyw_max = max( 0.0, $pwyw_max );
		update_post_meta( $post_id, 'gg_class_pwyw_max', number_format( $pwyw_max, 2, '.', '' ) );

		// "Allow $0" is its own stored flag and NOT inferred from a zero
		// minimum — the line above writes "0.00" for every class that left
		// the minimum blank, so treating that as consent would turn free
		// bookings on across every studio already using PWYW (rule 135).
		$pwyw_allow_free = ! empty( $_POST['gg_class_pwyw_allow_free'] ) ? 1 : 0;
		update_post_meta( $post_id, 'gg_class_pwyw_allow_free', $pwyw_allow_free );

		// Suggested amount (1.259.0). Blank stays blank — the fallback (drop-in
		// or course price) is resolved at read time by ClassPrice::suggested(),
		// so no migration and no stale copy of the price. A set amount must sit
		// inside the band: one outside it is moved to the nearest end and the
		// studio told, while the scale is on (a stored amount on a scale that is
		// off is kept as typed — like min / max, it waits for the toggle).
		$pwyw_suggested_raw = isset( $_POST['gg_class_pwyw_suggested'] )
			? trim( sanitize_text_field( wp_unslash( $_POST['gg_class_pwyw_suggested'] ) ) )
			: '';
		if ( '' === $pwyw_suggested_raw || ! is_numeric( $pwyw_suggested_raw ) ) {
			update_post_meta( $post_id, 'gg_class_pwyw_suggested', '' );
		} else {
			$pwyw_suggested = max( 0.0, round( (float) $pwyw_suggested_raw, 2 ) );
			if ( $pwyw_enabled ) {
				$fitted = SlidingBand::clamp( $pwyw_suggested, $pwyw_min, $pwyw_max, (bool) $pwyw_allow_free );
				if ( abs( $fitted - $pwyw_suggested ) > 0.001 ) {
					$this->queue_save_notice(
						'warning',
						sprintf(
							/* translators: 1: the suggested amount as typed (e.g. "$5.00"), 2: the amount it was moved to (e.g. "$10.00") */
							__( 'Sliding scale: the suggested amount %1$s is outside your range, so it was saved as %2$s.', 'gather-grove-booking' ),
							CurrencyHelper::site( $pwyw_suggested ),
							CurrencyHelper::site( $fitted )
						)
					);
					$pwyw_suggested = $fitted;
				}
			}
			update_post_meta( $post_id, 'gg_class_pwyw_suggested', number_format( $pwyw_suggested, 2, '.', '' ) );
		}

		// Note for bookers (1.259.0) — plain text; {min} / {max} / {suggested}
		// are filled in at render time (SlidingBand::note_text()).
		$pwyw_note = isset( $_POST['gg_class_pwyw_note'] )
			? sanitize_textarea_field( wp_unslash( $_POST['gg_class_pwyw_note'] ) )
			: '';
		update_post_meta( $post_id, 'gg_class_pwyw_note', $pwyw_note );

		// --- Class Mode ---
		// Determines whether the schedule-blocks save path or the course-design
		// save path runs below. The inactive mode's data is left untouched so
		// flipping modes back doesn't lose configuration.
		$class_mode = sanitize_text_field( wp_unslash( $_POST['gg_class_mode'] ?? 'dropin' ) );
		$class_mode = 'enrollment' === $class_mode ? 'enrollment' : 'dropin';

		
		// Force-downgrade incoming 'enrollment' to 'dropin' if the gate is
		// closed, UNLESS the class was already in enrollment mode (preserve
		// existing data; the PURCHASE gate in EnrollmentsController keeps
		// new sales blocked regardless).
		if ( 'enrollment' === $class_mode ) {
			
		}

		update_post_meta( $post_id, 'gg_class_mode', $class_mode );

		// --- Session horizon (applies to drop-in mode; harmless for enrollment) ---
		$session_horizon = absint( $_POST['gg_class_session_horizon'] ?? 180 );
		$session_horizon = max( 30, min( 365, $session_horizon ) );
		update_post_meta( $post_id, 'gg_class_session_horizon', $session_horizon );

		// --- Schedule Blocks (drop-in mode only) ---
		// Parse the multi-block repeater into a sanitized array of blocks.
		// Build the canonical gg_class_schedule_blocks JSON, then mirror the
		// FIRST block back into the legacy gg_class_recurrence_rule and
		// gg_class_start_date metas for back-compat with anything still
		// reading them (CPT meta registration, future code paths). Empty or
		// fully-removed input results in zero blocks — SessionGenerator
		// gracefully no-ops in that case.
		// Initialised in both branches; consumed by the apply-scope SQL below.
		$sanitized_blocks = [];
		$rule_is_valid    = false;

		if ( 'dropin' === $class_mode ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Array is unslashed here and sanitized element-wise in sanitize_schedule_blocks() below.
			$blocks_input = ( isset( $_POST['gg_class_schedule_blocks'] ) && is_array( $_POST['gg_class_schedule_blocks'] ) ) ? wp_unslash( $_POST['gg_class_schedule_blocks'] ) : [];

			// Capture old block ids BEFORE overwriting the meta — used to detect
			// orphans (blocks that existed but no longer do) for cascade cleanup.
			$old_blocks_json = (string) get_post_meta( $post_id, 'gg_class_schedule_blocks', true );
			$old_blocks      = '' === $old_blocks_json ? [] : json_decode( $old_blocks_json, true );
			if ( ! is_array( $old_blocks ) ) {
				$old_blocks = [];
			}
			$old_block_ids = array_values( array_filter( array_map(
				static fn( $b ) => is_array( $b ) && isset( $b['id'] ) ? (string) $b['id'] : '',
				$old_blocks
			) ) );

			$sanitized_blocks = $this->sanitize_schedule_blocks( $blocks_input, $duration_minutes );

			
			
			// one, forcing inherit from the class-level instructor. Existing
			// per-block overrides are PRESERVED (rule 11 — never delete
			// configuration on downgrade; mirrors the enrollment-mode gate):
			// an unrelated save, or an edit to a block that was already
			// overridden, keeps the override; only a NEW override on a block
			// that previously inherited is dropped. Without this preservation,
			// re-saving an unrelated field on a class with existing per-block
			// instructors would silently lose them. Class-level instructor and
			// the substitute-instructor flow (rule 51) remain free. The
			
			// build (the override UI is stripped there too).
			

			$new_block_ids = array_column( $sanitized_blocks, 'id' );

			update_post_meta(
				$post_id,
				'gg_class_schedule_blocks',
				wp_json_encode( $sanitized_blocks, JSON_UNESCAPED_UNICODE )
			);

			// Orphan cleanup: any old block id missing from the new set has its
			// future scheduled sessions cancelled (only those without bookings —
			// rule 11). Bookings-bearing sessions stay; the studio is told.
			$orphan_block_ids = array_values( array_diff( $old_block_ids, $new_block_ids ) );
			if ( ! empty( $orphan_block_ids ) ) {
				$this->cancel_orphan_block_sessions( $post_id, $orphan_block_ids );
			}

			// Cross-block collision warning (non-blocking).
			$collisions = $this->detect_block_collisions( $sanitized_blocks );
			if ( ! empty( $collisions ) ) {
				$this->queue_save_notice(
					'warning',
					sprintf(
						/* translators: %s: comma-separated list of "Day at HH:MM" strings */
						esc_html__( 'Heads-up: two or more schedules produce sessions at the same day & time (%s). The schedule will show duplicate sessions in those slots.', 'gather-grove-booking' ),
						esc_html( implode( ', ', $collisions ) )
					)
				);
			}

			$first_block      = $sanitized_blocks[0] ?? null;
			$first_rrule      = is_array( $first_block ) && isset( $first_block['rrule'] ) && is_array( $first_block['rrule'] )
				? $first_block['rrule']
				: null;
			$first_start_date = is_array( $first_block ) && isset( $first_block['start_date'] ) && is_string( $first_block['start_date'] )
				? $first_block['start_date']
				: '';

			// Legacy mirrors. Keep these consistent with the first block so
			// pre-blocks code paths (Upgrader fallbacks, ClassPostType meta
			// registration defaults) continue to operate.
			if ( null !== $first_rrule ) {
				update_post_meta( $post_id, 'gg_class_recurrence_rule', wp_json_encode( $first_rrule, JSON_UNESCAPED_UNICODE ) );
			} else {
				delete_post_meta( $post_id, 'gg_class_recurrence_rule' );
			}
			update_post_meta( $post_id, 'gg_class_start_date', $first_start_date );

			// Trigger session generation when at least one block has a usable rule.
			// SessionGenerator inserts occurrences only after the furthest existing
			// session, so re-saves are idempotent.
			foreach ( $sanitized_blocks as $blk ) {
				$rrule = is_array( $blk['rrule'] ?? null ) ? $blk['rrule'] : [];
				$bfreq = isset( $rrule['freq'] ) ? (string) $rrule['freq'] : '';
				$bday  = isset( $rrule['byday'] ) && is_array( $rrule['byday'] ) ? $rrule['byday'] : [];
				$bsd   = isset( $blk['start_date'] ) && is_string( $blk['start_date'] ) ? $blk['start_date'] : '';

				if ( 'DAILY' === $bfreq || 'MONTHLY' === $bfreq ) {
					$rule_is_valid = true;
					break;
				}
				// MONTHLY_BYDAY always carries a weekday (the sanitizer derives
				// one from start_date when the picker is blank), so it sits
				// with the byday-bearing frequencies.
				if ( in_array( $bfreq, [ 'WEEKLY', 'BIWEEKLY', 'MONTHLY_BYDAY' ], true ) && ! empty( $bday ) ) {
					$rule_is_valid = true;
					break;
				}
				if ( 'ONCE' === $bfreq && '' !== $bsd ) {
					$rule_is_valid = true;
					break;
				}
			}
		} else {
			// --- Course Design (enrollment mode) ---
			// Single-recurrence course capped at total_sessions. Course meta is
			// stored in dedicated keys; gg_class_schedule_blocks stays
			// untouched so flipping back to drop-in mode preserves the
			// existing schedules. Apply-scope below operates on a synthetic
			// 'course' block so the per-block UPDATE SQL works uniformly.
			$freq_whitelist   = [ 'WEEKLY', 'DAILY', 'BIWEEKLY', 'MONTHLY' ];
			$day_whitelist    = [ 'MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU' ];
			$hour_whitelist   = range( 6, 21 );
			$minute_whitelist = [ 0, 15, 30, 45 ];

			$cfreq = sanitize_text_field( wp_unslash( $_POST['gg_class_course_freq'] ?? 'WEEKLY' ) );
			$cfreq = in_array( $cfreq, $freq_whitelist, true ) ? $cfreq : 'WEEKLY';

			$cbyday_raw = isset( $_POST['gg_class_course_byday'] ) && is_array( $_POST['gg_class_course_byday'] )
				? array_map( 'sanitize_text_field', wp_unslash( $_POST['gg_class_course_byday'] ) )
				: [];
			$cbyday = array_values( array_intersect( $cbyday_raw, $day_whitelist ) );

			$cbyhour = isset( $_POST['gg_class_course_byhour'] ) ? absint( wp_unslash( $_POST['gg_class_course_byhour'] ) ) : 9;
			$cbyhour = in_array( $cbyhour, $hour_whitelist, true ) ? $cbyhour : 9;

			$cbyminute = isset( $_POST['gg_class_course_byminute'] ) ? absint( wp_unslash( $_POST['gg_class_course_byminute'] ) ) : 0;
			$cbyminute = in_array( $cbyminute, $minute_whitelist, true ) ? $cbyminute : 0;

			$cstart_raw = sanitize_text_field( wp_unslash( $_POST['gg_class_course_start_date'] ?? '' ) );
			$cstart     = '';
			if ( '' !== $cstart_raw ) {
				$sd = \DateTime::createFromFormat( 'Y-m-d', $cstart_raw );
				if ( $sd instanceof \DateTime && $sd->format( 'Y-m-d' ) === $cstart_raw ) {
					$cstart = $cstart_raw;
				}
			}

			$total_sessions = absint( $_POST['gg_class_total_sessions'] ?? 0 );
			$total_sessions = max( 0, min( 200, $total_sessions ) );

			$course_price_input = isset( $_POST['gg_class_course_price'] ) ? sanitize_text_field( wp_unslash( $_POST['gg_class_course_price'] ) ) : '';
			$course_price_raw   = '' !== $course_price_input
				? number_format( round( (float) $course_price_input, 2 ), 2, '.', '' )
				: '0.00';

			$is_open = ! empty( $_POST['gg_class_is_open_enrollment'] ) ? 1 : 0;

			$refund = sanitize_text_field( wp_unslash( $_POST['gg_class_cancellation_refund_policy'] ?? 'full' ) );
			if ( ! in_array( $refund, [ 'full', 'prorated', 'none' ], true ) ) {
				$refund = 'full';
			}

			$allow_dropin = ! empty( $_POST['gg_class_allow_dropin_alongside_enrollment'] ) ? 1 : 0;

			$course_rrule = [
				'freq'             => $cfreq,
				'byday'            => $cbyday,
				'byhour'           => [ $cbyhour ],
				'byminute'         => [ $cbyminute ],
				'duration_minutes' => $duration_minutes,
				'until'            => null,
			];

			update_post_meta( $post_id, 'gg_class_course_recurrence', wp_json_encode( $course_rrule, JSON_UNESCAPED_UNICODE ) );
			update_post_meta( $post_id, 'gg_class_course_start_date', $cstart );
			update_post_meta( $post_id, 'gg_class_total_sessions', $total_sessions );
			update_post_meta( $post_id, 'gg_class_course_price', $course_price_raw );
			update_post_meta( $post_id, 'gg_class_is_open_enrollment', $is_open );
			update_post_meta( $post_id, 'gg_class_cancellation_refund_policy', $refund );
			update_post_meta( $post_id, 'gg_class_allow_dropin_alongside_enrollment', $allow_dropin );

			// --- Schedule Style (recurring vs custom dates) ---
			// When 'custom', the rrule meta above stays untouched — flipping
			// back to 'recurring' restores the prior config. When 'custom',
			// gg_class_total_sessions is overridden below with count(rows).
			$schedule_style = sanitize_text_field( wp_unslash( $_POST['gg_class_course_schedule_style'] ?? 'recurring' ) );
			if ( ! in_array( $schedule_style, [ 'recurring', 'custom' ], true ) ) {
				$schedule_style = 'recurring';
			}
			update_post_meta( $post_id, 'gg_class_course_schedule_style', $schedule_style );

			if ( 'custom' === $schedule_style ) {
				// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Array is unslashed here and sanitized element-wise in sanitize_custom_date_rows() below.
				$raw_rows = ( isset( $_POST['gg_class_course_custom_dates'] ) && is_array( $_POST['gg_class_course_custom_dates'] ) ) ? wp_unslash( $_POST['gg_class_course_custom_dates'] ) : [];

				$sanitized_rows = $this->sanitize_custom_date_rows( $raw_rows );

				if ( empty( $sanitized_rows ) ) {
					// No usable rows — clear the meta and zero total_sessions
					// so the studio sees the empty state cleanly on next render.
					update_post_meta( $post_id, 'gg_class_course_custom_dates', wp_json_encode( [], JSON_UNESCAPED_UNICODE ) );
					update_post_meta( $post_id, 'gg_class_total_sessions', 0 );

					// Synthetic block stays from the recurring branch but with
					// empty start_date so the apply-scope loop below is a no-op.
					$sanitized_blocks[0]['start_date'] = null;
					$rule_is_valid                     = false;
				} else {
					// Conflict detection — instructor + room overlaps with
					// other scheduled sessions. Class-level instructor /
					// location / room are needed to resolve each row's
					// effective instructor + room when the row doesn't
					// override.
					$class_instructor_default = absint( $_POST['gg_class_instructor_id'] ?? 0 );
					$class_location_default   = absint( $_POST['gg_class_location_id'] ?? 0 );
					$class_room_default       = absint( $_POST['gg_class_room_id'] ?? 0 );

					$conflicts = $this->detect_custom_date_conflicts(
						$post_id,
						$sanitized_rows,
						$class_instructor_default,
						$class_location_default,
						$class_room_default
					);

					$override_flag = ! empty( $_POST['gg_class_course_custom_dates_override_conflicts'] );

					if ( ! empty( $conflicts ) && ! $override_flag ) {
						// Partial save: skip writing custom_dates so the
						// previous (clean) value is preserved. Queue a
						// warning notice listing the offending dates —
						// studio fixes the rows or ticks the override
						// checkbox and re-submits.
						$this->queue_save_notice(
							'warning',
							$this->format_custom_date_conflict_notice( $conflicts )
						);
						$rule_is_valid = false;
					} else {
						update_post_meta( $post_id, 'gg_class_course_custom_dates', wp_json_encode( $sanitized_rows, JSON_UNESCAPED_UNICODE ) );
						update_post_meta( $post_id, 'gg_class_total_sessions', count( $sanitized_rows ) );

						if ( ! empty( $conflicts ) && $override_flag ) {
							Logger::info(
								'ClassMetaBox: enrollment custom-dates saved with conflict override.',
								[
									'class_id'       => $post_id,
									'user_id'        => get_current_user_id(),
									'conflict_count' => count( $conflicts ),
									'row_count'      => count( $sanitized_rows ),
								]
							);
						}

						// Replace the synthetic block's start_date with the
						// earliest custom date so apply-scope SQL has a
						// reasonable lower bound. Mark rule valid so the
						// post-save SessionGenerator run picks up the new
						// custom dates.
						$sanitized_blocks[0]['start_date'] = (string) $sanitized_rows[0]['date'];
						$rule_is_valid                     = true;
					}
				}
			}

			// Synthetic single-block representation used by the apply-scope
			// SQL loop below. The 'course' sentinel id matches what
			// SessionGenerator's enrollment branch tags onto generated rows
			// so the UPDATE finds the right sessions.
			$sanitized_blocks = [
				[
					'id'            => 'course',
					'label'         => '',
					'rrule'         => $course_rrule,
					'instructor_id' => null,
					'location_id'   => null,
					'room_id'       => null,
					'capacity'      => null,
					'start_date'    => '' !== $cstart ? $cstart : null,
				],
			];

			// Course is generation-ready when it has a start date, a positive
			// session count, and (for weekly/biweekly) at least one byday.
			// Custom-dates courses have no recurring start date ($cstart is
			// empty by design) — their validity was already resolved in the
			// 'custom' branch above, so this recurring recompute must not
			// clobber it back to false.
			if ( 'custom' !== $schedule_style ) {
				$rule_is_valid = (
					'' !== $cstart
					&& $total_sessions > 0
					&& ( ! in_array( $cfreq, [ 'WEEKLY', 'BIWEEKLY' ], true ) || ! empty( $cbyday ) )
				);
			}
		}

		// --- Apply scope to already-generated future sessions ---
		// Per the apply-scope modal, decide whether existing future sessions
		// should be overwritten with the new instructor/location/capacity.
		// Time-of-day changes are never pushed to existing rows — new times
		// only affect newly generated sessions.
		$apply_scope    = sanitize_text_field( wp_unslash( $_POST['gg_apply_sessions_scope'] ?? 'new_only' ) );
		$allowed_scopes = [ 'new_only', 'non_overridden', 'all' ];
		if ( ! in_array( $apply_scope, $allowed_scopes, true ) ) {
			$apply_scope = 'new_only';
		}

		if ( 'new_only' !== $apply_scope ) {
			global $wpdb;
			$sessions_t            = DbTables::sessions();
			$class_instructor_id   = absint( $_POST['gg_class_instructor_id'] ?? 0 );
			$class_location_id     = absint( $_POST['gg_class_location_id'] ?? 0 );
			// Phase 3 Stage 2: room is optional. 0 = no room assigned (rule
			// 122). Flows through the UPDATEs below as NULL since the column
			// is a nullable foreign-keyish ref and 0 has no meaning.
			$class_room_id         = absint( $_POST['gg_class_room_id'] ?? 0 );
			$class_capacity        = $capacity;

			// Block-aware apply: each block resolves its own
			// instructor/location/capacity (override OR class default), then
			// UPDATEs only sessions tagged with that block_id. This keeps
			// per-block overrides intact when the studio bumps a class-level
			// default — without this, the legacy class-wide UPDATE would
			// overwrite Block A's custom instructor with the new class
			// default just because the form was saved.
			//
			// Substitute-cleared dispatch (rule 51) collects ids first so we
			// fire the action once per session even though the UPDATE runs
			// per-block.
			$total_updated           = 0;
			$cleared_sub_session_ids = [];

			if ( 'all' === $apply_scope ) {
				$cleared_sub_session_ids = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT id FROM %i
						 WHERE class_id = %d
						   AND status = 'scheduled'
						   AND start_datetime > UTC_TIMESTAMP()
						   AND is_substitute = 1",
						$sessions_t,
						$post_id
					)
				);
			}

			foreach ( $sanitized_blocks as $blk ) {
				$block_id        = (string) ( $blk['id'] ?? '' );
				if ( '' === $block_id ) {
					continue;
				}
				$resolved_instr  = isset( $blk['instructor_id'] ) && null !== $blk['instructor_id']
					? (int) $blk['instructor_id']
					: $class_instructor_id;
				$resolved_loc    = isset( $blk['location_id'] ) && null !== $blk['location_id']
					? (int) $blk['location_id']
					: $class_location_id;
				$resolved_room   = isset( $blk['room_id'] ) && null !== $blk['room_id']
					? (int) $blk['room_id']
					: $class_room_id;
				$resolved_cap    = isset( $blk['capacity'] ) && null !== $blk['capacity']
					? (int) $blk['capacity']
					: $class_capacity;

				// room_id is a nullable column. NULLIF(%d, 0) maps 0 (no room
				// assigned) to SQL NULL and any other id to itself, so the
				// value rides a plain %d placeholder — no SQL fragment is
				// ever spliced into the query string (wp.org Round 8).
				if ( 'non_overridden' === $apply_scope ) {
					$rows = (int) $wpdb->query(
						$wpdb->prepare(
							"UPDATE %i
							 SET instructor_id = %d,
							     location_id   = %d,
							     room_id       = NULLIF(%d, 0),
							     capacity      = %d,
							     updated_at    = UTC_TIMESTAMP()
							 WHERE class_id = %d
							   AND schedule_block_id = %s
							   AND status = 'scheduled'
							   AND start_datetime > UTC_TIMESTAMP()
							   AND is_overridden = 0",
							$sessions_t,
							$resolved_instr,
							$resolved_loc,
							$resolved_room,
							$resolved_cap,
							$post_id,
							$block_id
						)
					);
				} else { // 'all'
					$rows = (int) $wpdb->query(
						$wpdb->prepare(
							"UPDATE %i
							 SET instructor_id     = %d,
							     sub_instructor_id = NULL,
							     is_substitute     = 0,
							     location_id       = %d,
							     room_id           = NULLIF(%d, 0),
							     capacity          = %d,
							     is_overridden     = 0,
							     updated_at        = UTC_TIMESTAMP()
							 WHERE class_id = %d
							   AND schedule_block_id = %s
							   AND status = 'scheduled'
							   AND start_datetime > UTC_TIMESTAMP()",
							$sessions_t,
							$resolved_instr,
							$resolved_loc,
							$resolved_room,
							$resolved_cap,
							$post_id,
							$block_id
						)
					);
				}

				$total_updated += $rows;
			}

			foreach ( (array) $cleared_sub_session_ids as $cleared_id ) {
				do_action(
					'gather_grove_substitute_cleared',
					(int) $cleared_id,
					$class_instructor_id
				);
			}

			// Team Teaching: push the class default co-team onto existing future
			// sessions too. Phase 0 has no per-session co overrides, so both
			// 'non_overridden' and 'all' replace each future session's co-team.
			\GatherGrove\Booking\Services\SessionInstructors::apply_class_team_to_future_sessions( $post_id );

			// Capacity just applied to upcoming sessions may have opened seats
			// on full ones — offer them to the waitlist (#255).
			( new \GatherGrove\Booking\Services\WaitlistService() )->offer_open_seats_for_class( $post_id );

			\GatherGrove\Booking\Utilities\Logger::info(
				'Class save applied to sessions.',
				[
					'class_id'         => $post_id,
					'scope'            => $apply_scope,
					'blocks_processed' => count( $sanitized_blocks ),
					'sessions_updated' => $total_updated,
					'saved_by'         => get_current_user_id(),
				]
			);
		}

		if ( 'active' === $status && $rule_is_valid ) {
			do_action( 'gather_grove_generate_sessions_for_class', $post_id );
		}

		$this->save_notifications_section( $post_id );
		$this->save_registration_window_section( $post_id );
		$this->save_refund_terms_section( $post_id );
	}

	/**
	 * Renders the per-class "Registration Closes" override (all class kinds).
	 * Inherit = use the studio-wide default (Settings → Bookings); Relative =
	 * a custom offset before each session start; Fixed = a hard date/time.
	 */
	/**
	 * "Online link" row: which link this class's online sessions use
	 * (OnlineLinkResolver level 2 / 3 / 5). Only takes effect for sessions
	 * at a virtual location; the prompt below it offers to move upcoming
	 * sessions once a change is saved.
	 *
	 * @param WP_Post $post          The class.
	 * @param int     $instructor_id The class's lead instructor (for the hint).
	 */
	private function render_online_link_row( WP_Post $post, int $instructor_id ): void {
		$mode       = OnlineLinkResolver::class_mode( (int) $post->ID );
		$custom_url = (string) get_post_meta( $post->ID, OnlineLinkResolver::CLASS_URL_META, true );
		$person     = mb_strtolower( LabelHelper::instructor_singular_for( $instructor_id ) );
		$room       = OnlineLinkResolver::instructor_room( $instructor_id );
		$zoom_on    = (bool) SettingsManager::get( 'integrations.zoom_enabled', false );
		?>
		<tr>
			<th scope="row"><?php esc_html_e( 'Online link', 'gather-grove-booking' ); ?></th>
			<td>
				<fieldset class="gg-booking-online-link">
					<legend class="screen-reader-text"><?php esc_html_e( 'Online link', 'gather-grove-booking' ); ?></legend>
					<label>
						<input type="radio" name="gg_class_online_link_mode" value="" <?php checked( OnlineLinkResolver::MODE_FACILITATOR, $mode ); ?>>
						<?php
						printf(
							/* translators: %s: the studio's word for an instructor, lowercase (e.g. "facilitator"). */
							esc_html__( 'Use the %s’s regular room', 'gather-grove-booking' ),
							esc_html( $person )
						);
						?>
					</label>
					<p class="description" style="margin:2px 0 8px 24px;">
						<?php
						if ( '' !== $room ) {
							echo esc_html( $room );
						} else {
							printf(
								/* translators: %s: the studio's word for an instructor, lowercase. */
								esc_html__( 'This %s has no regular room set, so sessions use the location’s link or an automatic Zoom meeting, as before.', 'gather-grove-booking' ),
								esc_html( $person )
							);
						}
						?>
					</p>
					<label>
						<input type="radio" name="gg_class_online_link_mode" value="zoom" <?php checked( OnlineLinkResolver::MODE_ZOOM, $mode ); ?>>
						<?php esc_html_e( 'Create a new Zoom meeting for each session', 'gather-grove-booking' ); ?>
					</label>
					<?php if ( ! $zoom_on ) : ?>
						<p class="description" style="margin:2px 0 8px 24px;">
							<?php esc_html_e( 'Zoom isn’t switched on in Settings → Integrations yet — until it is, sessions use the location’s link.', 'gather-grove-booking' ); ?>
						</p>
					<?php else : ?>
						<br>
					<?php endif; ?>
					<label>
						<input type="radio" name="gg_class_online_link_mode" value="custom" <?php checked( OnlineLinkResolver::MODE_CUSTOM, $mode ); ?>>
						<?php esc_html_e( 'Use this link:', 'gather-grove-booking' ); ?>
					</label>
					<input type="url" name="gg_class_online_link_url" id="gg_class_online_link_url"
						value="<?php echo esc_attr( $custom_url ); ?>" class="regular-text" placeholder="https://"
						aria-label="<?php esc_attr_e( 'Online link for every session of this class', 'gather-grove-booking' ); ?>">
				</fieldset>
				<p class="description">
					<?php esc_html_e( 'Applies to sessions at an online (virtual) location. One session can still get its own link from Sessions → Edit Session.', 'gather-grove-booking' ); ?>
				</p>
				<?php OnlineRoomAction::render_prompt( OnlineRoomService::SCOPE_CLASS, $post ); ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * Saves the "Online link" row. "Use this link" without a usable link
	 * falls back to the default (the facilitator's room), with a notice.
	 */
	private function save_online_link( int $post_id ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- save() verified the nonce.
		if ( ! isset( $_POST['gg_class_online_link_mode'] ) ) {
			return;
		}

		$mode = sanitize_key( wp_unslash( (string) $_POST['gg_class_online_link_mode'] ) );
		$url  = OnlineLinkResolver::sanitize_url( esc_url_raw( wp_unslash( (string) ( $_POST['gg_class_online_link_url'] ?? '' ) ) ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( ! in_array( $mode, [ OnlineLinkResolver::MODE_ZOOM, OnlineLinkResolver::MODE_CUSTOM ], true ) ) {
			$mode = OnlineLinkResolver::MODE_FACILITATOR;
		}

		if ( OnlineLinkResolver::MODE_CUSTOM === $mode && '' === $url ) {
			$mode = OnlineLinkResolver::MODE_FACILITATOR;
			$this->queue_save_notice( 'warning', __( 'Online link: "Use this link" needs a full web address (https://…), so this class was left on the regular-room setting.', 'gather-grove-booking' ) );
		}

		if ( OnlineLinkResolver::MODE_FACILITATOR === $mode ) {
			delete_post_meta( $post_id, OnlineLinkResolver::CLASS_MODE_META );
		} else {
			update_post_meta( $post_id, OnlineLinkResolver::CLASS_MODE_META, $mode );
		}

		// The typed link is kept even when another option is picked, so
		// switching back doesn't lose it.
		if ( '' === $url ) {
			delete_post_meta( $post_id, OnlineLinkResolver::CLASS_URL_META );
		} else {
			update_post_meta( $post_id, OnlineLinkResolver::CLASS_URL_META, $url );
		}
	}

	private function render_registration_window_section( WP_Post $post ): void {
		$mode = (string) get_post_meta( $post->ID, 'gg_class_registration_close_mode', true );
		$mode = in_array( $mode, [ 'relative', 'absolute' ], true ) ? $mode : 'inherit';
		$val  = (int) get_post_meta( $post->ID, 'gg_class_registration_close_value', true );
		$unit = (string) get_post_meta( $post->ID, 'gg_class_registration_close_unit', true );
		$unit = in_array( $unit, [ 'minutes', 'hours', 'days' ], true ) ? $unit : 'hours';
		$abs  = (string) get_post_meta( $post->ID, 'gg_class_registration_close_datetime', true );
		$abs  = str_replace( ' ', 'T', $abs );

		$units = [
			'minutes' => __( 'minutes', 'gather-grove-booking' ),
			'hours'   => __( 'hours', 'gather-grove-booking' ),
			'days'    => __( 'days', 'gather-grove-booking' ),
		];
		?>
		<h3 class="gg-booking-section-title"><?php esc_html_e( 'Registration Closes', 'gather-grove-booking' ); ?></h3>
		<p class="description"><?php esc_html_e( 'When registration/enrollment for this class stops. For drop-in and open-enrollment classes the cutoff applies before each session; for cohort courses it applies before the course starts.', 'gather-grove-booking' ); ?></p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="gg_class_registration_close_mode"><?php esc_html_e( 'Close mode', 'gather-grove-booking' ); ?></label></th>
				<td>
					<select name="gg_class_registration_close_mode" id="gg_class_registration_close_mode">
						<option value="inherit" <?php selected( $mode, 'inherit' ); ?>><?php esc_html_e( 'Use studio default (Settings → Bookings)', 'gather-grove-booking' ); ?></option>
						<option value="relative" <?php selected( $mode, 'relative' ); ?>><?php esc_html_e( 'Custom: a set time before start', 'gather-grove-booking' ); ?></option>
						<option value="absolute" <?php selected( $mode, 'absolute' ); ?>><?php esc_html_e( 'Fixed date & time', 'gather-grove-booking' ); ?></option>
					</select>
				</td>
			</tr>
			<tr class="gg-regclose-relative">
				<th scope="row"><?php esc_html_e( 'Closes', 'gather-grove-booking' ); ?></th>
				<td>
					<input type="number" name="gg_class_registration_close_value" value="<?php echo esc_attr( (string) $val ); ?>" min="0" step="1" class="small-text" />
					<select name="gg_class_registration_close_unit">
						<?php foreach ( $units as $k => $label ) : ?>
							<option value="<?php echo esc_attr( $k ); ?>" <?php selected( $unit, $k ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<?php esc_html_e( 'before start', 'gather-grove-booking' ); ?>
				</td>
			</tr>
			<tr class="gg-regclose-absolute">
				<th scope="row"><label for="gg_class_registration_close_datetime"><?php esc_html_e( 'Closes on', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="datetime-local" name="gg_class_registration_close_datetime" id="gg_class_registration_close_datetime" value="<?php echo esc_attr( $abs ); ?>" />
					<p class="description"><?php esc_html_e( 'In your studio timezone.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
		ob_start();
		?>
		( function () {
			var sel = document.getElementById( 'gg_class_registration_close_mode' );
			if ( ! sel ) { return; }
			function sync() {
				var rel = document.querySelector( '.gg-regclose-relative' );
				var abs = document.querySelector( '.gg-regclose-absolute' );
				if ( rel ) { rel.style.display = ( 'relative' === sel.value ) ? '' : 'none'; }
				if ( abs ) { abs.style.display = ( 'absolute' === sel.value ) ? '' : 'none'; }
			}
			sel.addEventListener( 'change', sync );
			sync();
		} )();
		<?php
		$inline_js = (string) ob_get_clean();
		wp_add_inline_script( 'gather-grove-admin', $inline_js );
	}

	/**
	 * Persists the per-class registration-close override (runs for all classes).
	 */
	/**
	 * Per-class refund terms (rule 184): this class's own cancellation window,
	 * where money goes on a cancel, and its late-cancel fee. Each blank field
	 * keeps the studio's (Settings → Booking → Refund terms). RefundTerms is
	 * the only reader.
	 */
	private function render_refund_terms_section( WP_Post $post ): void {
		$on     = '1' === (string) get_post_meta( $post->ID, \GatherGrove\Booking\Services\RefundTerms::META_OVERRIDE, true );
		$window = (string) get_post_meta( $post->ID, \GatherGrove\Booking\Services\RefundTerms::META_WINDOW, true );
		$to     = (string) get_post_meta( $post->ID, \GatherGrove\Booking\Services\RefundTerms::META_REFUND_TO, true );
		$fee    = (string) get_post_meta( $post->ID, \GatherGrove\Booking\Services\RefundTerms::META_LATE_FEE, true );
		$studio = \GatherGrove\Booking\Services\RefundTerms::studio();
		?>
		<h3 class="gg-booking-section-title"><?php esc_html_e( 'Refund terms', 'gather-grove-booking' ); ?></h3>
		<p class="description"><?php esc_html_e( 'What a client gets back when they cancel a booking for this class. Leave this off to use the studio\'s terms. Course enrollments use the Cancellation Refund Policy in the course section instead.', 'gather-grove-booking' ); ?></p>
		<p class="description"><strong><?php esc_html_e( 'Studio terms:', 'gather-grove-booking' ); ?></strong> <?php echo esc_html( \GatherGrove\Booking\Services\RefundTerms::describe( $studio ) ); ?></p>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Own terms', 'gather-grove-booking' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="gg_class_refund_terms_override" value="1" <?php checked( $on ); ?>>
						<?php esc_html_e( 'Use different refund terms for this class', 'gather-grove-booking' ); ?>
					</label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_class_refund_window_hours"><?php esc_html_e( 'Cancellation window (hours)', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="number" name="gg_class_refund_window_hours" id="gg_class_refund_window_hours" value="<?php echo esc_attr( $window ); ?>" min="0" step="1" class="small-text" placeholder="<?php echo esc_attr( (string) $studio['window_hours'] ); ?>">
					<p class="description"><?php esc_html_e( 'Blank = the studio\'s window. 0 = cancel any time with money back.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_class_refund_to"><?php esc_html_e( 'Money back as', 'gather-grove-booking' ); ?></label></th>
				<td>
					<select name="gg_class_refund_to" id="gg_class_refund_to">
						<option value="" <?php selected( $to, '' ); ?>><?php esc_html_e( 'Studio\'s choice', 'gather-grove-booking' ); ?></option>
						<option value="credit" <?php selected( $to, 'credit' ); ?>><?php esc_html_e( 'Studio credit', 'gather-grove-booking' ); ?></option>
						<option value="card" <?php selected( $to, 'card' ); ?>><?php esc_html_e( 'A refund the way they paid', 'gather-grove-booking' ); ?></option>
						<option value="choice" <?php selected( $to, 'choice' ); ?>><?php esc_html_e( 'The client chooses', 'gather-grove-booking' ); ?></option>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_class_late_cancel_fee_percent"><?php esc_html_e( 'Late-cancel fee (%)', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="number" name="gg_class_late_cancel_fee_percent" id="gg_class_late_cancel_fee_percent" value="<?php echo esc_attr( $fee ); ?>" min="0" max="100" step="1" class="small-text">
					<p class="description"><?php esc_html_e( 'Blank = the studio\'s rule. 0 = late cancels get nothing back. 1–99 = late cancels get their money back minus this fee.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/** Saves the per-class refund terms (rule 184). */
	private function save_refund_terms_section( int $post_id ): void {
		// save() verified this nonce before delegating; re-verifying keeps the
		// guard beside the request reads it protects.
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) ), self::NONCE_ACTION ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		update_post_meta( $post_id, \GatherGrove\Booking\Services\RefundTerms::META_OVERRIDE, ! empty( $_POST['gg_class_refund_terms_override'] ) ? '1' : '' );

		$window = trim( sanitize_text_field( wp_unslash( $_POST['gg_class_refund_window_hours'] ?? '' ) ) );
		update_post_meta( $post_id, \GatherGrove\Booking\Services\RefundTerms::META_WINDOW, '' !== $window && is_numeric( $window ) ? (string) absint( $window ) : '' );

		$to = sanitize_key( wp_unslash( $_POST['gg_class_refund_to'] ?? '' ) );
		update_post_meta( $post_id, \GatherGrove\Booking\Services\RefundTerms::META_REFUND_TO, in_array( $to, [ 'credit', 'card', 'choice' ], true ) ? $to : '' );

		$fee = trim( sanitize_text_field( wp_unslash( $_POST['gg_class_late_cancel_fee_percent'] ?? '' ) ) );
		update_post_meta( $post_id, \GatherGrove\Booking\Services\RefundTerms::META_LATE_FEE, '' !== $fee && is_numeric( $fee ) ? (string) \GatherGrove\Booking\Services\RefundTerms::normalize_fee( $fee ) : '' );

		\GatherGrove\Booking\Services\RefundTerms::flush();
	}

	private function save_registration_window_section( int $post_id ): void {
		// save() verified this nonce before delegating; re-verifying keeps the
		// guard beside the request reads it protects.
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) ), self::NONCE_ACTION ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$mode = sanitize_text_field( wp_unslash( $_POST['gg_class_registration_close_mode'] ?? 'inherit' ) );
		$mode = in_array( $mode, [ 'relative', 'absolute' ], true ) ? $mode : 'inherit';
		update_post_meta( $post_id, 'gg_class_registration_close_mode', $mode );

		$val = absint( $_POST['gg_class_registration_close_value'] ?? 0 );
		update_post_meta( $post_id, 'gg_class_registration_close_value', $val );

		$unit = sanitize_text_field( wp_unslash( $_POST['gg_class_registration_close_unit'] ?? 'hours' ) );
		$unit = in_array( $unit, [ 'minutes', 'hours', 'days' ], true ) ? $unit : 'hours';
		update_post_meta( $post_id, 'gg_class_registration_close_unit', $unit );

		// datetime-local arrives as 'Y-m-d\TH:i'; store normalised, or clear.
		$abs_raw = sanitize_text_field( wp_unslash( $_POST['gg_class_registration_close_datetime'] ?? '' ) );
		$abs     = '';
		if ( '' !== $abs_raw ) {
			$norm = str_replace( 'T', ' ', $abs_raw );
			$dt   = \DateTime::createFromFormat( 'Y-m-d H:i', $norm ) ?: \DateTime::createFromFormat( 'Y-m-d H:i:s', $norm );
			if ( $dt instanceof \DateTime ) {
				$abs = $dt->format( 'Y-m-d H:i:s' );
			}
		}
		update_post_meta( $post_id, 'gg_class_registration_close_datetime', $abs );
	}

	/**
	 * Renders the per-class email notification overrides section.
	 *
	 * Iterates AutomationType::all() filtered to per_class-eligible
	 * types and emits a row per type with inherit/on/off radios, an
	 * optional delay override, and a custom-body textarea (when the
	 * type carries one — pre_class_prep is the only Phase 1 type that
	 * really benefits from class-specific copy, but the field is
	 * available for all per-class types so studios can tailor any).
	 */
	private function render_notifications_section( WP_Post $post ): void {
		$per_class = array_filter(
			AutomationType::all(),
			static fn( array $meta ): bool => (bool) $meta['per_class']
		);
		if ( empty( $per_class ) ) {
			return;
		}
		?>
		<details class="gg-booking-meta-section" data-section="notifications" open>
		<summary class="gg-booking-meta-section-title"><?php esc_html_e( 'Email Notifications', 'gather-grove-booking' ); ?></summary>
		<div class="gg-booking-meta-section__body">
		<p class="description" style="max-width:680px;">
			<?php esc_html_e( "Override automated notifications for this class. \"Inherit\" uses the global setting under Settings → Email → Automated. Custom Body, when set, replaces the global template intro paragraph for this class only.", 'gather-grove-booking' ); ?>
		</p>

		<table class="form-table" role="presentation">
			<?php foreach ( $per_class as $type => $meta ) : ?>
				<?php
				$enabled_meta = (string) get_post_meta( $post->ID, 'gg_class_notif_' . $type . '_enabled', true );
				$delay_meta   = (string) get_post_meta( $post->ID, 'gg_class_notif_' . $type . '_delay', true );
				$body_meta    = (string) get_post_meta( $post->ID, 'gg_class_notif_' . $type . '_body', true );
				$resolved     = AutomationConfig::resolve( $type, $post->ID );
				$has_delay    = null !== $resolved['delay'];
				$delay_unit   = (string) ( $resolved['unit'] ?? '' );
				$radio_name   = 'gg_class_notif_' . $type . '_enabled';
				$delay_name   = 'gg_class_notif_' . $type . '_delay';
				$body_name    = 'gg_class_notif_' . $type . '_body';
				?>
				<tr>
					<th scope="row">
						<label><?php echo esc_html( (string) $meta['label'] ); ?></label>
						<p class="description" style="font-weight:normal;margin-top:4px;">
							<?php echo esc_html( (string) $meta['description'] ); ?>
						</p>
					</th>
					<td>
						<?php if ( ! empty( $resolved['covered'] ) ) : ?>
							<p class="description gg-booking-muted">
								<?php esc_html_e( 'Another Gather Grove plugin sends this email right now, so Booking won’t — for this class too. See Settings → Email → Automated.', 'gather-grove-booking' ); ?>
							</p>
						<?php endif; ?>
						<fieldset>
							<label style="margin-right:14px;">
								<input type="radio" name="<?php echo esc_attr( $radio_name ); ?>" value="" <?php checked( '', $enabled_meta ); ?>>
								<?php esc_html_e( 'Inherit', 'gather-grove-booking' ); ?>
							</label>
							<label style="margin-right:14px;">
								<input type="radio" name="<?php echo esc_attr( $radio_name ); ?>" value="1" <?php checked( '1', $enabled_meta ); ?>>
								<?php esc_html_e( 'On', 'gather-grove-booking' ); ?>
							</label>
							<label>
								<input type="radio" name="<?php echo esc_attr( $radio_name ); ?>" value="0" <?php checked( '0', $enabled_meta ); ?>>
								<?php esc_html_e( 'Off', 'gather-grove-booking' ); ?>
							</label>
						</fieldset>

						<?php if ( $has_delay ) : ?>
							<p style="margin:10px 0 4px;">
								<label for="<?php echo esc_attr( $delay_name ); ?>">
									<?php
									switch ( $delay_unit ) {
										case 'days':
											esc_html_e( 'Override delay (days):', 'gather-grove-booking' );
											break;
										case 'hours':
											esc_html_e( 'Override delay (hours):', 'gather-grove-booking' );
											break;
										case 'minutes':
											esc_html_e( 'Override delay (minutes):', 'gather-grove-booking' );
											break;
										case 'percent':
											esc_html_e( 'Override threshold (%):', 'gather-grove-booking' );
											break;
										default:
											esc_html_e( 'Override delay:', 'gather-grove-booking' );
											break;
									}
									?>
								</label>
								<input type="number"
									id="<?php echo esc_attr( $delay_name ); ?>"
									name="<?php echo esc_attr( $delay_name ); ?>"
									value="<?php echo esc_attr( $delay_meta ); ?>"
									min="0" step="1" class="small-text"
									placeholder="<?php echo esc_attr__( 'Inherit', 'gather-grove-booking' ); ?>">
							</p>
						<?php endif; ?>

						<p style="margin:10px 0 4px;">
							<label for="<?php echo esc_attr( $body_name ); ?>" style="display:block;font-weight:600;">
								<?php esc_html_e( 'Custom body for this class:', 'gather-grove-booking' ); ?>
							</label>
							<textarea
								id="<?php echo esc_attr( $body_name ); ?>"
								name="<?php echo esc_attr( $body_name ); ?>"
								rows="3"
								class="large-text"
								style="max-width:600px;"
								placeholder="<?php echo esc_attr__( 'Inherit global template body', 'gather-grove-booking' ); ?>"><?php echo esc_textarea( $body_meta ); ?></textarea>
						</p>
					</td>
				</tr>
			<?php endforeach; ?>
		</table>
		</div>
		</details>
		<?php
	}

	/**
	 * Persists per-class notification overrides. Empty values are deleted
	 * so the resolver falls back to global config.
	 */
	private function save_notifications_section( int $post_id ): void {
		// save() verified this nonce before delegating; re-verifying keeps the
		// guard beside the request reads it protects.
		if ( ! isset( $_POST[ self::NONCE_NAME ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_NAME ] ) ), self::NONCE_ACTION ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$per_class = array_filter(
			AutomationType::all(),
			static fn( array $meta ): bool => (bool) $meta['per_class']
		);

		foreach ( $per_class as $type => $_meta ) {
			$enabled_key = 'gg_class_notif_' . $type . '_enabled';
			$delay_key   = 'gg_class_notif_' . $type . '_delay';
			$body_key    = 'gg_class_notif_' . $type . '_body';

			// Enabled: '' (inherit), '1' (on), '0' (off). Anything else → inherit.
			$enabled_raw = isset( $_POST[ $enabled_key ] )
				? sanitize_text_field( wp_unslash( (string) $_POST[ $enabled_key ] ) )
				: '';
			if ( '' === $enabled_raw || ! in_array( $enabled_raw, [ '0', '1' ], true ) ) {
				delete_post_meta( $post_id, $enabled_key );
			} else {
				update_post_meta( $post_id, $enabled_key, $enabled_raw );
			}

			// Delay: numeric string only. Empty / non-numeric → inherit.
			$delay_raw = isset( $_POST[ $delay_key ] )
				? sanitize_text_field( wp_unslash( (string) $_POST[ $delay_key ] ) )
				: '';
			if ( '' === $delay_raw || ! is_numeric( $delay_raw ) ) {
				delete_post_meta( $post_id, $delay_key );
			} else {
				$delay = (int) $delay_raw;
				if ( $delay < 0 ) {
					$delay = 0;
				}
				if ( $delay > 3650 ) {
					$delay = 3650;
				}
				update_post_meta( $post_id, $delay_key, (string) $delay );
			}

			// Body: textarea content. Empty → inherit.
			$body_raw = isset( $_POST[ $body_key ] )
				? sanitize_textarea_field( wp_unslash( (string) $_POST[ $body_key ] ) )
				: '';
			if ( '' === $body_raw ) {
				delete_post_meta( $post_id, $body_key );
			} else {
				update_post_meta( $post_id, $body_key, $body_raw );
			}
		}
	}

	/**
	 * Renders the Schedules section — a repeater of one or more schedule
	 * blocks. Each block has its own RRULE and optional instructor /
	 * location / capacity overrides.
	 *
	 * @param WP_Post                              $post           Class post.
	 * @param string                               $legacy_rule_json Legacy gg_class_recurrence_rule JSON, used to seed
	 *                                                              the first block on classes that pre-date PR 2.
	 * @param string                               $start_date_meta Legacy gg_class_start_date meta.
	 * @param int                                  $session_horizon Class-level horizon (days).
	 * @param array<string,string>                 $freq_options    Map of FREQ value → display label.
	 * @param array<string,string>                 $day_options     Map of byday code → display label.
	 * @param \WP_Post[]                           $instructors     Published ggrove_instructor posts.
	 * @param \WP_Post[]                           $locations       Published ggrove_location posts.
	 * @param int                                  $class_capacity  Class-level capacity (default for unset overrides).
	 * @param array<int,string>                    $ordinal_options Map of MONTHLY_BYDAY bysetpos → display label.
	 */
	private function render_schedule_blocks_section(
		WP_Post $post,
		string $legacy_rule_json,
		string $start_date_meta,
		int $session_horizon,
		array $freq_options,
		array $day_options,
		array $instructors,
		array $locations,
		array $rooms,
		int $class_capacity,
		array $ordinal_options = []
	): void {
		// Load existing blocks. Order: persisted JSON > legacy rule > empty seed.
		$blocks_json = (string) get_post_meta( $post->ID, 'gg_class_schedule_blocks', true );
		$blocks      = '' === $blocks_json ? [] : json_decode( $blocks_json, true );
		if ( ! is_array( $blocks ) ) {
			$blocks = [];
		}

		if ( empty( $blocks ) && '' !== $legacy_rule_json ) {
			$decoded = json_decode( $legacy_rule_json, true );
			if ( is_array( $decoded ) ) {
				$blocks = [
					[
						'id'            => \GatherGrove\Booking\Utilities\ScheduleBlock::PRIMARY_ID,
						'label'         => '',
						'rrule'         => $decoded,
						'instructor_id' => null,
						'location_id'   => null,
						'capacity'      => null,
						'start_date'    => '' !== $start_date_meta ? $start_date_meta : null,
					],
				];
			}
		}

		if ( empty( $blocks ) ) {
			$blocks = [
				[
					'id'            => \GatherGrove\Booking\Utilities\ScheduleBlock::PRIMARY_ID,
					'label'         => '',
					'rrule'         => [
						'freq'             => 'WEEKLY',
						'byday'            => [],
						'byhour'           => [ 9 ],
						'byminute'         => [ 0 ],
						'duration_minutes' => 60,
						'until'            => null,
					],
					'instructor_id' => null,
					'location_id'   => null,
					'capacity'      => null,
					'start_date'    => null,
				],
			];
		}
		?>
		<details class="gg-booking-meta-section" data-section="schedules" open>
		<summary class="gg-booking-meta-section-title"><?php esc_html_e( 'Schedules', 'gather-grove-booking' ); ?></summary>
		<div class="gg-booking-meta-section__body">
		<p class="description gg-booking-sched-section-help">
			<?php esc_html_e( 'Add one schedule per recurrence pattern. A class running Mon/Wed/Fri at 6:30 PM with one instructor and Tues/Fri/Sat at 9:30 AM with a different instructor would have two schedules.', 'gather-grove-booking' ); ?>
		</p>

		<div
			class="gg-booking-sched-blocks"
			id="gg-booking-sched-blocks"
			data-default-capacity="<?php echo esc_attr( (string) $class_capacity ); ?>"
		>
			<?php foreach ( $blocks as $i => $block ) : ?>
				<?php $this->render_schedule_block_row( (int) $i, $block, $freq_options, $day_options, $instructors, $locations, $rooms, $class_capacity, false, $ordinal_options ); ?>
			<?php endforeach; ?>
		</div>

		<?php $this->render_add_block_button(); ?>

		<table class="form-table" role="presentation">
			<tr class="gg-booking-recurrence-horizon-row">
				<th scope="row">
					<label for="gg_class_session_horizon">
						<?php esc_html_e( 'Generate Sessions (days ahead)', 'gather-grove-booking' ); ?>
					</label>
				</th>
				<td>
					<input
						type="number"
						name="gg_class_session_horizon"
						id="gg_class_session_horizon"
						value="<?php echo esc_attr( (string) $session_horizon ); ?>"
						min="30" max="365" step="1" class="small-text">
					<p class="description">
						<?php esc_html_e( 'Applies to every schedule on this class.', 'gather-grove-booking' ); ?>
					</p>
				</td>
			</tr>
		</table>

		<template id="gg-booking-sched-block-template">
			<?php
			$this->render_schedule_block_row(
				0, // Index is replaced client-side via __INDEX__.
				[
					'id'            => '__BLOCK_ID__',
					'label'         => '',
					'rrule'         => [
						'freq'             => 'WEEKLY',
						'byday'            => [],
						'byhour'           => [ 9 ],
						'byminute'         => [ 0 ],
						'duration_minutes' => 60,
						'until'            => null,
					],
					'instructor_id' => null,
					'location_id'   => null,
					'room_id'       => null,
					'capacity'      => null,
					'start_date'    => null,
				],
				$freq_options,
				$day_options,
				$instructors,
				$locations,
				$rooms,
				$class_capacity,
				true, // is_template
				$ordinal_options
			);
			?>
		</template>
		</div>
		</details>
		<?php
	}

	/**
	 * Renders the "Add another schedule" button.
	 */
	private function render_add_block_button(): void {
		?>
		<p class="gg-booking-sched-add-row">
			<button type="button" class="button" id="gg-booking-sched-add-block">
				+ <?php esc_html_e( 'Add another schedule', 'gather-grove-booking' ); ?>
			</button>
		</p>
		<?php
	}

	/**
	 * Renders a single schedule-block row for the repeater.
	 *
	 * @param int                  $index       Numeric form index.
	 * @param array<string,mixed>  $block       Block data.
	 * @param array<string,string> $freq_options Frequency labels.
	 * @param array<string,string> $day_options  Day-of-week labels.
	 * @param \WP_Post[]           $instructors  Published instructor posts.
	 * @param \WP_Post[]           $locations    Published location posts.
	 * @param int                  $class_capacity Class-level capacity (placeholder for the override field).
	 * @param bool                 $is_template  When true, emits __INDEX__ placeholders for client-side cloning.
	 * @param array<int,string>    $ordinal_options MONTHLY_BYDAY bysetpos labels (1st–4th, Last).
	 */
	private function render_schedule_block_row(
		int $index,
		array $block,
		array $freq_options,
		array $day_options,
		array $instructors,
		array $locations,
		array $rooms,
		int $class_capacity,
		bool $is_template,
		array $ordinal_options = []
	): void {
		$idx_token = $is_template ? '__INDEX__' : (string) $index;

		$rrule = isset( $block['rrule'] ) && is_array( $block['rrule'] ) ? $block['rrule'] : [];

		$block_id      = isset( $block['id'] ) ? (string) $block['id'] : '';
		$label         = isset( $block['label'] ) ? (string) $block['label'] : '';
		$freq          = isset( $rrule['freq'] ) && is_string( $rrule['freq'] ) ? $rrule['freq'] : 'WEEKLY';
		$byday         = isset( $rrule['byday'] ) && is_array( $rrule['byday'] ) ? $rrule['byday'] : [];
		$byhour        = isset( $rrule['byhour'] )
			? (int) ( is_array( $rrule['byhour'] ) ? ( $rrule['byhour'][0] ?? 9 ) : $rrule['byhour'] )
			: 9;
		$byminute      = isset( $rrule['byminute'] )
			? (int) ( is_array( $rrule['byminute'] ) ? ( $rrule['byminute'][0] ?? 0 ) : $rrule['byminute'] )
			: 0;
		$until         = isset( $rrule['until'] ) && is_string( $rrule['until'] ) ? $rrule['until'] : '';
		$start_date    = isset( $block['start_date'] ) && is_string( $block['start_date'] ) ? $block['start_date'] : '';
		$instructor_id = isset( $block['instructor_id'] ) ? (int) $block['instructor_id'] : 0;
		$location_id   = isset( $block['location_id'] ) ? (int) $block['location_id'] : 0;
		$room_id       = isset( $block['room_id'] ) ? (int) $block['room_id'] : 0;
		$capacity      = isset( $block['capacity'] ) ? (int) $block['capacity'] : 0;

		$is_once       = ( 'ONCE' === $freq );
		$shows_byday   = in_array( $freq, [ 'WEEKLY', 'BIWEEKLY' ], true );
		$name_prefix   = sprintf( 'gg_class_schedule_blocks[%s]', $idx_token );
		$tz_label      = DateTimeHelper::get_site_timezone();

		// MONTHLY_BYDAY picker state. A saved block shows its own weekday +
		// ordinal; anything else (template, other freqs) is left "auto" so
		// the JS derives both from Start Date the moment the studio switches
		// to this frequency — the same derivation the sanitizer runs on save.
		$is_monthly_byday = ( 'MONTHLY_BYDAY' === $freq );
		$byday_weekday    = $is_monthly_byday && isset( $byday[0] ) && is_string( $byday[0] ) ? $byday[0] : '';
		$bysetpos         = $is_monthly_byday && isset( $rrule['bysetpos'] ) && is_numeric( $rrule['bysetpos'] )
			? (int) $rrule['bysetpos']
			: 0;
		$byday_is_auto    = ( '' === $byday_weekday || 0 === $bysetpos );
		?>
		<details class="gg-booking-sched-block" open<?php echo $is_template ? ' data-gg-booking-template="1"' : ''; ?>>
			<summary class="gg-booking-sched-block-header">
				<span class="gg-booking-sched-block-title">
					<?php
					if ( '' !== $label ) {
						echo esc_html( $label );
					} else {
						esc_html_e( 'Schedule', 'gather-grove-booking' );
					}
					?>
				</span>
				<button type="button" class="button-link gg-booking-sched-block-remove" aria-label="<?php esc_attr_e( 'Remove this schedule', 'gather-grove-booking' ); ?>">
					<?php esc_html_e( 'Remove', 'gather-grove-booking' ); ?>
				</button>
			</summary>

			<input type="hidden" name="<?php echo esc_attr( $name_prefix . '[id]' ); ?>" value="<?php echo esc_attr( $block_id ); ?>">

			<table class="form-table gg-booking-sched-block-table" role="presentation">
				<tr>
					<th scope="row">
						<label><?php esc_html_e( 'Schedule Label', 'gather-grove-booking' ); ?></label>
					</th>
					<td>
						<input
							type="text"
							name="<?php echo esc_attr( $name_prefix . '[label]' ); ?>"
							value="<?php echo esc_attr( $label ); ?>"
							class="gg-booking-sched-block-label-input regular-text"
							placeholder="<?php esc_attr_e( 'e.g. Mon/Wed/Fri 6:30 PM with Pam', 'gather-grove-booking' ); ?>">
						<p class="description"><?php esc_html_e( 'Optional. Helps you identify the schedule when there are multiple.', 'gather-grove-booking' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label><?php esc_html_e( 'Frequency', 'gather-grove-booking' ); ?></label></th>
					<td>
						<select name="<?php echo esc_attr( $name_prefix . '[freq]' ); ?>" class="gg-booking-sched-block-freq">
							<?php foreach ( $freq_options as $value => $label_opt ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $freq, $value ); ?>>
									<?php echo esc_html( $label_opt ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</td>
				</tr>
				<tr class="gg-booking-sched-block-startdate-row">
					<th scope="row">
						<label class="gg-booking-sched-block-startdate-label">
							<?php echo esc_html( $is_once ? __( 'Event Date *', 'gather-grove-booking' ) : __( 'Start Date', 'gather-grove-booking' ) ); ?>
						</label>
					</th>
					<td>
						<input
							type="date"
							name="<?php echo esc_attr( $name_prefix . '[start_date]' ); ?>"
							value="<?php echo esc_attr( $start_date ); ?>">
						<p class="description"><?php esc_html_e( 'First date this schedule should run. Leave empty to start generating from today.', 'gather-grove-booking' ); ?></p>
					</td>
				</tr>
				<tr class="gg-booking-sched-block-monthly-byday-row" <?php echo $is_monthly_byday ? '' : 'style="display:none;"'; ?> data-gg-auto="<?php echo $byday_is_auto ? '1' : '0'; ?>">
					<th scope="row"><?php esc_html_e( 'Day of the Month', 'gather-grove-booking' ); ?></th>
					<td>
						<select name="<?php echo esc_attr( $name_prefix . '[bysetpos]' ); ?>" class="gg-booking-sched-block-bysetpos">
							<?php foreach ( $ordinal_options as $value => $label_opt ) : ?>
								<option value="<?php echo esc_attr( (string) $value ); ?>" <?php selected( $bysetpos, $value ); ?>>
									<?php echo esc_html( $label_opt ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<select name="<?php echo esc_attr( $name_prefix . '[byweekday]' ); ?>" class="gg-booking-sched-block-byweekday">
							<?php foreach ( $day_options as $value => $label_opt ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $byday_weekday, $value ); ?>>
									<?php echo esc_html( $label_opt ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<span class="description"><?php esc_html_e( 'of every month', 'gather-grove-booking' ); ?></span>
						<p class="description"><?php esc_html_e( 'Pre-filled from the Start Date (a Tuesday the 15th becomes "3rd Tuesday"). Pick "Last" for months where the 4th and 5th vary. Months without that weekday are skipped rather than moved.', 'gather-grove-booking' ); ?></p>
					</td>
				</tr>
				<tr class="gg-booking-sched-block-byday-row" <?php echo $shows_byday ? '' : 'style="display:none;"'; ?>>
					<th scope="row"><?php esc_html_e( 'Days of Week', 'gather-grove-booking' ); ?></th>
					<td>
						<?php foreach ( $day_options as $value => $label_opt ) : ?>
							<label style="margin-right:12px;">
								<input
									type="checkbox"
									name="<?php echo esc_attr( $name_prefix . '[byday][]' ); ?>"
									value="<?php echo esc_attr( $value ); ?>"
									<?php checked( in_array( $value, $byday, true ) ); ?>>
								<?php echo esc_html( $label_opt ); ?>
							</label>
						<?php endforeach; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Start Time', 'gather-grove-booking' ); ?></th>
					<td>
						<select name="<?php echo esc_attr( $name_prefix . '[byhour]' ); ?>">
							<?php for ( $h = 6; $h <= 21; $h++ ) : ?>
								<option value="<?php echo esc_attr( (string) $h ); ?>" <?php selected( $byhour, $h ); ?>>
									<?php echo esc_html( $this->format_hour_label( $h ) ); ?>
								</option>
							<?php endfor; ?>
						</select>
						<select name="<?php echo esc_attr( $name_prefix . '[byminute]' ); ?>">
							<option value="0" <?php selected( $byminute, 0 ); ?>><?php echo esc_html__( ':00', 'gather-grove-booking' ); ?></option>
							<option value="15" <?php selected( $byminute, 15 ); ?>><?php echo esc_html__( ':15', 'gather-grove-booking' ); ?></option>
							<option value="30" <?php selected( $byminute, 30 ); ?>><?php echo esc_html__( ':30', 'gather-grove-booking' ); ?></option>
							<option value="45" <?php selected( $byminute, 45 ); ?>><?php echo esc_html__( ':45', 'gather-grove-booking' ); ?></option>
						</select>
						<p class="description">
							<?php
							printf(
								/* translators: %s: timezone identifier, e.g. America/Denver */
								esc_html__( 'Time is in your studio\'s timezone (%s). DST is handled automatically.', 'gather-grove-booking' ),
								esc_html( $tz_label )
							);
							?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'End Date (optional)', 'gather-grove-booking' ); ?></th>
					<td>
						<input
							type="date"
							name="<?php echo esc_attr( $name_prefix . '[until]' ); ?>"
							value="<?php echo esc_attr( $until ); ?>">
						<p class="description"><?php esc_html_e( 'Leave empty for no end date.', 'gather-grove-booking' ); ?></p>
					</td>
				</tr>
				<?php
				
				
				// class-level instructor (SessionGenerator falls back to it).
				
				// also strips new overrides as defense-in-depth.
				
				?>
				<tr>
					<th scope="row"><?php esc_html_e( 'Location', 'gather-grove-booking' ); ?></th>
					<td>
						<select name="<?php echo esc_attr( $name_prefix . '[location_id]' ); ?>"
							class="gg-booking-room-cascade-trigger"
							data-room-target="<?php echo esc_attr( $name_prefix . '[room_id]' ); ?>">
							<option value="0"><?php esc_html_e( '— Use class default —', 'gather-grove-booking' ); ?></option>
							<?php foreach ( $locations as $location ) : ?>
								<option value="<?php echo esc_attr( (string) $location->ID ); ?>" <?php selected( $location_id, $location->ID ); ?>>
									<?php echo esc_html( $location->post_title ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Leave on default to use the class-level location.', 'gather-grove-booking' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Room', 'gather-grove-booking' ); ?></th>
					<td>
						<select name="<?php echo esc_attr( $name_prefix . '[room_id]' ); ?>" class="gg-booking-room-cascade-target">
							<option value="0" data-location-id="0"><?php esc_html_e( '— Use class default —', 'gather-grove-booking' ); ?></option>
							<?php foreach ( $rooms as $room ) : ?>
								<option
									value="<?php echo esc_attr( (string) $room->ID ); ?>"
									data-location-id="<?php echo esc_attr( (string) $room->location_id ); ?>"
									<?php selected( $room_id, $room->ID ); ?>
								>
									<?php echo esc_html( $room->post_title ); ?>
								</option>
							<?php endforeach; ?>
						</select>
						<p class="description"><?php esc_html_e( 'Optional. Auto-filters to rooms within the chosen location. Leave on default to inherit the class-level room (or no room).', 'gather-grove-booking' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Capacity', 'gather-grove-booking' ); ?></th>
					<td>
						<input
							type="number"
							name="<?php echo esc_attr( $name_prefix . '[capacity]' ); ?>"
							value="<?php echo $capacity > 0 ? esc_attr( (string) $capacity ) : ''; ?>"
							min="1" max="500" step="1" class="small-text"
							placeholder="<?php echo esc_attr( (string) $class_capacity ); ?>">
						<p class="description"><?php esc_html_e( 'Leave empty to use the class-level capacity.', 'gather-grove-booking' ); ?></p>
					</td>
				</tr>
			</table>
		</details>
		<?php
	}

	/**
	 * Drop-in-only Class Mode field for the free WordPress.org build. The
	 * enrollment-courses feature (and its mode option) is absent there, so the
	 * field offers a single drop-in option. Kept in both builds.
	 */
	private function render_class_mode_field_free(): void {
		?>
		<select name="gg_class_mode" id="gg_class_mode" class="gg-booking-class-mode">
			<option value="dropin" selected>
				<?php esc_html_e( 'Drop-in (sessions sell individually)', 'gather-grove-booking' ); ?>
			</option>
		</select>
		<p class="description">
			<?php esc_html_e( 'Drop-in classes sell sessions individually using the schedules below.', 'gather-grove-booking' ); ?>
		</p>
		<?php
	}

	/**
	 * Renders a single Custom Date row for the Course Design custom-dates
	 * repeater. The "Customize" expander reveals optional per-row
	 * instructor / location / room override dropdowns; blank dropdowns
	 * (value="0") inherit the class-level setting at session generation
	 * time. The row template (idx="__GG_IDX__") is cloned by JS on
	 * "Add Date" click — placeholders are replaced with a fresh integer
	 * index before injection so name="..." stays unique.
	 *
	 * @param int|string                                            $idx          Row index (int for real rows, "__GG_IDX__" for the JS template).
	 * @param array<string, mixed>                                  $row          Existing row data (may be empty for new rows).
	 * @param array<int, \WP_Post>                                  $instructors  Available instructor CPT posts.
	 * @param array<int, \WP_Post>                                  $locations    Available location CPT posts.
	 * @param array<int, \WP_Post>                                  $rooms        Available room CPT posts (rule 122).
	 * @param bool                                                  $is_template  When true, this is the hidden JS template — render with empty values, do not pre-select anything.
	 */
	private function render_custom_date_row(
		int|string $idx,
		array $row,
		array $instructors,
		array $locations,
		array $rooms,
		bool $is_template = false
	): void {
		$idx_attr        = (string) $idx;
		$date            = $is_template ? '' : (string) ( $row['date'] ?? '' );
		$start_time      = $is_template ? '' : (string) ( $row['start_time'] ?? '' );
		$end_time        = $is_template ? '' : (string) ( $row['end_time'] ?? '' );
		$instructor_id   = $is_template ? 0 : (int) ( $row['instructor_id'] ?? 0 );
		$location_id     = $is_template ? 0 : (int) ( $row['location_id'] ?? 0 );
		$room_id         = $is_template ? 0 : (int) ( $row['room_id'] ?? 0 );
		$has_override    = ( $instructor_id > 0 || $location_id > 0 || $room_id > 0 );
		$row_classes     = 'gg-booking-course-custom-date-row';
		?>
		<tr class="<?php echo esc_attr( $row_classes ); ?>" data-row-idx="<?php echo esc_attr( $idx_attr ); ?>">
			<td>
				<input type="date" name="gg_class_course_custom_dates[<?php echo esc_attr( $idx_attr ); ?>][date]"
					value="<?php echo esc_attr( $date ); ?>" class="gg-booking-course-custom-date-input" style="width:100%;">
			</td>
			<td>
				<input type="time" name="gg_class_course_custom_dates[<?php echo esc_attr( $idx_attr ); ?>][start_time]"
					value="<?php echo esc_attr( $start_time ); ?>" style="width:100%;">
			</td>
			<td>
				<input type="time" name="gg_class_course_custom_dates[<?php echo esc_attr( $idx_attr ); ?>][end_time]"
					value="<?php echo esc_attr( $end_time ); ?>" style="width:100%;">
			</td>
			<td>
				<details class="gg-booking-course-custom-overrides" <?php echo $has_override ? 'open' : ''; ?>>
					<summary style="cursor:pointer;color:#2271b1;font-size:13px;">
						<?php echo $has_override
							? esc_html__( 'Customize ▾ (in use)', 'gather-grove-booking' )
							: esc_html__( 'Customize ▾', 'gather-grove-booking' ); ?>
					</summary>
					<div style="margin-top:6px;padding:6px 0;font-size:13px;">
						<label style="display:block;margin-bottom:4px;">
							<span style="display:inline-block;width:90px;color:#646970;"><?php esc_html_e( 'Instructor', 'gather-grove-booking' ); ?></span>
							<select name="gg_class_course_custom_dates[<?php echo esc_attr( $idx_attr ); ?>][instructor_id]">
								<option value="0"><?php esc_html_e( '— Use class default —', 'gather-grove-booking' ); ?></option>
								<?php foreach ( $instructors as $instructor ) : ?>
									<option value="<?php echo esc_attr( (string) $instructor->ID ); ?>" <?php selected( $instructor_id, $instructor->ID ); ?>>
										<?php echo esc_html( $instructor->post_title ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</label>
						<label style="display:block;margin-bottom:4px;">
							<span style="display:inline-block;width:90px;color:#646970;"><?php esc_html_e( 'Location', 'gather-grove-booking' ); ?></span>
							<select name="gg_class_course_custom_dates[<?php echo esc_attr( $idx_attr ); ?>][location_id]">
								<option value="0"><?php esc_html_e( '— Use class default —', 'gather-grove-booking' ); ?></option>
								<?php foreach ( $locations as $location ) : ?>
									<option value="<?php echo esc_attr( (string) $location->ID ); ?>" <?php selected( $location_id, $location->ID ); ?>>
										<?php echo esc_html( $location->post_title ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</label>
						<label style="display:block;">
							<span style="display:inline-block;width:90px;color:#646970;"><?php esc_html_e( 'Room', 'gather-grove-booking' ); ?></span>
							<select name="gg_class_course_custom_dates[<?php echo esc_attr( $idx_attr ); ?>][room_id]">
								<option value="0"><?php esc_html_e( '— Use class default —', 'gather-grove-booking' ); ?></option>
								<?php foreach ( $rooms as $room ) : ?>
									<option value="<?php echo esc_attr( (string) $room->ID ); ?>" <?php selected( $room_id, $room->ID ); ?>>
										<?php echo esc_html( $room->post_title ); ?>
									</option>
								<?php endforeach; ?>
							</select>
						</label>
					</div>
				</details>
			</td>
			<td>
				<button type="button" class="button-link button-link-delete gg-booking-course-custom-remove"
					aria-label="<?php esc_attr_e( 'Remove this date', 'gather-grove-booking' ); ?>">
					&times;
				</button>
			</td>
		</tr>
		<?php
	}

	/**
	 * Sanitises the raw repeater POST array into a clean
	 * gg_class_schedule_blocks structure.
	 *
	 * Per-block field handling:
	 *  - id: kept verbatim if alphanumeric/hyphenated; otherwise regenerated
	 *        as a fresh UUID. Brand-new rows from the JS template arrive
	 *        with a client-generated UUID; the regen path covers any path
	 *        where id is missing/blank/junk.
	 *  - label: trimmed; max 200 chars.
	 *  - freq / byday / byhour / byminute / until: re-uses the same
	 *        whitelists the legacy single-recurrence handler used.
	 *  - MONTHLY_BYDAY only: `byweekday` (single MO–SU select) becomes the
	 *        one-element byday, and `bysetpos` (1–4 or -1 = last) is kept
	 *        on the rrule. Either missing/invalid → derived from start_date
	 *        ("3rd Tuesday" for a Tuesday the 17th); no start_date → today.
	 *        Every other frequency stores exactly the rrule shape it always
	 *        has — no bysetpos key is ever added to a MONTHLY/WEEKLY block.
	 *  - duration_minutes: comes from the class-level duration field — every
	 *        block currently shares the same duration (per PR 2 scope).
	 *  - start_date: validated as Y-m-d; '' or invalid → null.
	 *  - instructor_id / location_id / capacity: 0 means "use class default"
	 *        (stored as null in the JSON).
	 *
	 * Blocks with no usable recurrence pattern (e.g. WEEKLY without any
	 * byday checkboxes, or ONCE without a start_date) are kept — saving an
	 * incomplete block matches the legacy single-recurrence behaviour and
	 * SessionGenerator silently no-ops on them.
	 *
	 * @param array<int|string,array<string,mixed>> $raw      Raw $_POST['gg_class_schedule_blocks'] input.
	 * @param int                                   $duration Class-level duration in minutes.
	 *
	 * @return array<int,array<string,mixed>> Indexed array of sanitized blocks.
	 */
	private function sanitize_schedule_blocks( array $raw, int $duration ): array {
		$freq_whitelist   = [ 'WEEKLY', 'DAILY', 'BIWEEKLY', 'MONTHLY', 'MONTHLY_BYDAY', 'ONCE' ];
		$day_whitelist    = [ 'MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU' ];
		$hour_whitelist   = range( 6, 21 );
		$minute_whitelist = [ 0, 15, 30, 45 ];
		$setpos_whitelist = [ 1, 2, 3, 4, -1 ];

		$out      = [];
		$seen_ids = [];

		foreach ( $raw as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			// --- id: keep if it looks safe, else regenerate ---
			$raw_id = isset( $entry['id'] ) ? (string) $entry['id'] : '';
			$id     = preg_match( '/^[a-zA-Z0-9_-]{1,36}$/', $raw_id ) ? $raw_id : '';
			if ( '' === $id || isset( $seen_ids[ $id ] ) ) {
				// wp_generate_uuid4() returns 36 chars (hex + hyphens), within VARCHAR(36).
				$id = wp_generate_uuid4();
			}
			$seen_ids[ $id ] = true;

			$label = isset( $entry['label'] ) ? sanitize_text_field( (string) $entry['label'] ) : '';
			if ( strlen( $label ) > 200 ) {
				$label = substr( $label, 0, 200 );
			}

			$freq = isset( $entry['freq'] ) ? (string) $entry['freq'] : 'WEEKLY';
			$freq = in_array( $freq, $freq_whitelist, true ) ? $freq : 'WEEKLY';

			$byday_raw = isset( $entry['byday'] ) && is_array( $entry['byday'] )
				? array_map( 'sanitize_text_field', $entry['byday'] )
				: [];
			$byday = array_values( array_intersect( $byday_raw, $day_whitelist ) );

			$byhour = isset( $entry['byhour'] ) ? (int) $entry['byhour'] : 9;
			$byhour = in_array( $byhour, $hour_whitelist, true ) ? $byhour : 9;

			$byminute = isset( $entry['byminute'] ) ? (int) $entry['byminute'] : 0;
			$byminute = in_array( $byminute, $minute_whitelist, true ) ? $byminute : 0;

			$until_raw = isset( $entry['until'] ) ? sanitize_text_field( (string) $entry['until'] ) : '';
			$until     = null;
			if ( '' !== $until_raw ) {
				$d = \DateTime::createFromFormat( 'Y-m-d', $until_raw );
				if ( $d instanceof \DateTime && $d->format( 'Y-m-d' ) === $until_raw ) {
					$until = $until_raw;
				}
			}

			$start_date_raw = isset( $entry['start_date'] ) ? sanitize_text_field( (string) $entry['start_date'] ) : '';
			$start_date     = null;
			if ( '' !== $start_date_raw ) {
				$sd = \DateTime::createFromFormat( 'Y-m-d', $start_date_raw );
				if ( $sd instanceof \DateTime && $sd->format( 'Y-m-d' ) === $start_date_raw ) {
					$start_date = $start_date_raw;
				}
			}

			$instructor_id = isset( $entry['instructor_id'] ) ? absint( $entry['instructor_id'] ) : 0;
			$location_id   = isset( $entry['location_id'] ) ? absint( $entry['location_id'] ) : 0;
			$room_id       = isset( $entry['room_id'] ) ? absint( $entry['room_id'] ) : 0;
			$capacity_raw  = isset( $entry['capacity'] ) ? absint( $entry['capacity'] ) : 0;
			$capacity      = $capacity_raw > 0 ? min( 500, max( 1, $capacity_raw ) ) : 0;

			$rrule = [
				'freq'             => $freq,
				'byday'            => $byday,
				'byhour'           => [ $byhour ],
				'byminute'         => [ $byminute ],
				'duration_minutes' => $duration,
				'until'            => $until,
			];

			if ( 'MONTHLY_BYDAY' === $freq ) {
				$defaults = self::monthly_byday_defaults_for_date( (string) $start_date );

				$weekday_raw = isset( $entry['byweekday'] ) ? sanitize_text_field( (string) $entry['byweekday'] ) : '';
				$weekday     = in_array( $weekday_raw, $day_whitelist, true ) ? $weekday_raw : $defaults['byday'];

				$setpos_raw = isset( $entry['bysetpos'] ) && is_numeric( $entry['bysetpos'] ) ? (int) $entry['bysetpos'] : 0;
				$setpos     = in_array( $setpos_raw, $setpos_whitelist, true ) ? $setpos_raw : $defaults['bysetpos'];

				$rrule['byday']    = [ $weekday ];
				$rrule['bysetpos'] = $setpos;
			}

			$out[] = [
				'id'            => $id,
				'label'         => $label,
				'rrule'         => $rrule,
				'instructor_id' => $instructor_id > 0 ? $instructor_id : null,
				'location_id'   => $location_id > 0 ? $location_id : null,
				'room_id'       => $room_id > 0 ? $room_id : null,
				'capacity'      => $capacity > 0 ? $capacity : null,
				'start_date'    => $start_date,
			];
		}

		return $out;
	}

	/**
	 * Derives the "Nth weekday" a MONTHLY_BYDAY block should default to from
	 * a Y-m-d date: 2026-09-15 (a Tuesday, the 15th) → 3rd Tuesday.
	 *
	 * A date that is the 5th of its weekday in the month is reported as
	 * "last" (-1) — the picker offers 1st–4th and Last, and a 5th-Tuesday
	 * rule would skip most months, which is never what a studio picking
	 * that date meant. An empty or unparseable date falls back to today in
	 * the site timezone, matching the "leave blank to start from today"
	 * contract of the start_date field.
	 *
	 * Mirrored in gather-grove-admin.js (ggMonthlyBydayDefaults) so the
	 * picker pre-fills identically before the save round-trip.
	 *
	 * @param string $ymd Y-m-d local date, or ''.
	 * @return array{byday:string, bysetpos:int}
	 */
	public static function monthly_byday_defaults_for_date( string $ymd ): array {
		$tz = new \DateTimeZone( DateTimeHelper::get_site_timezone() );

		$date = '' !== $ymd ? \DateTimeImmutable::createFromFormat( '!Y-m-d', $ymd, $tz ) : false;
		if ( ! $date instanceof \DateTimeImmutable || $date->format( 'Y-m-d' ) !== $ymd ) {
			$date = new \DateTimeImmutable( 'today', $tz );
		}

		$day_codes = [ 'MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU' ];
		$byday     = $day_codes[ (int) $date->format( 'N' ) - 1 ];
		$ordinal   = (int) ceil( (int) $date->format( 'j' ) / 7 );

		return [
			'byday'    => $byday,
			'bysetpos' => $ordinal >= 5 ? -1 : $ordinal,
		];
	}

	/**
	 * Cancels future scheduled sessions belonging to removed (orphan) blocks.
	 *
	 * Sessions that have any non-cancelled bookings are intentionally left
	 * alone — rule 11 forbids deleting booking records, and silently
	 * cancelling a session that someone is paid to attend would create a
	 * customer-service problem. The studio is notified about kept sessions
	 * so they can decide whether to manually cancel + refund.
	 *
	 * @param int      $class_id        Parent class.
	 * @param string[] $orphan_block_ids Block IDs that no longer exist on the class.
	 */
	private function cancel_orphan_block_sessions( int $class_id, array $orphan_block_ids ): void {
		global $wpdb;

		$sessions_t = DbTables::sessions();
		$bookings_t = DbTables::bookings();

		$total_cancelled = 0;
		$total_kept      = 0;

		foreach ( $orphan_block_ids as $block_id ) {
			$block_id = (string) $block_id;
			if ( '' === $block_id ) {
				continue;
			}

			// Total future scheduled rows for this orphan, before cleanup.
			$total = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM %i
					 WHERE class_id = %d
					   AND schedule_block_id = %s
					   AND status = 'scheduled'
					   AND start_datetime > UTC_TIMESTAMP()",
					$sessions_t,
					$class_id,
					$block_id
				)
			);

			if ( 0 === $total ) {
				continue;
			}

			// Cancel only those without any confirmed booking.
			$cancelled = (int) $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i s
					 SET s.status     = 'cancelled',
					     s.updated_at = UTC_TIMESTAMP()
					 WHERE s.class_id = %d
					   AND s.schedule_block_id = %s
					   AND s.status = 'scheduled'
					   AND s.start_datetime > UTC_TIMESTAMP()
					   AND NOT EXISTS (
					     SELECT 1 FROM %i b
					     WHERE b.session_id = s.id
					       AND b.status = 'confirmed'
					   )",
					$sessions_t,
					$class_id,
					$block_id,
					$bookings_t
				)
			);

			$total_cancelled += $cancelled;
			$total_kept      += max( 0, $total - $cancelled );
		}

		if ( $total_cancelled > 0 || $total_kept > 0 ) {
			\GatherGrove\Booking\Utilities\Logger::info(
				'Schedule block removed: cleaned up future sessions.',
				[
					'class_id'        => $class_id,
					'orphan_blocks'   => $orphan_block_ids,
					'sessions_cancelled' => $total_cancelled,
					'sessions_kept'   => $total_kept,
				]
			);

			if ( $total_cancelled > 0 && 0 === $total_kept ) {
				$this->queue_save_notice(
					'success',
					sprintf(
						/* translators: %d: number of sessions cancelled */
						esc_html( _n(
							'Schedule removed — %d future session was cancelled.',
							'Schedule removed — %d future sessions were cancelled.',
							$total_cancelled,
							'gather-grove-booking'
						) ),
						$total_cancelled
					)
				);
			} elseif ( $total_kept > 0 && 0 === $total_cancelled ) {
				$this->queue_save_notice(
					'warning',
					sprintf(
						/* translators: %d: number of sessions kept because they have bookings */
						esc_html( _n(
							'Schedule removed, but %d future session has bookings and was left alone — cancel it from the Sessions screen if needed.',
							'Schedule removed, but %d future sessions have bookings and were left alone — cancel them from the Sessions screen if needed.',
							$total_kept,
							'gather-grove-booking'
						) ),
						$total_kept
					)
				);
			} else {
				$this->queue_save_notice(
					'warning',
					sprintf(
						/* translators: 1: number cancelled, 2: number kept */
						esc_html__( 'Schedule removed — %1$d future session(s) cancelled. %2$d session(s) had bookings and were left alone; cancel them from the Sessions screen if needed.', 'gather-grove-booking' ),
						$total_cancelled,
						$total_kept
					)
				);
			}
		}
	}

	/**
	 * Detects pairs of blocks that share at least one (day, hour, minute)
	 * tuple — a sufficient condition for them to produce a colliding session
	 * at some point. Returns an array of human-readable "Day at HH:MM"
	 * strings for use in the warning notice.
	 *
	 * Approximation: doesn't enumerate concrete dates (which would be
	 * expensive); two blocks running on the same weekday at the same time
	 * but in non-overlapping date windows would still get flagged. The
	 * trade-off is conscious — see rule discussion in CLAUDE.md plan for
	 * PR 3. Studios who hit a false positive can ignore the warning.
	 *
	 * @param array<int, array<string, mixed>> $blocks
	 * @return string[]
	 */
	private function detect_block_collisions( array $blocks ): array {
		if ( count( $blocks ) < 2 ) {
			return [];
		}

		$day_names = [
			'MO' => __( 'Mon', 'gather-grove-booking' ),
			'TU' => __( 'Tue', 'gather-grove-booking' ),
			'WE' => __( 'Wed', 'gather-grove-booking' ),
			'TH' => __( 'Thu', 'gather-grove-booking' ),
			'FR' => __( 'Fri', 'gather-grove-booking' ),
			'SA' => __( 'Sat', 'gather-grove-booking' ),
			'SU' => __( 'Sun', 'gather-grove-booking' ),
		];

		// Build a multiset of (day, h, m) tuples → block index.
		$slot_to_blocks = [];
		foreach ( $blocks as $idx => $blk ) {
			$rrule  = is_array( $blk['rrule'] ?? null ) ? $blk['rrule'] : [];
			$freq   = (string) ( $rrule['freq'] ?? '' );
			$bydays = isset( $rrule['byday'] ) && is_array( $rrule['byday'] ) ? $rrule['byday'] : [];
			$bh     = isset( $rrule['byhour'][0] ) ? (int) $rrule['byhour'][0] : 0;
			$bm     = isset( $rrule['byminute'][0] ) ? (int) $rrule['byminute'][0] : 0;

			// ONCE blocks have a unique single date — they cannot collide via
			// the (day, hour, minute) tuple test.
			if ( 'ONCE' === $freq ) {
				continue;
			}

			// DAILY/MONTHLY don't carry meaningful byday selections — skip.
			// (DAILY would collide with everything; MONTHLY uses day-of-month,
			// not weekday. The simple weekday-based detector doesn't apply.)
			// MONTHLY_BYDAY is skipped too: "1st Tuesday" and "3rd Tuesday"
			// share a weekday but never a date, so the (day, h, m) tuple
			// would over-report.
			if ( ! in_array( $freq, [ 'WEEKLY', 'BIWEEKLY' ], true ) || empty( $bydays ) ) {
				continue;
			}

			foreach ( $bydays as $day ) {
				$slot                          = sprintf( '%s|%02d|%02d', (string) $day, $bh, $bm );
				$slot_to_blocks[ $slot ][]     = (int) $idx;
			}
		}

		$collisions = [];
		foreach ( $slot_to_blocks as $slot => $idxs ) {
			if ( count( array_unique( $idxs ) ) < 2 ) {
				continue;
			}
			[ $day, $h, $m ] = explode( '|', $slot );
			$day_label       = $day_names[ $day ] ?? $day;
			$collisions[]    = sprintf( '%s at %02d:%02d', $day_label, (int) $h, (int) $m );
		}

		return $collisions;
	}

	/**
	 * Formats an hour (0-23) as e.g. "9:00 AM" / "1:00 PM".
	 */
	private function format_hour_label( int $hour ): string {
		$period = $hour >= 12 ? 'PM' : 'AM';
		$h12    = $hour % 12;
		if ( 0 === $h12 ) {
			$h12 = 12;
		}
		return sprintf( '%d:00 %s', $h12, $period );
	}

	/**
	 * Cleans the raw POSTed custom-dates array into a canonical sorted
	 * shape. Drops fully-empty rows, validates date / time formats,
	 * enforces end > start, dedupes by (date, start_time), sorts
	 * chronologically. Override fields default to 0 (= inherit class
	 * setting at generation time, rule 122 for room).
	 *
	 * @param array<mixed> $raw POSTed gg_class_course_custom_dates payload.
	 * @return list<array{date:string, start_time:string, end_time:string, instructor_id:int, location_id:int, room_id:int}>
	 */
	private function sanitize_custom_date_rows( array $raw ): array {
		$clean = [];
		$seen  = [];

		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$date       = isset( $row['date'] ) ? sanitize_text_field( (string) $row['date'] ) : '';
			$start_time = isset( $row['start_time'] ) ? sanitize_text_field( (string) $row['start_time'] ) : '';
			$end_time   = isset( $row['end_time'] ) ? sanitize_text_field( (string) $row['end_time'] ) : '';

			// Skip fully-empty rows (template float row or studio cleared all fields).
			if ( '' === $date && '' === $start_time && '' === $end_time ) {
				continue;
			}

			// All three are required for a usable row — drop partials.
			if ( '' === $date || '' === $start_time || '' === $end_time ) {
				continue;
			}

			// Strict Y-m-d validation.
			$d = \DateTime::createFromFormat( 'Y-m-d', $date );
			if ( ! ( $d instanceof \DateTime ) || $d->format( 'Y-m-d' ) !== $date ) {
				continue;
			}

			// Strict H:i validation. <input type="time"> emits HH:MM.
			if ( ! preg_match( '/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $start_time )
				|| ! preg_match( '/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $end_time ) ) {
				continue;
			}

			// End must be strictly after start (same-day sessions only —
			// crossing midnight isn't a real use case for the workshop
			// pattern this feature targets).
			if ( strcmp( $end_time, $start_time ) <= 0 ) {
				continue;
			}

			$dedupe_key = $date . ' ' . $start_time;
			if ( isset( $seen[ $dedupe_key ] ) ) {
				continue;
			}
			$seen[ $dedupe_key ] = true;

			$clean[] = [
				'date'          => $date,
				'start_time'    => $start_time,
				'end_time'      => $end_time,
				'instructor_id' => isset( $row['instructor_id'] ) ? absint( $row['instructor_id'] ) : 0,
				'location_id'   => isset( $row['location_id'] ) ? absint( $row['location_id'] ) : 0,
				'room_id'       => isset( $row['room_id'] ) ? absint( $row['room_id'] ) : 0,
			];
		}

		// Chronological sort so the apply-scope start_date pick is the
		// earliest, and the rendered table reads naturally.
		usort(
			$clean,
			static fn( array $a, array $b ): int =>
				strcmp(
					$a['date'] . ' ' . $a['start_time'],
					$b['date'] . ' ' . $b['start_time']
				)
		);

		return $clean;
	}

	/**
	 * Formats a conflict list (from `detect_custom_date_conflicts()`) into
	 * the HTML payload of a warning admin notice. Lists each offending row
	 * with the date/time and the conflicting class name, plus a tail
	 * instruction pointing the studio at the override checkbox.
	 *
	 * @param list<array{row_idx:int, date:string, start:string, end:string, kind:string, conflict_label:string}> $conflicts
	 */
	private function format_custom_date_conflict_notice( array $conflicts ): string {
		$count    = count( $conflicts );
		$header   = sprintf(
			/* translators: %d: number of conflicts found */
			esc_html( _n(
				'<strong>%d custom date conflict</strong> blocked the save:',
				'<strong>%d custom date conflicts</strong> blocked the save:',
				$count,
				'gather-grove-booking'
			) ),
			$count
		);

		$rows_html = '<ul style="list-style:disc;margin:8px 0 8px 22px;">';
		foreach ( $conflicts as $c ) {
			$rows_html .= sprintf(
				'<li><strong>%s @ %s&ndash;%s</strong> %s %s</li>',
				esc_html( $c['date'] ),
				esc_html( $c['start'] ),
				esc_html( $c['end'] ),
				'room' === $c['kind']
					? esc_html__( 'shares a room with', 'gather-grove-booking' )
					: esc_html__( 'overlaps the instructor\'s', 'gather-grove-booking' ),
				esc_html( $c['conflict_label'] )
			);
		}
		$rows_html .= '</ul>';

		$tail = '<em>' . esc_html__( 'Your other Class Settings saved normally — only the Custom Dates rows were skipped. Fix the conflicts and re-save, or tick "Override conflict warnings and save anyway" below the Custom Dates table.', 'gather-grove-booking' ) . '</em>';

		return $header . $rows_html . $tail;
	}

	/**
	 * Walks the sanitized custom-date rows and returns any instructor /
	 * room conflicts against existing scheduled sessions. Bounded to the
	 * custom-dates save flow — NOT a general instructor double-booking
	 * feature (that's PR 5 territory, see ROADMAP "Instructor
	 * double-booking prevention").
	 *
	 * Time-range overlap is half-open per the RoomConflictChecker contract
	 * (rule 123): `a.start < b.end AND b.start < a.end`. Back-to-back
	 * sessions where one ends exactly when the next begins do NOT conflict.
	 * Sessions belonging to THIS class are excluded — re-saves of the same
	 * course shouldn't flag the course's own existing rows.
	 *
	 * Each row resolves: row override → class default → 0. Room defaults
	 * to 0 are skipped from the room check (rule 122: NULL rooms never
	 * conflict). Instructor 0 means "no instructor resolved" and skips the
	 * instructor check rather than erroring.
	 *
	 * @param int                                                                       $class_id           Post being saved (excluded from conflict scope).
	 * @param list<array{date:string, start_time:string, end_time:string, instructor_id:int, location_id:int, room_id:int}> $rows               Sanitized custom dates.
	 * @param int                                                                       $instructor_default Class-level instructor (used when row overrides unset).
	 * @param int                                                                       $location_default   Class-level location (drives timezone resolution).
	 * @param int                                                                       $room_default       Class-level room (used when row overrides unset).
	 * @return list<array{row_idx:int, date:string, start:string, end:string, kind:string, conflict_label:string}>
	 */
	private function detect_custom_date_conflicts(
		int $class_id,
		array $rows,
		int $instructor_default,
		int $location_default,
		int $room_default
	): array {
		global $wpdb;

		$conflicts = [];
		$sessions  = DbTables::sessions();

		// Resolve timezone once — every row uses the same location TZ unless
		// it overrides location (rare; out of scope to vary per row here).
		// Falls back to site TZ when no location is selected yet.
		$tz_string = '';
		if ( $location_default > 0 ) {
			$tz_string = (string) get_post_meta( $location_default, 'gg_location_timezone', true );
		}
		if ( '' === $tz_string ) {
			$tz_string = DateTimeHelper::get_site_timezone();
		}

		foreach ( $rows as $idx => $row ) {
			$row_instructor = $row['instructor_id'] > 0 ? $row['instructor_id'] : $instructor_default;
			$row_location   = $row['location_id']   > 0 ? $row['location_id']   : $location_default;
			$row_room       = $row['room_id']       > 0 ? $row['room_id']       : $room_default;

			// Resolve per-row TZ when row overrides location.
			$row_tz = $tz_string;
			if ( $row['location_id'] > 0 && $row['location_id'] !== $location_default ) {
				$loc_tz = (string) get_post_meta( $row['location_id'], 'gg_location_timezone', true );
				if ( '' !== $loc_tz ) {
					$row_tz = $loc_tz;
				}
			}

			// Build UTC datetime range. Skip the row on TZ failure rather
			// than blocking the whole save — sanitization passed the format,
			// so this should only ever fail on a deleted TZ name.
			try {
				$tz_obj  = new \DateTimeZone( $row_tz );
				$start_l = new \DateTimeImmutable( $row['date'] . ' ' . $row['start_time'], $tz_obj );
				$end_l   = new \DateTimeImmutable( $row['date'] . ' ' . $row['end_time'], $tz_obj );
				$utc     = new \DateTimeZone( 'UTC' );
				$start_u = $start_l->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
				$end_u   = $end_l->setTimezone( $utc )->format( 'Y-m-d H:i:s' );
			} catch ( \Exception $e ) {
				continue;
			}

			// --- Instructor conflict check ---
			if ( $row_instructor > 0 ) {
				$instr_hits = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT s.id, s.start_datetime, s.end_datetime, s.class_id, p.post_title AS class_title
						 FROM %i s
						 LEFT JOIN {$wpdb->posts} p ON p.ID = s.class_id
						 WHERE s.instructor_id = %d
						   AND s.class_id != %d
						   AND s.status = 'scheduled'
						   AND s.start_datetime < %s
						   AND s.end_datetime   > %s
						 LIMIT 10",
						$sessions,
						$row_instructor,
						$class_id,
						$end_u,
						$start_u
					)
				);

				foreach ( (array) $instr_hits as $hit ) {
					$conflicts[] = [
						'row_idx'        => (int) $idx,
						'date'           => $row['date'],
						'start'          => $row['start_time'],
						'end'            => $row['end_time'],
						'kind'           => 'instructor',
						'conflict_label' => sprintf(
							/* translators: 1: class name, 2: start datetime in studio TZ */
							__( '%1$s on %2$s', 'gather-grove-booking' ),
							$hit->class_title ?: __( '(untitled class)', 'gather-grove-booking' ),
							$hit->start_datetime
						),
					];
				}
			}

			// --- Room conflict check (reuses the existing helper) ---
			if ( $row_room > 0 ) {
				$room_hits = RoomConflictChecker::check_conflict(
					$row_room,
					$start_u,
					$end_u
				);
				foreach ( (array) $room_hits as $hit ) {
					// Don't flag conflicts with this same class's existing
					// sessions (re-saves shouldn't self-flag).
					if ( isset( $hit->class_id ) && (int) $hit->class_id === $class_id ) {
						continue;
					}
					$conflicts[] = [
						'row_idx'        => (int) $idx,
						'date'           => $row['date'],
						'start'          => $row['start_time'],
						'end'            => $row['end_time'],
						'kind'           => 'room',
						'conflict_label' => sprintf(
							/* translators: 1: class name, 2: start datetime */
							__( '%1$s on %2$s (same room)', 'gather-grove-booking' ),
							$hit->class_name ?? __( '(untitled class)', 'gather-grove-booking' ),
							$hit->when ?? ''
						),
					];
				}
			}
		}

		return $conflicts;
	}
}
