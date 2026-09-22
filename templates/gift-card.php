<?php
/**
 * Email content template — gift card delivery (Gift Cards arc, Phase 1).
 *
 * Sent to the recipient once a gift-card purchase settles
 * (NotificationService::on_gift_card_activated). Shows the code prominently
 * (it's the deliverable), the value, an optional gift message, and a CTA to
 * redeem it for studio credit.
 *
 * Available variables (injected by GiftCardEmail::get_content()):
 *   string $recipient_name  Recipient display name (or "there").
 *   string $studio_name     Studio name from settings.
 *   string $sender_name     Purchaser display name (may be empty).
 *   string $code            The gift card code (GG-XXXX-XXXX-XXXX).
 *   string $value_display   Formatted card value, e.g. "$50.00".
 *   string $gift_message    Optional personal message (may be empty).
 *   string $redeem_url      Where to go to redeem.
 *   string $cta_label       Redeem button label.
 *   string $heading         Optional studio-overridable heading (may be empty).
 *   string $signoff         Optional studio-overridable signoff (may be empty).
 *   array  $styles          Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text  = (string) ( $styles['body_text_color']    ?? '#2c2c2c' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']    ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color']  ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius']  ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']        ?? 15 );
?>

<!-- Greeting -->
<p style="margin:0 0 24px;font-size:18px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	&#127873;&nbsp;
	<?php
	printf(
		/* translators: %s: recipient display name */
		esc_html__( 'You&rsquo;ve received a gift card, %s!', 'gather-grove-booking' ),
		esc_html( $recipient_name ?? '' )
	);
	?>
</p>

<p style="margin:0 0 16px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php
	if ( ! empty( $sender_name ) ) {
		printf(
			/* translators: 1: sender name, 2: gift card value, 3: studio name */
			esc_html__( '%1$s has sent you a %2$s gift card for %3$s.', 'gather-grove-booking' ),
			esc_html( $sender_name ),
			esc_html( $value_display ?? '' ),
			esc_html( $studio_name ?? '' )
		);
	} else {
		printf(
			/* translators: 1: gift card value, 2: studio name */
			esc_html__( 'You&rsquo;ve been sent a %1$s gift card for %2$s.', 'gather-grove-booking' ),
			esc_html( $value_display ?? '' ),
			esc_html( $studio_name ?? '' )
		);
	}
	?>
</p>

<?php if ( ! empty( $gift_message ) ) : ?>
	<!-- Personal message from the gifter -->
	<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 24px;">
		<tr>
			<td style="border-left:4px solid <?php echo esc_attr( $gg_btn_bg ); ?>;padding:8px 16px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-style:italic;">
				&ldquo;<?php echo esc_html( $gift_message ); ?>&rdquo;
			</td>
		</tr>
	</table>
<?php endif; ?>

<!-- The code — the deliverable -->
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 24px;">
	<tr>
		<td align="center" style="border:2px dashed <?php echo esc_attr( $gg_btn_bg ); ?>;border-radius:<?php echo (int) $gg_btn_radius; ?>px;padding:20px;">
			<div style="font-size:13px;text-transform:uppercase;letter-spacing:1px;color:<?php echo esc_attr( $gg_body_text ); ?>;margin:0 0 8px;">
				<?php esc_html_e( 'Your gift card code', 'gather-grove-booking' ); ?>
			</div>
			<div style="font-size:26px;font-weight:700;letter-spacing:2px;color:<?php echo esc_attr( $gg_btn_bg ); ?>;font-family:monospace;">
				<?php echo esc_html( $code ?? '' ); ?>
			</div>
			<div style="font-size:16px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;margin:8px 0 0;">
				<?php echo esc_html( $value_display ?? '' ); ?>
			</div>
		</td>
	</tr>
</table>

<!-- CTA button -->
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 24px;">
	<tr>
		<td class="gg-email-btn" style="background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;border-radius:<?php echo (int) $gg_btn_radius; ?>px;padding:14px 32px;">
			<a href="<?php echo esc_url( $redeem_url ?? '' ); ?>"
				style="color:<?php echo esc_attr( $gg_btn_text ); ?>;text-decoration:none;font-size:16px;font-weight:600;display:inline-block;">
				<?php echo esc_html( $cta_label ?: __( 'Redeem Your Gift Card', 'gather-grove-booking' ) ); ?> &rarr;
			</a>
		</td>
	</tr>
</table>

<p style="margin:0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php esc_html_e( 'Log in (or create your free account) and enter the code above to add the balance to your account — then spend it on any class or appointment.', 'gather-grove-booking' ); ?>
</p>
