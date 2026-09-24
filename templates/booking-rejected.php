<?php
/**
 * Email content template — booking rejected (rule 125).
 *
 * Sent to the client when their pending_approval booking was declined
 * by the instructor or admin. Refund state is communicated directly so
 * the client knows what to expect on their card.
 *
 * Available variables:
 *   string $client_name   Recipient display name.
 *   string $class_name    Class post title.
 *   string $session_date  Formatted local date.
 *   string $session_time  Formatted local time.
 *   string $location_name Location post title.
 *   string $reason        Optional reason text (may be empty).
 *   bool   $refund_issued True when a Stripe refund was successfully issued.
 *   string $studio_name   Studio name from settings.
 *   string $schedule_url  Studio schedule page link (may be empty).
 *   string $heading       Heading override.
 *   string $signoff       Optional signoff.
 *   array  $styles        Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

// Custom Labels (rule 124). get_template() injects $class_label / $instructor_label;
// the settings preview renders templates directly, hence the fallbacks.
$gg_class_label      = (string) ( $class_label ?? \GatherGrove\Booking\Utilities\LabelHelper::class_singular() );
$gg_class_lower      = mb_strtolower( $gg_class_label );
$gg_instructor_label = (string) ( $instructor_label ?? \GatherGrove\Booking\Utilities\LabelHelper::instructor_singular() );

$gg_body_text  = (string) ( $styles['body_text_color']    ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color']  ?? '#777' );
$gg_card_bg    = (string) ( $styles['card_bg_color']      ?? '#f5f0e8' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']    ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color']  ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius'] ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']       ?? 15 );
?>

<p style="margin:0 0 6px;font-size:22px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php echo esc_html( ! empty( $heading ) ? (string) $heading : __( 'Your booking was declined', 'gather-grove-booking' ) ); ?>
</p>

<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php
	printf(
		/* translators: 1: client name, 2: class name */
		esc_html__( 'Hi %1$s — we\'re sorry to let you know your booking for %2$s wasn\'t approved this time.', 'gather-grove-booking' ),
		esc_html( $client_name ?: '' ),
		esc_html( $class_name ?? '' )
	);
	?>
</p>

<!-- Session details card -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 24px;">
	<tr>
		<td style="padding:20px 24px;">
			<table role="presentation" width="100%" cellpadding="5" cellspacing="0" border="0">
				<?php if ( ! empty( $class_name ) ) : ?>
					<tr>
						<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;width:32%;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php echo esc_html( $gg_class_label ); ?></td>
						<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;"><?php echo esc_html( $class_name ); ?></td>
					</tr>
				<?php endif; ?>
				<?php if ( ! empty( $session_date ) ) : ?>
					<tr>
						<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Date', 'gather-grove-booking' ); ?></td>
						<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;"><?php echo esc_html( $session_date ); ?><?php if ( ! empty( $session_time ) ) echo ' &middot; ' . esc_html( $session_time ); ?></td>
					</tr>
				<?php endif; ?>
				<?php if ( ! empty( $location_name ) ) : ?>
					<tr>
						<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Location', 'gather-grove-booking' ); ?></td>
						<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;"><?php echo esc_html( $location_name ); ?></td>
					</tr>
				<?php endif; ?>
			</table>
		</td>
	</tr>
</table>

<?php if ( ! empty( $refund_issued ) ) : ?>
<!-- Refund notice -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#e8f4ee;border-left:4px solid <?php echo esc_attr( $gg_btn_bg ); ?>;border-radius:0 6px 6px 0;margin:0 0 24px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;line-height:1.55;">
				<strong><?php esc_html_e( 'Refund:', 'gather-grove-booking' ); ?></strong>
				<?php esc_html_e( 'A full refund has been issued to your original payment method. It typically appears within 5–10 business days.', 'gather-grove-booking' ); ?>
			</p>
		</td>
	</tr>
</table>
<?php endif; ?>

<?php if ( ! empty( $reason ) ) : ?>
<p style="margin:0 0 24px;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;line-height:1.55;">
	<strong><?php esc_html_e( 'Note from the studio:', 'gather-grove-booking' ); ?></strong><br>
	<?php echo nl2br( esc_html( $reason ) ); ?>
</p>
<?php endif; ?>

<?php if ( ! empty( $schedule_url ) ) : ?>
<p style="margin:8px 0 0;text-align:center;">
	<a href="<?php echo esc_url( $schedule_url ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:13px 26px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:600;
		font-size:<?php echo (int) $gg_font_size; ?>px;">
		<?php esc_html_e( 'Browse our schedule', 'gather-grove-booking' ); ?>
	</a>
</p>
<?php endif; ?>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
