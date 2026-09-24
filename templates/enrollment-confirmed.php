<?php
/**
 * Email content template — course enrollment confirmed (rule 157).
 *
 * The one email that replaces the N per-session booking confirmations an
 * enrollment used to send. Everything those carried is here: every date, the
 * room, the instructor, the amount, and a calendar invite covering the whole
 * run rather than one date at a time.
 *
 * Available variables (injected by EnrollmentConfirmedEmail::get_content()):
 *   string $client_name         Recipient display name.
 *   string $booked_for          Household member enrolled (login-less
 *                               dependent), or '' for a self-enrollment.
 *   string $class_name          Course post title.
 *   array  $sessions            Ordered rows, each with keys:
 *                                date, time, location_name, instructor_name,
 *                                gcal_url.
 *   int    $session_count       count( $sessions ).
 *   string $location_name       First session's location (the common case).
 *   string $location_address    Single-line street address, or '' if unavailable.
 *   string $instructor_name     First session's instructor.
 *   int    $enrollment_id       Row ID in gg_enrollments.
 *   string $amount_paid         Pre-formatted currency string, or '' if $0.
 *   string $cancellation_policy Human-readable cancellation window notice.
 *   string $ics_url             Multi-date .ics invite URL, or '' when none.
 *   string $cta_label           Resolved CTA button text (rule 104).
 *   string $cta_url             Resolved CTA URL, defaulting to $ics_url.
 *   string $intro               Editable intro paragraph from SettingsManager, or ''.
 *   array  $styles              Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

// Custom Labels (rule 124). get_template() injects $class_label / $instructor_label;
// the settings preview renders templates directly, hence the fallbacks.
$gg_class_label      = (string) ( $class_label ?? \GatherGrove\Booking\Utilities\LabelHelper::class_singular() );
$gg_class_lower      = mb_strtolower( $gg_class_label );
$gg_instructor_label = (string) ( $instructor_label ?? \GatherGrove\Booking\Utilities\LabelHelper::instructor_singular() );

$gg_body_text  = (string) ( $styles['body_text_color']   ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color'] ?? '#777' );
$gg_card_bg    = (string) ( $styles['card_bg_color']     ?? '#f5f0e8' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']   ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color'] ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius'] ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']       ?? 15 );
$gg_link       = (string) ( $styles['link_color']        ?? '#4a7c59' );

$gg_sessions = (array) ( $sessions ?? [] );
$gg_count    = (int) ( $session_count ?? count( $gg_sessions ) );

$display_intro = ! empty( $intro )
	? (string) $intro
	: sprintf(
		/* translators: %d: number of sessions in the course */
		_n(
			'Your place in the course is confirmed — that is %d session, listed below. We look forward to seeing you.',
			'Your place in the course is confirmed — all %d sessions are listed below. We look forward to seeing you.',
			$gg_count,
			'gather-grove-booking'
		),
		$gg_count
	);
?>

<!-- Greeting -->
<?php
$gg_heading = isset( $heading ) && '' !== $heading
	? (string) $heading
	: sprintf(
		/* translators: %s: client display name */
		__( "You're enrolled, %s!", 'gather-grove-booking' ),
		(string) ( $client_name ?? '' )
	);
?>
<p style="margin:0 0 24px;font-size:18px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	&#9989;&nbsp;<?php echo esc_html( $gg_heading ); ?>
</p>

<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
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
						<?php esc_html_e( 'Sessions', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( (string) $gg_count ); ?>
					</td>
				</tr>

				<?php if ( ! empty( $location_name ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Location', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( $location_name ); ?>
						<?php if ( ! empty( $location_address ) ) : ?>
						<br><span style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;"><?php echo esc_html( $location_address ); ?></span>
						<?php endif; ?>
					</td>
				</tr>
				<?php endif; ?>

				<?php if ( ! empty( $instructor_name ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php echo esc_html( $gg_instructor_label ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( $instructor_name ); ?>
					</td>
				</tr>
				<?php endif; ?>

				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Enrollment #', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( (string) ( $enrollment_id ?? '' ) ); ?>
					</td>
				</tr>

				<?php if ( ! empty( $amount_paid ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Amount paid', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;">
						<?php echo esc_html( $amount_paid ); ?>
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

<!-- The schedule -->
<?php if ( ! empty( $gg_sessions ) ) : ?>
<p style="margin:0 0 12px;font-size:13px;font-weight:600;color:<?php echo esc_attr( $gg_muted ); ?>;text-transform:uppercase;letter-spacing:0.5px;">
	<?php esc_html_e( 'Your schedule', 'gather-grove-booking' ); ?>
</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 28px;">
	<?php foreach ( $gg_sessions as $gg_i => $gg_session ) : ?>
	<tr>
		<td style="padding:12px 0;border-bottom:1px solid #e8e3db;">
			<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
				<tr>
					<td style="vertical-align:top;color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;width:28px;">
						<?php echo esc_html( (string) ( (int) $gg_i + 1 ) ); ?>.
					</td>
					<td style="vertical-align:top;">
						<p style="margin:0;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
							<?php echo esc_html( (string) ( $gg_session['date'] ?? '' ) ); ?>
						</p>
						<p style="margin:2px 0 0;font-size:14px;color:<?php echo esc_attr( $gg_body_text ); ?>;">
							<?php echo esc_html( (string) ( $gg_session['time'] ?? '' ) ); ?>
							<?php if ( ! empty( $gg_session['location_name'] ) ) : ?>
								&middot; <?php echo esc_html( (string) $gg_session['location_name'] ); ?>
							<?php endif; ?>
							<?php
							// Only worth naming when it differs from the course-level
							// instructor already shown in the card above — otherwise
							// it is the same name repeated on every row.
							$gg_row_instructor = (string) ( $gg_session['instructor_name'] ?? '' );
							if ( '' !== $gg_row_instructor && $gg_row_instructor !== (string) ( $instructor_name ?? '' ) ) :
								?>
								&middot; <?php echo esc_html( $gg_row_instructor ); ?>
							<?php endif; ?>
						</p>
					</td>
					<?php if ( ! empty( $gg_session['gcal_url'] ) ) : ?>
					<td style="vertical-align:top;text-align:right;white-space:nowrap;padding-left:12px;">
						<a href="<?php echo esc_url( (string) $gg_session['gcal_url'] ); ?>"
							style="font-size:13px;color:<?php echo esc_attr( $gg_link ); ?>;text-decoration:none;">
							<?php esc_html_e( 'Add', 'gather-grove-booking' ); ?> &rarr;
						</a>
					</td>
					<?php endif; ?>
				</tr>
			</table>
		</td>
	</tr>
	<?php endforeach; ?>
</table>
<?php endif; ?>

<?php
// CTA button — one click seats the whole course, rather than the per-date
// "Add" links above (which stay for anyone who wants only some of the dates).
?>
<?php if ( ! empty( $cta_url ) && ! empty( $cta_label ) ) : ?>
<p style="margin:0 0 28px;text-align:center;">
	<a href="<?php echo esc_url( $cta_url ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:13px 26px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:600;
		font-size:<?php echo (int) $gg_font_size; ?>px;letter-spacing:0.2px;">
		<?php echo esc_html( $cta_label ); ?>
	</a>
</p>
<?php endif; ?>

<!-- Cancellation policy -->
<?php if ( ! empty( $cancellation_policy ) ) : ?>
<p style="margin:0;font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;border-top:1px solid #e8e3db;padding-top:16px;">
	<strong><?php esc_html_e( 'Cancellation policy:', 'gather-grove-booking' ); ?></strong>
	<?php echo esc_html( $cancellation_policy ); ?>
</p>
<?php endif; ?>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
