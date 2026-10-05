<?php
/**
 * Email content template — an add-seats card charge the browser never came
 * back from, settled by the orphaned-charge job (rule 182).
 *
 * Available variables:
 *   string $client_name   Recipient.
 *   string $class_name    Class post title.
 *   string $session_date  Formatted local date.
 *   string $session_time  Formatted local time.
 *   string $outcome       'added' | 'refunded'.
 *   string $amount        Formatted amount charged.
 *   string $reason        Why the seats could not be added ('refunded').
 *   array  $seat_names    Names in the seats added ('added').
 *   string $heading       Heading override.
 *   string $signoff       Optional signoff.
 *   array  $styles        Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_the_studio = \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' );
$gg_body_text  = (string) ( $styles['body_text_color']   ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color'] ?? '#777' );
$gg_card_bg    = (string) ( $styles['card_bg_color']     ?? '#f5f0e8' );
$gg_font_size  = absint( $styles['base_font_size'] ?? 15 );
$gg_added      = 'added' === ( $outcome ?? '' );
$gg_names      = is_array( $seat_names ?? null ) ? $seat_names : [];
?>

<p style="margin:0 0 6px;font-size:22px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php echo esc_html( (string) ( $heading ?? '' ) ); ?>
</p>

<p style="margin:0 0 18px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php
	if ( $gg_added ) {
		printf(
			/* translators: 1: recipient name, 2: amount, 3: class name */
			esc_html__( 'Hi %1$s — your card check went through after you left the page, so we finished adding your seats for %3$s with your payment of %2$s.', 'gather-grove-booking' ),
			esc_html( (string) ( $client_name ?? '' ) ),
			esc_html( (string) ( $amount ?? '' ) ),
			esc_html( (string) ( $class_name ?? '' ) )
		);
	} else {
		printf(
			/* translators: 1: recipient name, 2: amount, 3: class name */
			esc_html__( 'Hi %1$s — your card check went through after you left the page, but by then the extra seats for %3$s could no longer be added, so we refunded your payment of %2$s. It can take 5–10 business days to appear.', 'gather-grove-booking' ),
			esc_html( (string) ( $client_name ?? '' ) ),
			esc_html( (string) ( $amount ?? '' ) ),
			esc_html( (string) ( $class_name ?? '' ) )
		);
	}
	?>
</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 24px;">
	<tr>
		<td style="padding:20px 24px;">
			<table role="presentation" width="100%" cellpadding="5" cellspacing="0" border="0">
				<?php if ( ! empty( $session_date ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;width:32%;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Date', 'gather-grove-booking' ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;"><?php echo esc_html( (string) $session_date ); ?><?php if ( ! empty( $session_time ) ) echo ' &middot; ' . esc_html( (string) $session_time ); ?></td>
				</tr>
				<?php endif; ?>
				<?php foreach ( $gg_names as $gg_name ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'New seat', 'gather-grove-booking' ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;"><?php echo esc_html( (string) $gg_name ); ?></td>
				</tr>
				<?php endforeach; ?>
				<?php if ( ! $gg_added && ! empty( $reason ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Why', 'gather-grove-booking' ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;"><?php echo esc_html( (string) $reason ); ?></td>
				</tr>
				<?php endif; ?>
			</table>
		</td>
	</tr>
</table>

<p style="margin:0 0 18px;color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;line-height:1.55;">
	<?php
	printf(
		/* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone */
		esc_html__( 'Questions? Just reply to this email and %s will help.', 'gather-grove-booking' ),
		esc_html( $gg_the_studio )
	);
	?>
</p>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( (string) $signoff ); ?>
</p>
<?php endif; ?>
