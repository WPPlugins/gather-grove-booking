<?php
/**
 * Email content template — guest seat notification (Me + Guests, rule 130
 * extension).
 *
 * Sent to a named guest when a buyer books them onto a group booking.
 * Includes the tokened waiver-signing link when a required waiver is
 * still outstanding.
 *
 * Available variables:
 *   string $guest_name    Recipient (the guest).
 *   string $buyer_name    Who booked them.
 *   string $class_name    Class post title.
 *   string $session_date  Formatted local date.
 *   string $session_time  Formatted local time.
 *   string $location_name Location post title.
 *   string $location_address    Single-line street address, or '' if unavailable.
 *   string $waiver_url    Signing link ('' when nothing is outstanding).
 *   string $studio_name   Studio name from settings.
 *   string $heading       Heading override.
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

$gg_body_text  = (string) ( $styles['body_text_color']    ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color']  ?? '#777' );
$gg_card_bg    = (string) ( $styles['card_bg_color']      ?? '#f5f0e8' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']    ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color']  ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius'] ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']       ?? 15 );
?>

<p style="margin:0 0 6px;font-size:22px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php echo esc_html( ! empty( $heading ) ? (string) $heading : __( 'You\'re on the list!', 'gather-grove-booking' ) ); ?>
</p>

<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php
	printf(
		/* translators: 1: guest name, 2: buyer name, 3: class name */
		esc_html__( 'Hi %1$s — %2$s has booked you a spot in %3$s. Here are the details:', 'gather-grove-booking' ),
		esc_html( $guest_name ?: '' ),
		esc_html( $buyer_name ?: __( 'a friend', 'gather-grove-booking' ) ),
		esc_html( $class_name ?? '' )
	);
	?>
</p>

<!-- Session details card -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 24px;">
	<tr>
		<td style="padding:20px 24px;">
			<table role="presentation" width="100%" cellpadding="5" cellspacing="0" border="0">
				<?php if ( ! empty( $class_name ) ) : ?>
					<tr>
						<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;width:32%;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php echo esc_html( $gg_class_label ); ?></td>
						<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;vertical-align:top;"><?php echo esc_html( $class_name ); ?></td>
					</tr>
				<?php endif; ?>
				<?php if ( ! empty( $session_date ) ) : ?>
					<tr>
						<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Date', 'gather-grove-booking' ); ?></td>
						<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;"><?php echo esc_html( $session_date ); ?><?php if ( ! empty( $session_time ) ) echo ' &middot; ' . esc_html( $session_time ); ?></td>
					</tr>
				<?php endif; ?>
				<?php if ( ! empty( $location_name ) ) : ?>
					<tr>
						<td style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Location', 'gather-grove-booking' ); ?></td>
						<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;"><?php echo esc_html( $location_name ); ?><?php if ( ! empty( $location_address ) ) : ?><br><span style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;"><?php echo esc_html( $location_address ); ?></span><?php endif; ?></td>
					</tr>
				<?php endif; ?>
			</table>
		</td>
	</tr>
</table>

<?php if ( ! empty( $waiver_url ) ) : ?>
<!-- Waiver call-to-action -->
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:#fdf6e8;border-left:4px solid #d4a017;border-radius:0 6px 6px 0;margin:0 0 20px;">
	<tr>
		<td style="padding:16px 20px;">
			<p style="margin:0;font-size:<?php echo (int) $gg_font_size; ?>px;color:<?php echo esc_attr( $gg_body_text ); ?>;line-height:1.55;">
				<strong><?php esc_html_e( 'One thing before you come:', 'gather-grove-booking' ); ?></strong>
				<?php
				printf(
					/* translators: %s: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */
					esc_html__( '%s needs a signed waiver from you. It takes a minute — you can sign it right now:', 'gather-grove-booking' ),
					esc_html( $gg_the_studio )
				);
				?>
			</p>
		</td>
	</tr>
</table>

<p style="margin:0 0 24px;text-align:center;">
	<a href="<?php echo esc_url( $waiver_url ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:13px 28px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:600;
		font-size:<?php echo (int) $gg_font_size; ?>px;">
		<?php esc_html_e( 'Sign the waiver', 'gather-grove-booking' ); ?>
	</a>
</p>
<?php endif; ?>

<p style="margin:0 0 18px;color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;line-height:1.55;">
	<?php
	printf(
		/* translators: 1: buyer name, 2: the studio with its determiner (e.g. "the studio"), or its name alone when the studio is a name (e.g. "Alana") */
		esc_html__( 'Questions about this booking? Check with %1$s or contact %2$s.', 'gather-grove-booking' ),
		esc_html( $buyer_name ?: __( 'the person who booked you', 'gather-grove-booking' ) ),
		esc_html( $gg_the_studio )
	);
	?>
</p>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
