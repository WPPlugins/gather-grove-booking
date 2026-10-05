<?php
/**
 * Email content template — seats added to a booking were released because
 * their invoice was voided or not paid before the class (rule 184 C).
 *
 * Available variables:
 *   string $client_name     Recipient.
 *   string $class_name      Class post title.
 *   string $session_date    Formatted local date.
 *   string $session_time    Formatted local time.
 *   string $invoice_number  The closed invoice.
 *   string $reason          'voided' | 'expired'.
 *   int    $seat_count      Seats released.
 *   array  $seat_names      Names in the released seats.
 *   string $heading         Heading override.
 *   string $signoff         Optional signoff.
 *   array  $styles          Resolved email.* style values.
 *
 * @package GatherGrove\Booking
 */

defined( 'ABSPATH' ) || exit;

$gg_the_studio = \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' );
$gg_body_text  = (string) ( $styles['body_text_color'] ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color'] ?? '#777' );
$gg_card_bg    = (string) ( $styles['card_bg_color'] ?? '#f5f0e8' );
$gg_font_size  = absint( $styles['base_font_size'] ?? 15 );
$gg_count      = max( 1, (int) ( $seat_count ?? 1 ) );
$gg_names      = is_array( $seat_names ?? null ) ? $seat_names : array();
$gg_why        = 'expired' === ( $reason ?? '' )
	/* translators: %s: invoice number */
	? sprintf( __( 'invoice %s was not paid in time', 'gather-grove-booking' ), (string) ( $invoice_number ?? '' ) )
	/* translators: %s: invoice number */
	: sprintf( __( 'invoice %s was voided', 'gather-grove-booking' ), (string) ( $invoice_number ?? '' ) );
?>

<p style="margin:0 0 6px;font-size:22px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php echo esc_html( (string) ( $heading ?? '' ) ); ?>
</p>

<p style="margin:0 0 18px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php
	printf(
		/* translators: 1: recipient name, 2: number of seats, 3: class name, 4: session date, 5: why (e.g. "invoice INV-1 was voided") */
		esc_html( _n( 'Hi %1$s — your %2$d extra seat for %3$s on %4$s was released because %5$s. Your own booking is unchanged.', 'Hi %1$s — your %2$d extra seats for %3$s on %4$s were released because %5$s. Your own booking is unchanged.', $gg_count, 'gather-grove-booking' ) ),
		esc_html( (string) ( $client_name ?? '' ) ),
		(int) $gg_count,
		esc_html( (string) ( $class_name ?? '' ) ),
		esc_html( (string) ( $session_date ?? '' ) ),
		esc_html( $gg_why )
	);
	?>
</p>

<?php if ( array() !== $gg_names ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 24px;">
	<tr>
		<td style="padding:20px 24px;">
			<table role="presentation" width="100%" cellpadding="5" cellspacing="0" border="0">
				<?php foreach ( $gg_names as $gg_name ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;width:32%;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Released seat', 'gather-grove-booking' ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;"><?php echo esc_html( (string) $gg_name ); ?></td>
				</tr>
				<?php endforeach; ?>
			</table>
		</td>
	</tr>
</table>
<?php endif; ?>

<p style="margin:0 0 18px;color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;line-height:1.55;">
	<?php
	printf(
		/* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone */
		esc_html__( 'Still want them? Add the seats again from your booking while places are left, or reply to this email and %s will help.', 'gather-grove-booking' ),
		esc_html( $gg_the_studio )
	);
	?>
</p>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( (string) $signoff ); ?>
</p>
<?php endif; ?>
