<?php
/**
 * Email content template — waitlist seat available.
 *
 * Available variables (injected by WaitlistNotifiedEmail::get_content()):
 *   string $client_name         Recipient display name.
 *   string $class_name          Class post title.
 *   string $session_date        Formatted local date.
 *   string $session_time        Formatted local time.
 *   string $accept_by_datetime  Formatted local deadline.
 *   string $booking_url         Direct URL to book the session.
 *   string $intro               Editable intro paragraph from SettingsManager, or ''.
 *   array  $styles              Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

// Custom Labels (rule 124). get_template() injects $class_label / $instructor_label;
// the settings preview renders templates directly, hence the fallbacks.
$gg_class_label      = (string) ( $class_label ?? \GatherGrove\Booking\Utilities\LabelHelper::class_singular() );
$gg_class_lower      = mb_strtolower( $gg_class_label );
$gg_instructor_label = (string) ( $instructor_label ?? \GatherGrove\Booking\Utilities\LabelHelper::instructor_singular() );

$gg_body_text  = (string) ( $styles['body_text_color']      ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color']    ?? '#777' );
$gg_card_bg    = (string) ( $styles['card_bg_color']        ?? '#f5f0e8' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']      ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color']    ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius']   ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']         ?? 15 );
?>

<!-- Heading -->
<p style="margin:0 0 6px;font-size:22px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	&#127881;&nbsp;<?php
	if ( ! empty( $heading ) ) {
		echo esc_html( (string) $heading );
	} else {
		echo wp_kses( __( 'Good news &#8212; a spot opened up!', 'gather-grove-booking' ), [] );
	}
	?>
</p>

<?php if ( ! empty( $intro ) ) : ?>
<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php echo esc_html( $intro ); ?>
</p>
<?php else : ?>
<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php
	printf(
		/* translators: %s: client display name */
		esc_html__( 'Hi %s, you\'ve been on the waitlist and a seat is now available. Act quickly &#8212; this spot is held for a limited time.', 'gather-grove-booking' ),
		esc_html( $client_name ?? '' )
	);
	?>
</p>
<?php endif; ?>

<!-- Session details card -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 28px;">
	<tr>
		<td style="padding:20px 24px;">
			<table role="presentation" width="100%" cellpadding="5" cellspacing="0" border="0">

				<?php if ( ! empty( $class_name ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;width:36%;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php echo esc_html( $gg_class_label ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;">
						<?php echo esc_html( $class_name ); ?>
					</td>
				</tr>
				<?php endif; ?>

				<?php if ( ! empty( $session_date ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Date', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( $session_date ); ?>
					</td>
				</tr>
				<?php endif; ?>

				<?php if ( ! empty( $session_time ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Time', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( $session_time ); ?>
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

<!-- Claim deadline warning -->
<?php if ( ! empty( $accept_by_datetime ) ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#fff8e8;border-left:4px solid #c8910a;border-radius:0 6px 6px 0;margin:0 0 28px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0;font-size:14px;color:#7a5a00;">
				&#9203;&nbsp;
				<strong><?php esc_html_e( 'Deadline to claim:', 'gather-grove-booking' ); ?></strong>
				<?php echo esc_html( $accept_by_datetime ); ?>
			</p>
			<p style="margin:8px 0 0;font-size:13px;color:#7a5a00;">
				<?php esc_html_e( 'If you don\'t claim your spot before this deadline, it will be released to the next person on the waitlist.', 'gather-grove-booking' ); ?>
			</p>
		</td>
	</tr>
</table>
<?php endif; ?>

<!-- CTA: claim spot -->
<p style="margin:0 0 24px;text-align:center;">
	<a href="<?php echo esc_url( ! empty( $cta_url ) ? (string) $cta_url : $booking_url ?? home_url() ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:15px 36px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:700;
		font-size:16px;letter-spacing:0.2px;">
		<?php echo esc_html( ! empty( $cta_label ) ? (string) $cta_label : __( 'Claim Your Spot', 'gather-grove-booking' ) ); ?>
	</a>
</p>

<?php
// ONE closing line: the studio-editable sign-off (its default is this same
// sentence — the template used to print both, so a custom sign-off appeared
// under the hardcoded one).
?>
<p style="margin:0;font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;text-align:center;">
	<?php echo esc_html( ! empty( $signoff ) ? (string) $signoff : __( 'This spot cannot be held without completing the booking.', 'gather-grove-booking' ) ); ?>
</p>
