<?php
/**
 * Email content template — booking approval request (rule 125).
 *
 * Sent to the class instructor + admins when a booking lands in
 * pending_approval status. Approve / Reject buttons hit the
 * BookingApprovalController REST endpoints with a signed token bound
 * to the booking's created_at.
 *
 * Available variables (injected by BookingApprovalRequestEmail::get_content()):
 *   string $recipient_name   The instructor / admin being addressed.
 *   string $client_name      Client display name.
 *   string $client_email     Client email (for context).
 *   string $class_name       Class post title.
 *   string $session_date     Formatted local date.
 *   string $session_time     Formatted local time.
 *   string $location_name    Location post title.
 *   string $instructor_name  Class's primary instructor.
 *   string $approve_url      Signed-token REST URL → approves the booking.
 *   string $reject_url       Signed-token REST URL → rejects + refunds.
 *   string $studio_name      Studio name from settings.
 *   string $heading          Optional heading override.
 *   string $extra_info       Optional callout block.
 *   string $signoff          Optional signoff.
 *   array  $styles           Resolved email.* style values.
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
	<?php echo esc_html( ! empty( $heading ) ? (string) $heading : __( 'A booking is awaiting your approval', 'gather-grove-booking' ) ); ?>
</p>

<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php
	printf(
		/* translators: 1: recipient name, 2: client name, 3: class name */
		esc_html__( 'Hi %1$s — %2$s has booked %3$s and is waiting on your approval before their spot is confirmed.', 'gather-grove-booking' ),
		esc_html( $recipient_name ?: '' ),
		esc_html( $client_name ?? '' ),
		esc_html( $class_name ?? '' )
	);
	?>
</p>

<!-- Booking detail card -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 28px;">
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
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Client', 'gather-grove-booking' ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( $client_name ?? '' ); ?>
						<?php if ( ! empty( $client_email ) ) : ?>
							<br><a href="mailto:<?php echo esc_attr( $client_email ); ?>" style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;text-decoration:none;"><?php echo esc_html( $client_email ); ?></a>
						<?php endif; ?>
					</td>
				</tr>
			</table>
		</td>
	</tr>
</table>

<?php if ( ! empty( $extra_info ) ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background-color:#faf8f4;border-radius:6px;margin:0 0 24px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0;font-size:14px;color:<?php echo esc_attr( $gg_body_text ); ?>;line-height:1.6;"><?php echo nl2br( esc_html( $extra_info ) ); ?></p>
		</td>
	</tr>
</table>
<?php endif; ?>

<!-- Action buttons -->
<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="margin:0 auto 24px;">
	<tr>
		<td style="padding:0 8px;">
			<a href="<?php echo esc_url( $approve_url ); ?>"
				class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
				padding:13px 28px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:600;
				font-size:<?php echo (int) $gg_font_size; ?>px;">
				<?php esc_html_e( 'Approve', 'gather-grove-booking' ); ?>
			</a>
		</td>
		<td style="padding:0 8px;">
			<a href="<?php echo esc_url( $reject_url ); ?>"
				style="display:inline-block;background-color:#ffffff;color:#b32d2e;border:1px solid #b32d2e;
				padding:12px 27px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:600;
				font-size:<?php echo (int) $gg_font_size; ?>px;">
				<?php esc_html_e( 'Reject (refund)', 'gather-grove-booking' ); ?>
			</a>
		</td>
	</tr>
</table>

<p style="margin:0 0 18px;color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;text-align:center;line-height:1.55;">
	<?php esc_html_e( 'Rejecting issues a full refund automatically. The client will be notified either way.', 'gather-grove-booking' ); ?>
</p>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
