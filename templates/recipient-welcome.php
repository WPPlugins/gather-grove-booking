<?php
/**
 * Email content template — recipient welcome.
 *
 * Used in two contexts:
 *   'package' — someone bought a package / membership for this recipient
 *   'booking' — someone booked a class for this recipient
 *
 * Available variables (injected by NotificationService::send_recipient_welcome()):
 *   string $display_name  Recipient display name or email.
 *   string $studio_name   Studio name from settings.
 *   string $reset_url     Password reset URL.
 *   string $email         Recipient email address.
 *   string $context_var   'package' or 'booking'.
 *   array  $styles        Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text  = (string) ( $styles['body_text_color']      ?? '#2c2c2c' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']      ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color']    ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius']   ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']         ?? 15 );

// Accept either $context_var (new) or $context (legacy) so existing callers work.
$gg_context   = $context_var ?? ( $context ?? 'package' );
$gg_item_name = (string) ( $gift_item_name ?? '' );
$gg_item_kind = (string) ( $gift_item_kind ?? '' ); // 'membership' | 'package' | ''
?>

<!-- Greeting -->
<p style="margin:0 0 24px;font-size:18px;font-weight:600;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	&#127873;&nbsp;
	<?php
	printf(
		/* translators: %s: recipient display name */
		esc_html__( 'Great news, %s!', 'gather-grove-booking' ),
		esc_html( $display_name ?? '' )
	);
	?>
</p>

<p style="margin:0 0 16px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php
	if ( 'booking' === $gg_context ) {
		printf(
			/* translators: %s: studio name */
			esc_html__( 'Someone has booked a spot for you at %s!', 'gather-grove-booking' ),
			esc_html( $studio_name ?? '' )
		);
	} elseif ( '' !== $gg_item_name && 'membership' === $gg_item_kind ) {
		printf(
			/* translators: 1: membership name, 2: studio name */
			esc_html__( 'You&rsquo;ve been gifted a membership at %2$s: %1$s!', 'gather-grove-booking' ),
			esc_html( $gg_item_name ),
			esc_html( $studio_name ?? '' )
		);
	} elseif ( '' !== $gg_item_name ) {
		printf(
			/* translators: 1: package name, 2: studio name */
			esc_html__( 'You&rsquo;ve been gifted a package at %2$s: %1$s!', 'gather-grove-booking' ),
			esc_html( $gg_item_name ),
			esc_html( $studio_name ?? '' )
		);
	} elseif ( 'membership' === $gg_item_kind ) {
		printf(
			/* translators: %s: studio name */
			esc_html__( 'A membership has been gifted to you at %s!', 'gather-grove-booking' ),
			esc_html( $studio_name ?? '' )
		);
	} else {
		printf(
			/* translators: %s: studio name */
			esc_html__( 'A package has been purchased for you at %s!', 'gather-grove-booking' ),
			esc_html( $studio_name ?? '' )
		);
	}
	?>
</p>

<p style="margin:0 0 16px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php
	printf(
		/* translators: %s: recipient email */
		esc_html__( 'Your account has been created automatically. Use your email address (%s) to log in and set your password:', 'gather-grove-booking' ),
		esc_html( $email ?? '' )
	);
	?>
</p>

<!-- CTA button -->
<table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:24px 0;">
	<tr>
		<td class="gg-email-btn" style="background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;border-radius:<?php echo (int) $gg_btn_radius; ?>px;padding:14px 32px;">
			<a href="<?php echo esc_url( $reset_url ?? '' ); ?>"
				style="color:<?php echo esc_attr( $gg_btn_text ); ?>;text-decoration:none;font-size:16px;font-weight:600;display:inline-block;">
				<?php esc_html_e( 'Set Your Password', 'gather-grove-booking' ); ?> &rarr;
			</a>
		</td>
	</tr>
</table>

<p style="margin:0 0 16px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php
	if ( 'booking' === $gg_context ) {
		echo esc_html( sprintf( /* translators: %s: the studio's word for classes, plural, lowercase (e.g. "classes"). */ __( 'Once logged in you can book %s and manage your account.', 'gather-grove-booking' ), mb_strtolower( \GatherGrove\Booking\Utilities\LabelHelper::class_plural() ) ) );
	} else {
		echo esc_html( sprintf( /* translators: %s: the studio's word for classes, plural, lowercase (e.g. "classes"). */ __( 'Once logged in you can view your packages, book %s, and manage your account.', 'gather-grove-booking' ), mb_strtolower( \GatherGrove\Booking\Utilities\LabelHelper::class_plural() ) ) );
	}
	?>
</p>

<p style="margin:0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;">
	<?php esc_html_e( 'We look forward to seeing you!', 'gather-grove-booking' ); ?>
</p>
