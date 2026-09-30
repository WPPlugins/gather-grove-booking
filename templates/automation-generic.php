<?php
/**
 * Shared content template for automation senders.
 *
 * Available variables (injected by AutomationSender subclasses via
 * EmailNotification::get_template()):
 *   string                  $heading      Top headline text.
 *   string                  $intro        Intro paragraph (already token-replaced).
 *   array<int,array{label:string, value:string}> $details
 *                                          Optional fact rows shown in a card.
 *   string                  $extra_info   Optional callout box rendered between
 *                                          the details and the CTA. Empty hides.
 *   string                  $cta_label    Button text. Empty hides the button.
 *   string                  $cta_url      Button URL.
 *   array<int,array{label:string, url:string}> $links
 *                                          Optional secondary text links under
 *                                          the button (1.209.0). Empty hides.
 *   string                  $signoff      Closing paragraph. Empty hides.
 *   array                   $styles       Resolved email.* style values.
 */

defined( 'ABSPATH' ) || exit;

$gg_body_text  = (string) ( $styles['body_text_color']    ?? '#2c2c2c' );
$gg_muted      = (string) ( $styles['footer_text_color']  ?? '#777' );
$gg_card_bg    = (string) ( $styles['card_bg_color']      ?? '#f5f0e8' );
$gg_btn_bg     = (string) ( $styles['button_bg_color']    ?? '#4a7c59' );
$gg_btn_text   = (string) ( $styles['button_text_color']  ?? '#ffffff' );
$gg_btn_radius = absint( $styles['button_border_radius'] ?? 6 );
$gg_font_size  = absint( $styles['base_font_size']       ?? 15 );
$gg_link       = (string) ( $styles['link_color']         ?? '#4a7c59' );

$heading    = (string) ( $heading    ?? '' );
$intro      = (string) ( $intro      ?? '' );
$extra_info = (string) ( $extra_info ?? '' );
$cta_label  = (string) ( $cta_label  ?? '' );
$cta_url    = (string) ( $cta_url    ?? '' );
$signoff    = (string) ( $signoff    ?? '' );
$details    = is_array( $details ?? null ) ? $details : [];
$links      = is_array( $links ?? null ) ? $links : [];
?>

<?php if ( '' !== $heading ) : ?>
<p style="margin:0 0 16px;font-size:22px;font-weight:700;color:<?php echo esc_attr( $gg_body_text ); ?>;">
	<?php echo esc_html( $heading ); ?>
</p>
<?php endif; ?>

<?php if ( '' !== $intro ) : ?>
<p style="margin:0 0 22px;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $intro ); ?>
</p>
<?php endif; ?>

<?php if ( ! empty( $details ) ) : ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
	style="background-color:<?php echo esc_attr( $gg_card_bg ); ?>;border-radius:6px;margin:0 0 24px;">
	<tr>
		<td class="gg-card-pad" style="padding:18px 22px;">
			<?php
			// 🚨 **`gg-stack` is why this reads on a phone.** The widths here
			// compound with the shell's: on a 390px screen the body left 278px,
			// these 22px gutters took it to 234, cellpadding to 224 — and then
			// `width:36%` left the VALUE about 134px, so "Mindful Movement / Qi
			// Gong" wrapped onto three lines in a two-word field.
			//
			// 🔑 Shrinking padding cannot fix a fixed-percentage column. Below
			// 600px the class (defined in core's `email-layout.php`, the one
			// `<style>` block a Gather Grove email has) stacks label above
			// value, each full width. Desktop is untouched.
			?>
			<table role="presentation" width="100%" cellpadding="5" cellspacing="0" border="0">
				<?php foreach ( $details as $row ) :
					if ( ! is_array( $row ) ) { continue; }
					$label = (string) ( $row['label'] ?? '' );
					$value = (string) ( $row['value'] ?? '' );
					if ( '' === $label || '' === $value ) { continue; }
				?>
				<tr class="gg-stack">
					<td class="gg-key" style="color:<?php echo esc_attr( $gg_muted ); ?>;font-size:13px;width:36%;vertical-align:top;text-transform:uppercase;letter-spacing:0.5px;">
						<?php echo esc_html( $label ); ?>
					</td>
					<td style="color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;vertical-align:top;">
						<?php echo esc_html( $value ); ?>
					</td>
				</tr>
				<?php endforeach; ?>
			</table>
		</td>
	</tr>
</table>
<?php endif; ?>

<?php if ( '' !== $extra_info ) : ?>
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

<?php if ( '' !== $cta_label && '' !== $cta_url ) : ?>
<p style="margin:0 0 24px;text-align:center;">
	<a href="<?php echo esc_url( $cta_url ); ?>"
		class="gg-email-btn" style="display:inline-block;background-color:<?php echo esc_attr( $gg_btn_bg ); ?>;color:<?php echo esc_attr( $gg_btn_text ); ?>;
		padding:14px 30px;border-radius:<?php echo (int) $gg_btn_radius; ?>px;text-decoration:none;font-weight:700;
		font-size:15px;letter-spacing:0.2px;">
		<?php echo esc_html( $cta_label ); ?>
	</a>
</p>
<?php endif; ?>

<?php
// Secondary links (1.209.0). $styles holds resolved hex colours — never a
// var(): no email client resolves a CSS variable.
$gg_links = array_values( array_filter(
	$links,
	static fn( $link ): bool => is_array( $link ) && '' !== (string) ( $link['label'] ?? '' ) && '' !== (string) ( $link['url'] ?? '' )
) );
?>
<?php if ( [] !== $gg_links ) : ?>
<p style="margin:0 0 24px;text-align:center;font-size:14px;line-height:1.8;color:<?php echo esc_attr( $gg_muted ); ?>;">
	<?php foreach ( $gg_links as $gg_i => $gg_link_row ) : ?>
		<?php if ( $gg_i > 0 ) : ?>&nbsp;·&nbsp;<?php endif; ?>
		<a href="<?php echo esc_url( (string) $gg_link_row['url'] ); ?>" style="color:<?php echo esc_attr( $gg_link ); ?>;text-decoration:underline;"><?php echo esc_html( (string) $gg_link_row['label'] ); ?></a>
	<?php endforeach; ?>
</p>
<?php endif; ?>

<?php if ( '' !== $signoff ) : ?>
<p style="margin:0;color:<?php echo esc_attr( $gg_body_text ); ?>;font-size:<?php echo (int) $gg_font_size; ?>px;line-height:1.55;">
	<?php echo esc_html( $signoff ); ?>
</p>
<?php endif; ?>
