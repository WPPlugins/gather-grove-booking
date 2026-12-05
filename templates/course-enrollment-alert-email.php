<?php
/**
 * Email content template — "New enrollment: {name} in {course}"
 * (Notifications\CourseEnrollmentAlertEmail, staff).
 *
 * Available variables:
 *   string   $who          Student name (or email when nameless).
 *   string   $buyer_email  Student email.
 *   string[] $courses      Course titles granted.
 *   string   $payment_line How it was paid.
 *   string   $client_url   Their Booking client record.
 *   array    $styles       Resolved email.* style values.
 *
 * @package GatherGrove\Booking
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text  = (string) ( $styles['body_text_color'] ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color'] ?? '#777' );
$gg_btn_bg     = (string) ( $styles['button_bg_color'] ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color'] ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius'] ?? 6 );
$gg_font_size  = absint( $styles['base_font_size'] ?? 15 );
$gg_email      = (string) ( $buyer_email ?? '' );
$gg_who        = (string) ( $who ?? '' );
$gg_courses    = array_values( array_filter( array_map( 'strval', (array) ( $courses ?? array() ) ) ) );
$gg_cell       = 'padding:6px 0;vertical-align:top;font-size:' . (int) $gg_font_size . 'px;line-height:1.5;color:' . $gg_body_text . ';';
$gg_key        = 'padding:6px 12px 6px 0;vertical-align:top;font-size:13px;line-height:1.5;color:' . $gg_muted . ';width:30%;';
?>

<p style="margin:0 0 16px;font-size:20px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php esc_html_e( 'New course enrollment', 'gather-grove-booking' ); ?>
</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="gg-stack" style="margin:0 0 20px;">
	<tr>
		<td class="gg-key" style="<?php echo esc_attr( $gg_key ); ?>"><?php esc_html_e( 'Student', 'gather-grove-booking' ); ?></td>
		<td style="<?php echo esc_attr( $gg_cell ); ?>">
			<?php echo esc_html( $gg_who ); ?>
			<?php if ( '' !== $gg_email && strtolower( $gg_email ) !== strtolower( $gg_who ) ) : ?>
				<br><a href="mailto:<?php echo esc_attr( $gg_email ); ?>" style="color:<?php echo esc_attr( $gg_body_text ); ?>;"><?php echo esc_html( $gg_email ); ?></a>
			<?php endif; ?>
		</td>
	</tr>
	<tr>
		<td class="gg-key" style="<?php echo esc_attr( $gg_key ); ?>"><?php echo esc_html( _n( 'Course', 'Courses', max( 1, count( $gg_courses ) ), 'gather-grove-booking' ) ); ?></td>
		<td style="<?php echo esc_attr( $gg_cell ); ?>"><?php echo esc_html( implode( ', ', $gg_courses ) ); ?></td>
	</tr>
	<?php if ( '' !== (string) ( $payment_line ?? '' ) ) : ?>
		<tr>
			<td class="gg-key" style="<?php echo esc_attr( $gg_key ); ?>"><?php esc_html_e( 'Payment', 'gather-grove-booking' ); ?></td>
			<td style="<?php echo esc_attr( $gg_cell ); ?>"><?php echo esc_html( (string) $payment_line ); ?></td>
		</tr>
	<?php endif; ?>
</table>

<p style="margin:0 0 8px;">
	<a href="<?php echo esc_url( (string) ( $client_url ?? admin_url() ) ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;padding:12px 28px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:700;font-size:15px;">
		<?php esc_html_e( 'View in Booking', 'gather-grove-booking' ); ?>
	</a>
</p>
