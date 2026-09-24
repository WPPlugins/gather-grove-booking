<?php
/**
 * Email content template — waitlist join confirmation.
 *
 * Available variables (injected by WaitlistJoinedEmail::get_content()):
 *   string $client_name         Recipient display name.
 *   string $class_name          Class post title.
 *   string $session_date        Formatted local date.
 *   string $session_time        Formatted local time.
 *   int    $position            Position in the waitlist queue.
 *   int    $accept_window_hours Hours the recipient will have to claim a spot.
 *   string $schedule_url        URL to the studio's schedule page.
 *   string $intro               Editable intro paragraph from SettingsManager, or ''.
 *   array  $styles              Resolved email.* style values.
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
	<?php echo esc_html( ! empty( $heading ) ? (string) $heading : __( "You're on the waitlist", 'gather-grove-booking' ) ); ?>
</p>

<?php if ( ! empty( $intro ) ) : ?>
<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php echo esc_html( $intro ); ?>
</p>
<?php else : ?>
<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php
	printf(
		/* translators: 1: client display name  2: class name  3: the studio's word for a class, lowercase (e.g. "class", "session") */
		esc_html__( 'Hi %1$s, this %3$s is currently full but we have you on the waitlist for %2$s. We\'ll let you know if a spot opens.', 'gather-grove-booking' ),
		esc_html( $client_name ?? '' ),
		esc_html( $class_name ?? '' ),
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

				<?php if ( ! empty( $position ) ) : ?>
				<tr>
					<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php esc_html_e( 'Your position', 'gather-grove-booking' ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;">
						<?php
						printf(
							/* translators: %d: position number in the waitlist */
							esc_html__( '#%d', 'gather-grove-booking' ),
							(int) $position
						);
						?>
					</td>
				</tr>
				<?php endif; ?>

			</table>


		</td>
	</tr>
</table>

<?php if ( ! empty( $extra_info ) ) : ?>
<!-- Next-steps note — ONE block, driven by the studio-editable Extra Info
	field (email.templates.waitlist_joined.extra_info). Saved blank → hidden. -->
<p style="margin:0 0 12px;font-size:16px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php esc_html_e( 'What happens next', 'gather-grove-booking' ); ?>
</p>
<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo nl2br( esc_html( str_replace( '{accept_window_hours}', (string) (int) ( $accept_window_hours ?? 12 ), (string) $extra_info ) ) ); ?>
</p>
<?php endif; ?>

<?php if ( ! empty( $schedule_url ) ) : ?>
<p style="margin:0 0 24px;text-align:center;">
	<a href="<?php echo esc_url( ! empty( $cta_url ) ? (string) $cta_url : $schedule_url ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:14px 32px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:700;
		font-size:15px;letter-spacing:0.2px;">
		<?php echo esc_html( ! empty( $cta_label ) ? (string) $cta_label : sprintf( /* translators: %s: the studio's word for classes, plural (e.g. "Classes") */ __( 'Browse Other %s', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\LabelHelper::class_plural() ) ); ?>
	</a>
</p>
<?php endif; ?>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
