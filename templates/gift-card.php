<?php
/**
 * Email content template — gift card delivery (Gift Cards arc, Phase 1).
 *
 * Sent to the recipient once a gift-card purchase settles
 * (NotificationService::on_gift_card_activated). Shows the code prominently
 * (it's the deliverable), the value, an optional gift message, and a CTA to
 * redeem it for studio credit.
 *
 * Available variables (injected by GiftCardEmail::get_content()):
 *   string $recipient_name  Recipient display name; '' when unknown (the nameless greeting is used).
 *   string $studio_name     Studio name from settings.
 *   string $sender_name     Purchaser display name (may be empty).
 *   string $code            The gift card code (GG-XXXX-XXXX-XXXX).
 *   string $value_display   Formatted card value, e.g. "$50.00".
 *   string $gift_message    Optional personal message (may be empty).
 *   string $redeem_url      Where to go to redeem.
 *   string $cta_label       Redeem button label.
 *   string $print_url       Printable card page (1.182.0); may be empty.
 *   string $course_title    A course gift's course (rule 253); '' for a gift card.
 *   string $heading         Optional studio-overridable heading (may be empty).
 *   string $signoff         Optional studio-overridable signoff (may be empty).
 *   array  $styles          Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text  = (string) ( $styles['body_text_color']    ?? '#2c2c2c' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']    ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color']  ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius']  ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']        ?? 15 );
?>

<?php
$gg_course = (string) ( $course_title ?? '' );
if ( '' !== $gg_course ) :
	// A course gift (rule 253): the course, not an amount.
	?>
<p style="margin:0 0 24px;font-size:18px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	&#127873;&nbsp;
	<?php
	$gg_gift_name = (string) ( $recipient_name ?? '' );
	if ( '' !== $gg_gift_name ) {
		/* translators: %s: recipient display name */
		printf( esc_html__( 'You&rsquo;ve been given a gift, %s!', 'gather-grove-booking' ), esc_html( $gg_gift_name ) );
	} else {
		esc_html_e( 'You&rsquo;ve been given a gift!', 'gather-grove-booking' );
	}
	?>
</p>
<p style="margin:0 0 16px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php
	if ( ! empty( $sender_name ) ) {
		printf(
			/* translators: 1: sender name, 2: course name, 3: studio name */
			esc_html__( '%1$s has given you %2$s at %3$s. It is already paid for.', 'gather-grove-booking' ),
			esc_html( $sender_name ),
			'<strong>' . esc_html( $gg_course ) . '</strong>',
			esc_html( $studio_name ?? '' )
		);
	} else {
		printf(
			/* translators: 1: course name, 2: studio name */
			esc_html__( 'You&rsquo;ve been given %1$s at %2$s. It is already paid for.', 'gather-grove-booking' ),
			'<strong>' . esc_html( $gg_course ) . '</strong>',
			esc_html( $studio_name ?? '' )
		);
	}
	?>
</p>
<?php if ( ! empty( $gift_message ) ) : ?>
	<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 24px;">
		<tr>
			<td style="border-left:4px solid <?php echo esc_attr( $gg_btn_bg ); ?>;padding:8px 16px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-style:italic;">
				&ldquo;<?php echo esc_html( $gift_message ); ?>&rdquo;
			</td>
		</tr>
	</table>
<?php endif; ?>
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 24px;">
	<tr>
		<td align="center" style="border:2px dashed <?php echo esc_attr( $gg_btn_bg ); ?>;border-radius:<?php echo (int) $gg_btn_radius; ?>px;padding:20px;">
			<div style="font-size:13px;text-transform:uppercase;letter-spacing:1px;color:<?php echo esc_attr( $gg_body_text ); ?>;margin:0 0 8px;">
				<?php esc_html_e( 'Your code', 'gather-grove-booking' ); ?>
			</div>
			<div style="font-size:26px;font-weight:700;letter-spacing:2px;color:<?php echo esc_attr( $gg_btn_bg ); ?>;font-family:monospace;">
				<?php echo esc_html( $code ?? '' ); ?>
			</div>
		</td>
	</tr>
</table>
<?php if ( ! empty( $redeem_url ) ) : ?>
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 24px;">
	<tr>
		<td class="gg-email-btn" style="background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;border-radius:<?php echo (int) $gg_btn_radius; ?>px;padding:14px 32px;">
			<a href="<?php echo esc_url( $redeem_url ); ?>" style="color:<?php echo esc_attr( $gg_btn_text ); ?>;text-decoration:none;font-size:16px;font-weight:600;display:inline-block;">
				<?php echo esc_html( $cta_label ?: __( 'Start your course', 'gather-grove-booking' ) ); ?> &rarr;
			</a>
		</td>
	</tr>
</table>
<?php endif; ?>
<p style="margin:0 0 16px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php esc_html_e( 'Press the button and sign up for the course — your code is filled in, so there is nothing to pay. Or type the code into the "Gift card or promo code" box when you sign up. The course is yours whenever you are ready to begin.', 'gather-grove-booking' ); ?>
</p>
<?php if ( ! empty( $print_url ) ) : ?>
	<p style="margin:0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
		&#128424;&nbsp;<a href="<?php echo esc_url( $print_url ); ?>" style="color:<?php echo esc_attr( $gg_btn_bg ); ?>;"><?php esc_html_e( 'Print the gift certificate', 'gather-grove-booking' ); ?></a>
	</p>
<?php endif; ?>
<?php
	return;
endif;
?>

<!-- Greeting -->
<p style="margin:0 0 24px;font-size:18px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	&#127873;&nbsp;
	<?php
	$gg_gift_name = (string) ( $recipient_name ?? '' );
	if ( '' !== $gg_gift_name ) {
		printf(
			/* translators: %s: recipient display name */
			esc_html__( 'You&rsquo;ve received a gift card, %s!', 'gather-grove-booking' ),
			esc_html( $gg_gift_name )
		);
	} else {
		esc_html_e( 'You&rsquo;ve received a gift card!', 'gather-grove-booking' );
	}
	?>
</p>

<p style="margin:0 0 16px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php
	if ( ! empty( $sender_name ) ) {
		printf(
			/* translators: 1: sender name, 2: gift card value, 3: studio name */
			esc_html__( '%1$s has sent you a %2$s gift card for %3$s.', 'gather-grove-booking' ),
			esc_html( $sender_name ),
			esc_html( $value_display ?? '' ),
			esc_html( $studio_name ?? '' )
		);
	} else {
		printf(
			/* translators: 1: gift card value, 2: studio name */
			esc_html__( 'You&rsquo;ve been sent a %1$s gift card for %2$s.', 'gather-grove-booking' ),
			esc_html( $value_display ?? '' ),
			esc_html( $studio_name ?? '' )
		);
	}
	?>
</p>

<?php if ( ! empty( $gift_message ) ) : ?>
	<!-- Personal message from the gifter -->
	<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 24px;">
		<tr>
			<td style="border-left:4px solid <?php echo esc_attr( $gg_btn_bg ); ?>;padding:8px 16px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-style:italic;">
				&ldquo;<?php echo esc_html( $gift_message ); ?>&rdquo;
			</td>
		</tr>
	</table>
<?php endif; ?>

<!-- The code — the deliverable -->
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="margin:0 0 24px;">
	<tr>
		<td align="center" style="border:2px dashed <?php echo esc_attr( $gg_btn_bg ); ?>;border-radius:<?php echo (int) $gg_btn_radius; ?>px;padding:20px;">
			<div style="font-size:13px;text-transform:uppercase;letter-spacing:1px;color:<?php echo esc_attr( $gg_body_text ); ?>;margin:0 0 8px;">
				<?php esc_html_e( 'Your gift card code', 'gather-grove-booking' ); ?>
			</div>
			<div style="font-size:26px;font-weight:700;letter-spacing:2px;color:<?php echo esc_attr( $gg_btn_bg ); ?>;font-family:monospace;">
				<?php echo esc_html( $code ?? '' ); ?>
			</div>
			<div style="font-size:16px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;margin:8px 0 0;">
				<?php echo esc_html( $value_display ?? '' ); ?>
			</div>
		</td>
	</tr>
</table>

<!-- CTA button -->
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 24px;">
	<tr>
		<td class="gg-email-btn" style="background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;border-radius:<?php echo (int) $gg_btn_radius; ?>px;padding:14px 32px;">
			<a href="<?php echo esc_url( $redeem_url ?? '' ); ?>"
				style="color:<?php echo esc_attr( $gg_btn_text ); ?>;text-decoration:none;font-size:16px;font-weight:600;display:inline-block;">
				<?php echo esc_html( $cta_label ?: __( 'Redeem Your Gift Card', 'gather-grove-booking' ) ); ?> &rarr;
			</a>
		</td>
	</tr>
</table>

<!-- How to use (1.182.0) -->
<p style="margin:0 0 8px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;">
	<?php esc_html_e( 'How to use it', 'gather-grove-booking' ); ?>
</p>
<ol style="margin:0 0 16px;padding-left:20px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<li style="margin:0 0 4px;"><?php esc_html_e( 'Click the button above and log in (or create your free account) — the card is added to your studio credit.', 'gather-grove-booking' ); ?></li>
	<li style="margin:0 0 4px;"><?php esc_html_e( 'Or just type the code into the "Gift card or promo code" box when you check out.', 'gather-grove-booking' ); ?></li>
	<li style="margin:0;">
		<?php
		echo esc_html(
			sprintf(
				/* translators: 1: the studio's word for a class, lowercase (e.g. "class"), 2: its word for an appointment, lowercase. */
				__( 'Your credit applies automatically to any %1$s, class pack, membership, course or %2$s.', 'gather-grove-booking' ),
				mb_strtolower( \GatherGrove\Booking\Utilities\LabelHelper::class_singular() ),
				mb_strtolower( \GatherGrove\Booking\Utilities\LabelHelper::service_singular() )
			)
		);
		?>
	</li>
</ol>

<?php if ( ! empty( $print_url ) ) : ?>
	<p style="margin:0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
		&#128424;&nbsp;<a href="<?php echo esc_url( $print_url ); ?>" style="color:<?php echo esc_attr( $gg_btn_bg ); ?>;"><?php esc_html_e( 'Print this gift card', 'gather-grove-booking' ); ?></a>
		<?php esc_html_e( '— handy for giving it in person.', 'gather-grove-booking' ); ?>
	</p>
<?php endif; ?>
