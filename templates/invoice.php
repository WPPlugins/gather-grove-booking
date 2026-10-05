<?php
/**
 * Email content template — invoice.
 *
 * Available variables (injected by InvoiceEmail::get_content()):
 *   string $client_name        Recipient display name.
 *   string $invoice_number     e.g. INV-2026-0001.
 *   string $amount             Pre-formatted currency string.
 *   string $description        Invoice description text.
 *   string $payment_url        Stripe Payment Link URL.
 *   string $expires_date       Formatted local expiry date, or ''.
 *   string $linked_object_name Linked object display name, or ''.
 *   string $studio_name        Studio name from settings.
 *   string $intro              Editable intro from SettingsManager, or ''.
 *   string $refund_terms       Plain-language refund terms for what it bills (rule 184), or ''.
 *   array  $styles             Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text  = (string) ( $styles['body_text_color']    ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color']  ?? '#777' );
$gg_card_bg    = (string) ( $styles['card_bg_color']      ?? '#f5f0e8' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']    ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color']  ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius'] ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']       ?? 15 );

$display_intro = ! empty( $intro )
	? (string) $intro
	: __( 'You have a new invoice. Please review the details below and click the button to complete your payment.', 'gather-grove-booking' );
?>

<?php if ( ! empty( $heading ) ) : ?>
<p style="margin:0 0 16px;font-size:22px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php echo esc_html( (string) $heading ); ?>
</p>
<?php endif; ?>

<!-- Greeting -->
<p style="margin:0 0 24px;font-size:18px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php
	printf(
		/* translators: %s: client display name */
		esc_html__( 'Hi %s,', 'gather-grove-booking' ),
		esc_html( $client_name ?? '' )
	);
	?>
</p>

<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php echo esc_html( $display_intro ); ?>
</p>

<!-- Invoice details card -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 28px;">
	<tr>
		<td style="padding:20px 24px;">
			<table role="presentation" width="100%" cellpadding="5" cellspacing="0" border="0">

				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;padding:5px 0;"><?php esc_html_e( 'Invoice', 'gather-grove-booking' ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;padding:5px 0;">
						<?php echo esc_html( $invoice_number ?? '' ); ?>
					</td>
				</tr>

				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;padding:5px 0;"><?php esc_html_e( 'Amount Due', 'gather-grove-booking' ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:20px;font-weight:700;padding:5px 0;">
						<?php echo esc_html( $amount ?? '' ); ?>
					</td>
				</tr>

				<?php if ( ! empty( $description ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;padding:5px 0;"><?php esc_html_e( 'Description', 'gather-grove-booking' ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;padding:5px 0;">
						<?php echo esc_html( $description ); ?>
					</td>
				</tr>
				<?php endif; ?>

				<?php if ( ! empty( $linked_object_name ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;padding:5px 0;"><?php esc_html_e( 'For', 'gather-grove-booking' ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;padding:5px 0;">
						<?php echo esc_html( $linked_object_name ); ?>
					</td>
				</tr>
				<?php endif; ?>

				<?php if ( ! empty( $expires_date ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;padding:5px 0;"><?php esc_html_e( 'Due By', 'gather-grove-booking' ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;padding:5px 0;">
						<?php echo esc_html( $expires_date ); ?>
					</td>
				</tr>
				<?php endif; ?>

			</table>
		</td>
	</tr>
</table>

<!-- CTA button -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 28px;">
	<tr>
		<td align="center">
			<a href="<?php echo esc_url( ! empty( $cta_url ) ? (string) $cta_url : $payment_url ?? '' ); ?>"
				style="display:inline-block;padding:14px 36px;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;text-decoration:none;border-radius:<?php echo (int) $gg_btn_radius; ?>px;font-size:16px;font-weight:600;">
				<?php echo esc_html( ! empty( $cta_label ) ? (string) $cta_label : __( 'Pay Now', 'gather-grove-booking' ) ); ?>
			</a>
		</td>
	</tr>
</table>

<?php if ( ! empty( $refund_terms ) ) : ?>
<p style="margin:0 0 16px;color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;line-height:1.6;">
	<strong><?php esc_html_e( 'Refund terms:', 'gather-grove-booking' ); ?></strong>
	<?php echo esc_html( (string) $refund_terms ); ?>
</p>
<?php endif; ?>

<?php if ( ! empty( $expires_date ) ) : ?>
<p style="margin:0 0 16px;color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;text-align:center;">
	<?php
	printf(
		/* translators: %s: expiry date */
		esc_html__( 'This invoice expires on %s.', 'gather-grove-booking' ),
		esc_html( $expires_date )
	);
	?>
</p>
<?php endif; ?>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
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
