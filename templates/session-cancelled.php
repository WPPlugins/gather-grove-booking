<?php
/**
 * Email content template — session cancelled by studio.
 *
 * Available variables (injected by SessionCancelledEmail::get_content()):
 *   string $client_name          Recipient display name.
 *   string $class_name           Class post title.
 *   string $session_date         Formatted local date.
 *   string $session_time         Formatted local time.
 *   string $cancellation_reason  Human-readable reason, or '' if not provided.
 *   bool   $credit_issued        Whether studio credit was issued as compensation.
 *   array  $refund_lines         What happened to this booking's money, one
 *                                sentence per outcome (rule 172), or [] when unknown.
 *   string $booked_for           Household member the booking was for, when the
 *                                email goes to the household's address, or ''.
 *   array  $seat_names           Everyone in the booking's seats (booker first) when it
 *                                held more than one, or [] (rule 182 follow-up).
 *   string $schedule_url         Link to the studio's class schedule.
 *   string $intro                Editable intro paragraph from SettingsManager, or ''.
 *   array  $styles               Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

// Custom Labels (rule 124). get_template() injects $class_label / $instructor_label;
// the settings preview renders templates directly, hence the fallbacks.
$gg_class_label      = (string) ( $class_label ?? \GatherGrove\Booking\Utilities\LabelHelper::class_singular() );
$gg_class_lower      = mb_strtolower( $gg_class_label );
$gg_instructor_label = (string) ( $instructor_label ?? \GatherGrove\Booking\Utilities\LabelHelper::instructor_singular() );

$gg_body_text  = (string) ( $styles['body_text_color']      ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color']    ?? '#777' );
$gg_card_bg    = (string) ( $styles['card_bg_color']        ?? '#f5f0e8' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']      ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color']    ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius']   ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']         ?? 15 );
?>

<!-- Heading -->
<p style="margin:0 0 6px;font-size:22px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php
	if ( ! empty( $heading ) ) {
		echo esc_html( (string) $heading );
	} else {
		/* translators: %s: the studio's word for a class, lowercase (e.g. "class", "session") */
		echo wp_kses( sprintf( __( "We're sorry &#8212; this %s has been cancelled", 'gather-grove-booking' ), esc_html( $gg_class_lower ) ), [] );
	}
	?>
</p>

<?php if ( ! empty( $intro ) ) : ?>
<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php echo esc_html( $intro ); ?>
</p>
<?php else : ?>
<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php
	printf(
		/* translators: 1: client display name, 2: the studio's word for a class, lowercase (e.g. "class", "session") */
		esc_html__( 'Hi %1$s, we\'re very sorry to let you know that the following %2$s has been cancelled.', 'gather-grove-booking' ),
		esc_html( $client_name ?? '' ),
		esc_html( $gg_class_lower )
	);
	?>
</p>
<?php endif; ?>

<!-- Session details card -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 28px;">
	<tr>
		<td style="padding:20px 24px;">
			<table role="presentation" width="100%" cellpadding="5" cellspacing="0" border="0">

				<?php if ( ! empty( $class_name ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;width:36%;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php echo esc_html( $gg_class_label ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;">
						<?php echo esc_html( $class_name ); ?>
					</td>
				</tr>
				<?php endif; ?>

				<?php if ( ! empty( $session_date ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Date', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( $session_date ); ?>
					</td>
				</tr>
				<?php endif; ?>

				<?php if ( ! empty( $booked_for ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Booked for', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( (string) $booked_for ); ?>
					</td>
				</tr>
				<?php endif; ?>

				<?php if ( ! empty( $seat_names ) && is_array( $seat_names ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Seats', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( implode( ', ', array_map( 'strval', $seat_names ) ) ); ?>
					</td>
				</tr>
				<?php endif; ?>

				<?php if ( ! empty( $session_time ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Time', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( $session_time ); ?>
					</td>
				</tr>
				<?php endif; ?>

			</table>

<?php if ( ! empty( $extra_info ) ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#faf8f4;border-radius:6px;margin:0 0 24px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0;font-size:14px;color:<?php echo esc_attr( $gg_body_text ); ?>;line-height:1.6;">
				<?php echo nl2br( esc_html( $extra_info ) ); ?>
			</p>
		</td>
	</tr>
</table>
<?php endif; ?>

		</td>
	</tr>
</table>

<?php if ( ! empty( $cancellation_reason ) ) : ?>
<!-- Reason for cancellation -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#faf8f4;border-left:4px solid #aaa;border-radius:0 6px 6px 0;margin:0 0 28px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0 0 4px;font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;font-weight:600;text-transform:uppercase;letter-spacing:0.5px;">
				<?php esc_html_e( 'Reason', 'gather-grove-booking' ); ?>
			</p>
			<p style="margin:0;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;">
				<?php echo esc_html( $cancellation_reason ); ?>
			</p>
		</td>
	</tr>
</table>
<?php endif; ?>

<?php if ( ! empty( $refund_lines ) && is_array( $refund_lines ) ) : ?>
<!-- What happens to your payment (rule 172) -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#e8f4ee;border-left:4px solid <?php echo esc_attr( $gg_btn_bg ); ?>;border-radius:0 6px 6px 0;margin:0 0 28px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0 0 4px;font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;font-weight:600;text-transform:uppercase;letter-spacing:0.5px;">
				<?php esc_html_e( 'Your payment', 'gather-grove-booking' ); ?>
			</p>
			<?php foreach ( $refund_lines as $gg_refund_line ) : ?>
			<p style="margin:0 0 4px;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;">
				<?php echo esc_html( (string) $gg_refund_line ); ?>
			</p>
			<?php endforeach; ?>
		</td>
	</tr>
</table>
<?php endif; ?>

<?php if ( ! empty( $credit_issued ) ) : ?>
<!-- Credit issued notice -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#e8f4ee;border-left:4px solid <?php echo esc_attr( $gg_btn_bg ); ?>;border-radius:0 6px 6px 0;margin:0 0 28px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;">
				&#9989;&nbsp;
				<strong><?php esc_html_e( 'Credit issued:', 'gather-grove-booking' ); ?></strong>
				<?php
				printf(
					/* translators: %s: the studio's word for a class, lowercase (e.g. "class", "session") */
					esc_html__( 'A credit has been added to your account and can be used toward any future %s.', 'gather-grove-booking' ),
					esc_html( $gg_class_lower )
				);
				?>
			</p>
		</td>
	</tr>
</table>
<?php endif; ?>

<!-- CTA: view schedule -->
<p style="margin:0 0 8px;text-align:center;">
	<a href="<?php echo esc_url( ! empty( $cta_url ) ? (string) $cta_url : $schedule_url ?? home_url() ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:13px 26px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:600;
		font-size:<?php echo (int) $gg_font_size; ?>px;">
		<?php echo esc_html( ! empty( $cta_label ) ? (string) $cta_label : __( 'View our schedule', 'gather-grove-booking' ) ); ?>
	</a>
</p>

<p style="margin:16px 0 0;font-size:14px;color:<?php echo esc_attr( $gg_muted ); ?>;text-align:center;">
	<?php
	if ( ! empty( $signoff ) ) {
		echo esc_html( (string) $signoff );
	} else {
		printf(
			/* translators: %s: the studio's word for a class, lowercase (e.g. "class", "session") */
			esc_html__( 'We hope to see you at another %s soon. Thank you for your understanding.', 'gather-grove-booking' ),
			esc_html( $gg_class_lower )
		);
	}
	?>
</p>
