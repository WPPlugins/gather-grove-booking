<?php
/**
 * Email content template — seats added to a booking, instructor (rule 182).
 *
 * One email per add (rule 157), listing every new seat.
 *
 * Available variables:
 *   string $instructor_name  Instructor display name.
 *   string $holder_name      Who holds the booking.
 *   string $class_name       Class post title.
 *   string $session_date     Formatted local date/time.
 *   string $location_name    Location post title.
 *   array  $names            list<string> — the people in the new seats.
 *   int    $enrolled         Confirmed seats on the session now.
 *   int    $capacity         Session capacity.
 *   string $attendance_url   Admin attendance URL.
 *   string $heading          Heading override.
 *   string $signoff          Optional signoff.
 *   array  $styles           Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_class_label = (string) ( $class_label ?? \GatherGrove\Booking\Utilities\LabelHelper::class_singular() );
$gg_body_text   = (string) ( $styles['body_text_color'] ?? '#2c2c2c' );
$gg_muted       = (string) ( $styles['footer_text_color'] ?? '#777' );
$gg_card_bg     = (string) ( $styles['card_bg_color'] ?? '#f5f0e8' );
$gg_btn_bg      = (string) ( $styles['button_bg_color'] ?? '#4a7c59' );
$gg_btn_text    = (string) ( $styles['button_text_color'] ?? '#ffffff' );
$gg_btn_radius  = absint( $styles['button_border_radius'] ?? 6 );
$gg_font_size   = absint( $styles['base_font_size'] ?? 15 );
$gg_names       = is_array( $names ?? null ) ? $names : array();
?>

<?php if ( ! empty( $heading ) ) : ?>
<p style="margin:0 0 16px;font-size:22px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php echo esc_html( (string) $heading ); ?>
</p>
<?php endif; ?>

<p style="margin:0 0 24px;font-size:18px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php
	printf(
		/* translators: %s: instructor display name */
		esc_html__( 'Hi %s,', 'gather-grove-booking' ),
		esc_html( $instructor_name ?? '' )
	);
	?>
</p>

<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php
	printf(
		/* translators: 1: booking holder's name, 2: number of seats added, 3: class name */
		esc_html( _n( '%1$s added %2$d seat to their booking for %3$s.', '%1$s added %2$d seats to their booking for %3$s.', count( $gg_names ), 'gather-grove-booking' ) ),
		esc_html( (string) ( $holder_name ?? '' ) ),
		count( $gg_names ),
		esc_html( (string) ( $class_name ?? '' ) )
	);
	?>
</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 28px;">
	<tr>
		<td style="padding:20px 24px;">
			<table role="presentation" width="100%" cellpadding="5" cellspacing="0" border="0">
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;width:36%;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php echo esc_html( $gg_class_label ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;"><?php echo esc_html( (string) ( $class_name ?? '' ) ); ?></td>
				</tr>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Date', 'gather-grove-booking' ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;"><?php echo esc_html( (string) ( $session_date ?? '' ) ); ?></td>
				</tr>
				<?php if ( ! empty( $location_name ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Location', 'gather-grove-booking' ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;"><?php echo esc_html( (string) $location_name ); ?></td>
				</tr>
				<?php endif; ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'New seats', 'gather-grove-booking' ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php foreach ( $gg_names as $gg_name ) : ?>
							<?php echo esc_html( (string) $gg_name ); ?><br>
						<?php endforeach; ?>
					</td>
				</tr>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Enrollment', 'gather-grove-booking' ); ?></td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php
						printf(
							/* translators: 1: enrolled count 2: capacity */
							esc_html__( '%1$d of %2$d seats filled', 'gather-grove-booking' ),
							(int) ( $enrolled ?? 0 ),
							(int) ( $capacity ?? 0 )
						);
						?>
					</td>
				</tr>
			</table>
		</td>
	</tr>
</table>

<?php if ( ! empty( $attendance_url ) ) : ?>
<p style="margin:0 0 28px;text-align:center;">
	<a href="<?php echo esc_url( (string) $attendance_url ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:13px 26px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:600;
		font-size:<?php echo (int) $gg_font_size; ?>px;letter-spacing:0.2px;">
		<?php esc_html_e( 'View Attendance List', 'gather-grove-booking' ); ?>
	</a>
</p>
<?php endif; ?>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( (string) $signoff ); ?>
</p>
<?php endif; ?>
