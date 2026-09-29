<?php
/**
 * Email content template — one or more cancelled sessions, listed (rule 172).
 *
 * Shared by the instructor notice (InstructorSessionCancelledEmail) and the
 * waitlist notice (WaitlistSessionCancelledEmail): one email per person per
 * cancel action, so a series cancel lists every date in a single message.
 *
 * Available variables:
 *   string $heading              Resolved heading (rule 104), or ''.
 *   string $intro                Resolved intro paragraph.
 *   array  $sessions             Rows: class_name, date, time, location_name, booked (int|null).
 *   int    $session_count        count( $sessions ).
 *   bool   $show_booked          Show each row's booked-seat count (instructors).
 *   string $cancellation_reason  The reason the canceller typed, or ''.
 *   string $extra_info           Studio-edited extra box, or ''.
 *   string $cta_label / $cta_url Button (rendered only when both are set).
 *   string $signoff              Sign-off line, or ''.
 *   array  $styles               Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text  = (string) ( $styles['body_text_color']   ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color'] ?? '#777' );
$gg_card_bg    = (string) ( $styles['card_bg_color']     ?? '#f5f0e8' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']   ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color'] ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius'] ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']       ?? 15 );

$gg_sessions    = (array) ( $sessions ?? [] );
$gg_show_booked = ! empty( $show_booked );
?>

<?php if ( ! empty( $heading ) ) : ?>
<p style="margin:0 0 6px;font-size:22px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php echo esc_html( (string) $heading ); ?>
</p>
<?php endif; ?>

<?php if ( ! empty( $intro ) ) : ?>
<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php echo esc_html( (string) $intro ); ?>
</p>
<?php endif; ?>

<?php if ( ! empty( $gg_sessions ) ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 24px;">
	<tr>
		<td style="padding:16px 24px;">
			<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
				<?php foreach ( $gg_sessions as $gg_row ) : ?>
				<tr>
					<td style="padding:8px 0;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;vertical-align:top;">
						<strong><?php echo esc_html( (string) ( $gg_row['class_name'] ?? '' ) ); ?></strong><br />
						<span style="font-size:14px;color:<?php echo esc_attr( $gg_muted ); ?>;text-decoration:line-through;">
							<?php
							echo esc_html( trim( (string) ( $gg_row['date'] ?? '' ) . ( ! empty( $gg_row['time'] ) ? ' · ' . (string) $gg_row['time'] : '' ) ) );
							?>
						</span>
						<?php if ( ! empty( $gg_row['location_name'] ) ) : ?>
						<br /><span style="font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;"><?php echo esc_html( (string) $gg_row['location_name'] ); ?></span>
						<?php endif; ?>
					</td>
					<?php if ( $gg_show_booked ) : ?>
					<td style="padding:8px 0;font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;text-align:right;white-space:nowrap;vertical-align:top;">
						<?php
						$gg_booked = (int) ( $gg_row['booked'] ?? 0 );
						printf(
							/* translators: %d: number of booked seats that were released */
							esc_html( _n( '%d booked', '%d booked', $gg_booked, 'gather-grove-booking' ) ),
							(int) $gg_booked
						);
						?>
					</td>
					<?php endif; ?>
				</tr>
				<?php endforeach; ?>
			</table>
		</td>
	</tr>
</table>
<?php endif; ?>

<?php if ( ! empty( $cancellation_reason ) ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#faf8f4;border-left:4px solid #aaa;border-radius:0 6px 6px 0;margin:0 0 24px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0 0 4px;font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;font-weight:600;text-transform:uppercase;letter-spacing:0.5px;">
				<?php esc_html_e( 'Reason', 'gather-grove-booking' ); ?>
			</p>
			<p style="margin:0;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;">
				<?php echo esc_html( (string) $cancellation_reason ); ?>
			</p>
		</td>
	</tr>
</table>
<?php endif; ?>

<?php if ( ! empty( $extra_info ) ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#faf8f4;border-radius:6px;margin:0 0 24px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0;font-size:14px;color:<?php echo esc_attr( $gg_body_text ); ?>;line-height:1.6;">
				<?php echo nl2br( esc_html( (string) $extra_info ) ); ?>
			</p>
		</td>
	</tr>
</table>
<?php endif; ?>

<?php if ( ! empty( $cta_url ) && ! empty( $cta_label ) ) : ?>
<p style="margin:0 0 24px;text-align:center;">
	<a href="<?php echo esc_url( (string) $cta_url ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:13px 26px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:600;
		font-size:<?php echo (int) $gg_font_size; ?>px;letter-spacing:0.2px;">
		<?php echo esc_html( (string) $cta_label ); ?>
	</a>
</p>
<?php endif; ?>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( (string) $signoff ); ?>
</p>
<?php endif; ?>
