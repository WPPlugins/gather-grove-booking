<?php
/**
 * Email content template — booking reminder.
 *
 * Available variables (injected by BookingReminderEmail::get_content()):
 *   string $client_name      Recipient display name.
 *   string $class_name       Class post title.
 *   string $session_date     Formatted local date.
 *   string $session_time     Formatted local time.
 *   string $location_name    Location post title.
 *   string $location_address Single-line street address, or '' if unavailable.
 *   string $instructor_name  Instructor post title.
 *   string $virtual_url      Virtual meeting link, or '' for in-person.
 *   bool   $is_today         True when the session starts today (vs. tomorrow).
 *   string $intro            Editable intro paragraph from SettingsManager, or ''.
 *   array  $styles           Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text  = (string) ( $styles['body_text_color']      ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color']    ?? '#777' );
$gg_card_bg    = (string) ( $styles['card_bg_color']        ?? '#f5f0e8' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']      ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color']    ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius']   ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']         ?? 15 );
$gg_link       = (string) ( $styles['link_color']           ?? '#4a7c59' );

if ( empty( $heading ) ) {
	$heading = ( ! empty( $is_today ) )
		? __( 'See you today!', 'gather-grove-booking' )
		: __( 'See you tomorrow!', 'gather-grove-booking' );
}
?>

<!-- Heading -->
<p style="margin:0 0 6px;font-size:22px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php echo esc_html( $heading ); ?>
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
		esc_html__( 'Hi %s, this is your friendly reminder about your upcoming class.', 'gather-grove-booking' ),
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
						<?php esc_html_e( 'Class', 'gather-grove-booking' ); ?>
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

				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Time', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;">
						<?php echo esc_html( $session_time ?? '' ); ?>
					</td>
				</tr>

				<?php if ( ! empty( $instructor_name ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Instructor', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( $instructor_name ); ?>
					</td>
				</tr>
				<?php endif; ?>

				<?php if ( ! empty( $location_name ) && empty( $virtual_url ) ) : ?>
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
<!-- Virtual join link — prominent button -->
<p style="margin:0 0 20px;text-align:center;">
	<a href="<?php echo esc_url( $virtual_url ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:15px 32px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:700;
		font-size:16px;letter-spacing:0.2px;">
		&#127760;&nbsp;<?php esc_html_e( 'Join the class online', 'gather-grove-booking' ); ?>
	</a>
</p>
<p style="margin:0 0 24px;text-align:center;font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;">
	<?php
	printf(
		/* translators: %s: URL */
		esc_html__( 'Link: %s', 'gather-grove-booking' ),
		'<a href="' . esc_url( $virtual_url ) . '" style="color:' . esc_attr( $gg_link ) . ';">' . esc_html( $virtual_url ) . '</a>'
	);
	?>
</p>
<?php endif; ?>

<!-- What to bring / prepare note -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#faf8f4;border-radius:6px;margin:0 0 8px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0 0 4px;font-size:13px;color:<?php echo esc_attr( $gg_btn_bg ); ?>;font-weight:600;text-transform:uppercase;letter-spacing:0.5px;">
				<?php esc_html_e( 'Prepare for class', 'gather-grove-booking' ); ?>
			</p>
			<p style="margin:0;font-size:14px;color:<?php echo esc_attr( $gg_body_text ); ?>;line-height:1.6;">
				<?php esc_html_e( 'Arrive a few minutes early, bring water, and wear comfortable clothing. We\'re excited to see you!', 'gather-grove-booking' ); ?>
			</p>
		</td>
	</tr>
</table>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
