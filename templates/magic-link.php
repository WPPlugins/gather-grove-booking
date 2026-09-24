<?php
/**
 * Email content template — magic-link sign-in (ADR 0013).
 *
 * Available variables (injected by MagicLinkEmail::get_content()):
 *   string $first_name First name ('' for a brand-new address).
 *   string $site_name  Site title (get_bloginfo('name')).
 *   string $link_url   Fully-built /auth/magic URL (one-time, 24 h).
 *   bool   $is_new     True when no account exists yet ('anyone' policy) —
 *                      the account is created only when the link is clicked.
 *   string $intro      Editable intro paragraph from SettingsManager,
 *                      or '' to use the default copy below.
 *   string $heading    Resolved heading (studio-overridable).
 *   string $cta_label  Resolved CTA button text.
 *   string $cta_url    Resolved CTA URL (defaults to $link_url).
 *   string $signoff    Optional sign-off paragraph.
 *   array  $styles     Resolved email.* style values.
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
	<?php echo esc_html( ! empty( $heading ) ? (string) $heading : __( 'Sign in with one click', 'gather-grove-booking' ) ); ?>
</p>

<?php if ( ! empty( $intro ) ) : ?>
<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php echo esc_html( $intro ); ?>
</p>
<?php elseif ( ! empty( $is_new ) ) : ?>
<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php
	printf(
		/* translators: %s: site name. */
		esc_html__( 'You\'re one click from your account at %s. Press the button below and you\'re in — no password to set, no form to fill.', 'gather-grove-booking' ),
		esc_html( $site_name ?? '' )
	);
	?>
</p>
<?php else : ?>
<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php
	printf(
		/* translators: 1: recipient first name. 2: site name. */
		esc_html__( 'Hi %1$s, here\'s your sign-in link for %2$s. Press the button below and you\'re in — no password to remember.', 'gather-grove-booking' ),
		esc_html( $first_name ?? '' ),
		esc_html( $site_name ?? '' )
	);
	?>
</p>
<?php endif; ?>

<!-- Link summary card -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 28px;">
	<tr>
		<td style="padding:20px 24px;">
			<table role="presentation" width="100%" cellpadding="5" cellspacing="0" border="0">
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;width:36%;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Works', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php esc_html_e( 'Once', 'gather-grove-booking' ); ?>
					</td>
				</tr>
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
			<a href="<?php echo esc_url( $cta_url ?? $link_url ); ?>"
				style="display:inline-block;padding:14px 32px;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;color:<?php echo esc_attr( $gg_btn_text ); ?>;text-decoration:none;border-radius:<?php echo (int) $gg_btn_radius; ?>px;">
				<?php echo esc_html( ! empty( $cta_label ) ? (string) $cta_label : __( 'Sign in', 'gather-grove-booking' ) ); ?>
			</a>
		</td>
	</tr>
</table>

<!-- Fallback link for clients whose email client strips the button -->
<p style="margin:0 0 20px;color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;text-align:center;">
	<?php esc_html_e( 'Button not working? Copy and paste this URL into your browser:', 'gather-grove-booking' ); ?><br>
	<a href="<?php echo esc_url( $link_url ); ?>" style="color:<?php echo esc_attr( $gg_muted ); ?>;word-break:break-all;">
		<?php echo esc_html( $link_url ); ?>
	</a>
</p>

<!-- Safety line -->
<p style="margin:0 0 20px;color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;">
	<?php esc_html_e( 'This link is yours alone and works once, within 24 hours. If you didn\'t request it, you can safely ignore this email — nothing happens without the click.', 'gather-grove-booking' ); ?>
</p>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:24px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
