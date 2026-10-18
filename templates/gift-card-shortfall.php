<?php
/**
 * Email content template — a refunded gift card's credit was already spent (staff).
 *
 * Available variables:
 *   string $lead         The one-paragraph explanation.
 *   string $client       Client name.
 *   string $code         The gift card code.
 *   string $refunded     Formatted amount refunded.
 *   string $taken        Formatted credit taken back.
 *   string $shortfall    Formatted amount already spent (not taken back).
 *   string $cta_label    Button label.
 *   string $cta_url      Button URL.
 *   string $studio_name  Studio name from settings.
 *   array  $styles       Resolved email.* style values.
 *
 * @package GatherGrove\Booking
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text  = (string) ( $styles['body_text_color'] ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color'] ?? '#777' );
$gg_card_bg    = (string) ( $styles['card_bg_color'] ?? '#f5f0e8' );
$gg_btn_bg     = (string) ( $styles['button_bg_color'] ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color'] ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius'] ?? 6 );
$gg_font_size  = absint( $styles['base_font_size'] ?? 15 );

$gg_rows = array(
	__( 'Client', 'gather-grove-booking' )            => (string) ( $client ?? '' ),
	__( 'Gift card', 'gather-grove-booking' )         => (string) ( $code ?? '' ),
	__( 'Refunded', 'gather-grove-booking' )          => (string) ( $refunded ?? '' ),
	__( 'Credit taken back', 'gather-grove-booking' ) => (string) ( $taken ?? '' ),
	__( 'Already spent', 'gather-grove-booking' )     => (string) ( $shortfall ?? '' ),
);
?>

<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( (string) ( $lead ?? '' ) ); ?>
</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 28px;">
	<tr>
		<td style="padding:20px 24px;">
			<table role="presentation" width="100%" cellpadding="5" cellspacing="0" border="0">
				<?php foreach ( $gg_rows as $gg_label => $gg_value ) : ?>
					<?php if ( '' === $gg_value ) : ?>
						<?php continue; ?>
					<?php endif; ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;width:36%;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php echo esc_html( $gg_label ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( $gg_value ); ?>
					</td>
				</tr>
				<?php endforeach; ?>
			</table>
		</td>
	</tr>
</table>

<?php if ( ! empty( $cta_url ) ) : ?>
<p style="margin:0 0 28px;text-align:center;">
	<a href="<?php echo esc_url( $cta_url ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:13px 26px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:600;
		font-size:<?php echo (int) $gg_font_size; ?>px;letter-spacing:0.2px;">
		<?php echo esc_html( (string) ( $cta_label ?? '' ) ); ?>
	</a>
</p>
<?php endif; ?>

<p style="margin:0;color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;line-height:1.5;">
	<?php
	printf(
		/* translators: %s: studio name */
		esc_html__( 'Sent by %s because you manage bookings here.', 'gather-grove-booking' ),
		esc_html( (string) ( $studio_name ?? '' ) )
	);
	?>
</p>
