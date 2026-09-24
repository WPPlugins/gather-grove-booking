<?php
/**
 * Email content template — course enrollment cancelled (rule 157, cancel side).
 *
 * The one email that replaces the N per-session cancellation notices an
 * enrollment cancellation used to send. Lists every date released and states
 * the refund plainly.
 *
 * Available variables (injected by EnrollmentCancelledEmail::get_content()):
 *   string $client_name   Recipient display name.
 *   string $booked_for    Household member enrolled (login-less dependent), or ''.
 *   string $class_name    Course post title.
 *   array  $sessions      Ordered rows, each with keys: date, time.
 *   int    $session_count count( $sessions ).
 *   int    $enrollment_id Row ID in gg_enrollments.
 *   string $reason        Cancellation reason (may be empty).
 *   string $refund_amount Pre-formatted currency string, or '' when no refund.
 *   bool   $refund_issued True when the refund went through.
 *   bool   $refund_failed True when a refund was due but could not be issued.
 *   string $schedule_url  Studio schedule page link (may be empty).
 *   string $cta_label     Resolved CTA button text.
 *   string $cta_url       Resolved CTA URL.
 *   string $intro         Editable intro paragraph, or ''.
 *   string $heading       Heading override.
 *   string $extra_info    Optional extra paragraph.
 *   string $signoff       Optional signoff.
 *   array  $styles        Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

// Custom Labels (rule 124) + the studio's word for itself (core vocabulary
// term `studio`). get_template() injects $class_label / $instructor_label;
// the settings preview renders templates directly, hence the fallbacks.
$gg_class_label      = (string) ( $class_label ?? \GatherGrove\Booking\Utilities\LabelHelper::class_singular() );
$gg_class_lower      = mb_strtolower( $gg_class_label );
$gg_instructor_label = (string) ( $instructor_label ?? \GatherGrove\Booking\Utilities\LabelHelper::instructor_singular() );
// The studio with its determiner — "the studio", or "Alana" when the
// studio term is a name (keep-case). Never write "the %s" around it.
$gg_the_studio = \GatherGrove\Booking\Utilities\LabelHelper::studio_ref( 'the' );

$gg_body_text  = (string) ( $styles['body_text_color']   ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color'] ?? '#777' );
$gg_card_bg    = (string) ( $styles['card_bg_color']     ?? '#f5f0e8' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']   ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color'] ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius'] ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']       ?? 15 );

$gg_sessions = (array) ( $sessions ?? [] );
$gg_count    = (int) ( $session_count ?? count( $gg_sessions ) );

$gg_heading = isset( $heading ) && '' !== $heading
	? (string) $heading
	: __( 'Your enrollment has been cancelled', 'gather-grove-booking' );

if ( ! empty( $intro ) ) {
	$display_intro = (string) $intro;
} elseif ( ! empty( $booked_for ) ) {
	$display_intro = sprintf(
		/* translators: 1: payer name, 2: enrollee name, 3: class name */
		__( 'Hi %1$s — %2$s\'s enrollment in %3$s has been cancelled. The dates released are listed below.', 'gather-grove-booking' ),
		(string) ( $client_name ?? '' ),
		(string) $booked_for,
		(string) ( $class_name ?? '' )
	);
} else {
	$display_intro = sprintf(
		/* translators: 1: client name, 2: class name */
		__( 'Hi %1$s — your enrollment in %2$s has been cancelled. The dates released are listed below.', 'gather-grove-booking' ),
		(string) ( $client_name ?? '' ),
		(string) ( $class_name ?? '' )
	);
}
?>

<p style="margin:0 0 24px;font-size:18px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php echo esc_html( $gg_heading ); ?>
</p>

<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $display_intro ); ?>
</p>

<!-- Course summary card -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 28px;">
	<tr>
		<td style="padding:20px 24px;">
			<table role="presentation" width="100%" cellpadding="5" cellspacing="0" border="0">

				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;width:36%;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Course', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;">
						<?php echo esc_html( $class_name ?? '' ); ?>
					</td>
				</tr>

				<?php if ( ! empty( $booked_for ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Enrolled', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;">
						<?php echo esc_html( $booked_for ); ?>
					</td>
				</tr>
				<?php endif; ?>

				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Sessions released', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( (string) $gg_count ); ?>
					</td>
				</tr>

				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Enrollment #', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( (string) ( $enrollment_id ?? '' ) ); ?>
					</td>
				</tr>

			</table>
		</td>
	</tr>
</table>

<?php if ( ! empty( $refund_amount ) && ! empty( $refund_issued ) ) : ?>
<!-- Refund notice -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#e8f4ee;border-left:4px solid <?php echo esc_attr( $gg_btn_bg ); ?>;border-radius:0 6px 6px 0;margin:0 0 24px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;line-height:1.55;">
				<strong><?php esc_html_e( 'Refund:', 'gather-grove-booking' ); ?></strong>
				<?php
				printf(
					/* translators: %s: formatted refund amount */
					esc_html__( 'A refund of %s has been issued to your original payment method. It typically appears within 5–10 business days.', 'gather-grove-booking' ),
					esc_html( (string) $refund_amount )
				);
				?>
			</p>
		</td>
	</tr>
</table>
<?php elseif ( ! empty( $refund_failed ) ) : ?>
<p style="margin:0 0 24px;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;line-height:1.55;">
	<strong><?php esc_html_e( 'Refund:', 'gather-grove-booking' ); ?></strong>
	<?php
	printf(
		/* translators: 1: formatted refund amount, 2: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */
		esc_html__( 'A refund of %1$s is due and %2$s will arrange it with you directly.', 'gather-grove-booking' ),
		esc_html( (string) $refund_amount ),
		esc_html( $gg_the_studio )
	);
	?>
</p>
<?php endif; ?>

<?php if ( ! empty( $reason ) ) : ?>
<p style="margin:0 0 24px;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;line-height:1.55;">
	<strong><?php esc_html_e( 'Reason:', 'gather-grove-booking' ); ?></strong><br>
	<?php echo nl2br( esc_html( $reason ) ); ?>
</p>
<?php endif; ?>

<!-- The released dates -->
<?php if ( ! empty( $gg_sessions ) ) : ?>
<p style="margin:0 0 12px;font-size:13px;font-weight:600;color:<?php echo esc_attr( $gg_muted ); ?>;text-transform:uppercase;letter-spacing:0.5px;">
	<?php esc_html_e( 'Dates released', 'gather-grove-booking' ); ?>
</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 28px;">
	<?php foreach ( $gg_sessions as $gg_i => $gg_session ) : ?>
	<tr>
		<td style="padding:10px 0;border-bottom:1px solid #e8e3db;">
			<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
				<tr>
					<td style="vertical-align:top;color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;width:28px;">
						<?php echo esc_html( (string) ( (int) $gg_i + 1 ) ); ?>.
					</td>
					<td style="vertical-align:top;">
						<p style="margin:0;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;">
							<?php echo esc_html( (string) ( $gg_session['date'] ?? '' ) ); ?>
							<?php if ( ! empty( $gg_session['time'] ) ) : ?>
								&middot; <?php echo esc_html( (string) $gg_session['time'] ); ?>
							<?php endif; ?>
						</p>
					</td>
				</tr>
			</table>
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
				<?php echo nl2br( esc_html( $extra_info ) ); ?>
			</p>
		</td>
	</tr>
</table>
<?php endif; ?>

<?php if ( ! empty( $cta_url ) && ! empty( $cta_label ) ) : ?>
<p style="margin:8px 0 0;text-align:center;">
	<a href="<?php echo esc_url( $cta_url ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:13px 26px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:600;
		font-size:<?php echo (int) $gg_font_size; ?>px;">
		<?php echo esc_html( $cta_label ); ?>
	</a>
</p>
<?php endif; ?>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
