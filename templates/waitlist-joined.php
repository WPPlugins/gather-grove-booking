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
		/* translators: 1: client display name  2: class name */
		esc_html__( 'Hi %1$s, this class is currently full but we have you on the waitlist for %2$s. We\'ll let you know if a spot opens.', 'gather-grove-booking' ),
		esc_html( $client_name ?? '' ),
		esc_html( $class_name ?? '' )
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
						<?php esc_html_e( 'Class', 'gather-grove-booking' ); ?>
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

<!-- What happens next -->
<p style="margin:0 0 12px;font-size:16px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php esc_html_e( 'What happens next', 'gather-grove-booking' ); ?>
</p>
<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php
	printf(
		/* translators: %d: number of hours to claim the spot */
		esc_html__( "If a seat opens, you'll receive an email with a link to claim it. You'll have %d hours to respond before the spot is offered to the next person on the waitlist.", 'gather-grove-booking' ),
		(int) ( $accept_window_hours ?? 12 )
	);
	?>
</p>

<?php if ( ! empty( $schedule_url ) ) : ?>
<p style="margin:0 0 24px;text-align:center;">
	<a href="<?php echo esc_url( $schedule_url ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:14px 32px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:700;
		font-size:15px;letter-spacing:0.2px;">
		<?php esc_html_e( 'Browse Other Classes', 'gather-grove-booking' ); ?>
	</a>
</p>
<?php endif; ?>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
