<?php
/**
 * Email content template — waiver reminder.
 *
 * Sent from the Waivers compliance screen, one per selected client, only when
 * a human clicks send. Never scheduled, never automatic.
 *
 * Available variables:
 *   string   $client_name   Recipient.
 *   string[] $waiver_titles Titles of the waivers still outstanding.
 *   string   $sign_url      Signing link (login-gated for account holders).
 *   bool     $is_revision   True when they signed before and the waiver changed.
 *   string   $studio_name   Studio name from settings.
 *   string   $heading       Heading override.
 *   string   $signoff       Optional signoff.
 *   array    $styles        Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text  = (string) ( $styles['body_text_color']    ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color']  ?? '#777' );
$gg_card_bg    = (string) ( $styles['card_bg_color']      ?? '#f5f0e8' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']    ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color']  ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius'] ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']       ?? 15 );
?>

<p style="margin:0 0 6px;font-size:22px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php echo esc_html( ! empty( $heading ) ? (string) $heading : __( 'A quick signature, please', 'gather-grove-booking' ) ); ?>
</p>

<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php
	if ( ! empty( $is_revision ) ) {
		printf(
			/* translators: 1: client name, 2: studio name */
			esc_html__( 'Hi %1$s — we\'ve updated our waiver at %2$s, so we need a fresh signature from you before your next visit. It only takes a minute.', 'gather-grove-booking' ),
			esc_html( $client_name ?: '' ),
			esc_html( $studio_name ?? '' )
		);
	} else {
		printf(
			/* translators: 1: client name, 2: studio name */
			esc_html__( 'Hi %1$s — we don\'t have a signed waiver on file for you at %2$s yet. Could you take a minute to sign before your next visit?', 'gather-grove-booking' ),
			esc_html( $client_name ?: '' ),
			esc_html( $studio_name ?? '' )
		);
	}
	?>
</p>

<?php if ( ! empty( $waiver_titles ) ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 24px;">
	<tr>
		<td style="padding:20px 24px;">
			<p style="margin:0 0 8px;color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;text-transform:uppercase;letter-spacing:0.5px;">
				<?php esc_html_e( 'Waiting for your signature', 'gather-grove-booking' ); ?>
			</p>
			<?php foreach ( (array) $waiver_titles as $gg_title ) : ?>
				<p style="margin:0 0 4px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;font-weight:600;">
					<?php echo esc_html( (string) $gg_title ); ?>
				</p>
			<?php endforeach; ?>
		</td>
	</tr>
</table>
<?php endif; ?>

<?php if ( ! empty( $sign_url ) ) : ?>
<p style="margin:0 0 24px;text-align:center;">
	<a href="<?php echo esc_url( $sign_url ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:13px 28px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:600;
		font-size:<?php echo (int) $gg_font_size; ?>px;">
		<?php esc_html_e( 'Review and sign', 'gather-grove-booking' ); ?>
	</a>
</p>
<?php endif; ?>

<p style="margin:0 0 18px;color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;line-height:1.55;">
	<?php esc_html_e( 'If you have an account with us, the link will ask you to log in first — that keeps your signature attached to the right person. Already signed? Then nothing is needed and you can ignore this.', 'gather-grove-booking' ); ?>
</p>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
