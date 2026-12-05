<?php
/**
 * Email content template — document expiry reminder (rule 240).
 *
 * Sent by the daily sweep, at most twice per document: before it expires
 * and just after. Names the document and a date only: no health details.
 *
 * Available variables:
 *   string $client_name   Recipient.
 *   string $document_name Lower-case document name ("medical certificate").
 *   string $expires_on    The expiry date, formatted the site's way.
 *   bool   $is_expired    True once the date has passed.
 *   bool   $blocks        True when the studio stops online booking on expiry.
 *   string $studio_name   Studio name from settings.
 *   string $heading       Heading override.
 *   string $signoff       Optional signoff.
 *   array  $styles        Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text = (string) ( $styles['body_text_color']   ?? '#2c2c2c' );
$gg_muted     = (string) ( $styles['footer_text_color'] ?? '#777' );
$gg_card_bg   = (string) ( $styles['card_bg_color']     ?? '#f5f0e8' );
$gg_font_size = absint( $styles['base_font_size']      ?? 15 );
?>

<p style="margin:0 0 6px;font-size:22px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php echo esc_html( ! empty( $heading ) ? (string) $heading : __( 'Time for a new certificate', 'gather-grove-booking' ) ); ?>
</p>

<p style="margin:0 0 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php
	if ( ! empty( $is_expired ) ) {
		printf(
			/* translators: 1: client name, 2: document name, 3: date, 4: studio name */
			esc_html__( 'Hi %1$s, the %2$s we have on file for you expired on %3$s. Please bring or send a new one to %4$s.', 'gather-grove-booking' ),
			esc_html( $client_name ?: '' ),
			esc_html( (string) $document_name ),
			esc_html( (string) $expires_on ),
			esc_html( $studio_name ?? '' )
		);
	} else {
		printf(
			/* translators: 1: client name, 2: document name, 3: date, 4: studio name */
			esc_html__( 'Hi %1$s, the %2$s we have on file for you expires on %3$s. Please bring or send a new one to %4$s before then.', 'gather-grove-booking' ),
			esc_html( $client_name ?: '' ),
			esc_html( (string) $document_name ),
			esc_html( (string) $expires_on ),
			esc_html( $studio_name ?? '' )
		);
	}
	?>
</p>

<?php if ( ! empty( $blocks ) ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 24px;">
	<tr>
		<td style="padding:16px 24px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
			<?php esc_html_e( 'Once it has expired, online booking pauses until we have the new one. You can still book with us in person.', 'gather-grove-booking' ); ?>
		</td>
	</tr>
</table>
<?php endif; ?>

<p style="margin:0 0 18px;color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;line-height:1.55;">
	<?php esc_html_e( 'Already given us the new one? Then nothing is needed and you can ignore this.', 'gather-grove-booking' ); ?>
</p>

<?php if ( ! empty( $signoff ) ) : ?>
<p style="margin:18px 0 0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
