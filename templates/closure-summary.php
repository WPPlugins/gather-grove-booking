<?php
/**
 * Email content template — the staff summary of a studio closure run
 * (ClosureSummaryEmail, rule 173).
 *
 * Available variables:
 *   string $heading              Resolved heading, or ''.
 *   string $intro                Resolved intro paragraph.
 *   array  $stats                Rows: label, value (already formatted).
 *   array  $failures             Rows: session_id, label, error.
 *   array  $manual_refunds       Rows: booking_id, label, error — payments staff must refund by hand.
 *   string $cancellation_reason  The closure's client-facing reason, or ''.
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

$gg_stats    = (array) ( $stats ?? [] );
$gg_failures = (array) ( $failures ?? [] );
$gg_manual   = (array) ( $manual_refunds ?? [] );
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

<?php if ( ! empty( $gg_stats ) ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 24px;">
	<tr>
		<td style="padding:16px 24px;">
			<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
				<?php foreach ( $gg_stats as $gg_stat ) : ?>
				<tr>
					<td style="padding:5px 0;font-size:14px;color:<?php echo esc_attr( $gg_muted ); ?>;"><?php echo esc_html( (string) ( $gg_stat['label'] ?? '' ) ); ?></td>
					<td style="padding:5px 0;font-size:14px;color:<?php echo esc_attr( $gg_body_text ); ?>;text-align:right;font-weight:600;white-space:nowrap;"><?php echo esc_html( (string) ( $gg_stat['value'] ?? '' ) ); ?></td>
				</tr>
				<?php endforeach; ?>
			</table>
		</td>
	</tr>
</table>
<?php endif; ?>

<?php if ( ! empty( $gg_failures ) ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#fdf2f2;border-left:4px solid #b54848;border-radius:0 6px 6px 0;margin:0 0 24px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0 0 8px;font-size:13px;color:#8a2f2f;font-weight:600;text-transform:uppercase;letter-spacing:0.5px;">
				<?php esc_html_e( 'Not cancelled — retry from the closure screen', 'gather-grove-booking' ); ?>
			</p>
			<?php foreach ( $gg_failures as $gg_failure ) : ?>
			<p style="margin:0 0 4px;font-size:14px;color:<?php echo esc_attr( $gg_body_text ); ?>;">
				<?php echo esc_html( (string) ( $gg_failure['label'] ?? '' ) ); ?>
				<?php if ( ! empty( $gg_failure['error'] ) ) : ?>
				<span style="color:<?php echo esc_attr( $gg_muted ); ?>;">(<?php echo esc_html( (string) $gg_failure['error'] ); ?>)</span>
				<?php endif; ?>
			</p>
			<?php endforeach; ?>
		</td>
	</tr>
</table>
<?php endif; ?>

<?php if ( ! empty( $gg_manual ) ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#fdf8ec;border-left:4px solid #b7892c;border-radius:0 6px 6px 0;margin:0 0 24px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0 0 8px;font-size:13px;color:#7a5a14;font-weight:600;text-transform:uppercase;letter-spacing:0.5px;">
				<?php esc_html_e( 'Needs a manual refund', 'gather-grove-booking' ); ?>
			</p>
			<?php foreach ( $gg_manual as $gg_row ) : ?>
			<p style="margin:0 0 4px;font-size:14px;color:<?php echo esc_attr( $gg_body_text ); ?>;">
				<?php echo esc_html( (string) ( $gg_row['label'] ?? '' ) ); ?>
				<?php if ( ! empty( $gg_row['error'] ) ) : ?>
				<span style="color:<?php echo esc_attr( $gg_muted ); ?>;">(<?php echo esc_html( (string) $gg_row['error'] ); ?>)</span>
				<?php endif; ?>
			</p>
			<?php endforeach; ?>
		</td>
	</tr>
</table>
<?php endif; ?>

<?php if ( ! empty( $cancellation_reason ) ) : ?>
<p style="margin:0 0 24px;font-size:14px;color:<?php echo esc_attr( $gg_muted ); ?>;">
	<?php
	/* translators: %s: the reason clients were given */
	echo esc_html( sprintf( __( 'Clients were told: "%s"', 'gather-grove-booking' ), (string) $cancellation_reason ) );
	?>
</p>
<?php endif; ?>

<?php if ( ! empty( $extra_info ) ) : ?>
<p style="margin:0 0 24px;font-size:14px;color:<?php echo esc_attr( $gg_body_text ); ?>;line-height:1.6;">
	<?php echo nl2br( esc_html( (string) $extra_info ) ); ?>
</p>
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
