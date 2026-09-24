<?php
/**
 * Email content template — instructor course-enrollment notification (rule 157).
 *
 * One email per enrollment, replacing the N per-session instructor pings a
 * course enrollment used to fire. Lists every date the student was just added
 * to, with the seat count for each.
 *
 * Available variables (injected by InstructorEnrollmentEmail::get_content()):
 *   string $instructor_name  Instructor display name.
 *   string $client_name      Enrolling student's display name.
 *   string $class_name       Course post title.
 *   string $location_name    First session's location.
 *   array  $sessions         Ordered rows, each with keys: date, enrolled, capacity.
 *   int    $session_count    count( $sessions ).
 *   string $roster_url       Attendance list for the first session, or ''.
 *   string $studio_name      Studio name from settings.
 *   string $cta_label        Resolved CTA button text (rule 104).
 *   string $cta_url          Resolved CTA URL, defaulting to $roster_url.
 *   string $intro            Editable intro paragraph from SettingsManager, or ''.
 *   array  $styles           Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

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
	: sprintf(
		/* translators: %s: instructor display name */
		__( 'Hi %s,', 'gather-grove-booking' ),
		(string) ( $instructor_name ?? '' )
	);

$display_intro = ! empty( $intro )
	? (string) $intro
	: sprintf(
		/* translators: 1: client name 2: course name 3: number of sessions */
		_n(
			'%1$s has enrolled in %2$s. That puts them on your roster for the %3$d session below.',
			'%1$s has enrolled in %2$s. That puts them on your roster for all %3$d sessions below.',
			$gg_count,
			'gather-grove-booking'
		),
		(string) ( $client_name ?? '' ),
		(string) ( $class_name ?? '' ),
		$gg_count
	);
?>

<!-- Greeting -->
<p style="margin:0 0 24px;font-size:18px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php echo esc_html( $gg_heading ); ?>
</p>

<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php echo esc_html( $display_intro ); ?>
</p>

<!-- Course card -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 24px;">
	<tr>
		<td style="padding:20px 24px;">
			<p style="margin:0 0 4px;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
				<?php echo esc_html( (string) ( $class_name ?? '' ) ); ?>
			</p>
			<?php if ( ! empty( $location_name ) ) : ?>
			<p style="margin:0;font-size:14px;color:<?php echo esc_attr( $gg_muted ); ?>;">
				<?php echo esc_html( (string) $location_name ); ?>
			</p>
			<?php endif; ?>

			<?php if ( ! empty( $gg_sessions ) ) : ?>
			<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:16px 0 0;">
				<?php foreach ( $gg_sessions as $gg_session ) : ?>
				<tr>
					<td style="padding:6px 0;font-size:14px;color:<?php echo esc_attr( $gg_body_text ); ?>;vertical-align:top;">
						<?php echo esc_html( (string) ( $gg_session['date'] ?? '' ) ); ?>
					</td>
					<td style="padding:6px 0;font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;text-align:right;white-space:nowrap;vertical-align:top;">
						<?php
						printf(
							/* translators: 1: enrolled count 2: capacity */
							esc_html__( '%1$d of %2$d seats', 'gather-grove-booking' ),
							(int) ( $gg_session['enrolled'] ?? 0 ),
							(int) ( $gg_session['capacity'] ?? 0 )
						);
						?>
					</td>
				</tr>
				<?php endforeach; ?>
			</table>
			<?php endif; ?>
		</td>
	</tr>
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

<?php if ( ! empty( $cta_url ) && ! empty( $cta_label ) ) : ?>
<p style="margin:0 0 24px;text-align:center;">
	<a href="<?php echo esc_url( $cta_url ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:13px 26px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:600;
		font-size:<?php echo (int) $gg_font_size; ?>px;letter-spacing:0.2px;">
		<?php echo esc_html( $cta_label ); ?>
	</a>
</p>
<?php endif; ?>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
