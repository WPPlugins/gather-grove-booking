<?php
/**
 * Email content template — seats added to an existing booking (rule 182).
 *
 * Sent once to the person who added the seats, for all of them (rule 157).
 *
 * Available variables:
 *   string $client_name       Recipient.
 *   string $class_name        Class post title.
 *   string $session_date      Formatted local date.
 *   string $session_time      Formatted local time.
 *   string $location_name     Location post title.
 *   string $location_address  Single-line street address, or ''.
 *   array  $added             list<{name, paid}> — each new seat.
 *   int    $total_seats       Seats on the booking now.
 *   string $studio_name       Studio name from settings.
 *   string $heading           Heading override.
 *   string $signoff           Optional signoff.
 *   array  $styles            Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_class_label = (string) ( $class_label ?? \GatherGrove\Booking\Utilities\LabelHelper::class_singular() );
$gg_the_studio  = \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' );
$gg_body_text   = (string) ( $styles['body_text_color']   ?? '#2c2c2c' );
$gg_muted       = (string) ( $styles['footer_text_color'] ?? '#777' );
$gg_card_bg     = (string) ( $styles['card_bg_color']     ?? '#f5f0e8' );
$gg_font_size   = absint( $styles['base_font_size'] ?? 15 );
$gg_added       = is_array( $added ?? null ) ? $added : [];
?>

<p style="margin:0 0 6px;font-size:22px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php echo esc_html( ! empty( $heading ) ? (string) $heading : __( 'Your booking has grown', 'gather-grove-booking' ) ); ?>
</p>

<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php
	printf(
		/* translators: 1: recipient name, 2: number of seats added, 3: class name, 4: seats on the booking now */
		esc_html( _n( 'Hi %1$s — %2$d seat has been added to your booking for %3$s. Your booking now has %4$d seats.', 'Hi %1$s — %2$d seats have been added to your booking for %3$s. Your booking now has %4$d seats.', count( $gg_added ), 'gather-grove-booking' ) ),
		esc_html( $client_name ?: '' ),
		count( $gg_added ),
		esc_html( $class_name ?? '' ),
		(int) ( $total_seats ?? 0 )
	);
	?>
</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 24px;">
	<tr>
		<td style="padding:20px 24px;">
			<table role="presentation" width="100%" cellpadding="5" cellspacing="0" border="0">
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;width:32%;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php echo esc_html( $gg_class_label ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;"><?php echo esc_html( (string) ( $class_name ?? '' ) ); ?></td>
				</tr>
				<?php if ( ! empty( $session_date ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Date', 'gather-grove-booking' ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;"><?php echo esc_html( $session_date ); ?><?php if ( ! empty( $session_time ) ) echo ' &middot; ' . esc_html( $session_time ); ?></td>
				</tr>
				<?php endif; ?>
				<?php if ( ! empty( $location_name ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Location', 'gather-grove-booking' ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;"><?php echo esc_html( $location_name ); ?><?php if ( ! empty( $location_address ) ) : ?><br><span style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;"><?php echo esc_html( $location_address ); ?></span><?php endif; ?></td>
				</tr>
				<?php endif; ?>
				<?php foreach ( $gg_added as $gg_seat ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'New seat', 'gather-grove-booking' ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;"><?php echo esc_html( (string) ( $gg_seat['name'] ?? '' ) ); ?><br><span style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;"><?php echo esc_html( (string) ( $gg_seat['paid'] ?? '' ) ); ?></span></td>
				</tr>
				<?php endforeach; ?>
			</table>
		</td>
	</tr>
</table>

<p style="margin:0 0 18px;color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;line-height:1.55;">
	<?php
	printf(
		/* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone */
		esc_html__( 'Cancelling the booking cancels every seat on it, and each seat gets back what it paid under %s\'s usual cancellation terms.', 'gather-grove-booking' ),
		esc_html( $gg_the_studio )
	);
	?>
</p>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
