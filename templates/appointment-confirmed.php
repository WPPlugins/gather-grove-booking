<?php
/**
 * Email content template — appointment confirmed.
 *
 * Available variables (injected by AppointmentConfirmedEmail::get_content()):
 *   string $client_name     Recipient display name.
 *   string $service_name    Service post title.
 *   string $session_date    Formatted local date.
 *   string $session_time    Formatted local time.
 *   string $location_name   Location post title.
 *   string $location_address    Single-line street address, or '' if unavailable.
 *   string $instructor_name Instructor post title.
 *   int    $booking_id      Row ID in gg_bookings.
 *   string $amount_paid     Pre-formatted currency string for the deposit / paid amount.
 *   string $total_amount    Pre-formatted total when has_deposit=true; else ''.
 *   string $balance_due     Pre-formatted balance due when has_deposit=true; else ''.
 *   bool   $has_deposit     True when total_amount > amount_paid (deposit booking).
 *   string $gcal_url        Google Calendar "Add to Calendar" URL.
 *   string $ics_url         Tokenized .ics invite URL, or '' when none.
 *   string $manage_url      The "Manage booking" page (reschedule / cancel), or ''.
 *   string $virtual_url     Virtual meeting link, or '' for in-person.
 *   string $intro           Editable intro paragraph from SettingsManager, or ''.
 *   string $heading         Resolved heading copy.
 *   string $extra_info      Resolved extra-info copy.
 *   string $cta_label       Resolved CTA label.
 *   string $cta_url         Resolved CTA URL.
 *   string $signoff         Resolved sign-off copy.
 *   array  $styles          Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text   = (string) ( $styles['body_text_color']      ?? '#2c2c2c' );
$gg_muted       = (string) ( $styles['footer_text_color']    ?? '#777' );
$gg_card_bg     = (string) ( $styles['card_bg_color']        ?? '#f5f0e8' );
$gg_btn_bg      = (string) ( $styles['button_bg_color']      ?? '#4a7c59' );
$gg_btn_text    = (string) ( $styles['button_text_color']    ?? '#ffffff' );
$gg_btn_radius  = absint( $styles['button_border_radius']   ?? 6 );
$gg_font_size   = absint( $styles['base_font_size']         ?? 15 );
$gg_link        = (string) ( $styles['link_color']           ?? '#4a7c59' );

$display_intro  = ! empty( $intro )
	? $intro
	: __( 'Your appointment is confirmed. We look forward to seeing you.', 'gather-grove-booking' );

$gg_heading = isset( $heading ) && '' !== $heading
	? (string) $heading
	: sprintf(
		/* translators: %s: client display name */
		__( "You're booked, %s!", 'gather-grove-booking' ),
		(string) ( $client_name ?? '' )
	);
?>

<p style="margin:0 0 24px;font-size:18px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	&#9989;&nbsp;<?php echo esc_html( $gg_heading ); ?>
</p>

<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php echo esc_html( $display_intro ); ?>
</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 28px;">
	<tr>
		<td style="padding:20px 24px;">
			<table role="presentation" width="100%" cellpadding="5" cellspacing="0" border="0">

				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;width:36%;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Service', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;">
						<?php echo esc_html( $service_name ?? '' ); ?>
					</td>
				</tr>

				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Date', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( $session_date ?? '' ); ?>
					</td>
				</tr>

				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Time', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( $session_time ?? '' ); ?>
					</td>
				</tr>

				<?php if ( ! empty( $location_name ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Location', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( $location_name ); ?>
						<?php if ( ! empty( $location_address ) ) : ?>
						<br><span style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;"><?php echo esc_html( $location_address ); ?></span>
						<?php endif; ?>
					</td>
				</tr>
				<?php endif; ?>

				<?php if ( ! empty( $instructor_name ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Provider', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php
						echo esc_html( $instructor_name );
						// Team Teaching: "with B & C" co-provider clause.
						if ( ! empty( $instructor_co ) ) {
							echo ' <span style="color:' . esc_attr( $gg_muted ) . ';">' . esc_html( $instructor_co ) . '</span>';
						}
						?>
					</td>
				</tr>
				<?php endif; ?>

				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Booking #', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( (string) ( $booking_id ?? '' ) ); ?>
					</td>
				</tr>

				<?php if ( ! empty( $amount_paid ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php echo ! empty( $has_deposit )
							? esc_html__( 'Deposit paid', 'gather-grove-booking' )
							: esc_html__( 'Amount paid', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;">
						<?php echo esc_html( $amount_paid ); ?>
					</td>
				</tr>
				<?php endif; ?>

				<?php if ( ! empty( $has_deposit ) && ! empty( $balance_due ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Balance due at appointment', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:#854d0e;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;">
						<?php echo esc_html( $balance_due ); ?>
					</td>
				</tr>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Total', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( $total_amount ); ?>
					</td>
				</tr>
				<?php endif; ?>

			</table>

<?php if ( ! empty( $extra_info ) ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#faf8f4;border-radius:6px;margin:0 0 24px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0;font-size:14px;color:<?php echo esc_attr( $gg_body_text ); ?>;line-height:1.6;">
				<?php echo nl2br( esc_html( $extra_info ) ); ?>
			</p>
		</td>
	</tr>
</table>
<?php endif; ?>

		</td>
	</tr>
</table>

<?php if ( ! empty( $virtual_url ) ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#e8f4ee;border-left:4px solid <?php echo esc_attr( $gg_btn_bg ); ?>;border-radius:0 6px 6px 0;margin:0 0 28px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0 0 8px;font-size:14px;color:<?php echo esc_attr( $gg_btn_bg ); ?>;font-weight:600;text-transform:uppercase;letter-spacing:0.5px;">
				<?php esc_html_e( 'Virtual appointment', 'gather-grove-booking' ); ?>
			</p>
			<p style="margin:0;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;">
				<?php esc_html_e( 'Join your appointment online:', 'gather-grove-booking' ); ?>
				<a href="<?php echo esc_url( $virtual_url ); ?>"
					style="color:<?php echo esc_attr( $gg_link ); ?>;font-weight:600;">
					<?php echo esc_html( $virtual_url ); ?>
				</a>
			</p>
		</td>
	</tr>
</table>
<?php endif; ?>

<?php if ( ! empty( $cta_url ) && ! empty( $cta_label ) ) : ?>
<p style="margin:0 0 28px;text-align:center;">
	<a href="<?php echo esc_url( $cta_url ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:13px 26px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:600;
		font-size:<?php echo (int) $gg_font_size; ?>px;letter-spacing:0.2px;">
		<?php echo esc_html( $cta_label ); ?>
	</a>
</p>
<?php endif; ?>

<?php
// The .ics invite is a LINK, never an attachment — mailers that replace
// wp_mail() mishandle PHPMailer string attachments and fail the whole send
// (see Services\Calendar\BookingInvite). Covers Apple Calendar / Outlook,
// which the Google link above does not.
?>
<?php if ( ! empty( $ics_url ) ) : ?>
<p style="margin:0 0 28px;text-align:center;font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;">
	<a href="<?php echo esc_url( $ics_url ); ?>"
		style="color:<?php echo esc_attr( $gg_link ); ?>;font-weight:600;text-decoration:underline;">
		<?php esc_html_e( 'Add to Apple Calendar or Outlook', 'gather-grove-booking' ); ?>
	</a>
</p>
<?php endif; ?>

<?php if ( ! empty( $manage_url ) ) : ?>
<p style="margin:0 0 28px;text-align:center;font-size:14px;">
	<a href="<?php echo esc_url( $manage_url ); ?>"
		style="color:<?php echo esc_attr( $gg_link ); ?>;font-weight:600;text-decoration:underline;">
		<?php esc_html_e( 'Need to change it? Reschedule or cancel', 'gather-grove-booking' ); ?>
	</a>
</p>
<?php endif; ?>

<?php if ( ! empty( $cancellation_policy ) ) : ?>
<p style="margin:0 0 16px;font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;border-top:1px solid #e8e3db;padding-top:16px;">
	<strong><?php esc_html_e( 'Cancellation policy:', 'gather-grove-booking' ); ?></strong>
	<?php echo nl2br( esc_html( $cancellation_policy ) ); ?>
</p>
<?php endif; ?>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
