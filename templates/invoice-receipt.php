<?php
/**
 * Email content template — invoice paid receipt (InvoiceReceiptEmail).
 *
 * Available variables (injected by EmailNotification::get_template()):
 *   string $payer_name      Payer display name.
 *   string $invoice_number  e.g. INV-2026-0001.
 *   string $amount_display  Formatted amount, e.g. "$500.00".
 *   string $description     What the invoice covered; may be empty.
 *   string $paid_on         Formatted local date; may be empty.
 *   array  $styles          Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text = (string) ( $styles['body_text_color'] ?? '#2c2c2c' );
$gg_muted     = (string) ( $styles['muted_text_color'] ?? '#6b7280' );
$gg_card_bg   = (string) ( $styles['card_bg_color'] ?? '#f7f6f2' );
$gg_card_brd  = (string) ( $styles['card_border_color'] ?? '#e5e3dc' );
$gg_font_size = absint( $styles['base_font_size'] ?? 15 );

$gg_payer  = (string) ( $payer_name ?? '' );
$gg_number = (string) ( $invoice_number ?? '' );
$gg_amount = (string) ( $amount_display ?? '' );
$gg_desc   = trim( (string) ( $description ?? '' ) );
$gg_paid   = trim( (string) ( $paid_on ?? '' ) );
?>

<!-- Greeting -->
<p style="margin:0 0 20px;font-size:18px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php
	if ( '' !== $gg_payer ) {
		printf(
			/* translators: %s: payer name */
			esc_html__( 'Thanks, %s!', 'gather-grove-booking' ),
			esc_html( $gg_payer )
		);
	} else {
		esc_html_e( 'Thanks!', 'gather-grove-booking' );
	}
	?>
</p>

<p style="margin:0 0 20px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php esc_html_e( 'Your payment came through. Here are the details for your records.', 'gather-grove-booking' ); ?>
</p>

<!-- Receipt card -->
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 24px;border:1px solid <?php echo esc_attr( $gg_card_brd ); ?>;border-radius:8px;background-color:<?php echo esc_attr( $gg_card_bg ); ?>;">
	<tr>
		<td style="padding:18px 20px;">
			<p style="margin:0 0 4px;font-size:13px;text-transform:uppercase;letter-spacing:.04em;color:<?php echo esc_attr( $gg_muted ); ?>;">
				<?php esc_html_e( 'Invoice', 'gather-grove-booking' ); ?>
			</p>
			<p style="margin:0 0 14px;font-size:17px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
				<?php echo esc_html( $gg_number ); ?>
			</p>

			<?php if ( '' !== $gg_desc ) : ?>
				<p style="margin:0 0 14px;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;">
					<?php echo esc_html( $gg_desc ); ?>
				</p>
			<?php endif; ?>

			<?php if ( '' !== $gg_paid ) : ?>
				<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 6px;">
					<tr>
						<td style="font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_muted ); ?>;">
							<?php esc_html_e( 'Paid on', 'gather-grove-booking' ); ?>
						</td>
						<td style="text-align:right;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_muted ); ?>;">
							<?php echo esc_html( $gg_paid ); ?>
						</td>
					</tr>
				</table>
			<?php endif; ?>

			<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%">
				<tr>
					<td style="font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
						<?php esc_html_e( 'Total paid', 'gather-grove-booking' ); ?>
					</td>
					<td style="text-align:right;font-size:17px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
						<?php echo esc_html( $gg_amount ); ?>
					</td>
				</tr>
			</table>
		</td>
	</tr>
</table>

<p style="margin:0;color:<?php echo esc_attr( $gg_muted ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php esc_html_e( 'This email is your receipt. Reply to it if anything looks off.', 'gather-grove-booking' ); ?>
</p>
