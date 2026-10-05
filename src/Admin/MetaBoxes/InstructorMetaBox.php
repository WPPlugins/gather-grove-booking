<?php
/**
 * Meta boxes for the ggrove_instructor post type.
 *
 * Renders the "Instructor Details" meta box and saves linked WP user,
 * profile photo, biography, specialties, and contact info.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\MetaBoxes;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\OnlineRoomAction;
use GatherGrove\Booking\Services\OnlineRoom\OnlineLinkResolver;
use GatherGrove\Booking\Services\OnlineRoom\OnlineRoomService;
use GatherGrove\Booking\Utilities\LabelHelper;
use WP_Post;

final class InstructorMetaBox {

	private const POST_TYPE    = 'ggrove_instructor';
	private const NONCE_NAME   = 'gather_grove_instructor_meta_nonce';
	private const NONCE_ACTION = 'gather_grove_save_instructor_meta';

	/**
	 * Registers WP hooks. Called once from Admin::init().
	 */
	public function init(): void {
		add_action( 'add_meta_boxes_' . self::POST_TYPE, [ $this, 'register' ] );
		add_action( 'save_post_' . self::POST_TYPE,      [ $this, 'save' ], 10, 2 );
	}

	/**
	 * Registers the meta box.
	 */
	public function register(): void {
		add_meta_box(
			'gg_instructor_details',
			esc_html__( 'Instructor Details', 'gather-grove-booking' ),
			[ $this, 'render' ],
			self::POST_TYPE,
			'normal',
			'high'
		);
	}

	/**
	 * Renders the meta box markup.
	 *
	 * @param WP_Post $post Current post being edited.
	 */
	public function render( WP_Post $post ): void {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );

		$linked_user_id = (int) get_post_meta( $post->ID, 'gg_instructor_user_id', true );

		// Self-heal stale meta: if the linked WP user was deleted outside the
		// plugin (e.g., via the Users screen or WP-CLI), the meta still holds
		// an orphan ID and the "Create Login Account" button would stay hidden
		// forever. Clear the stale value and reset to unlinked so the studio
		// can issue a new account without touching the database manually.
		if ( $linked_user_id > 0 && ! get_userdata( $linked_user_id ) ) {
			delete_post_meta( $post->ID, 'gg_instructor_user_id' );
			$linked_user_id = 0;
		}

		$photo_id       = (int) get_post_meta( $post->ID, 'gg_instructor_photo_id', true );
		$bio            = (string) get_post_meta( $post->ID, 'gg_instructor_bio', true );
		$video_url      = (string) get_post_meta( $post->ID, 'gg_instructor_video_url', true );
		$email          = (string) get_post_meta( $post->ID, 'gg_instructor_email', true );
		$phone          = (string) get_post_meta( $post->ID, 'gg_instructor_phone', true );
		$zoom_email     = (string) get_post_meta( $post->ID, 'gg_instructor_zoom_email', true );
		$regular_room   = (string) get_post_meta( $post->ID, OnlineLinkResolver::INSTRUCTOR_ROOM_META, true );

		// Specialties may be stored as JSON or as a serialized array (legacy). Normalize to array.
		$raw_specialties = get_post_meta( $post->ID, 'gg_instructor_specialties', true );
		$specialties     = [];
		if ( is_array( $raw_specialties ) ) {
			$specialties = $raw_specialties;
		} elseif ( is_string( $raw_specialties ) && '' !== $raw_specialties ) {
			$decoded = json_decode( $raw_specialties, true );
			if ( is_array( $decoded ) ) {
				$specialties = $decoded;
			}
		}
		$specialties = array_values( $specialties );

		// Show at least 3 rows, but keep any extras the instructor added
		// (add-more is supported now). Capped generously at save time.
		for ( $i = count( $specialties ); $i < 3; $i++ ) {
			$specialties[] = '';
		}

		// External links (personal site, socials, …) — repeatable {label,url}.
		// Always show at least one (empty) row so there's something to clone.
		$link_rows = \GatherGrove\Booking\Utilities\InstructorLinks::get( $post->ID );
		if ( empty( $link_rows ) ) {
			$link_rows = [ [ 'label' => '', 'url' => '' ] ];
		}

		// Build user-account dropdown: prefer users with the gg_instructor role,
		// but fall back to all users when no instructor-role users exist yet.
		$users = get_users( [ 'role' => 'gg_instructor', 'orderby' => 'display_name' ] );
		if ( empty( $users ) ) {
			$users = get_users( [ 'orderby' => 'display_name' ] );
		}

		$photo_url = $photo_id ? (string) wp_get_attachment_image_url( $photo_id, 'thumbnail' ) : '';
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row">
					<label for="gg_instructor_name"><?php esc_html_e( 'Instructor Name', 'gather-grove-booking' ); ?></label>
				</th>
				<td>
					<input
						type="text"
						id="gg_instructor_name"
						name="gg_instructor_name"
						value="<?php
						$gg_post  = get_post( $post->ID );
						$gg_title = '';
						if ( $gg_post && 'auto-draft' !== $gg_post->post_status && 'Auto Draft' !== $gg_post->post_title ) {
							$gg_title = $gg_post->post_title;
						}
						echo esc_attr( $gg_title );
					?>"
						class="large-text"
						placeholder="<?php esc_attr_e( 'e.g. Jane Smith', 'gather-grove-booking' ); ?>"
					>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_instructor_email"><?php esc_html_e( 'Contact Email (admin only)', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="email" name="gg_instructor_email" id="gg_instructor_email"
						value="<?php echo esc_attr( $email ); ?>" class="regular-text">
					<p class="description"><?php esc_html_e( 'Used when creating a WordPress login account below, and for direct contact only — never shown publicly.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_instructor_phone"><?php esc_html_e( 'Contact Phone (admin only)', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="tel" name="gg_instructor_phone" id="gg_instructor_phone"
						value="<?php echo esc_attr( $phone ); ?>" class="regular-text">
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_instructor_zoom_email"><?php esc_html_e( 'Zoom Host Email (admin only)', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="email" name="gg_instructor_zoom_email" id="gg_instructor_zoom_email"
						value="<?php echo esc_attr( $zoom_email ); ?>" class="regular-text">
					<p class="description"><?php esc_html_e( 'Auto-created Zoom meetings for this instructor\'s virtual sessions are hosted under this Zoom user. Must belong to a user on the studio\'s Zoom account. Leave blank to use the Default Host Email from Settings → Integrations.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<?php
			// Regular meeting room (OnlineLinkResolver level 3). Wording follows
			// the studio's word for an instructor (rule 124) — "Facilitator"
			// where a studio renamed it.
			$gg_person = mb_strtolower( LabelHelper::instructor_singular_for( (int) $post->ID ) );
			?>
			<tr>
				<th scope="row"><label for="gg_instructor_regular_room_url"><?php esc_html_e( 'My regular meeting room', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="url" name="gg_instructor_regular_room_url" id="gg_instructor_regular_room_url"
						value="<?php echo esc_attr( $regular_room ); ?>" class="large-text" placeholder="https://zoom.us/j/…">
					<p class="description"><?php
						printf(
							/* translators: %s: the studio's word for an instructor, lowercase (e.g. "facilitator"). */
							esc_html__( 'Optional. One link this %s uses for every online class — people always join the same room, and no separate Zoom meeting is created per session. A class can still choose its own link on its edit screen.', 'gather-grove-booking' ),
							esc_html( $gg_person )
						);
					?></p>
					<p class="description"><?php esc_html_e( 'To get a Zoom link: in the Zoom app or at zoom.us, open Meetings → Personal Room and copy the Invite Link (your Personal Meeting Room). Or schedule a meeting, tick Recurring meeting, choose "No Fixed Time", save, and copy its invite link. Turn on the waiting room or a passcode in Zoom if you want one.', 'gather-grove-booking' ); ?></p>
					<?php OnlineRoomAction::render_prompt( OnlineRoomService::SCOPE_INSTRUCTOR, $post ); ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_instructor_user_id"><?php esc_html_e( 'WordPress User Account', 'gather-grove-booking' ); ?></label></th>
				<td>
					<?php if ( 0 === $linked_user_id ) : ?>
					<div class="notice notice-warning inline gg-booking-notice gg-booking-instructor-no-account-notice">
						<p>
							<strong><?php esc_html_e( 'No login account yet', 'gather-grove-booking' ); ?></strong><br>
							<?php esc_html_e( 'This instructor can\'t sign in to the Instructor portal or receive booking-related emails until an account is created or linked below.', 'gather-grove-booking' ); ?>
						</p>
					</div>
					<?php endif; ?>

					<select name="gg_instructor_user_id" id="gg_instructor_user_id">
						<option value="0"><?php esc_html_e( '— No linked account —', 'gather-grove-booking' ); ?></option>
						<?php foreach ( $users as $user ) : ?>
							<option value="<?php echo esc_attr( (string) $user->ID ); ?>" <?php selected( $linked_user_id, $user->ID ); ?>>
								<?php echo esc_html( $user->display_name . ' (' . $user->user_login . ')' ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Link to an existing WordPress user account so this instructor can log in and view their schedule.', 'gather-grove-booking' ); ?></p>

					<?php if ( 0 === $linked_user_id ) : ?>
					<div id="gg-booking-create-instructor-account-wrap" style="margin-top:10px;">
						<button
							type="button"
							id="gg-booking-create-instructor-account-btn"
							class="button button-secondary"
							data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>"
							data-nonce="<?php echo esc_attr( wp_create_nonce( 'gather_grove_save_instructor_meta' ) ); ?>"
						>
							<?php esc_html_e( 'Create Login Account', 'gather-grove-booking' ); ?>
						</button>
						<span id="gg-booking-create-account-feedback"
							style="margin-left:10px;font-size:13px;display:none;"></span>
						<p class="description" style="margin-top:6px;">
							<?php esc_html_e( 'Creates a WordPress account using the Contact Email above and sends the instructor a password-set email. Save the post first if you have unsaved changes.', 'gather-grove-booking' ); ?>
						</p>
					</div>
					<?php else : ?>
					<div id="gg-booking-remove-instructor-account-wrap" style="margin-top:10px;">
						<button
							type="button"
							id="gg-booking-remove-instructor-account-btn"
							class="button button-link-delete"
							data-user-id="<?php echo esc_attr( (string) $linked_user_id ); ?>"
							data-post-id="<?php echo esc_attr( (string) $post->ID ); ?>"
							data-nonce="<?php echo esc_attr( wp_create_nonce( 'gather_grove_remove_instructor_account_' . $linked_user_id ) ); ?>"
						>
							<?php esc_html_e( 'Remove Login Account', 'gather-grove-booking' ); ?>
						</button>
						<span id="gg-booking-remove-account-feedback"
							style="margin-left:10px;font-size:13px;display:none;"></span>
						<p class="description" style="margin-top:6px;">
							<?php esc_html_e( 'Deletes this instructor\'s WordPress user account so they can no longer log in. The instructor record itself stays — use Trash on the post to archive. Any content they authored in WordPress is reassigned to you.', 'gather-grove-booking' ); ?>
						</p>
					</div>
					<?php endif; ?>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Profile Photo', 'gather-grove-booking' ); ?></th>
				<td>
					<button type="button" class="button gg-booking-upload-photo">
						<?php esc_html_e( 'Choose Photo', 'gather-grove-booking' ); ?>
					</button>
					<img id="gg-booking-instructor-photo-preview"
						src="<?php echo esc_url( $photo_url ); ?>"
						alt=""
						style="max-width:150px; margin-top:8px; display:<?php echo $photo_url ? 'block' : 'none'; ?>;">
					<input type="hidden"
						name="gg_instructor_photo_id"
						id="gg-booking-instructor-photo-id"
						value="<?php echo esc_attr( (string) $photo_id ); ?>">
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_instructor_bio"><?php esc_html_e( 'Biography', 'gather-grove-booking' ); ?></label></th>
				<td>
					<?php
					wp_editor(
						$bio,
						'gg_instructor_bio',
						[
							'textarea_name' => 'gg_instructor_bio',
							'textarea_rows' => 6,
							'media_buttons' => false,
							'teeny'         => true,
							'quicktags'     => true,
						]
					);
					?>
					<p class="description"><?php esc_html_e( 'Shown on the instructor profile widget. Basic formatting (bold, lists, links) is supported.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_instructor_video_url"><?php esc_html_e( 'Intro Video URL', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="url"
						id="gg_instructor_video_url"
						name="gg_instructor_video_url"
						value="<?php echo esc_attr( $video_url ); ?>"
						class="regular-text"
						placeholder="https://youtu.be/…">
					<p class="description"><?php esc_html_e( 'Optional. Paste a YouTube or Vimeo link, or a link to a video file you host, to show an intro video on the instructor profile.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Specialties', 'gather-grove-booking' ); ?></th>
				<td>
					<div class="gg-repeat" data-gg-repeat="specialties">
						<div class="gg-repeat__rows">
							<?php foreach ( $specialties as $specialty ) : ?>
								<div class="gg-repeat__row">
									<input type="text"
										name="gg_instructor_specialties[]"
										value="<?php echo esc_attr( $specialty ); ?>"
										placeholder="<?php echo esc_attr__( 'e.g. Vinyasa Yoga', 'gather-grove-booking' ); ?>"
										class="regular-text">
									<button type="button" class="button-link gg-repeat__remove"><?php esc_html_e( 'Remove', 'gather-grove-booking' ); ?></button>
								</div>
							<?php endforeach; ?>
						</div>
						<button type="button" class="button gg-repeat__add"><?php esc_html_e( '+ Add specialty', 'gather-grove-booking' ); ?></button>
					</div>
					<p class="description"><?php esc_html_e( 'Shown on the instructor profile.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'External Links', 'gather-grove-booking' ); ?></th>
				<td>
					<div class="gg-repeat" data-gg-repeat="links">
						<div class="gg-repeat__rows">
							<?php foreach ( $link_rows as $i => $row ) : ?>
								<div class="gg-repeat__row gg-repeat__row--link">
									<input type="text"
										name="gg_instructor_links[<?php echo (int) $i; ?>][label]"
										data-key="label"
										value="<?php echo esc_attr( (string) ( $row['label'] ?? '' ) ); ?>"
										placeholder="<?php echo esc_attr__( 'Label (e.g. Instagram)', 'gather-grove-booking' ); ?>"
										class="regular-text">
									<input type="url"
										name="gg_instructor_links[<?php echo (int) $i; ?>][url]"
										data-key="url"
										value="<?php echo esc_attr( (string) ( $row['url'] ?? '' ) ); ?>"
										placeholder="https://"
										class="regular-text">
									<button type="button" class="button-link gg-repeat__remove"><?php esc_html_e( 'Remove', 'gather-grove-booking' ); ?></button>
								</div>
							<?php endforeach; ?>
						</div>
						<button type="button" class="button gg-repeat__add"><?php esc_html_e( '+ Add link', 'gather-grove-booking' ); ?></button>
					</div>
					<p class="description"><?php esc_html_e( 'Personal site, social profiles, portfolio — shown as clickable pills on the instructor profile.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="gg_instructor_notification_cadence"><?php esc_html_e( 'Booking Notifications', 'gather-grove-booking' ); ?></label>
				</th>
				<td>
					<select id="gg_instructor_notification_cadence" name="gg_instructor_notification_cadence">
						<?php
						$cadence = get_post_meta( $post->ID, 'gg_instructor_notification_cadence', true ) ?: 'immediate';
						$cadence_options = [
							'immediate' => __( 'Immediate — notify on every booking', 'gather-grove-booking' ),
							'daily'     => __( 'Daily digest — one email per day at 7am', 'gather-grove-booking' ),
							'weekly'    => __( 'Weekly digest — one email per week', 'gather-grove-booking' ),
							'off'       => __( 'Off — no booking notifications', 'gather-grove-booking' ),
						];
						foreach ( $cadence_options as $cadence_value => $cadence_label ) {
							printf(
								'<option value="%s"%s>%s</option>',
								esc_attr( $cadence_value ),
								selected( $cadence, $cadence_value, false ),
								esc_html( $cadence_label )
							);
						}
						?>
					</select>
					<p class="description"><?php esc_html_e( 'How often this instructor receives email notifications when clients book their classes.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="gg_instructor_calendar_feed_url"><?php esc_html_e( 'Calendar Feed (ICS)', 'gather-grove-booking' ); ?></label>
				</th>
				<td>
					<?php if ( 'auto-draft' === $post->post_status ) : ?>
						<p class="description"><?php esc_html_e( 'Save the instructor first — the calendar feed link is generated once the record exists.', 'gather-grove-booking' ); ?></p>
					<?php else :
						// Generated on demand: first render mints + persists the token.
						$feed_url = \GatherGrove\Booking\Services\Calendar\InstructorCalendarFeed::feed_url( $post->ID );
						?>
						<input type="text"
							readonly
							id="gg_instructor_calendar_feed_url"
							class="large-text code"
							value="<?php echo esc_attr( $feed_url ); ?>"
							onfocus="this.select();">
						<p class="description">
							<?php esc_html_e( 'Subscribe from Google Calendar: Other calendars → + → From URL, then paste this link. It lists this instructor\'s upcoming classes and appointments (past week through the next 90 days). Note: Google refreshes subscribed calendars on its own schedule — often only every 12–24 hours — so new bookings can take a while to appear there.', 'gather-grove-booking' ); ?>
						</p>
						<label>
							<input type="checkbox" name="gg_instructor_calendar_regenerate" value="1">
							<?php esc_html_e( 'Generate a new link on save (the current link stops working — use if it was shared too widely)', 'gather-grove-booking' ); ?>
						</label>
					<?php endif; ?>
				</td>
			</tr>
			<?php
			// Provider calendars that block appointment slots (iCal import,
			
			
			// Custom Labels Stage 2 — per-instructor override. Blank values
			// inherit the global Custom Labels setting (rule 124). Defaults
			// shown as placeholders so studios see what they'd get without
			// any override at this level.
			$instructor_label_singular = (string) get_post_meta( $post->ID, 'gg_instructor_label_singular', true );
			$label_defaults            = LabelHelper::all();
			?>
			<tr>
				<th scope="row">
					<label for="gg_instructor_label_singular"><?php esc_html_e( 'Singular Label Override', 'gather-grove-booking' ); ?></label>
				</th>
				<td>
					<input type="text"
						   name="gg_instructor_label_singular"
						   id="gg_instructor_label_singular"
						   value="<?php echo esc_attr( $instructor_label_singular ); ?>"
						   class="regular-text"
						   placeholder="<?php echo esc_attr( $label_defaults['instructor_singular'] ); ?>">
					<p class="description"><?php
						printf(
							/* translators: %s: current global singular label, e.g. "Instructor" */
							esc_html__( 'Optional. Leave blank to inherit the global label (currently "%s"). Use this when one specific person needs different wording — e.g. "Guide" instead of "Instructor". The plural is derived automatically (e.g. "Guide" → "Guides").', 'gather-grove-booking' ),
							esc_html( $label_defaults['instructor_singular'] )
						);
					?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Saves instructor meta. Called by save_post_gg_instructor.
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

		// --- Instructor Title ---
		// Persist the friendly name field back to the WordPress post title.
		// We unhook ourselves around wp_update_post() to avoid an infinite
		// save_post recursion loop.
		$title = sanitize_text_field( wp_unslash( $_POST['gg_instructor_name'] ?? '' ) );
		if ( '' !== $title ) {
			remove_action( 'save_post_' . self::POST_TYPE, [ $this, 'save' ], 10 );

			wp_update_post( [
				'ID'         => $post_id,
				'post_title' => $title,
				'post_name'  => sanitize_title( $title ),
			] );

			add_action( 'save_post_' . self::POST_TYPE, [ $this, 'save' ], 10, 2 );
		}

		update_post_meta( $post_id, 'gg_instructor_user_id',  absint( $_POST['gg_instructor_user_id'] ?? 0 ) );
		update_post_meta( $post_id, 'gg_instructor_photo_id', absint( $_POST['gg_instructor_photo_id'] ?? 0 ) );
		update_post_meta( $post_id, 'gg_instructor_bio',      wp_kses_post( wp_unslash( $_POST['gg_instructor_bio'] ?? '' ) ) );
		update_post_meta( $post_id, 'gg_instructor_video_url', esc_url_raw( wp_unslash( $_POST['gg_instructor_video_url'] ?? '' ) ) );
		update_post_meta( $post_id, 'gg_instructor_email',    sanitize_email( wp_unslash( $_POST['gg_instructor_email'] ?? '' ) ) );
		update_post_meta( $post_id, 'gg_instructor_phone',    sanitize_text_field( wp_unslash( $_POST['gg_instructor_phone'] ?? '' ) ) );
		update_post_meta( $post_id, 'gg_instructor_zoom_email', sanitize_email( wp_unslash( $_POST['gg_instructor_zoom_email'] ?? '' ) ) );
		if ( isset( $_POST['gg_instructor_regular_room_url'] ) ) {
			$room_url = OnlineLinkResolver::sanitize_url( esc_url_raw( wp_unslash( (string) $_POST['gg_instructor_regular_room_url'] ) ) );
			if ( '' === $room_url ) {
				delete_post_meta( $post_id, OnlineLinkResolver::INSTRUCTOR_ROOM_META );
			} else {
				update_post_meta( $post_id, OnlineLinkResolver::INSTRUCTOR_ROOM_META, $room_url );
			}
		}

		$allowed_cadences = [ 'immediate', 'daily', 'weekly', 'off' ];
		$cadence_val      = sanitize_text_field( wp_unslash( $_POST['gg_instructor_notification_cadence'] ?? 'immediate' ) );
		if ( ! in_array( $cadence_val, $allowed_cadences, true ) ) {
			$cadence_val = 'immediate';
		}
		update_post_meta( $post_id, 'gg_instructor_notification_cadence', $cadence_val );

		
		

		// Calendar feed token regeneration (opt-in checkbox; revokes the old
		// subscribe URL immediately).
		if ( ! empty( $_POST['gg_instructor_calendar_regenerate'] ) ) {
			\GatherGrove\Booking\Services\Calendar\InstructorCalendarFeed::regenerate( $post_id );
		}

		$specialties_raw = isset( $_POST['gg_instructor_specialties'] ) && is_array( $_POST['gg_instructor_specialties'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['gg_instructor_specialties'] ) )
			: [];
		$specialties = array_values( array_filter( $specialties_raw, 'strlen' ) );
		$specialties = array_slice( $specialties, 0, 10 );
		update_post_meta( $post_id, 'gg_instructor_specialties', wp_json_encode( $specialties, JSON_UNESCAPED_UNICODE ) );

		// External links (repeatable {label,url}) — sanitized + capped by the
		// shared InstructorLinks helper (same reader/sanitizer the dashboard
		// self-edit + the profile display use).
		$links_raw = isset( $_POST['gg_instructor_links'] ) && is_array( $_POST['gg_instructor_links'] )
			? map_deep( wp_unslash( $_POST['gg_instructor_links'] ), 'sanitize_text_field' ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized field-wise via map_deep here, then strictly (URL scheme, cap) inside InstructorLinks::sanitize().
			: [];
		$links     = \GatherGrove\Booking\Utilities\InstructorLinks::sanitize( $links_raw );
		update_post_meta( $post_id, 'gg_instructor_links', wp_json_encode( $links, JSON_UNESCAPED_UNICODE ) );

		// Custom Labels (rule 124). Per-instructor singular only — plural
		// is derived from singular via LabelHelper::pluralize() with the
		// `gather_grove/instructor/plural_label` filter for irregular cases.
		// Legacy gg_instructor_label_plural meta (set before v0.7.92) is
		// still honored at read time by LabelHelper, but no new writes go
		// through here.
		$label_singular = sanitize_text_field( wp_unslash( $_POST['gg_instructor_label_singular'] ?? '' ) );
		if ( '' !== $label_singular ) {
			update_post_meta( $post_id, 'gg_instructor_label_singular', $label_singular );
		} else {
			delete_post_meta( $post_id, 'gg_instructor_label_singular' );
		}
	}
}
