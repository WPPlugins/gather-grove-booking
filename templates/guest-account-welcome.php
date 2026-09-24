<?php
/**
 * Email content template — guest account welcome.
 *
 * Sent immediately at account creation when a logged-out visitor either
 * books a class as a guest (BookingService Step 1b) or purchases a
 * package (PackagesController purchase / purchase_and_book) — every
 * path that creates a WP user + gg_clients row with is_guest=1 (rule
 * 77). Replaces WordPress's default wp_new_user_notification() — that
 * sends a sterile "[Site] Login Details" email from the wordpress@
 * sender; this sends a branded studio welcome with the same direct
 * password-setup link.
 *
 * Available variables (injected by GuestAccountWelcomeEmail::get_content()):
 *   string $client_name  Recipient display name (or email if name was blank).
 *   string $studio_name  Studio identity from SettingsManager.
 *   string $setup_url    One-time password-setup URL (wp-login.php?action=rp&key=...&login=...).
 *   string $intro        Editable intro paragraph (from email.templates.* override), or ''.
 *   string $heading      Resolved heading (template override → default).
 *   string $extra_info   Optional secondary info block.
 *   string $cta_label    Resolved CTA label.
 *   string $cta_url      Resolved CTA URL (defaults to $setup_url).
 *   string $signoff      Optional sign-off paragraph.
 *   array  $styles       Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text  = (string) ( $styles['body_text_color']    ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color']  ?? '#777' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']    ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color']  ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius'] ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']       ?? 15 );

$display_intro = ! empty( $intro )
	? (string) $intro
	: sprintf(
		/* translators: 1: client name  2: studio name */
		__( 'Hi %1$s — thanks for signing up with %2$s! We\'ve set up a free account for you so you can manage your bookings and packages, see your booking history, and book again with one click next time.', 'gather-grove-booking' ),
		(string) ( $client_name ?? '' ),
		(string) ( $studio_name ?? '' )
	);
?>

<p style="margin:0 0 24px;font-size:18px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	&#127807;&nbsp;
	<?php echo esc_html( (string) ( $heading ?? __( 'Your account is ready', 'gather-grove-booking' ) ) ); ?>
</p>

<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $display_intro ); ?>
</p>

<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php esc_html_e( 'Choose a password by clicking the button below — the link is one-time-use and signs you in straight away.', 'gather-grove-booking' ); ?>
</p>

<?php if ( ! empty( $cta_url ) ) : ?>
<p style="margin:0 0 28px;text-align:center;">
	<a href="<?php echo esc_url( $cta_url ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:13px 28px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:600;
		font-size:<?php echo (int) $gg_font_size; ?>px;letter-spacing:0.2px;">
		<?php echo esc_html( (string) ( $cta_label ?? __( 'Set Your Password', 'gather-grove-booking' ) ) ); ?>
	</a>
</p>
<?php endif; ?>

<p style="margin:0 0 8px;font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;line-height:1.5;">
	<?php esc_html_e( "If the button doesn't work, copy and paste this link into your browser:", 'gather-grove-booking' ); ?>
</p>
<p style="margin:0 0 24px;font-size:12px;color:<?php echo esc_attr( $gg_muted ); ?>;word-break:break-all;">
	<?php echo esc_html( (string) ( $setup_url ?? '' ) ); ?>
</p>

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

<p style="margin:0;font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;border-top:1px solid #e8e3db;padding-top:16px;">
	<?php esc_html_e( "Booking and package details are in separate emails. If you didn't sign up, you can safely ignore this message.", 'gather-grove-booking' ); ?>
</p>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
