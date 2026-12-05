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
use GatherGrove\Booking\Services\Slots\BookingRules;
use GatherGrove\Booking\Services\Slots\ClientLimitStage;
use GatherGrove\Booking\Services\Slots\DailyLimitStage;
use GatherGrove\Booking\Services\Slots\DateOverrides;
use GatherGrove\Booking\Services\Slots\ServiceLengths;
use GatherGrove\Booking\Services\Slots\ServiceProviders;
use GatherGrove\Booking\Services\Slots\SlotPipeline;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\ServicePrice;
use GatherGrove\Booking\Utilities\SlidingBand;
use WP_Post;

final class ServiceMetaBox {

	private const POST_TYPE    = 'ggrove_service';
	private const NONCE_NAME   = 'gather_grove_service_meta_nonce';
	private const NONCE_ACTION = 'gather_grove_save_service_meta';

	public function init(): void {
		add_action( 'add_meta_boxes_' . self::POST_TYPE, [ $this, 'register' ] );
		add_action( 'save_post_' . self::POST_TYPE,      [ $this, 'save' ], 10, 2 );
		add_action( 'admin_notices',                     [ $this, 'render_save_notices' ] );
	}

	/**
	 * Notices left by the last save (rule 17: a per-user transient, shown once).
	 */
	public function render_save_notices(): void {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return;
		}

		$key   = 'gather_grove_service_save_notices_' . $user_id;
		$queue = get_transient( $key );
		if ( empty( $queue ) || ! is_array( $queue ) ) {
			return;
		}
		delete_transient( $key );

		foreach ( $queue as $notice ) {
			if ( is_array( $notice ) && '' !== (string) ( $notice['message'] ?? '' ) ) {
				printf(
					'<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
					esc_attr( in_array( $notice['type'] ?? '', [ 'success', 'warning', 'error', 'info' ], true ) ? $notice['type'] : 'info' ),
					wp_kses_post( (string) $notice['message'] )
				);
			}
		}
	}

	private function queue_save_notice( string $type, string $message ): void {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return;
		}
		$key     = 'gather_grove_service_save_notices_' . $user_id;
		$queue   = get_transient( $key );
		$queue   = is_array( $queue ) ? $queue : [];
		$queue[] = [
			'type'    => $type,
			'message' => $message,
		];
		set_transient( $key, $queue, 60 );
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

	/**
	 * The Sliding scale row (rule 135, 1.285.0): the class editor's fields for
	 * a service. The range is set for the default length (Slot Length +
	 * Price); other lengths scale by their price, shown below once saved.
	 */
	private function render_sliding_scale( WP_Post $post ): void {
		$enabled    = '1' === (string) get_post_meta( $post->ID, 'gg_service_pwyw_enabled', true );
		$min        = (float) get_post_meta( $post->ID, 'gg_service_pwyw_min', true );
		$max        = (float) get_post_meta( $post->ID, 'gg_service_pwyw_max', true );
		$allow_free = '1' === (string) get_post_meta( $post->ID, 'gg_service_pwyw_allow_free', true );
		$suggested  = (string) get_post_meta( $post->ID, 'gg_service_pwyw_suggested', true );
		$note       = (string) get_post_meta( $post->ID, 'gg_service_pwyw_note', true );
		$symbol     = CurrencyHelper::site_symbol();
		?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Sliding scale', 'gather-grove-booking' ); ?></th>
				<td>
					<label for="gg_service_pwyw_enabled">
						<input type="checkbox" name="gg_service_pwyw_enabled" id="gg_service_pwyw_enabled" value="1" <?php checked( $enabled ); ?>>
						<?php esc_html_e( 'Let people choose what to pay within a range', 'gather-grove-booking' ); ?>
					</label>
					<p class="description"><?php esc_html_e( "Clients choose an amount between your minimum and maximum (Stripe's $0.50 floor still applies). Set the range for this service's default length (its Slot Length and Price above); other lengths scale by their price. Promo codes apply to the amount they choose, and a deposit is a share of it. Package and comp bookings are not affected.", 'gather-grove-booking' ); ?></p>
					<p style="margin-top:10px;">
						<label>
							<?php echo esc_html( sprintf( /* translators: %s: currency symbol */ __( 'Minimum (%s):', 'gather-grove-booking' ), $symbol ) ); ?>
							<input type="number" name="gg_service_pwyw_min" value="<?php echo esc_attr( number_format( max( 0.0, $min ), 2, '.', '' ) ); ?>" step="0.01" min="0" style="width:100px;">
						</label>
						&nbsp;&nbsp;
						<label>
							<?php echo esc_html( sprintf( /* translators: %s: currency symbol */ __( 'Maximum (%s):', 'gather-grove-booking' ), $symbol ) ); ?>
							<input type="number" name="gg_service_pwyw_max" value="<?php echo esc_attr( number_format( max( 0.0, $max ), 2, '.', '' ) ); ?>" step="0.01" min="0" style="width:100px;">
						</label>
					</p>
					<p class="description"><?php esc_html_e( 'Leave maximum at 0 for no cap.', 'gather-grove-booking' ); ?></p>
					<p style="margin-top:10px;">
						<label for="gg_service_pwyw_allow_free">
							<input type="checkbox" name="gg_service_pwyw_allow_free" id="gg_service_pwyw_allow_free" value="1" <?php checked( $allow_free ); ?>>
							<?php esc_html_e( 'Allow $0 — this is a free or donation-based offering', 'gather-grove-booking' ); ?>
						</label>
					</p>
					<p style="margin-top:10px;">
						<label for="gg_service_pwyw_suggested">
							<?php echo esc_html( sprintf( /* translators: %s: currency symbol */ __( 'Suggested amount (%s):', 'gather-grove-booking' ), $symbol ) ); ?>
							<input type="number" name="gg_service_pwyw_suggested" id="gg_service_pwyw_suggested" value="<?php echo esc_attr( $suggested ); ?>" step="0.01" min="0" placeholder="<?php esc_attr_e( 'Price', 'gather-grove-booking' ); ?>" style="width:120px;">
						</label>
					</p>
					<p class="description"><?php esc_html_e( 'Filled in for clients to start from, and charged when someone books without changing it. Leave blank to suggest each length\'s own price. An amount outside your range is moved to the nearest end when you save.', 'gather-grove-booking' ); ?></p>
					<p style="margin-top:10px;">
						<label for="gg_service_pwyw_note"><?php esc_html_e( 'Note for clients', 'gather-grove-booking' ); ?></label><br>
						<textarea name="gg_service_pwyw_note" id="gg_service_pwyw_note" rows="3" class="large-text" placeholder="<?php echo esc_attr( SlidingBand::note_text( '', 0.0, 0.0, 0.0 ) ); ?>"><?php echo esc_textarea( $note ); ?></textarea>
					</p>
					<p class="description"><?php esc_html_e( 'Shown under the amount when booking. {min}, {max} and {suggested} are replaced with the amounts for the length being booked.', 'gather-grove-booking' ); ?></p>
					<?php
					if ( $enabled && ServiceLengths::has_choice( $post->ID ) ) :
						?>
					<p style="margin-top:10px;"><strong><?php esc_html_e( 'Range for each length (as saved):', 'gather-grove-booking' ); ?></strong></p>
					<ul class="gg-booking-service-sliding-lengths" style="margin-top:4px;">
						<?php
						foreach ( ServiceLengths::all( $post->ID ) as $length ) {
							$band = ServicePrice::sliding( $post->ID, (int) $length['min'] );
							if ( null === $band ) {
								continue;
							}
							printf(
								'<li>%s</li>',
								esc_html(
									sprintf(
										/* translators: 1: length in minutes, 2: the length's price, 3: the range, 4: the suggested amount */
										__( '%1$d min (%2$s): %3$s, suggested %4$s', 'gather-grove-booking' ),
										(int) $length['min'],
										CurrencyHelper::site( (float) $length['price'] ),
										$band['compact'],
										CurrencyHelper::site( (float) $band['suggested'] )
									)
								)
							);
						}
						?>
					</ul>
					<?php endif; ?>
				</td>
			</tr>
		<?php
	}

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

		// Booking rules (appointments-parity §4.2). A brand-new service starts
		// from the defaults; an existing one shows what it has (absent = off),
		// so re-saving an old service never quietly adds a limit.
		$is_new        = 'auto-draft' === $post->post_status;
		$notice_min    = $is_new ? BookingRules::DEFAULT_NOTICE_MIN : BookingRules::notice_minutes( $post->ID );
		$notice_unit   = (string) get_post_meta( $post->ID, 'gg_service_min_notice_unit', true );
		$notice_unit   = $is_new ? BookingRules::DEFAULT_NOTICE_UNIT : ( isset( BookingRules::NOTICE_UNITS[ $notice_unit ] ) ? $notice_unit : 'hours' );
		$notice_value  = $notice_min > 0 ? (int) round( $notice_min / BookingRules::NOTICE_UNITS[ $notice_unit ] ) : 0;
		$window        = BookingRules::window( $post->ID );
		$daily_limit   = DailyLimitStage::limit( $post->ID );
		$client_rule   = ClientLimitStage::rule( $post->ID );
		$extra_lengths = array_slice( ServiceLengths::all( $post->ID ), 1 );
		
		// available" picks, and whether clients may choose.
		$multi           = SlotPipeline::multi_provider_enabled();
		$extra_providers = array_slice( ServiceProviders::for_service( $post->ID ), 1 );
		$assign          = 'priority' === (string) get_post_meta( $post->ID, 'gg_service_assign', true ) ? 'priority' : 'balanced';
		$client_picks    = 'no' !== (string) get_post_meta( $post->ID, 'gg_service_client_picks', true );
		if ( $is_new ) {
			$window['mode'] = BookingRules::DEFAULT_WINDOW_MODE;
			$window['days'] = BookingRules::DEFAULT_WINDOW_DAYS;
		}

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
			<?php $this->render_sliding_scale( $post ); ?>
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
				<th scope="row"><?php esc_html_e( 'Other Lengths', 'gather-grove-booking' ); ?></th>
				<td>
					<table class="gg-service-lengths" id="gg-service-lengths">
						<tbody>
						<?php foreach ( $extra_lengths as $i => $length ) : ?>
							<?php $this->render_length_row( (string) $i, $length['min'], number_format( $length['price'], 2, '.', '' ) ); ?>
						<?php endforeach; ?>
						</tbody>
					</table>
					<template id="gg-service-length-template"><?php $this->render_length_row( '__INDEX__', 0, '' ); ?></template>
					<button type="button" class="button" id="gg-service-length-add"><?php esc_html_e( '+ Add a length', 'gather-grove-booking' ); ?></button>
					<p class="description"><?php esc_html_e( 'Offer this service for other lengths too, each with its own price — a 30, 60 or 90-minute massage. Clients choose the length first. The Slot Length and Price above are the default. A session pack covers any length.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_service_interval_min"><?php esc_html_e( 'Slot Interval', 'gather-grove-booking' ); ?></label></th>
				<td>
					<input type="number" id="gg_service_interval_min" name="gg_service_interval_min"
						value="<?php echo esc_attr( $interval > 0 ? (string) $interval : '' ); ?>"
						min="5" step="5" class="small-text" placeholder="<?php echo esc_attr( $duration > 0 ? (string) $duration : '30' ); ?>"> <?php esc_html_e( 'minutes', 'gather-grove-booking' ); ?>
					<p class="description"><?php esc_html_e( 'Time between slot start times. Leave blank for back-to-back slots (same as Slot Length). Set it lower to offer more start times — a 60-minute session every 15 minutes — or higher to leave gaps. A provider is never booked twice at once.', 'gather-grove-booking' ); ?></p>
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
				<th scope="row"><label for="gg_service_min_notice_value"><?php esc_html_e( 'Minimum Notice', 'gather-grove-booking' ); ?></label></th>
				<td>
					<?php esc_html_e( 'Don’t let people book less than', 'gather-grove-booking' ); ?>
					<input type="number" id="gg_service_min_notice_value" name="gg_service_min_notice_value"
						value="<?php echo esc_attr( (string) $notice_value ); ?>"
						min="0" step="1" class="small-text">
					<select name="gg_service_min_notice_unit" aria-label="<?php esc_attr_e( 'Notice unit', 'gather-grove-booking' ); ?>">
						<option value="minutes" <?php selected( $notice_unit, 'minutes' ); ?>><?php esc_html_e( 'minutes', 'gather-grove-booking' ); ?></option>
						<option value="hours" <?php selected( $notice_unit, 'hours' ); ?>><?php esc_html_e( 'hours', 'gather-grove-booking' ); ?></option>
						<option value="days" <?php selected( $notice_unit, 'days' ); ?>><?php esc_html_e( 'days', 'gather-grove-booking' ); ?></option>
					</select>
					<?php esc_html_e( 'ahead.', 'gather-grove-booking' ); ?>
					<p class="description"><?php esc_html_e( 'Times closer than this are not offered, so nobody books the slot that starts in ten minutes. 0 turns it off.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_service_window_mode"><?php esc_html_e( 'Booking Window', 'gather-grove-booking' ); ?></label></th>
				<td>
					<select name="gg_service_window_mode" id="gg_service_window_mode">
						<option value="" <?php selected( $window['mode'], '' ); ?>><?php esc_html_e( 'Any date in the future', 'gather-grove-booking' ); ?></option>
						<option value="rolling" <?php selected( $window['mode'], 'rolling' ); ?>><?php esc_html_e( 'Up to a number of days ahead', 'gather-grove-booking' ); ?></option>
						<option value="open_days" <?php selected( $window['mode'], 'open_days' ); ?>><?php esc_html_e( 'A number of days ahead, counting only days with opening hours', 'gather-grove-booking' ); ?></option>
						<option value="fixed" <?php selected( $window['mode'], 'fixed' ); ?>><?php esc_html_e( 'Between two dates', 'gather-grove-booking' ); ?></option>
					</select>
					<span class="gg-service-window-days">
						&nbsp;<input type="number" name="gg_service_window_days"
							value="<?php echo esc_attr( (string) ( $window['days'] > 0 ? $window['days'] : BookingRules::DEFAULT_WINDOW_DAYS ) ); ?>"
							min="1" max="730" step="1" class="small-text"> <?php esc_html_e( 'days', 'gather-grove-booking' ); ?>
					</span>
					<span class="gg-service-window-dates">
						&nbsp;<input type="date" name="gg_service_window_from" value="<?php echo esc_attr( $window['from'] ); ?>" aria-label="<?php esc_attr_e( 'First date', 'gather-grove-booking' ); ?>">
						<?php esc_html_e( 'to', 'gather-grove-booking' ); ?>
						<input type="date" name="gg_service_window_until" value="<?php echo esc_attr( $window['until'] ); ?>" aria-label="<?php esc_attr_e( 'Last date', 'gather-grove-booking' ); ?>">
					</span>
					<p class="description"><?php esc_html_e( 'How far ahead people can book. "Counting only days with opening hours" skips the days this service is closed, so 10 days on a twice-a-week service reaches about five weeks out.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_service_daily_limit"><?php esc_html_e( 'Daily Limit', 'gather-grove-booking' ); ?></label></th>
				<td>
					<?php esc_html_e( 'No more than', 'gather-grove-booking' ); ?>
					<input type="number" id="gg_service_daily_limit" name="gg_service_daily_limit"
						value="<?php echo esc_attr( $daily_limit > 0 ? (string) $daily_limit : '' ); ?>"
						min="0" step="1" class="small-text" placeholder="<?php esc_attr_e( 'any', 'gather-grove-booking' ); ?>">
					<?php esc_html_e( 'appointments a day.', 'gather-grove-booking' ); ?>
					<p class="description"><?php esc_html_e( 'Once a day has this many, its other times stop showing. Leave blank for no limit. People joining a group time that already has bookings don\'t count as a new appointment.', 'gather-grove-booking' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="gg_service_client_limit"><?php esc_html_e( 'Limit per Person', 'gather-grove-booking' ); ?></label></th>
				<td>
					<?php esc_html_e( 'Each person can book', 'gather-grove-booking' ); ?>
					<input type="number" id="gg_service_client_limit" name="gg_service_client_limit"
						value="<?php echo esc_attr( $client_rule['limit'] > 0 ? (string) $client_rule['limit'] : '' ); ?>"
						min="0" step="1" class="small-text" placeholder="<?php esc_attr_e( 'any', 'gather-grove-booking' ); ?>">
					<select name="gg_service_client_limit_period" aria-label="<?php esc_attr_e( 'Per', 'gather-grove-booking' ); ?>">
						<option value="day" <?php selected( $client_rule['period'], 'day' ); ?>><?php esc_html_e( 'per day', 'gather-grove-booking' ); ?></option>
						<option value="week" <?php selected( $client_rule['period'], 'week' ); ?>><?php esc_html_e( 'per week', 'gather-grove-booking' ); ?></option>
					</select>
					<p class="description"><?php esc_html_e( 'Stops one person taking every opening. Leave blank for no limit.', 'gather-grove-booking' ); ?></p>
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
			<?php if ( $multi ) : ?>
			<tr>
				<th scope="row"><?php esc_html_e( 'Also Bookable With', 'gather-grove-booking' ); ?></th>
				<td>
					<input type="hidden" name="gg_service_providers_present" value="1">
					<fieldset class="gg-service-extra-providers">
						<?php foreach ( $instructors as $ins ) : ?>
							<label style="display:inline-block;margin:0 16px 6px 0;">
								<input type="checkbox" name="gg_service_extra_providers[]" value="<?php echo esc_attr( (string) $ins->ID ); ?>" <?php checked( in_array( (int) $ins->ID, $extra_providers, true ) ); ?>>
								<?php echo esc_html( get_the_title( $ins ) ); ?>
							</label>
						<?php endforeach; ?>
					</fieldset>
					<p class="description"><?php esc_html_e( 'Everyone ticked can be booked for this service as well as the provider above — a massage any of your therapists can give. Each uses the weekly hours below marked with their name, or the hours marked "Everyone" when they have none of their own.', 'gather-grove-booking' ); ?></p>
					<p>
						<?php esc_html_e( 'When a client picks "Anyone available":', 'gather-grove-booking' ); ?><br>
						<label><input type="radio" name="gg_service_assign" value="balanced" <?php checked( $assign, 'balanced' ); ?>> <?php esc_html_e( 'Spread bookings evenly (whoever has fewest that day)', 'gather-grove-booking' ); ?></label><br>
						<label><input type="radio" name="gg_service_assign" value="priority" <?php checked( $assign, 'priority' ); ?>> <?php esc_html_e( 'Fill in order: the provider above first, then the others', 'gather-grove-booking' ); ?></label>
					</p>
					<label><input type="checkbox" name="gg_service_client_picks" value="1" <?php checked( $client_picks ); ?>> <?php esc_html_e( 'Let clients choose who they book with', 'gather-grove-booking' ); ?></label>
				</td>
			</tr>
			<?php endif; ?>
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

	/**
	 * The "Who" choices on a weekly-hours row: provider id => name, empty
	 * when the service has one provider (no column then).
	 *
	 * @var array<int, string>
	 */
	private array $row_providers = [];

	private function render_availability( WP_Post $post ): void {
		$rows = \GatherGrove\Booking\Services\AvailabilityService::get_availability_rows( $post->ID );

		$this->row_providers = [];
		$list                = ServiceProviders::for_service( $post->ID );
		if ( count( $list ) > 1 && SlotPipeline::multi_provider_enabled() ) {
			foreach ( $list as $pid ) {
				$this->row_providers[ $pid ] = get_the_title( $pid );
			}
		}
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
					<?php if ( [] !== $this->row_providers ) : ?>
						<th><?php esc_html_e( 'Who', 'gather-grove-booking' ); ?></th>
					<?php endif; ?>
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
		$this->render_date_overrides( $post );
	}

	/**
	 * Date-specific hours (appointments-parity §4.2): a date listed here
	 * replaces that weekday's hours — closed all day, or its own windows.
	 */
	private function render_date_overrides( WP_Post $post ): void {
		$overrides = DateOverrides::for_service( $post->ID );
		$rows      = [];
		foreach ( $overrides as $date => $entry ) {
			if ( $entry['closed'] ) {
				$rows[] = [ 'date' => $date, 'closed' => true, 'start' => '', 'end' => '' ];
				continue;
			}
			foreach ( $entry['windows'] as $w ) {
				$rows[] = [ 'date' => $date, 'closed' => false, 'start' => $w[0], 'end' => $w[1] ];
			}
		}
		?>
		<h4 style="margin:24px 0 6px;"><?php esc_html_e( 'Date-specific hours', 'gather-grove-booking' ); ?></h4>
		<p class="description" style="margin:0 0 10px;"><?php esc_html_e( 'Close a single day, or open different hours on it. A date listed here replaces that weekday\'s normal hours. Add the same date twice for two separate windows.', 'gather-grove-booking' ); ?></p>
		<table class="widefat striped" id="gg-booking-date-overrides" style="max-width:640px;">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Date', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'Closed all day', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'Start', 'gather-grove-booking' ); ?></th>
					<th><?php esc_html_e( 'End', 'gather-grove-booking' ); ?></th>
					<th></th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $rows as $i => $row ) : ?>
					<?php $this->render_date_override_row( (string) $i, $row ); ?>
				<?php endforeach; ?>
			</tbody>
		</table>
		<p style="margin-top:10px;">
			<button type="button" class="button" id="gg-booking-date-override-add"><?php esc_html_e( '+ Add a date', 'gather-grove-booking' ); ?></button>
		</p>
		<template id="gg-booking-date-override-template">
			<?php $this->render_date_override_row( '__INDEX__', [ 'date' => '', 'closed' => true, 'start' => '10:00', 'end' => '14:00' ] ); ?>
		</template>
		<?php
		ob_start();
		?>
( function () {
	var table = document.getElementById( 'gg-booking-date-overrides' );
	var addBtn = document.getElementById( 'gg-booking-date-override-add' );
	var tmpl  = document.getElementById( 'gg-booking-date-override-template' );
	if ( ! table || ! addBtn || ! tmpl ) { return; }

	function syncRow( tr ) {
		var closed = tr.querySelector( '.gg-date-override-closed' );
		tr.querySelectorAll( 'input[type="time"]' ).forEach( function ( input ) {
			input.disabled = !! ( closed && closed.checked );
		} );
	}

	addBtn.addEventListener( 'click', function () {
		var idx = Date.now();
		var wrap = document.createElement( 'tbody' );
		wrap.innerHTML = tmpl.innerHTML.replace( /__INDEX__/g, String( idx ) );
		var tr = wrap.firstElementChild;
		table.querySelector( 'tbody' ).appendChild( tr );
		syncRow( tr );
		var date = tr.querySelector( 'input[type="date"]' );
		if ( date ) { date.focus(); }
	} );

	table.addEventListener( 'change', function ( e ) {
		if ( e.target.classList.contains( 'gg-date-override-closed' ) ) { syncRow( e.target.closest( 'tr' ) ); }
	} );

	table.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '.gg-booking-date-override-remove' );
		if ( ! btn ) { return; }
		var tr = btn.closest( 'tr' );
		if ( tr ) { tr.parentNode.removeChild( tr ); }
	} );

	table.querySelectorAll( 'tbody tr' ).forEach( syncRow );
} )();
		<?php
		wp_add_inline_script( 'gather-grove-admin', (string) ob_get_clean() );
	}

	/**
	 * One "Other Lengths" row: minutes and price.
	 */
	private function render_length_row( string $idx, int $minutes, string $price ): void {
		$name = 'gg_service_lengths[' . $idx . ']';
		?>
		<tr>
			<td><input type="number" name="<?php echo esc_attr( $name . '[min]' ); ?>" value="<?php echo esc_attr( $minutes > 0 ? (string) $minutes : '' ); ?>" min="5" max="720" step="5" class="small-text" aria-label="<?php esc_attr_e( 'Minutes', 'gather-grove-booking' ); ?>"> <?php esc_html_e( 'minutes for', 'gather-grove-booking' ); ?></td>
			<td><input type="number" name="<?php echo esc_attr( $name . '[price]' ); ?>" value="<?php echo esc_attr( $price ); ?>" min="0" step="0.01" class="small-text" style="width:80px;" aria-label="<?php esc_attr_e( 'Price', 'gather-grove-booking' ); ?>"></td>
			<td><button type="button" class="button-link gg-service-length-remove" title="<?php esc_attr_e( 'Remove length', 'gather-grove-booking' ); ?>">&times;</button></td>
		</tr>
		<?php
	}

	/**
	 * @param array{date:string, closed:bool, start:string, end:string} $row
	 */
	private function render_date_override_row( string $idx, array $row ): void {
		$name = 'gg_date_overrides[' . $idx . ']';
		?>
		<tr>
			<td><input type="date" name="<?php echo esc_attr( $name . '[date]' ); ?>" value="<?php echo esc_attr( $row['date'] ); ?>"></td>
			<td><input type="checkbox" class="gg-date-override-closed" name="<?php echo esc_attr( $name . '[closed]' ); ?>" value="1" <?php checked( $row['closed'] ); ?> aria-label="<?php esc_attr_e( 'Closed all day', 'gather-grove-booking' ); ?>"></td>
			<td><input type="time" name="<?php echo esc_attr( $name . '[start]' ); ?>" value="<?php echo esc_attr( '' !== $row['start'] ? $row['start'] : '10:00' ); ?>"></td>
			<td><input type="time" name="<?php echo esc_attr( $name . '[end]' ); ?>" value="<?php echo esc_attr( '' !== $row['end'] ? $row['end'] : '14:00' ); ?>"></td>
			<td><button type="button" class="button-link gg-booking-date-override-remove" title="<?php esc_attr_e( 'Remove date', 'gather-grove-booking' ); ?>">&times;</button></td>
		</tr>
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
			<?php if ( [] !== $this->row_providers ) : ?>
				<td>
					<select name="gg_availability[<?php echo esc_attr( (string) $idx ); ?>][instructor_id]" aria-label="<?php esc_attr_e( 'Who these hours are for', 'gather-grove-booking' ); ?>">
						<option value="0"><?php esc_html_e( 'Everyone', 'gather-grove-booking' ); ?></option>
						<?php foreach ( $this->row_providers as $pid => $pname ) : ?>
							<option value="<?php echo esc_attr( (string) $pid ); ?>" <?php selected( (int) ( $row->instructor_id ?? 0 ), $pid ); ?>><?php echo esc_html( $pname ); ?></option>
						<?php endforeach; ?>
					</select>
				</td>
			<?php endif; ?>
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

	/**
	 * Saves the Sliding scale row (rule 135, 1.285.0). Same rules as the
	 * class editor: bounds stored whatever the toggle (switching it off and on
	 * keeps them); "Allow $0" is its own flag; a blank suggested amount stays
	 * blank (each length's price is used); a set one outside the range is
	 * moved to the nearest end, with a notice, while the scale is on.
	 */
	private function save_sliding_scale( int $post_id ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- save() verified the nonce before calling this.
		$enabled    = ! empty( $_POST['gg_service_pwyw_enabled'] ) ? 1 : 0;
		$min        = max( 0.0, isset( $_POST['gg_service_pwyw_min'] ) ? (float) $_POST['gg_service_pwyw_min'] : 0.0 );
		$max        = max( 0.0, isset( $_POST['gg_service_pwyw_max'] ) ? (float) $_POST['gg_service_pwyw_max'] : 0.0 );
		$allow_free = ! empty( $_POST['gg_service_pwyw_allow_free'] ) ? 1 : 0;
		$raw        = isset( $_POST['gg_service_pwyw_suggested'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['gg_service_pwyw_suggested'] ) ) ) : '';
		$note       = isset( $_POST['gg_service_pwyw_note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['gg_service_pwyw_note'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		update_post_meta( $post_id, 'gg_service_pwyw_enabled', $enabled );
		update_post_meta( $post_id, 'gg_service_pwyw_min', number_format( $min, 2, '.', '' ) );
		update_post_meta( $post_id, 'gg_service_pwyw_max', number_format( $max, 2, '.', '' ) );
		update_post_meta( $post_id, 'gg_service_pwyw_allow_free', $allow_free );
		update_post_meta( $post_id, 'gg_service_pwyw_note', $note );

		if ( '' === $raw || ! is_numeric( $raw ) ) {
			update_post_meta( $post_id, 'gg_service_pwyw_suggested', '' );
			return;
		}

		$suggested = max( 0.0, round( (float) $raw, 2 ) );
		if ( $enabled ) {
			$fitted = SlidingBand::clamp( $suggested, $min, $max, (bool) $allow_free );
			if ( abs( $fitted - $suggested ) > 0.001 ) {
				$this->queue_save_notice(
					'warning',
					sprintf(
						/* translators: 1: the suggested amount as typed (e.g. "$5.00"), 2: the amount it was moved to (e.g. "$10.00") */
						__( 'Sliding scale: the suggested amount %1$s is outside your range, so it was saved as %2$s.', 'gather-grove-booking' ),
						CurrencyHelper::site( $suggested ),
						CurrencyHelper::site( $fitted )
					)
				);
				$suggested = $fitted;
			}
		}
		update_post_meta( $post_id, 'gg_service_pwyw_suggested', number_format( $suggested, 2, '.', '' ) );
	}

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

		$this->save_sliding_scale( $post_id );

		$duration       = max( 5, absint( $_POST['gg_service_duration_min']  ?? 30 ) );
		// Interval defaults to duration (back-to-back slots) when blank.
		$interval_raw   = absint( $_POST['gg_service_interval_min']          ?? 0 );
		$interval       = $interval_raw > 0 ? max( 5, $interval_raw ) : $duration;
		// An interval shorter than the length is allowed (a 60-minute session
		// offered every 15 minutes): the slot pipeline's provider / room
		// conflict stage keeps one provider from being booked twice, and with
		// no provider each overlapping start is its own session.
		$capacity       = max( 1, absint( $_POST['gg_service_capacity']      ?? 1 ) );
		$buffer_before  = absint( $_POST['gg_service_buffer_before_min']     ?? 0 );
		$buffer_after   = absint( $_POST['gg_service_buffer_after_min']      ?? 0 );

		update_post_meta( $post_id, 'gg_service_duration_min',      $duration );
		update_post_meta( $post_id, 'gg_service_interval_min',      $interval );
		update_post_meta( $post_id, 'gg_service_capacity',          $capacity );
		update_post_meta( $post_id, 'gg_service_buffer_before_min', $buffer_before );
		update_post_meta( $post_id, 'gg_service_buffer_after_min',  $buffer_after );

		// Booking rules (appointments-parity §4.2).
		$notice_unit  = sanitize_key( wp_unslash( $_POST['gg_service_min_notice_unit'] ?? 'hours' ) );
		$notice_unit  = isset( BookingRules::NOTICE_UNITS[ $notice_unit ] ) ? $notice_unit : 'hours';
		$notice_value = absint( $_POST['gg_service_min_notice_value'] ?? 0 );
		update_post_meta( $post_id, 'gg_service_min_notice_min', min( 525600, $notice_value * BookingRules::NOTICE_UNITS[ $notice_unit ] ) );
		update_post_meta( $post_id, 'gg_service_min_notice_unit', $notice_unit );

		$window_mode = sanitize_key( wp_unslash( $_POST['gg_service_window_mode'] ?? '' ) );
		$window_mode = in_array( $window_mode, BookingRules::WINDOW_MODES, true ) ? $window_mode : '';
		$window_from  = sanitize_text_field( wp_unslash( $_POST['gg_service_window_from'] ?? '' ) );
		$window_until = sanitize_text_field( wp_unslash( $_POST['gg_service_window_until'] ?? '' ) );
		$window_from  = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $window_from ) ? $window_from : '';
		$window_until = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $window_until ) ? $window_until : '';
		if ( '' !== $window_from && '' !== $window_until && $window_until < $window_from ) {
			[ $window_from, $window_until ] = [ $window_until, $window_from ];
		}
		if ( 'fixed' === $window_mode && '' === $window_from && '' === $window_until ) {
			$window_mode = '';
		}
		update_post_meta( $post_id, 'gg_service_window_mode', $window_mode );
		update_post_meta( $post_id, 'gg_service_window_days', min( 730, max( 1, absint( $_POST['gg_service_window_days'] ?? BookingRules::DEFAULT_WINDOW_DAYS ) ) ) );
		update_post_meta( $post_id, 'gg_service_window_from', $window_from );
		update_post_meta( $post_id, 'gg_service_window_until', $window_until );
		update_post_meta( $post_id, 'gg_service_daily_limit', min( 500, absint( $_POST['gg_service_daily_limit'] ?? 0 ) ) );

		$length_rows = isset( $_POST['gg_service_lengths'] )
			? map_deep( (array) wp_unslash( $_POST['gg_service_lengths'] ), 'sanitize_text_field' ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized field-wise via map_deep, then strictly typed by ServiceLengths::normalise().
			: [];
		update_post_meta( $post_id, ServiceLengths::META, ServiceLengths::encode( array_values( $length_rows ), $duration ) );
		update_post_meta( $post_id, 'gg_service_client_limit', min( 500, absint( $_POST['gg_service_client_limit'] ?? 0 ) ) );
		$client_period = sanitize_key( wp_unslash( $_POST['gg_service_client_limit_period'] ?? 'day' ) );
		update_post_meta( $post_id, 'gg_service_client_limit_period', in_array( $client_period, ClientLimitStage::PERIODS, true ) ? $client_period : 'day' );

		$instructor_id = absint( $_POST['gg_service_instructor_id'] ?? 0 );
		$location_id   = absint( $_POST['gg_service_location_id']   ?? 0 );
		$room_id       = absint( $_POST['gg_service_room_id']       ?? 0 );

		// Validate against actual post types to avoid stale FK-ish meta.
		if ( $instructor_id > 0 && 'ggrove_instructor' !== get_post_type( $instructor_id ) ) { $instructor_id = 0; }
		if ( $location_id   > 0 && 'ggrove_location'   !== get_post_type( $location_id ) )   { $location_id   = 0; }
		if ( $room_id       > 0 && 'ggrove_room'       !== get_post_type( $room_id ) )       { $room_id       = 0; }

		update_post_meta( $post_id, 'gg_service_instructor_id', $instructor_id );

		
		// ticked, in the order the screen lists them.
		if ( ! empty( $_POST['gg_service_providers_present'] ) && SlotPipeline::multi_provider_enabled() ) {
			$extras = isset( $_POST['gg_service_extra_providers'] ) && is_array( $_POST['gg_service_extra_providers'] )
				? array_map( 'absint', wp_unslash( $_POST['gg_service_extra_providers'] ) )
				: [];
			ServiceProviders::save( $post_id, array_merge( [ $instructor_id ], $extras ) );
			update_post_meta( $post_id, 'gg_service_assign', 'priority' === sanitize_key( wp_unslash( $_POST['gg_service_assign'] ?? '' ) ) ? 'priority' : 'balanced' );
			update_post_meta( $post_id, 'gg_service_client_picks', empty( $_POST['gg_service_client_picks'] ) ? 'no' : 'yes' );
		}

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

		$override_rows = isset( $_POST['gg_date_overrides'] )
			? map_deep( (array) wp_unslash( $_POST['gg_date_overrides'] ), 'sanitize_text_field' ) // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized field-wise via map_deep, then strictly typed by DateOverrides::from_rows().
			: [];
		update_post_meta( $post_id, DateOverrides::META, (string) wp_json_encode( DateOverrides::from_rows( $override_rows, (string) wp_date( 'Y-m-d' ) ), JSON_UNESCAPED_UNICODE ) );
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
		// A row may belong to one of the service's providers (A3); anything
		// else is the service's own hours.
		$providers = count( ServiceProviders::for_service( $service_id ) ) > 1 && SlotPipeline::multi_provider_enabled()
			? ServiceProviders::for_service( $service_id )
			: [];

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
				'instructor_id'     => in_array( absint( $row['instructor_id'] ?? 0 ), $providers, true ) ? absint( $row['instructor_id'] ) : null,
				'created_at'        => $now_utc,
				'updated_at'        => $now_utc,
			], [ '%d', '%d', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s' ] );
		}
	}
}
