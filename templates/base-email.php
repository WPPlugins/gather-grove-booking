<?php
/**
 * Base HTML email wrapper.
 *
 * Variables available in scope:
 *   string $subject      Email subject line (used in <title> and preview text).
 *   string $content      Pre-rendered inner HTML — output via wp_kses_post().
 *   string $studio_name  Studio name from SettingsManager branding.studio_name.
 */

defined( 'ABSPATH' ) || exit;

$studio_name = isset( $studio_name ) ? $studio_name : (string) get_bloginfo( 'name' );
$subject     = isset( $subject ) ? $subject : '';
$content     = isset( $content ) ? $content : '';
?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( (string) get_locale() ); ?>">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<meta http-equiv="X-UA-Compatible" content="IE=edge">
	<title><?php echo esc_html( $subject ); ?></title>
	<?php
	/*
	 * Dark-mode handling. Without this the layout is unreadable in Gmail's
	 * dark theme: the client inverts the light card backgrounds but leaves
	 * the inline `color:` declarations alone, so #2c2c2c body text and the
	 * white-on-green button both land dark-on-dark.
	 *
	 * Two halves, and both are needed:
	 *   1. The color-scheme meta pair — Apple Mail / iOS Mail / Outlook.com
	 *      honour it and skip their own inversion entirely.
	 *   2. The prefers-color-scheme block below — for clients that invert
	 *      regardless (Gmail). Rather than fight the inversion we restate
	 *      every surface + text colour explicitly so the result is a
	 *      deliberate dark palette instead of whatever the client guesses.
	 *
	 * The hooks are classes, NOT element selectors — every colour that
	 * matters still ships as an inline style for the clients that strip
	 * <style> (rule 54: no CSS vars, flat hex only).
	 */
	?>
	<meta name="color-scheme" content="light dark">
	<meta name="supported-color-schemes" content="light dark">
	<style>
		:root {
			color-scheme: light dark;
			supported-color-schemes: light dark;
		}

		@media ( prefers-color-scheme: dark ) {
			.gg-email-bg      { background-color: #1c1c1a !important; }
			.gg-email-card    { background-color: #262623 !important; }
			.gg-email-header  { background-color: #3d6749 !important; }
			.gg-email-heading { color: #ffffff !important; }
			.gg-email-body    { color: #e6e4df !important; }
			.gg-email-body a  { color: #8ec89b !important; }
			.gg-email-rule    { border-top-color: #3a3a36 !important; }
			.gg-email-footer  { background-color: #201f1d !important; color: #9c9a94 !important; }

			/*
			 * The CTA is the one element a studio can recolour (Email
			 * Settings → button_bg_color), so we can't restate its brand
			 * colour here without overriding their choice. Instead pin only
			 * the label to white — the studio's button colour is already a
			 * saturated fill that reads fine on a dark card, and white-on-fill
			 * is what breaks when the client darkens the text.
			 */
			a.gg-email-btn,
			a.gg-email-btn * { color: #ffffff !important; }
		}
	</style>
	<!--[if mso]>
	<noscript><xml><o:OfficeDocumentSettings>
		<o:PixelsPerInch>96</o:PixelsPerInch>
	</o:OfficeDocumentSettings></xml></noscript>
	<![endif]-->
</head>
<body class="gg-email-bg" style="margin:0;padding:0;background-color:#f5f0e8;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">

	<!-- Preview text: hidden in email client body, shown in inbox snippet -->
	<div style="display:none;max-height:0;overflow:hidden;color:#f5f0e8;font-size:1px;line-height:1px;">
		<?php echo esc_html( $subject ); ?>
		&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;&nbsp;&#8203;
	</div>

	<!-- Outer wrapper -->
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"
		class="gg-email-bg" style="background-color:#f5f0e8;">
		<tr>
			<td align="center" style="padding:32px 16px;">

				<!-- Card: max-width 600px -->
				<table role="presentation" cellpadding="0" cellspacing="0" border="0"
					class="gg-email-card"
					style="width:100%;max-width:600px;background-color:#ffffff;border-radius:8px;overflow:hidden;">

					<!-- ── Header ── -->
					<tr>
						<td class="gg-email-header" style="background-color:#4a7c59;padding:28px 40px;text-align:center;">
							<?php
							$logo_id  = absint( \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'branding.studio_logo_id', 0 ) );
							$logo_url = $logo_id ? wp_get_attachment_image_url( $logo_id, 'medium' ) : '';
							?>
							<?php if ( $logo_url ) : ?>
							<img src="<?php echo esc_url( $logo_url ); ?>"
								alt="<?php echo esc_attr( $studio_name ); ?>"
								style="max-height:80px;max-width:300px;display:inline-block;">
							<?php else : ?>
							<p class="gg-email-heading" style="margin:0;font-size:20px;font-weight:700;color:#ffffff;letter-spacing:-0.2px;line-height:1.3;">
								<?php echo esc_html( $studio_name ); ?>
							</p>
							<?php endif; ?>
						</td>
					</tr>

					<!-- ── Body ── -->
					<tr>
						<td class="gg-email-body" style="padding:40px;color:#2c2c2c;font-size:16px;line-height:1.7;">
							<?php echo wp_kses_post( $content ); ?>
						</td>
					</tr>

					<!-- ── Divider ── -->
					<tr>
						<td style="padding:0 40px;">
							<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
								<tr>
									<td class="gg-email-rule" style="border-top:1px solid #e8e3db;font-size:0;line-height:0;">&nbsp;</td>
								</tr>
							</table>
						</td>
					</tr>

					<!-- ── Footer ── -->
					<tr>
						<td class="gg-email-footer" style="padding:24px 40px;background-color:#faf8f4;font-size:12px;color:#888888;line-height:1.6;text-align:center;">
							<p style="margin:0 0 6px;">
								<?php
								printf(
									/* translators: %s: studio name */
									esc_html__( 'You are receiving this email because you have a booking with %s.', 'gather-grove-booking' ),
									esc_html( $studio_name )
								);
								?>
							</p>
							<p style="margin:0;">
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
