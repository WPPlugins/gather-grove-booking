<?php
/**
 * Email content template — booking confirmed.
 *
 * Available variables (injected by BookingConfirmedEmail::get_content()):
 *   string $client_name         Recipient display name.
 *   string $booked_for          Household member the booking is for (login-less
 *                               dependent), or '' for a self-booking.
 *   string $class_name          Class post title.
 *   string $session_date        Formatted local date, e.g. "Tuesday, April 15, 2026".
 *   string $session_time        Formatted local time, e.g. "9:00 AM".
 *   string $location_name       Location post title.
 *   string $location_address    Single-line street address, or '' if unavailable.
 *   string $instructor_name     Instructor post title.
 *   int    $booking_id          Row ID in gg_bookings.
 *   string $amount_paid         Pre-formatted currency string, or '' if $0.
 *   string $amount_due          Pre-formatted amount owed at the door, or ''.
 *   array  $alt_payment         How to pay by Venmo / Zelle / Other when the
 *                               booker chose one (AltPayments::instructions()
 *                               shape), or [].
 *   string $cancellation_policy Human-readable cancellation window notice.
 *   string $gcal_url            Google Calendar "Add to Calendar" URL. Feeds
 *                               $cta_url's default; the button reads $cta_url.
 *   string $ics_url             Tokenized .ics invite URL, or '' when none.
 *   string $cta_label           Resolved CTA button text (rule 104).
 *   string $cta_url             Resolved CTA URL, defaulting to $gcal_url.
 *   string $virtual_url         Virtual meeting link, or '' for in-person.
 *   string $intro               Editable intro paragraph from SettingsManager, or ''.
 *   array  $styles              Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

// Custom Labels (rule 124). get_template() injects $class_label / $instructor_label;
// the settings preview renders templates directly, hence the fallbacks.
$gg_class_label      = (string) ( $class_label ?? \GatherGrove\Booking\Utilities\LabelHelper::class_singular() );
$gg_class_lower      = mb_strtolower( $gg_class_label );
$gg_instructor_label = (string) ( $instructor_label ?? \GatherGrove\Booking\Utilities\LabelHelper::instructor_singular() );

$gg_body_text   = (string) ( $styles['body_text_color']      ?? '#2c2c2c' );
$gg_muted       = (string) ( $styles['footer_text_color']    ?? '#777' );
$gg_card_bg     = (string) ( $styles['card_bg_color']        ?? '#f5f0e8' );
$gg_btn_bg      = (string) ( $styles['button_bg_color']      ?? '#4a7c59' );
$gg_btn_text    = (string) ( $styles['button_text_color']    ?? '#ffffff' );
$gg_btn_radius  = absint( $styles['button_border_radius']    ?? 6 );
$gg_font_size   = absint( $styles['base_font_size']          ?? 15 );
$gg_link        = (string) ( $styles['link_color']           ?? '#4a7c59' );

$display_intro  = ! empty( $intro )
	? (string) $intro
	: sprintf(
		/* translators: %s: the studio's word for a class, lowercase (e.g. "class", "session") */
		__( 'Your spot is confirmed. We look forward to seeing you at %s.', 'gather-grove-booking' ),
		$gg_class_lower
	);
?>

<!-- Greeting -->
<?php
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

<!-- Session details card -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 28px;">
	<tr>
		<td style="padding:20px 24px;">
			<table role="presentation" width="100%" cellpadding="5" cellspacing="0" border="0">

				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;width:36%;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php echo esc_html( $gg_class_label ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;">
						<?php echo esc_html( $class_name ?? '' ); ?>
					</td>
				</tr>

				<?php if ( ! empty( $booked_for ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Booked for', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;">
						<?php echo esc_html( $booked_for ); ?>
					</td>
				</tr>
				<?php endif; ?>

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
						<?php echo esc_html( $gg_instructor_label ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php
						echo esc_html( $instructor_name );
						// Team Teaching: "with B & C" co-instructor clause.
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
						<?php esc_html_e( 'Amount paid', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;">
						<?php echo esc_html( $amount_paid ); ?>
					</td>
				</tr>
				<?php endif; ?>

				<?php if ( ! empty( $amount_due ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php
						if ( 'in_person' === ( $alt_payment['method'] ?? '' ) ) {
							esc_html_e( 'Due when you arrive', 'gather-grove-booking' );
						} elseif ( ! empty( $alt_payment['label'] ) ) {
							echo esc_html( sprintf(
								/* translators: %s: payment method name, e.g. "Venmo" */
								__( 'Due by %s', 'gather-grove-booking' ),
								(string) $alt_payment['label']
							) );
						} else {
							esc_html_e( 'Due at the door', 'gather-grove-booking' );
						}
						?>
					</td>
					<td style="color:#854d0e;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;">
						<?php echo esc_html( $amount_due ); ?>
					</td>
				</tr>
				<?php endif; ?>

			</table>

<?php if ( ! empty( $alt_payment['method'] ) && 'in_person' !== $alt_payment['method'] ) : ?>
<!-- How to pay (alt payment methods; Pay in person needs none) -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#fbf0d9;border-radius:6px;margin:0 0 24px;">
	<tr>
		<td style="padding:16px 20px;font-size:14px;color:<?php echo esc_attr( $gg_body_text ); ?>;line-height:1.6;">
			<p style="margin:0 0 8px;font-weight:600;">
				<?php
				echo esc_html( sprintf(
					/* translators: %s: payment method name, e.g. "Venmo" */
					__( 'How to pay by %s', 'gather-grove-booking' ),
					(string) $alt_payment['label']
				) );
				?>
			</p>
			<p style="margin:0 0 4px;"><?php esc_html_e( 'Amount:', 'gather-grove-booking' ); ?> <strong><?php echo esc_html( (string) $alt_payment['amount_formatted'] ); ?></strong></p>
			<?php if ( ! empty( $alt_payment['recipient'] ) ) : ?>
			<p style="margin:0 0 4px;"><?php esc_html_e( 'Send to:', 'gather-grove-booking' ); ?> <strong><?php echo esc_html( (string) $alt_payment['recipient'] ); ?></strong></p>
			<?php endif; ?>
			<?php if ( ! empty( $alt_payment['note'] ) ) : ?>
			<p style="margin:0 0 4px;"><?php esc_html_e( 'Note:', 'gather-grove-booking' ); ?> <?php echo esc_html( (string) $alt_payment['note'] ); ?></p>
			<?php endif; ?>
			<?php if ( ! empty( $alt_payment['instructions'] ) ) : ?>
			<p style="margin:8px 0 0;"><?php echo nl2br( esc_html( (string) $alt_payment['instructions'] ) ); ?></p>
			<?php endif; ?>
			<?php if ( 'zelle' === $alt_payment['method'] ) : ?>
			<p style="margin:8px 0 0;"><?php esc_html_e( 'Open your banking app, choose Zelle, and send the amount above.', 'gather-grove-booking' ); ?></p>
			<?php endif; ?>
			<?php if ( ! empty( $alt_payment['link'] ) && str_starts_with( (string) $alt_payment['link'], 'https://' ) ) : ?>
			<p style="margin:12px 0 0;">
				<a href="<?php echo esc_url( (string) $alt_payment['link'] ); ?>"
					style="display:inline-block;padding:10px 18px;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:#ffffff;text-decoration:none;border-radius:4px;font-weight:600;">
					<?php
					echo esc_html( sprintf(
						/* translators: %s: payment method name, e.g. "Venmo" */
						__( 'Pay with %s', 'gather-grove-booking' ),
						(string) $alt_payment['label']
					) );
					?>
				</a>
			</p>
			<?php endif; ?>
			<p style="margin:12px 0 0;font-size:12px;color:<?php echo esc_attr( $gg_muted ); ?>;">
				<?php esc_html_e( 'Your spot is held. Please include the note so we can match your payment to your booking.', 'gather-grove-booking' ); ?>
			</p>
		</td>
	</tr>
</table>
<?php endif; ?>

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
<!-- Virtual meeting link -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#e8f4ee;border-left:4px solid <?php echo esc_attr( $gg_btn_bg ); ?>;border-radius:0 6px 6px 0;margin:0 0 28px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0 0 8px;font-size:14px;color:<?php echo esc_attr( $gg_btn_bg ); ?>;font-weight:600;text-transform:uppercase;letter-spacing:0.5px;">
				<?php
				/* translators: %s: the studio's word for a class, lowercase (e.g. "class", "session") */
				echo esc_html( sprintf( __( 'Virtual %s', 'gather-grove-booking' ), $gg_class_lower ) );
				?>
			</p>
			<p style="margin:0;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;">
				<?php
				/* translators: %s: the studio's word for a class, lowercase (e.g. "class", "session") */
				echo esc_html( sprintf( __( 'Join the %s online:', 'gather-grove-booking' ), $gg_class_lower ) );
				?>
				<a href="<?php echo esc_url( $virtual_url ); ?>"
					style="color:<?php echo esc_attr( $gg_link ); ?>;font-weight:600;">
					<?php echo esc_html( $virtual_url ); ?>
				</a>
			</p>
		</td>
	</tr>
</table>
<?php endif; ?>

<?php
// CTA button. Reads $cta_url / $cta_label (rule 104) — NOT $gcal_url and a
// hardcoded string. Both default to the Google Calendar link + label, so an
// unconfigured studio sees exactly what it always did; a studio that filled
// in Settings → Email → Templates → Booking Confirmed now actually gets its
// wording and destination, which it did not before 1.70.1.
?>
<?php if ( ! empty( $cta_url ) && ! empty( $cta_label ) ) : ?>
<p style="margin:0 0 <?php echo empty( $ics_url ) ? '28' : '10'; ?>px;text-align:center;">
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

<!-- Cancellation policy -->
<?php if ( ! empty( $cancellation_policy ) ) : ?>
<p style="margin:0;font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;border-top:1px solid #e8e3db;padding-top:16px;">
	<strong><?php esc_html_e( 'Cancellation policy:', 'gather-grove-booking' ); ?></strong>
	<?php echo esc_html( $cancellation_policy ); ?>
</p>
<?php endif; ?>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
