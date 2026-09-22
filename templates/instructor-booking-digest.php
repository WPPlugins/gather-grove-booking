<?php
/**
 * Email content template — instructor booking digest (daily/weekly).
 *
 * Available variables:
 *   string $instructor_name  Instructor display name.
 *   array  $bookings         Formatted booking rows, each with keys:
 *                             client_name, class_name, date, location_name,
 *                             enrolled, capacity, session_id, attendance_url.
 *   string $cadence          'daily' or 'weekly'.
 *   string $period           Translated period label ('today' or 'this week').
 *   string $studio_name      Studio name from settings.
 *   array  $styles           Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text = (string) ( $styles['body_text_color']   ?? '#2c2c2c' );
$gg_muted     = (string) ( $styles['footer_text_color'] ?? '#777' );
$gg_card_bg   = (string) ( $styles['card_bg_color']     ?? '#f5f0e8' );
$gg_link      = (string) ( $styles['link_color']        ?? '#4a7c59' );
$gg_font_size = absint( $styles['base_font_size']      ?? 15 );

// Group bookings by session_id so multiple bookings for the same session
// appear together for easy scanning.
$grouped = [];
foreach ( ( $bookings ?? [] ) as $booking ) {
	$sid = $booking['session_id'] ?? 0;
	if ( ! isset( $grouped[ $sid ] ) ) {
		$grouped[ $sid ] = [
			'class_name'     => $booking['class_name'] ?? '',
			'date'           => $booking['date'] ?? '',
			'location_name'  => $booking['location_name'] ?? '',
			'enrolled'       => $booking['enrolled'] ?? 0,
			'capacity'       => $booking['capacity'] ?? 0,
			'attendance_url' => $booking['attendance_url'] ?? '',
			'clients'        => [],
		];
	}
	$grouped[ $sid ]['clients'][] = $booking['client_name'] ?? '';
}
?>

<!-- Greeting -->
<p style="margin:0 0 24px;font-size:18px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php
	printf(
		/* translators: %s: instructor display name */
		esc_html__( 'Hi %s,', 'gather-grove-booking' ),
		esc_html( $instructor_name ?? '' )
	);
	?>
</p>

<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php
	printf(
		/* translators: %s: period label (today / this week) */
		esc_html__( 'Here\'s a summary of your new bookings %s:', 'gather-grove-booking' ),
		esc_html( $period ?? '' )
	);
	?>
</p>

<!-- Bookings grouped by session -->
<?php foreach ( $grouped as $session ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 20px;">
	<tr>
		<td style="padding:20px 24px;">
			<p style="margin:0 0 8px;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
				<?php echo esc_html( $session['class_name'] ); ?>
			</p>
			<p style="margin:0 0 4px;font-size:14px;color:<?php echo esc_attr( $gg_body_text ); ?>;">
				<?php echo esc_html( $session['date'] ); ?>
				<?php if ( ! empty( $session['location_name'] ) ) : ?>
					&middot; <?php echo esc_html( $session['location_name'] ); ?>
				<?php endif; ?>
			</p>

			<?php foreach ( $session['clients'] as $client ) : ?>
			<p style="margin:8px 0 0;font-size:14px;color:<?php echo esc_attr( $gg_body_text ); ?>;">
				<?php
				printf(
					/* translators: %s: client name */
					esc_html__( 'New booking: %s', 'gather-grove-booking' ),
					esc_html( $client )
				);
				?>
			</p>
			<?php endforeach; ?>

			<p style="margin:12px 0 0;font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;">
				<?php
				printf(
					/* translators: 1: enrolled count 2: capacity */
					esc_html__( 'Enrollment: %1$d of %2$d seats', 'gather-grove-booking' ),
					(int) $session['enrolled'],
					(int) $session['capacity']
				);
				?>
			</p>

			<?php if ( ! empty( $session['attendance_url'] ) ) : ?>
			<p style="margin:12px 0 0;">
				<a href="<?php echo esc_url( $session['attendance_url'] ); ?>"
					style="font-size:14px;color:<?php echo esc_attr( $gg_link ); ?>;font-weight:600;text-decoration:none;">
					<?php esc_html_e( 'View Attendance', 'gather-grove-booking' ); ?> &rarr;
				</a>
			</p>
			<?php endif; ?>
		</td>
	</tr>
</table>
<?php endforeach; ?>
