<?php
/**
 * Email content template — a studio closure, told to one person (rule 173).
 *
 * Shared by closure_notice (clients), closure_notice_waitlist,
 * closure_notice_instructor, closure_reminder and — 1.211.0 — closure_reopened
 * / closure_reopened_instructor (ClosureNoticeEmail).
 *
 * Available variables:
 *   string $heading              Resolved heading (rule 104), or ''.
 *   string $intro                Resolved intro paragraph.
 *   array  $rows                 Rows: class_name, date, time, location_name, and optionally
 *                                booked_for, seats, course, outcome_lines (list), booked (int),
 *                                sub_request_closed (bool).
 *   array  $waitlist_rows        Sessions whose waitlist places were closed (clients), or [].
 *   bool   $show_booked          Show each row's booked-seat count (instructors).
 *   bool   $show_outcomes        Show each row's money outcome (the client notice).
 *   bool   $struck               Strike the dates through (cancelled); false for "back on".
 *   string $cancellation_reason  The closure's client-facing reason, or ''.
 *   string $reason_heading       Label over the reason ("Why we are closed" / "Why").
 *   string $extra_info           Studio-edited extra box, or ''.
 *   string $cta_label / $cta_url Button (rendered only when both are set).
 *   string $signoff              Sign-off line, or ''.
 *   array  $styles               Resolved email.* style values (flat hex — rule 54).
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text  = (string) ( $styles['body_text_color']   ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color'] ?? '#777' );
$gg_card_bg    = (string) ( $styles['card_bg_color']     ?? '#f5f0e8' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']   ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color'] ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius'] ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']       ?? 15 );

$gg_rows          = (array) ( $rows ?? [] );
$gg_waitlist_rows = (array) ( $waitlist_rows ?? [] );
$gg_show_booked   = ! empty( $show_booked );
$gg_show_outcomes = ! empty( $show_outcomes );
$gg_struck        = ! isset( $struck ) || ! empty( $struck );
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

<?php if ( ! empty( $cancellation_reason ) ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#faf8f4;border-left:4px solid #aaa;border-radius:0 6px 6px 0;margin:0 0 24px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0 0 4px;font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;font-weight:600;text-transform:uppercase;letter-spacing:0.5px;">
				<?php echo esc_html( ! empty( $reason_heading ) ? (string) $reason_heading : __( 'Why we are closed', 'gather-grove-booking' ) ); ?>
			</p>
			<p style="margin:0;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;">
				<?php echo esc_html( (string) $cancellation_reason ); ?>
			</p>
		</td>
	</tr>
</table>
<?php endif; ?>

<?php if ( ! empty( $gg_rows ) ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 24px;">
	<tr>
		<td style="padding:16px 24px;">
			<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
				<?php foreach ( $gg_rows as $gg_row ) : ?>
				<tr>
					<td style="padding:10px 0;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;vertical-align:top;border-bottom:1px solid rgba(0,0,0,0.06);">
						<strong><?php echo esc_html( (string) ( $gg_row['class_name'] ?? '' ) ); ?></strong>
						<?php if ( ! empty( $gg_row['booked_for'] ) ) : ?>
						<span style="font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;">
							<?php
							/* translators: %s: the household member the seat was booked for */
							echo esc_html( sprintf( __( '— for %s', 'gather-grove-booking' ), (string) $gg_row['booked_for'] ) );
							?>
						</span>
						<?php endif; ?>
						<br />
						<span style="font-size:14px;color:<?php echo esc_attr( $gg_muted ); ?>;<?php echo esc_attr( $gg_struck ? 'text-decoration:line-through;' : 'font-weight:600;' ); ?>">
							<?php echo esc_html( trim( (string) ( $gg_row['date'] ?? '' ) . ( ! empty( $gg_row['time'] ) ? ' · ' . (string) $gg_row['time'] : '' ) ) ); ?>
						</span>
						<?php if ( ! empty( $gg_row['location_name'] ) ) : ?>
						<br /><span style="font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;"><?php echo esc_html( (string) $gg_row['location_name'] ); ?></span>
						<?php endif; ?>
						<?php if ( $gg_show_outcomes && (int) ( $gg_row['seats'] ?? 1 ) > 1 ) : ?>
						<br /><span style="font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;">
							<?php
							$gg_seats = (int) $gg_row['seats'];
							/* translators: %d: seats on the booking */
							echo esc_html( sprintf( _n( '%d seat', '%d seats', $gg_seats, 'gather-grove-booking' ), $gg_seats ) );
							?>
						</span>
						<?php endif; ?>
						<?php if ( $gg_show_outcomes && ! empty( $gg_row['outcome_lines'] ) ) : ?>
							<?php foreach ( (array) $gg_row['outcome_lines'] as $gg_line ) : ?>
						<br /><span style="font-size:14px;color:<?php echo esc_attr( $gg_body_text ); ?>;">&#10003; <?php echo esc_html( (string) $gg_line ); ?></span>
							<?php endforeach; ?>
						<?php endif; ?>
						<?php if ( ! empty( $gg_row['sub_request_closed'] ) ) : ?>
						<br /><span style="font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;"><?php esc_html_e( 'Your find-a-sub request for this one has been withdrawn.', 'gather-grove-booking' ); ?></span>
						<?php endif; ?>
					</td>
					<?php if ( $gg_show_booked ) : ?>
					<td style="padding:10px 0;font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;text-align:right;white-space:nowrap;vertical-align:top;border-bottom:1px solid rgba(0,0,0,0.06);">
						<?php
						$gg_booked = (int) ( $gg_row['booked'] ?? 0 );
						/* translators: %d: number of booked seats that were released */
						echo esc_html( sprintf( _n( '%d booked', '%d booked', $gg_booked, 'gather-grove-booking' ), $gg_booked ) );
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

<?php if ( ! empty( $gg_waitlist_rows ) ) : ?>
<p style="margin:0 0 8px;font-size:14px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php esc_html_e( 'Your waitlist places for these are closed:', 'gather-grove-booking' ); ?>
</p>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 24px;">
	<?php foreach ( $gg_waitlist_rows as $gg_row ) : ?>
	<tr>
		<td style="padding:4px 0;font-size:14px;color:<?php echo esc_attr( $gg_muted ); ?>;">
			<?php echo esc_html( trim( (string) ( $gg_row['class_name'] ?? '' ) . ' — ' . (string) ( $gg_row['date'] ?? '' ) . ( ! empty( $gg_row['time'] ) ? ' · ' . (string) $gg_row['time'] : '' ) ) ); ?>
		</td>
	</tr>
	<?php endforeach; ?>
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
