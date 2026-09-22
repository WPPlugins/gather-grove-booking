<?php
/**
 * Branded HTML wrapper for Gather Grove transactional emails.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Email;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the shared HTML email shell (header + logo, white card body, footer)
 * around a plugin's pre-rendered inner content. The single wrapper every GG
 * plugin's transactional emails use, so a studio that styled their Booking
 * emails gets identically-branded emails everywhere.
 *
 * The wrapper consumes a SUBSET of the {@see Styles} bag — header / body /
 * footer colours, the font family + base size, the footer text, and the runtime
 * studio logo URL. The card-body, link, and button colours live in the bag for
 * the inner CONTENT templates, not the chrome here.
 */
final class Layout {

	/**
	 * Builds the full HTML email document.
	 *
	 * @param string                    $content Pre-rendered inner HTML (output via wp_kses_post()).
	 * @param array<string, string|int> $styles  A resolved {@see Styles} bag (every key present).
	 * @param array{
	 *     subject?: string,
	 *     studio_name?: string,
	 *     footer_fallback?: string
	 * } $context {
	 *     @type string $subject         Subject line (used in <title> + preview text). Default ''.
	 *     @type string $studio_name     Studio name for the header/footer. Default get_bloginfo('name').
	 *     @type string $footer_fallback Footer line shown when the studio set no custom `footer_text`.
	 *                                   Each plugin passes its own (already i18n'd, in its text domain);
	 *                                   if empty, core uses a neutral "You're receiving this email from X."
	 * }
	 *
	 * @return string The complete HTML email.
	 */
	public static function render( string $content, array $styles, array $context = array() ): string {
		$subject     = (string) ( $context['subject'] ?? '' );
		$studio_name = (string) ( $context['studio_name'] ?? '' );
		if ( '' === $studio_name && function_exists( 'get_bloginfo' ) ) {
			$studio_name = (string) get_bloginfo( 'name' );
		}
		$footer_fallback = (string) ( $context['footer_fallback'] ?? '' );

		ob_start();
		include __DIR__ . '/templates/email-layout.php';
		return (string) ob_get_clean();
	}
}
