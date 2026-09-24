<?php
/**
 * Meta box for the ggrove_service post type.
 *
 * Service Details: pricing, deposit, slot length / interval, capacity,
 * buffers, resource bindings (instructor / location / room), booking
 * rules (requires approval, allow balance overdraft, membership-required,
 * required waiver), custom labels, cancellation policy.
 *
 * Weekly Availability: one row per day-of-week + time window. Slot length
 * and interval come from the service-level fields above — every row uses
 * the same dimensions, so studios only have one place to set them.
 *
 * Save is full-replace for availability rows: existing rows for the
 * service are deleted and rebuilt from the POSTed inputs.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\MetaBoxes;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\DemoMode;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use WP_Post;

final class ServiceMetaBox {

	private const POST_TYPE    = 'ggrove_service';
	private const NONCE_NAME   = 'gather_grove_service_meta_nonce';
	private const NONCE_ACTION = 'gather_grove_save_service_meta';

	public function init(): void {
		add_action( 'add_meta_boxes_' . self::POST_TYPE, [ $this, 'register' ] );
		add_action( 'save_post_' . self::POST_TYPE,      [ $this, 'save' ], 10, 2 );
	}

	public function register(): void {
		add_meta_box(
			'gg_service_details',
			esc_html__( 'Service Details', 'gather-grove-booking' ),
			[ $this, 'render' ],
			self::POST_TYPE,
			'normal',
			'high'
		);
	}

	// -------------------------------------------------------------------
	// Render — Service Details
	// -------------------------------------------------------------------

	public function render( WP_Post $post ): void {
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_NAME );

		$description    = (string) get_post_meta( $post->ID, 'gg_service_description', true );
		// Prefill from post_content for services authored before the meta
		// existed, so a re-save through this box can't silently blank the
		// public description (save() syncs the field back into post_content).
		// Same emptiness check as Utilities\ServiceDescription::resolve().
		if ( '' === trim( str_replace( [ '&nbsp;', "\xc2\xa0" ], ' ', wp_strip_all_tags( $description ) ) ) ) {
			$description = (string) $post->post_content;
		}
		$price          = (string) get_post_meta( $post->ID, 'gg_service_price', true );
		$duration       = (int) get_post_meta( $post->ID, 'gg_service_duration_min', true );
		$interval       = (int) get_post_meta( $post->ID, 'gg_service_interval_min', true );
		$capacity       = (int) get_post_meta( $post->ID, 'gg_service_capacity', true );
		$buffer_before  = (int) get_post_meta( $post->ID, 'gg_service_buffer_before_min', true );
		$buffer_after   = (int) get_post_meta( $post->ID, 'gg_service_buffer_after_min', true );
		$instructor_id  = (int) get_post_meta( $post->ID, 'gg_service_instructor_id', true );
		$location_id    = (int) get_post_meta( $post->ID, 'gg_service_location_id', true );
		$room_id        = (int) get_post_meta( $post->ID, 'gg_service_room_id', true );
		$waiver_id      = (int) get_post_meta( $post->ID, 'gg_service_required_waiver', true );
		$req_approval   = (bool) get_post_meta( $post->ID, 'gg_service_requires_approval', true );
		$allow_overdraft = (bool) get_post_meta( $post->ID, 'gg_service_allow_balance_overdraft', true );
		$guest_allowed  = (bool) get_post_meta( $post->ID, 'gg_service_guest_allowed', true );
		$is_live        = DemoMode::is_live_offering( $post->ID );
		$deposit_type   = (string) get_post_meta( $post->ID, 'gg_service_deposit_type', true ) ?: 'none';
		$deposit_value  = (string) get_post_meta( $post->ID, 'gg_service_deposit_value', true );
		$label_singular = (string) get_post_meta( $post->ID, 'gg_service_label_singular', true );
		$cancel_policy  = (string) get_post_meta( $post->ID, 'gg_service_cancellation_policy', true );

		$required_memberships_raw = get_post_meta( $post->ID, 'gg_service_membership_required', true );
		$required_memberships     = is_array( $required_memberships_raw )
			? array_map( 'absint', $required_memberships_raw )
			: [];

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
		$rooms = get_posts( [
			'post_type'      => 'ggrove_room',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		] );
		$waivers = get_posts( [
			'post_type'      => 'ggrove_waiver',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
		] );

		$membership_packages = get_posts( [
			'post_type'      => 'ggrove_package',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'title',
			'order'          => 'ASC',
			'meta_query'     => [
				[
					'key'     => 'gg_package_billing_interval',
					'value'   => '',
					'compare' => '!=',
				],
			],
		] );
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="gg_service_description"><?php esc_html_e( 'Description', 'gather-grove-booking' ); ?></label></th>
				<td>
					<?php
					wp_editor(
						$description,
						'gg_service_description',
						[
							'textarea_name' => 'gg_service_description',
							'textarea_rows' => 5,
							'media_buttons' => false,
							'teeny'         => true,
							'quicktags'     => true,
						]
					);
					?>
					<p class="description"><?php esc_html_e( 'Shown on the service page and in the Service Description dynamic tag. Basic formatting (bold, lists, links) is supported.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_service_price"><?php esc_html_e( 'Price', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="number" id="gg_service_price" name="gg_service_price"
						value="<?php echo esc_attr( $price ); ?>"
						min="0" step="0.01" class="regular-text">
					<p class="description"><?php esc_html_e( 'Base price per appointment.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_service_deposit_type"><?php esc_html_e( 'Deposit', 'gather-grove-booking' ); ?></label></th>
				<td>
					<select id="gg_service_deposit_type" name="gg_service_deposit_type">
						<option value="none"    <?php selected( $deposit_type, 'none' ); ?>><?php esc_html_e( 'No deposit (full payment up front)', 'gather-grove-booking' ); ?></option>
						<option value="percent" <?php selected( $deposit_type, 'percent' ); ?>><?php esc_html_e( 'Percent of price', 'gather-grove-booking' ); ?></option>
						<option value="fixed"   <?php selected( $deposit_type, 'fixed' ); ?>><?php esc_html_e( 'Fixed amount', 'gather-grove-booking' ); ?></option>
					</select>
					<input type="number" name="gg_service_deposit_value" id="gg_service_deposit_value"
						value="<?php echo esc_attr( $deposit_value ); ?>"
						min="0" step="0.01" class="small-text" style="margin-left:6px;width:90px;">
					<span id="gg-booking-deposit-preview" class="description" style="display:inline-block;margin-left:8px;font-style:italic;"></span>
					<p class="description">
						<?php esc_html_e( 'Customers paying by card put down this much at booking time; the remainder is settled at the appointment. Balance + free payments still pay the full price up front.', 'gather-grove-booking' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_service_duration_min"><?php esc_html_e( 'Slot Length', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="number" id="gg_service_duration_min" name="gg_service_duration_min"
						value="<?php echo esc_attr( $duration > 0 ? (string) $duration : '' ); ?>"
						min="5" step="5" class="small-text" placeholder="30"> <?php esc_html_e( 'minutes', 'gather-grove-booking' ); ?>
					<p class="description"><?php esc_html_e( 'How long each appointment is. Applies to every availability row below.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_service_interval_min"><?php esc_html_e( 'Slot Interval', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="number" id="gg_service_interval_min" name="gg_service_interval_min"
						value="<?php echo esc_attr( $interval > 0 ? (string) $interval : '' ); ?>"
						min="5" step="5" class="small-text" placeholder="<?php echo esc_attr( $duration > 0 ? (string) $duration : '30' ); ?>"> <?php esc_html_e( 'minutes', 'gather-grove-booking' ); ?>
					<p class="description"><?php esc_html_e( 'Time between slot start times. Leave blank for back-to-back slots (same as Slot Length). Set higher than Slot Length to leave gaps — e.g. 45-minute appointments starting every 60 minutes.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_service_capacity"><?php esc_html_e( 'Default Capacity', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="number" id="gg_service_capacity" name="gg_service_capacity"
						value="<?php echo esc_attr( $capacity > 0 ? (string) $capacity : '1' ); ?>"
						min="1" step="1" class="small-text">
					<p class="description"><?php esc_html_e( 'Seats per slot. Use 1 for 1:1 appointments; higher for tours / group reservations. Each availability row can override this.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Buffer Time', 'gather-grove-booking' ); ?></th>
				<td>
					<label>
						<input type="number" name="gg_service_buffer_before_min"
							value="<?php echo esc_attr( $buffer_before > 0 ? (string) $buffer_before : '0' ); ?>"
							min="0" step="5" class="small-text"> <?php esc_html_e( 'min before', 'gather-grove-booking' ); ?>
					</label>
					&nbsp;&nbsp;
					<label>
						<input type="number" name="gg_service_buffer_after_min"
							value="<?php echo esc_attr( $buffer_after > 0 ? (string) $buffer_after : '0' ); ?>"
							min="0" step="5" class="small-text"> <?php esc_html_e( 'min after', 'gather-grove-booking' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'Time kept free before and after each appointment. A slot is not offered when the provider or room has a class or another booking inside this margin.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_service_instructor_id"><?php esc_html_e( 'Instructor / Provider', 'gather-grove-booking' ); ?></label></th>
				<td>
					<select name="gg_service_instructor_id" id="gg_service_instructor_id">
						<option value="0"><?php esc_html_e( '— Unassigned —', 'gather-grove-booking' ); ?></option>
						<?php foreach ( $instructors as $ins ) : ?>
							<option value="<?php echo esc_attr( (string) $ins->ID ); ?>" <?php selected( $instructor_id, (int) $ins->ID ); ?>>
								<?php echo esc_html( get_the_title( $ins ) ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<a href="#" class="gg-booking-quick-add-trigger"
						data-type="instructor"
						data-target="gg_service_instructor_id"
						data-nonce="<?php echo esc_attr( wp_create_nonce( 'gather_grove_quick_add' ) ); ?>">
						+ <?php esc_html_e( 'Add New Instructor', 'gather-grove-booking' ); ?>
					</a>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_service_location_id"><?php esc_html_e( 'Location', 'gather-grove-booking' ); ?></label></th>
				<td>
					<select name="gg_service_location_id" id="gg_service_location_id">
						<option value="0"><?php esc_html_e( '— Unassigned —', 'gather-grove-booking' ); ?></option>
						<?php foreach ( $locations as $loc ) : ?>
							<option value="<?php echo esc_attr( (string) $loc->ID ); ?>" <?php selected( $location_id, (int) $loc->ID ); ?>>
								<?php echo esc_html( get_the_title( $loc ) ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<a href="#" class="gg-booking-quick-add-trigger"
						data-type="location"
						data-target="gg_service_location_id"
						data-nonce="<?php echo esc_attr( wp_create_nonce( 'gather_grove_quick_add' ) ); ?>">
						+ <?php esc_html_e( 'Add New Location', 'gather-grove-booking' ); ?>
					</a>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_service_room_id"><?php esc_html_e( 'Room', 'gather-grove-booking' ); ?></label></th>
				<td>
					<select name="gg_service_room_id" id="gg_service_room_id">
						<option value="0"><?php esc_html_e( '— None —', 'gather-grove-booking' ); ?></option>
						<?php foreach ( $rooms as $room ) : ?>
							<option value="<?php echo esc_attr( (string) $room->ID ); ?>" <?php selected( $room_id, (int) $room->ID ); ?>>
								<?php echo esc_html( get_the_title( $room ) ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<a href="#" class="gg-booking-quick-add-trigger"
						data-type="room"
						data-target="gg_service_room_id"
						data-location-source="gg_service_location_id"
						data-nonce="<?php echo esc_attr( wp_create_nonce( 'gather_grove_quick_add' ) ); ?>">
						+ <?php esc_html_e( 'Add New Room', 'gather-grove-booking' ); ?>
					</a>
					<p class="description"><?php esc_html_e( 'Optional. When set, a slot is not offered while a class or another appointment is using this room.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_service_required_waiver"><?php esc_html_e( 'Required Waiver', 'gather-grove-booking' ); ?></label></th>
				<td>
					<select name="gg_service_required_waiver" id="gg_service_required_waiver">
						<option value="0"><?php esc_html_e( '— None (use studio default only) —', 'gather-grove-booking' ); ?></option>
						<?php foreach ( $waivers as $w ) : ?>
							<option value="<?php echo esc_attr( (string) $w->ID ); ?>" <?php selected( $waiver_id, (int) $w->ID ); ?>>
								<?php echo esc_html( get_the_title( $w ) ); ?>
							</option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<?php
			
			// restriction depends on membership packages, which don't exist in
			// the free WordPress.org build, so the whole field is stripped there.
			 ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Requires Approval', 'gather-grove-booking' ); ?></th>
				<td>
					<label for="gg_service_requires_approval">
						<input type="checkbox" name="gg_service_requires_approval" id="gg_service_requires_approval" value="1" <?php checked( $req_approval ); ?>>
						<?php esc_html_e( 'Bookings must be approved before they\'re confirmed.', 'gather-grove-booking' ); ?>
					</label>
				</td>
			</tr>
			<?php
			
			// an APPROVED Forms application before this service can be booked.
			
			
			// application gate above, a set form never approves or rejects —
			// the answers are collected inside the booking flow itself.
			
			?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Book Now, Pay Later', 'gather-grove-booking' ); ?></th>
				<td>
					<label for="gg_service_allow_balance_overdraft">
						<input type="checkbox" name="gg_service_allow_balance_overdraft" id="gg_service_allow_balance_overdraft" value="1" <?php checked( $allow_overdraft ); ?>>
						<?php esc_html_e( 'Allow clients to book this service even when their studio credit balance is insufficient.', 'gather-grove-booking' ); ?>
					</label>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Guest Booking', 'gather-grove-booking' ); ?></th>
				<td>
					<label for="gg_service_guest_allowed">
						<input type="checkbox" name="gg_service_guest_allowed" id="gg_service_guest_allowed" value="1" <?php checked( $guest_allowed ); ?>>
						<?php esc_html_e( 'Let visitors book this service without an account (name + email only).', 'gather-grove-booking' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'Off by default — booking requires a logged-in account. When on, the booking form shows inline name + email fields and creates a guest account on submit (the same flow class drop-ins use). Membership-required services ignore this.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<?php if ( DemoMode::is_active() ) : ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Real Bookings', 'gather-grove-booking' ); ?></th>
				<td>
					<?php
					// Presence marker: the row only renders while Demo Mode is on, and
					// without this the save handler would read the absent checkbox as
					// "unticked" and quietly clear the flag the moment demo mode was
					// switched off.
					?>
					<input type="hidden" name="gg_service_is_live_present" value="1">
					<label for="gg_service_is_live">
						<input type="checkbox" name="gg_service_is_live" id="gg_service_is_live" value="1" <?php checked( $is_live ); ?>>
						<?php esc_html_e( 'Take real bookings for this service, even though Demo Mode is on.', 'gather-grove-booking' ); ?>
					</label>
					<p class="description"><?php esc_html_e( 'Demo Mode normally makes every booking a throwaway: comped, silent, and deleted overnight. Tick this for a service that must work for real — a discovery call, say — on a site that is otherwise a sandbox. Its bookings are charged normally, send their confirmations, get their video links, and survive the nightly cleanup.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<?php endif; ?>
			<tr>
				<th scope="row"><label for="gg_service_label_singular"><?php esc_html_e( 'Custom Label', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="text" id="gg_service_label_singular" name="gg_service_label_singular"
						value="<?php echo esc_attr( $label_singular ); ?>"
						class="regular-text"
						placeholder="<?php echo esc_attr( \GatherGrove\Booking\Utilities\LabelHelper::service_singular() ); ?>">
					<p class="description"><?php esc_html_e( 'Override how this specific service is referred to (e.g. "Massage", "Lesson", "Tour"). Leave blank to inherit the studio-wide setting. The plural is derived automatically (e.g. "Lesson" → "Lessons").', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_service_cancellation_policy"><?php esc_html_e( 'Cancellation Policy', 'gather-grove-booking' ); ?></label></th>
				<td>
					<textarea id="gg_service_cancellation_policy" name="gg_service_cancellation_policy"
						rows="3" style="width:100%;max-width:500px;"
						placeholder="<?php esc_attr_e( 'e.g. Cancel up to 24 hours before your appointment for a full refund. No-shows forfeit the deposit.', 'gather-grove-booking' ); ?>"><?php echo esc_textarea( $cancel_policy ); ?></textarea>
					<p class="description"><?php esc_html_e( 'Surfaced in the confirmation email and on the public booking widget. Free-form text; structured time-windowed enforcement is a future feature.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
		</table>

		<?php
		// Live deposit preview (Phase 2.1) — mirrors DepositCalculator so the
		// studio sees "Deposit: $50 · $50 due at appointment" as they type.
		$currency        = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.currency', 'USD' );
		$currency_symbol = trim( (string) preg_replace( '/[0-9.,\s]/', '', \GatherGrove\Booking\Utilities\CurrencyHelper::format( 0.0, $currency ) ) );

		$sym_js      = $currency_symbol ?: '$';
		$msg_none_js = __( 'No deposit — full payment up front.', 'gather-grove-booking' );
		/* translators: %1$s: deposit amount; %2$s: remaining balance due at appointment */
		$msg_due_js = __( 'Deposit %1$s · %2$s due at the appointment.', 'gather-grove-booking' );

		ob_start();
		?>
( function () {
	var priceEl = document.getElementById( 'gg_service_price' );
	var typeEl  = document.getElementById( 'gg_service_deposit_type' );
	var valEl   = document.getElementById( 'gg_service_deposit_value' );
	var out     = document.getElementById( 'gg-booking-deposit-preview' );
	if ( ! priceEl || ! typeEl || ! valEl || ! out ) { return; }

	var sym = <?php echo wp_json_encode( $sym_js ); ?>;
	var msgNone    = <?php echo wp_json_encode( $msg_none_js ); ?>;
	var msgDueTmpl = <?php echo wp_json_encode( $msg_due_js ); ?>;

	function money( n ) { return sym + n.toFixed( 2 ); }

	function update() {
		var price = parseFloat( priceEl.value ) || 0;
		var type  = typeEl.value;
		var val   = parseFloat( valEl.value ) || 0;
		if ( 'none' === type || val <= 0 || price <= 0 ) {
			out.textContent = msgNone;
			return;
		}
		var deposit = ( 'percent' === type ) ? ( price * val / 100 ) : val;
		deposit = Math.round( deposit * 100 ) / 100;
		// Collapse to "no deposit" when it covers (or exceeds) the price.
		if ( deposit >= price ) {
			out.textContent = msgNone;
			return;
		}
		out.textContent = msgDueTmpl
			.replace( '%1\$s', money( deposit ) )
			.replace( '%2\$s', money( price - deposit ) );
	}

	priceEl.addEventListener( 'input', update );
	typeEl.addEventListener( 'change', update );
	valEl.addEventListener( 'input', update );
	update();
} )();
		<?php
		$inline_js = (string) ob_get_clean();
		wp_add_inline_script( 'gather-grove-admin', $inline_js );
		?>

		<hr style="margin:24px 0 16px;border:0;border-top:1px solid #dcdcde;">
		<h2 style="font-size:14px;margin:0 0 12px;padding:0;"><?php esc_html_e( 'Weekly Availability', 'gather-grove-booking' ); ?></h2>
		<?php $this->render_availability( $post ); ?>

		<!-- Quick-Add Modal — shared with the inline "+ Add New" triggers on
		     Instructor / Location / Room above. JS lives in
		     assets/admin/js/gather-grove-admin.js (initQuickAddModal). -->
		<div id="gg-booking-quick-add-modal" class="gg-booking-admin-modal" style="display:none;">
			<div class="gg-booking-admin-modal__overlay">
				<div class="gg-booking-admin-modal__box" role="dialog" aria-modal="true" aria-labelledby="gg-booking-quick-add-title">
					<div class="gg-booking-admin-modal__header">
						<h2 id="gg-booking-quick-add-title"><?php esc_html_e( 'Add New', 'gather-grove-booking' ); ?></h2>
						<button type="button" class="gg-booking-admin-modal__close" id="gg-booking-quick-add-x" aria-label="<?php esc_attr_e( 'Close', 'gather-grove-booking' ); ?>">&times;</button>
					</div>
					<div class="gg-booking-admin-modal__body">
						<div id="gg-booking-quick-add-fields"></div>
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
		<?php
	}

	// -------------------------------------------------------------------
	// Render — Weekly Availability (inlined into Service Details metabox)
	// -------------------------------------------------------------------

	private function render_availability( WP_Post $post ): void {
		$rows = \GatherGrove\Booking\Services\AvailabilityService::get_availability_rows( $post->ID );
		$tz   = DateTimeHelper::get_site_timezone();

		$days = [
			0 => __( 'Sunday',    'gather-grove-booking' ),
			1 => __( 'Monday',    'gather-grove-booking' ),
			2 => __( 'Tuesday',   'gather-grove-booking' ),
			3 => __( 'Wednesday', 'gather-grove-booking' ),
			4 => __( 'Thursday',  'gather-grove-booking' ),
			5 => __( 'Friday',    'gather-grove-booking' ),
			6 => __( 'Saturday',  'gather-grove-booking' ),
		];

		$default_capacity = (int) get_post_meta( $post->ID, 'gg_service_capacity', true ) ?: 1;
		?>
		<p class="description" style="margin:0 0 10px;">
			<?php
			printf(
				/* translators: %s: site timezone (e.g. "America/Los_Angeles") */
				esc_html__( 'Define one row per day-of-week + time window. Slot length and interval are set above in Service Details and apply to every row. Slots are generated in the studio timezone (%s) and offered to clients in their own timezone at booking time.', 'gather-grove-booking' ),
				esc_html( $tz )
			);
			?>
		</p>

		<div class="gg-booking-availability-table-wrap" style="overflow-x:auto;min-width:0;max-width:100%;">
		<table class="widefat striped gg-booking-availability-table" id="gg-booking-availability-table" style="min-width:680px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Day', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'Start', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'End', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'Capacity', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'Valid From', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'Valid Until', 'gather-grove-booking' ); ?></th>
					<th></th>
				</tr>
			</thead>
			<tbody>
			<?php if ( empty( $rows ) ) : ?>
				<?php $this->render_availability_row( 0, null, $days, $default_capacity, $tz ); ?>
			<?php else : ?>
				<?php foreach ( $rows as $i => $row ) : ?>
					<?php $this->render_availability_row( $i, $row, $days, $default_capacity, $tz ); ?>
				<?php endforeach; ?>
			<?php endif; ?>
			</tbody>
		</table>
		</div>

		<p style="margin-top:10px;">
			<button type="button" class="button" id="gg-booking-availability-add">
				<?php esc_html_e( '+ Add Row', 'gather-grove-booking' ); ?>
			</button>
		</p>

		<template id="gg-booking-availability-row-template">
			<?php $this->render_availability_row( '__INDEX__', null, $days, $default_capacity, $tz ); ?>
		</template>

		<?php
		ob_start();
		?>
( function () {
	var table = document.getElementById( 'gg-booking-availability-table' );
	var addBtn = document.getElementById( 'gg-booking-availability-add' );
	var tmpl  = document.getElementById( 'gg-booking-availability-row-template' );
	if ( ! table || ! addBtn || ! tmpl ) { return; }

	function nextIndex() {
		var rows = table.querySelectorAll( 'tbody tr[data-row]' );
		var max = -1;
		rows.forEach( function ( r ) {
			var i = parseInt( r.getAttribute( 'data-row' ), 10 );
			if ( ! isNaN( i ) && i > max ) { max = i; }
		} );
		return max + 1;
	}

	addBtn.addEventListener( 'click', function () {
		var idx = nextIndex();
		var html = tmpl.innerHTML.replace( /__INDEX__/g, String( idx ) );
		var wrap = document.createElement( 'tbody' );
		wrap.innerHTML = html;
		var newRow = wrap.firstElementChild;
		table.querySelector( 'tbody' ).appendChild( newRow );
	} );

	table.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '.gg-booking-availability-remove' );
		if ( ! btn ) { return; }
		var tr = btn.closest( 'tr' );
		if ( tr ) { tr.parentNode.removeChild( tr ); }
	} );
} )();
		<?php
		$inline_js = (string) ob_get_clean();
		wp_add_inline_script( 'gather-grove-admin', $inline_js );
		?>
		<?php
	}

	/**
	 * Renders a single availability row in the table. Pass `$row=null` for
	 * a blank-add row.
	 *
	 * @param int|string $idx Row index (numeric, or '__INDEX__' for the JS template).
	 */
	private function render_availability_row( $idx, ?object $row, array $days, int $default_capacity, string $tz ): void {
		$dow        = $row ? (int) $row->day_of_week : 1; // Monday default for new rows.
		$start      = $row ? substr( (string) $row->start_time, 0, 5 ) : '09:00';
		$end        = $row ? substr( (string) $row->end_time,   0, 5 ) : '17:00';
		$capacity   = $row ? (int) $row->capacity         : $default_capacity;
		$valid_from = $row ? (string) ( $row->valid_from  ?? '' ) : '';
		$valid_to   = $row ? (string) ( $row->valid_until ?? '' ) : '';
		$row_tz     = $row ? (string) ( $row->timezone ?? $tz ) : $tz;
		?>
		<tr data-row="<?php echo esc_attr( (string) $idx ); ?>">
			<td>
				<select name="gg_availability[<?php echo esc_attr( (string) $idx ); ?>][day_of_week]">
					<?php foreach ( $days as $val => $label ) : ?>
						<option value="<?php echo esc_attr( (string) $val ); ?>" <?php selected( $dow, $val ); ?>>
							<?php echo esc_html( $label ); ?>
						</option>
					<?php endforeach; ?>
				</select>
			</td>
			<td><input type="time" name="gg_availability[<?php echo esc_attr( (string) $idx ); ?>][start_time]" value="<?php echo esc_attr( $start ); ?>" required></td>
			<td><input type="time" name="gg_availability[<?php echo esc_attr( (string) $idx ); ?>][end_time]"   value="<?php echo esc_attr( $end   ); ?>" required></td>
			<td><input type="number" name="gg_availability[<?php echo esc_attr( (string) $idx ); ?>][capacity]" value="<?php echo esc_attr( (string) $capacity ); ?>" min="1" step="1" class="small-text" style="width:55px;"></td>
			<td><input type="date" name="gg_availability[<?php echo esc_attr( (string) $idx ); ?>][valid_from]" value="<?php echo esc_attr( $valid_from ); ?>"></td>
			<td><input type="date" name="gg_availability[<?php echo esc_attr( (string) $idx ); ?>][valid_until]" value="<?php echo esc_attr( $valid_to ); ?>"></td>
			<td>
				<input type="hidden" name="gg_availability[<?php echo esc_attr( (string) $idx ); ?>][timezone]" value="<?php echo esc_attr( $row_tz ); ?>">
				<button type="button" class="button-link gg-booking-availability-remove" title="<?php esc_attr_e( 'Remove row', 'gather-grove-booking' ); ?>">&times;</button>
			</td>
		</tr>
		<?php
	}

	// -------------------------------------------------------------------
	// Save
	// -------------------------------------------------------------------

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

		// --- Singular meta ----------------------------------------------
		$description = wp_kses_post( wp_unslash( $_POST['gg_service_description'] ?? '' ) );
		update_post_meta( $post_id, 'gg_service_description', $description );

		// Keep the public service page in lockstep: the Description field is
		// the single authoring surface, and front-end consumers resolve
		// meta-first with a post_content fallback (ServiceDescription). Sync
		// into post_content so the single-post template, excerpts, and any
		// third-party reader stay coherent. We unhook ourselves around
		// wp_update_post() to avoid an infinite save_post recursion loop
		// (same idiom as PackageMetaBox / ClassMetaBox).
		if ( $description !== $post->post_content ) {
			remove_action( 'save_post_' . self::POST_TYPE, [ $this, 'save' ], 10 );

			wp_update_post( [
				'ID'           => $post_id,
				'post_content' => $description,
			] );

			add_action( 'save_post_' . self::POST_TYPE, [ $this, 'save' ], 10, 2 );
		}

		$price_raw = isset( $_POST['gg_service_price'] ) ? sanitize_text_field( wp_unslash( $_POST['gg_service_price'] ) ) : '';
		$price     = '' !== $price_raw
			? number_format( round( (float) $price_raw, 2 ), 2, '.', '' )
			: '0.00';
		update_post_meta( $post_id, 'gg_service_price', $price );

		$duration       = max( 5, absint( $_POST['gg_service_duration_min']  ?? 30 ) );
		// Interval defaults to duration (back-to-back slots) when blank.
		$interval_raw   = absint( $_POST['gg_service_interval_min']          ?? 0 );
		$interval       = $interval_raw > 0 ? max( 5, $interval_raw ) : $duration;
		// Interval must never be shorter than the slot length, or generated
		// slots would overlap and double-book the provider (Phase 2.1).
		$interval       = max( $interval, $duration );
		$capacity       = max( 1, absint( $_POST['gg_service_capacity']      ?? 1 ) );
		$buffer_before  = absint( $_POST['gg_service_buffer_before_min']     ?? 0 );
		$buffer_after   = absint( $_POST['gg_service_buffer_after_min']      ?? 0 );

		update_post_meta( $post_id, 'gg_service_duration_min',      $duration );
		update_post_meta( $post_id, 'gg_service_interval_min',      $interval );
		update_post_meta( $post_id, 'gg_service_capacity',          $capacity );
		update_post_meta( $post_id, 'gg_service_buffer_before_min', $buffer_before );
		update_post_meta( $post_id, 'gg_service_buffer_after_min',  $buffer_after );

		$instructor_id = absint( $_POST['gg_service_instructor_id'] ?? 0 );
		$location_id   = absint( $_POST['gg_service_location_id']   ?? 0 );
		$room_id       = absint( $_POST['gg_service_room_id']       ?? 0 );

		// Validate against actual post types to avoid stale FK-ish meta.
		if ( $instructor_id > 0 && 'ggrove_instructor' !== get_post_type( $instructor_id ) ) { $instructor_id = 0; }
		if ( $location_id   > 0 && 'ggrove_location'   !== get_post_type( $location_id ) )   { $location_id   = 0; }
		if ( $room_id       > 0 && 'ggrove_room'       !== get_post_type( $room_id ) )       { $room_id       = 0; }

		update_post_meta( $post_id, 'gg_service_instructor_id', $instructor_id );
		update_post_meta( $post_id, 'gg_service_location_id',   $location_id );
		update_post_meta( $post_id, 'gg_service_room_id',       $room_id );

		$waiver_id = absint( $_POST['gg_service_required_waiver'] ?? 0 );
		if ( $waiver_id > 0 && 'ggrove_waiver' !== get_post_type( $waiver_id ) ) { $waiver_id = 0; }
		update_post_meta( $post_id, 'gg_service_required_waiver', $waiver_id );

		// Membership-required: filter to actual published memberships.
		$required_raw = isset( $_POST['gg_service_membership_required'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['gg_service_membership_required'] ) ) : [];
		$valid_ids    = [];
		if ( is_array( $required_raw ) ) {
			foreach ( $required_raw as $maybe_id ) {
				$id = absint( $maybe_id );
				if ( $id <= 0 ) { continue; }
				if ( 'ggrove_package' !== get_post_type( $id ) ) { continue; }
				if ( 'publish' !== get_post_status( $id ) )  { continue; }
				$pkg_interval = (string) get_post_meta( $id, 'gg_package_billing_interval', true );
				if ( '' === $pkg_interval ) { continue; }
				$valid_ids[] = $id;
			}
		}
		update_post_meta( $post_id, 'gg_service_membership_required', array_values( array_unique( $valid_ids ) ) );

		update_post_meta( $post_id, 'gg_service_requires_approval',        ! empty( $_POST['gg_service_requires_approval'] ) ? 1 : 0 );

		
		// builds only — guard the save symmetrically).
		
		
		
		
		update_post_meta( $post_id, 'gg_service_allow_balance_overdraft',  ! empty( $_POST['gg_service_allow_balance_overdraft'] ) ? 1 : 0 );
		update_post_meta( $post_id, 'gg_service_guest_allowed',            ! empty( $_POST['gg_service_guest_allowed'] ) ? 1 : 0 );

		// Only written when the control was actually on screen (it renders only
		// while Demo Mode is on). Saving unconditionally would clear a service's
		// live flag on the next unrelated save once demo mode was switched off —
		// silently re-arming the sandbox behaviour if it were ever switched back.
		if ( ! empty( $_POST['gg_service_is_live_present'] ) ) {
			if ( ! empty( $_POST['gg_service_is_live'] ) ) {
				update_post_meta( $post_id, DemoMode::LIVE_OFFERING_META, 1 );
			} else {
				delete_post_meta( $post_id, DemoMode::LIVE_OFFERING_META );
			}
		}

		$deposit_type = sanitize_key( wp_unslash( $_POST['gg_service_deposit_type'] ?? 'none' ) );
		if ( ! in_array( $deposit_type, [ 'none', 'percent', 'fixed' ], true ) ) {
			$deposit_type = 'none';
		}
		update_post_meta( $post_id, 'gg_service_deposit_type', $deposit_type );

		$deposit_value_raw = isset( $_POST['gg_service_deposit_value'] ) ? sanitize_text_field( wp_unslash( $_POST['gg_service_deposit_value'] ) ) : '';
		$deposit_value     = '' !== $deposit_value_raw
			? max( 0.0, (float) $deposit_value_raw )
			: 0.0;
		// Clamp percent to 0-100 to avoid nonsense values.
		if ( 'percent' === $deposit_type && $deposit_value > 100 ) {
			$deposit_value = 100.0;
		}
		update_post_meta( $post_id, 'gg_service_deposit_value', number_format( round( $deposit_value, 2 ), 2, '.', '' ) );

		// Per-service singular only — plural is derived from singular via
		// LabelHelper::pluralize() with the `gather_grove/service/plural_label`
		// filter for irregular cases. Legacy gg_service_label_plural meta is
		// still honored at read time but no new writes go through here.
		update_post_meta( $post_id, 'gg_service_label_singular',
			sanitize_text_field( wp_unslash( $_POST['gg_service_label_singular'] ?? '' ) )
		);
		update_post_meta( $post_id, 'gg_service_cancellation_policy',
			sanitize_textarea_field( wp_unslash( $_POST['gg_service_cancellation_policy'] ?? '' ) )
		);

		// --- Availability rows (full replace) ---------------------------
		// Slot dimensions are forced from the service-level fields above so
		// every row uses the same length / interval. Studios only set them
		// once.
		$availability_raw = isset( $_POST['gg_availability'] )
			? map_deep( (array) wp_unslash( $_POST['gg_availability'] ), 'sanitize_text_field' ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized field-wise via map_deep here, then strictly typed inside save_availability_rows().
			: [];
		$this->save_availability_rows( $post_id, $availability_raw, $duration, $interval );
	}

	/**
	 * Full-replace save for gg_availability rows: delete every row for this
	 * service, then insert sanitized rows from the POST payload.
	 *
	 * @param array<int, mixed> $raw POSTed gg_availability sub-array.
	 */
	private function save_availability_rows( int $service_id, $raw, int $slot_duration, int $slot_interval ): void {
		global $wpdb;

		$table = DbTables::availability();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $table, [ 'service_id' => $service_id ], [ '%d' ] );

		if ( ! is_array( $raw ) || empty( $raw ) ) {
			return;
		}

		$site_tz = DateTimeHelper::get_site_timezone();
		$now_utc = gmdate( 'Y-m-d H:i:s' );

		foreach ( $raw as $row ) {
			if ( ! is_array( $row ) ) { continue; }

			$dow      = (int) ( $row['day_of_week'] ?? -1 );
			$start    = sanitize_text_field( (string) ( $row['start_time'] ?? '' ) );
			$end      = sanitize_text_field( (string) ( $row['end_time']   ?? '' ) );
			$cap      = max( 1, absint( $row['capacity']          ?? 1 ) );
			$vf       = sanitize_text_field( (string) ( $row['valid_from']  ?? '' ) );
			$vu       = sanitize_text_field( (string) ( $row['valid_until'] ?? '' ) );
			$tz       = sanitize_text_field( (string) ( $row['timezone']    ?? $site_tz ) ) ?: $site_tz;

			if ( $dow < 0 || $dow > 6 ) { continue; }
			if ( ! preg_match( '/^\d{2}:\d{2}(:\d{2})?$/', $start ) ) { continue; }
			if ( ! preg_match( '/^\d{2}:\d{2}(:\d{2})?$/', $end ) )   { continue; }

			// Normalize to HH:MM:SS for DB TIME columns.
			if ( 5 === strlen( $start ) ) { $start .= ':00'; }
			if ( 5 === strlen( $end ) )   { $end   .= ':00'; }

			// Reject inverted ranges.
			if ( strcmp( $end, $start ) <= 0 ) { continue; }

			$valid_from  = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $vf ) ? $vf : null;
			$valid_until = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $vu ) ? $vu : null;

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->insert( $table, [
				'service_id'        => $service_id,
				'day_of_week'       => $dow,
				'start_time'        => $start,
				'end_time'          => $end,
				'slot_duration_min' => $slot_duration,
				'slot_interval_min' => $slot_interval,
				'capacity'          => $cap,
				'valid_from'        => $valid_from,
				'valid_until'       => $valid_until,
				'timezone'          => $tz,
				'created_at'        => $now_utc,
				'updated_at'        => $now_utc,
			], [ '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s' ] );
		}
	}
}
