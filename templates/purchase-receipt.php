<?php
/**
 * Email content template — buyer purchase receipt (PurchaseReceiptEmail).
 *
 * Available variables (injected by EmailNotification::get_template()):
 *   string $buyer_name      Buyer display name.
 *   string $item_name       What was bought.
 *   string $type_label      "Class Pack" | "Membership" | "Course" | "Gift Card".
 *   string $amount_display  Formatted amount, e.g. "$50.00".
 *   bool   $is_for_other    True when bought for someone else (gift or household member).
 *   bool   $is_true_gift    True for an actual gift (vs a household-member purchase).
 *   string $recipient       Recipient name (only when $is_for_other).
 *   array  $styles          Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text  = (string) ( $styles['body_text_color']  ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['muted_text_color'] ?? '#6b7280' );
$gg_card_bg    = (string) ( $styles['card_bg_color']    ?? '#f7f6f2' );
$gg_card_brd   = (string) ( $styles['card_border_color'] ?? '#e5e3dc' );
$gg_font_size  = absint( $styles['base_font_size'] ?? 15 );

$gg_buyer    = (string) ( $buyer_name ?? '' );
$gg_item     = (string) ( $item_name ?? '' );
$gg_type     = (string) ( $type_label ?? '' );
$gg_amount   = (string) ( $amount_display ?? '' );
$gg_for_other = ! empty( $is_for_other );
$gg_true_gift = ! empty( $is_true_gift );
$gg_to        = (string) ( $recipient ?? '' );
?>

<!-- Greeting -->
<p style="margin:0 0 20px;font-size:18px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php
	if ( '' !== $gg_buyer ) {
		printf(
			/* translators: %s: buyer name */
			esc_html__( 'Thanks, %s!', 'gather-grove-booking' ),
			esc_html( $gg_buyer )
		);
	} else {
		esc_html_e( 'Thanks!', 'gather-grove-booking' );
	}
	?>
</p>

<p style="margin:0 0 20px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php
	if ( $gg_for_other && $gg_true_gift ) {
		printf(
			/* translators: %s: recipient name */
			esc_html__( 'Your gift is confirmed. We&rsquo;ll let %s know it&rsquo;s waiting for them.', 'gather-grove-booking' ),
			esc_html( $gg_to )
		);
	} elseif ( $gg_for_other ) {
		printf(
			/* translators: %s: recipient name */
			esc_html__( 'Your purchase for %s is confirmed. Here are the details for your records.', 'gather-grove-booking' ),
			esc_html( $gg_to )
		);
	} else {
		esc_html_e( 'Your purchase is confirmed. Here are the details for your records.', 'gather-grove-booking' );
	}
	?>
</p>

<!-- Receipt card -->
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 24px;border:1px solid <?php echo esc_attr( $gg_card_brd ); ?>;border-radius:8px;background-color:<?php echo esc_attr( $gg_card_bg ); ?>;">
	<tr>
		<td style="padding:18px 20px;">
			<p style="margin:0 0 4px;font-size:13px;text-transform:uppercase;letter-spacing:.04em;color:<?php echo esc_attr( $gg_muted ); ?>;">
				<?php echo esc_html( $gg_type ); ?>
			</p>
			<p style="margin:0 0 14px;font-size:17px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
				<?php echo esc_html( $gg_item ); ?>
			</p>
			<?php if ( $gg_for_other && '' !== $gg_to ) : ?>
				<p style="margin:0 0 14px;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;">
					<?php
					printf(
						/* translators: 1: "Gift for" or "For" label, 2: recipient name */
						esc_html__( '%1$s: %2$s', 'gather-grove-booking' ),
						$gg_true_gift ? esc_html__( 'Gift for', 'gather-grove-booking' ) : esc_html__( 'For', 'gather-grove-booking' ),
						'<strong>' . esc_html( $gg_to ) . '</strong>'
					);
					?>
				</p>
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
