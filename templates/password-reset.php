<?php
/**
 * Email content template — password reset request.
 *
 * Available variables (injected by PasswordResetEmail::get_content()):
 *   string $first_name   First name (falls back to display name).
 *   string $display_name WP display name.
 *   string $user_login   user_login for the recipient.
 *   string $site_name    Site title (get_bloginfo('name')).
 *   string $reset_url    Fully-built reset URL (studio's Password Reset
 *                        Page with ?key + ?login appended; or
 *                        /wp-login.php?action=rp fallback).
 *   string $intro        Editable intro paragraph from SettingsManager,
 *                        or '' to use the default copy below.
 *   string $heading      Resolved heading (studio-overridable).
 *   string $cta_label    Resolved CTA button text.
 *   string $cta_url      Resolved CTA URL (defaults to $reset_url).
 *   string $signoff      Optional sign-off paragraph.
 *   array  $styles       Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text  = (string) ( $styles['body_text_color']    ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color']  ?? '#777' );
$gg_card_bg    = (string) ( $styles['card_bg_color']      ?? '#f5f0e8' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']    ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color']  ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius'] ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']       ?? 15 );
?>

<!-- Heading -->
<p style="margin:0 0 6px;font-size:22px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php echo esc_html( ! empty( $heading ) ? (string) $heading : __( 'Reset your password', 'gather-grove-booking' ) ); ?>
</p>

<?php if ( ! empty( $intro ) ) : ?>
<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php echo esc_html( $intro ); ?>
</p>
<?php else : ?>
<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php
	printf(
		/* translators: 1: recipient first name. 2: site name. */
		esc_html__( 'Hi %1$s, someone requested a password reset for your account at %2$s. Click the button below to choose a new password. If you didn\'t request this, you can safely ignore this email — your password won\'t change.', 'gather-grove-booking' ),
		esc_html( $first_name ?? '' ),
		esc_html( $site_name ?? '' )
	);
	?>
</p>
<?php endif; ?>

<!-- Account summary card -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 28px;">
	<tr>
		<td style="padding:20px 24px;">
			<table role="presentation" width="100%" cellpadding="5" cellspacing="0" border="0">
				<?php if ( ! empty( $user_login ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;width:36%;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Account', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( $user_login ); ?>
					</td>
				</tr>
				<?php endif; ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Link expires', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php esc_html_e( 'In 24 hours', 'gather-grove-booking' ); ?>
					</td>
				</tr>
			</table>
		</td>
	</tr>
</table>

<!-- CTA button -->
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 auto 24px;">
	<tr>
		<td align="center" bgcolor="<?php echo esc_attr( $gg_btn_bg ); ?>"
			class="gg-email-btn" style="background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;border-radius:<?php echo (int) $gg_btn_radius; ?>px;">
			<a href="<?php echo esc_url( $cta_url ?? $reset_url ); ?>"
				style="display:inline-block;padding:14px 32px;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;color:<?php echo esc_attr( $gg_btn_text ); ?>;text-decoration:none;border-radius:<?php echo (int) $gg_btn_radius; ?>px;">
				<?php echo esc_html( ! empty( $cta_label ) ? (string) $cta_label : __( 'Reset Password', 'gather-grove-booking' ) ); ?>
			</a>
		</td>
	</tr>
</table>

<!-- Fallback link for clients whose email client strips the button -->
<p style="margin:0 0 20px;color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;text-align:center;">
	<?php esc_html_e( 'Button not working? Copy and paste this URL into your browser:', 'gather-grove-booking' ); ?><br>
	<a href="<?php echo esc_url( $reset_url ); ?>" style="color:<?php echo esc_attr( $gg_muted ); ?>;word-break:break-all;">
		<?php echo esc_html( $reset_url ); ?>
	</a>
</p>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:24px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
