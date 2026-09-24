<?php
/**
 * Email content template — booking reminder.
 *
 * Available variables (injected by BookingReminderEmail::get_content()):
 *   string $client_name      Recipient display name.
 *   string $class_name       Class post title.
 *   string $session_date     Formatted local date.
 *   string $session_time     Formatted local time.
 *   string $location_name    Location post title.
 *   string $location_address Single-line street address, or '' if unavailable.
 *   string $instructor_name  Instructor post title.
 *   string $virtual_url      Virtual meeting link, or '' for in-person.
 *   bool   $is_today         True when the session starts today (vs. tomorrow).
 *   string $intro            Editable intro paragraph from SettingsManager, or ''.
 *   string $extra_info       The "prepare" notice (email.templates.booking_reminder.extra_info;
 *                            default tips until the studio saves the field; saved blank → hidden).
 *   string $notice_heading   Small heading over that notice ("Preparing for your class").
 *   string $cta_label        Join-button label (studio-editable; default follows the class label).
 *   string $cta_url          Join-button URL (studio override, else $virtual_url).
 *   array|null $zoom_backup  { meeting_id, passcode } for joining by hand when the link
 *                            misbehaves; passcode '' when unknown. Null = not Zoom / off.
 *   string $class_label      Custom Label for "Class" (injected by get_template()).
 *   string $instructor_label Custom Label for "Instructor" (injected by get_template()).
 *   array  $styles           Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text  = (string) ( $styles['body_text_color']      ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color']    ?? '#777' );
$gg_card_bg    = (string) ( $styles['card_bg_color']        ?? '#f5f0e8' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']      ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color']    ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius']   ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']         ?? 15 );
$gg_link       = (string) ( $styles['link_color']           ?? '#4a7c59' );

// Labels come from get_template() (or the settings preview, which renders
// templates directly — hence the LabelHelper fallback).
$gg_class_label      = (string) ( $class_label ?? \GatherGrove\Booking\Utilities\LabelHelper::class_singular() );
$gg_instructor_label = (string) ( $instructor_label ?? \GatherGrove\Booking\Utilities\LabelHelper::instructor_singular() );
$gg_join_url         = ! empty( $cta_url ) ? (string) $cta_url : (string) ( $virtual_url ?? '' );
$gg_join_label       = ! empty( $cta_label )
	? (string) $cta_label
	: sprintf(
		/* translators: %s: the studio's word for a class, lowercase (e.g. "class", "session") */
		__( 'Join the %s online', 'gather-grove-booking' ),
		mb_strtolower( $gg_class_label )
	);

if ( empty( $heading ) ) {
	$heading = ( ! empty( $is_today ) )
		? __( 'See you today!', 'gather-grove-booking' )
		: __( 'See you tomorrow!', 'gather-grove-booking' );
}
?>

<!-- Heading -->
<p style="margin:0 0 6px;font-size:22px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php echo esc_html( $heading ); ?>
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
		esc_html__( 'Hi %1$s, this is your friendly reminder about your upcoming %2$s.', 'gather-grove-booking' ),
		esc_html( $client_name ?? '' ),
		esc_html( mb_strtolower( $gg_class_label ) )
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

				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Time', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;">
						<?php echo esc_html( $session_time ?? '' ); ?>
					</td>
				</tr>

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

				<?php if ( ! empty( $location_name ) && empty( $virtual_url ) ) : ?>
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

			</table>

		</td>
	</tr>
</table>

<?php if ( ! empty( $virtual_url ) && '' !== $gg_join_url ) : ?>
<!-- Virtual join link — prominent button (label + URL are the studio-editable CTA fields) -->
<p style="margin:0 0 20px;text-align:center;">
	<a href="<?php echo esc_url( $gg_join_url ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:15px 32px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:700;
		font-size:16px;letter-spacing:0.2px;">
		&#127760;&nbsp;<?php echo esc_html( $gg_join_label ); ?>
	</a>
</p>
<p style="margin:0 0 24px;text-align:center;font-size:13px;color:<?php echo esc_attr( $gg_muted ); ?>;">
	<?php
	printf(
		/* translators: %s: URL */
		esc_html__( 'Link: %s', 'gather-grove-booking' ),
		'<a href="' . esc_url( $gg_join_url ) . '" style="color:' . esc_attr( $gg_link ) . ';">' . esc_html( $gg_join_url ) . '</a>'
	);
	?>
</p>
	<?php if ( ! empty( $zoom_backup['meeting_id'] ) ) : ?>
<!-- Join-by-hand backup: some devices open the link and still ask for a passcode. -->
<p class="gg-email-zoom-backup" style="margin:-12px 0 24px;text-align:center;font-size:13px;line-height:1.6;color:<?php echo esc_attr( $gg_muted ); ?>;">
		<?php esc_html_e( 'Trouble with the link? Open Zoom, choose Join, and enter:', 'gather-grove-booking' ); ?><br>
		<?php
		printf(
			/* translators: %s: Zoom meeting ID, e.g. 861 8584 6898 */
			esc_html__( 'Meeting ID: %s', 'gather-grove-booking' ),
			'<strong style="color:' . esc_attr( $gg_body_text ) . ';">' . esc_html( (string) $zoom_backup['meeting_id'] ) . '</strong>'
		);
		if ( ! empty( $zoom_backup['passcode'] ) ) {
			echo ' &middot; ';
			printf(
				/* translators: %s: Zoom meeting passcode */
				esc_html__( 'Passcode: %s', 'gather-grove-booking' ),
				'<strong style="color:' . esc_attr( $gg_body_text ) . ';">' . esc_html( (string) $zoom_backup['passcode'] ) . '</strong>'
			);
		}
		?>
</p>
	<?php endif; ?>
<?php endif; ?>

<?php if ( ! empty( $extra_info ) ) : ?>
<!-- Prepare note — ONE block, driven by the studio-editable Extra Info field
	(email.templates.booking_reminder.extra_info). Saved blank → hidden. -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#faf8f4;border-radius:6px;margin:0 0 8px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0 0 4px;font-size:13px;color:<?php echo esc_attr( $gg_btn_bg ); ?>;font-weight:600;text-transform:uppercase;letter-spacing:0.5px;">
				<?php
				echo esc_html(
					! empty( $notice_heading )
						? (string) $notice_heading
						: sprintf(
							/* translators: %s: the studio's word for a class, lowercase (e.g. "class", "session") */
							__( 'Preparing for your %s', 'gather-grove-booking' ),
							mb_strtolower( $gg_class_label )
						)
				);
				?>
			</p>
			<p style="margin:0;font-size:14px;color:<?php echo esc_attr( $gg_body_text ); ?>;line-height:1.6;">
				<?php echo nl2br( esc_html( (string) $extra_info ) ); ?>
			</p>
		</td>
	</tr>
</table>
<?php endif; ?>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
