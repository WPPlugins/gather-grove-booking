<?php
/**
 * Shared HTML email wrapper — rendered by {@see GatherGrove\Core\Email\Layout::render()}.
 *
 * Variables in scope (set by Layout::render):
 *   string                    $content         Pre-rendered inner HTML (output via wp_kses_post()).
 *   array<string, string|int> $styles          Resolved style bag (see Email\Styles).
 *   string                    $subject         Subject line (<title> + preview text).
 *   string                    $studio_name     Studio name for header/footer.
 *   string                    $footer_fallback Caller's footer line when no custom footer_text.
 *
 * @package GatherGrove\Core
 */

defined( 'ABSPATH' ) || exit;

// Resolve each consumed style with a safe fallback in case $styles arrives partial.
$header_bg         = (string) ( $styles['header_bg_color'] ?? '#254032' );
$header_text       = (string) ( $styles['header_text_color'] ?? '#ffffff' );
$body_bg           = (string) ( $styles['body_bg_color'] ?? '#fefaf7' );
$body_text         = (string) ( $styles['body_text_color'] ?? '#2c2a26' );
$footer_bg_color   = (string) ( $styles['footer_bg_color'] ?? '#fefaf7' );
$footer_text_color = (string) ( $styles['footer_text_color'] ?? '#6b675f' );
$font_family       = (string) ( $styles['font_family'] ?? 'Verdana, Geneva, sans-serif' );
$base_font_size    = absint( $styles['base_font_size'] ?? 15 );
$footer_text       = (string) ( $styles['footer_text'] ?? '' );
$logo_url          = (string) ( $styles['studio_logo_url'] ?? '' );

$locale = function_exists( 'get_locale' ) ? (string) get_locale() : 'en-US';
?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( $locale ); ?>">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<meta http-equiv="X-UA-Compatible" content="IE=edge">
	<title><?php echo esc_html( $subject ); ?></title>
	<!--[if mso]>
	<noscript><xml><o:OfficeDocumentSettings>
		<o:PixelsPerInch>96</o:PixelsPerInch>
	</o:OfficeDocumentSettings></xml></noscript>
	<![endif]-->
</head>
<body style="margin:0;padding:0;background-color:<?php echo esc_attr( $body_bg ); ?>;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;font-family:<?php echo esc_attr( $font_family ); ?>;">

	<!-- Preview text: hidden in email client body, shown in inbox snippet -->
	<div style="display:none;max-height:0;overflow:hidden;color:<?php echo esc_attr( $body_bg ); ?>;font-size:1px;line-height:1px;">
		<?php echo esc_html( $subject ); ?>
		&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;
	</div>

	<!-- Outer wrapper -->
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
		style="background-color:<?php echo esc_attr( $body_bg ); ?>;">
		<tr>
			<td align="center" style="padding:32px 16px;">

				<!-- Card: max-width 600px -->
				<table role="presentation" cellpadding="0" cellspacing="0" border="0"
					style="width:100%;max-width:600px;background-color:#ffffff;border-radius:8px;overflow:hidden;">

					<!-- ── Header ── -->
					<tr>
						<td style="background-color:<?php echo esc_attr( $header_bg ); ?>;padding:28px 40px;text-align:center;">
							<?php if ( '' !== $logo_url ) : ?>
							<img src="<?php echo esc_url( $logo_url ); ?>"
								alt="<?php echo esc_attr( $studio_name ); ?>"
								style="max-height:80px;max-width:300px;display:inline-block;">
							<?php else : ?>
							<p style="margin:0;font-size:20px;font-weight:700;color:<?php echo esc_attr( $header_text ); ?>;letter-spacing:-0.2px;line-height:1.3;">
								<?php echo esc_html( $studio_name ); ?>
							</p>
							<?php endif; ?>
						</td>
					</tr>

					<!-- ── Body ── -->
					<tr>
						<td style="padding:40px;color:<?php echo esc_attr( $body_text ); ?>;font-size:<?php echo esc_attr( (string) $base_font_size ); ?>px;line-height:1.7;font-family:<?php echo esc_attr( $font_family ); ?>;">
							<?php echo wp_kses_post( $content ); ?>
						</td>
					</tr>

					<!-- ── Divider ── -->
					<tr>
						<td style="padding:0 40px;">
							<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
								<tr>
									<td style="border-top:1px solid #e8e3db;font-size:0;line-height:0;">&nbsp;</td>
								</tr>
							</table>
						</td>
					</tr>

					<!-- ── Footer ── -->
					<tr>
						<td style="padding:24px 40px;background-color:<?php echo esc_attr( $footer_bg_color ); ?>;font-size:12px;color:<?php echo esc_attr( $footer_text_color ); ?>;line-height:1.6;text-align:center;font-family:<?php echo esc_attr( $font_family ); ?>;">
							<p style="margin:0 0 6px;color:<?php echo esc_attr( $footer_text_color ); ?>;">
								<?php
								if ( '' !== $footer_text ) {
									echo wp_kses_post( $footer_text );
								} elseif ( '' !== $footer_fallback ) {
									echo wp_kses_post( $footer_fallback );
								} else {
									printf(
										/* translators: %s: studio name */
										esc_html__( 'You are receiving this email from %s.', 'gather-grove-core' ),
										esc_html( $studio_name )
									);
								}
								?>
							</p>
							<p style="margin:0;color:<?php echo esc_attr( $footer_text_color ); ?>;">
								&copy; <?php echo esc_html( (string) gmdate( 'Y' ) ); ?>
								<?php echo esc_html( $studio_name ); ?>
							</p>
						</td>
					</tr>

				</table>
				<!-- /Card -->

			</td>
		</tr>
	</table>

</body>
</html>
