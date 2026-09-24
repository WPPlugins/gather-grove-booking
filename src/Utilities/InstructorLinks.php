<?php
/**
 * InstructorLinks — canonical reader + sanitizer for an instructor's external
 * links (personal site, social profiles, portfolio, etc.).
 *
 * Stored on the `gg_instructor_links` post meta as a JSON array of
 * `{ "label": string, "url": string }` rows. This is the multi-link companion
 * to the legacy single `gg_instructor_url` (kept for back-compat) — instructors
 * (and admins) add as many links as they like, surfaced as clickable pills on
 * the Instructor Profile widget.
 *
 * One helper so the admin metabox, the dashboard self-edit REST, and the
 * display widget all read + clean links the same way (mirrors the rule-34/35
 * "one writer / one reader" discipline).
 *
 * @package GatherGrove\Booking\Utilities
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class InstructorLinks {

	/** Hard cap on stored links — generous, just an abuse backstop. */
	public const MAX_LINKS = 20;

	/**
	 * Returns an instructor's links as a clean list of `{ label, url }` rows.
	 * Only rows with a non-empty URL are returned; the label falls back to the
	 * URL's host when blank so a pill always has readable text.
	 *
	 * @return array<int, array{label: string, url: string}>
	 */
	public static function get( int $post_id ): array {
		$raw = get_post_meta( $post_id, 'gg_instructor_links', true );

		$rows = [];
		if ( is_array( $raw ) ) {
			$rows = $raw;
		} elseif ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				$rows = $decoded;
			}
		}

		$out = [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$url = esc_url_raw( (string) ( $row['url'] ?? '' ) );
			if ( '' === $url ) {
				continue;
			}
			$label = sanitize_text_field( (string) ( $row['label'] ?? '' ) );
			if ( '' === $label ) {
				$label = self::host_label( $url );
			}
			$out[] = [ 'label' => $label, 'url' => $url ];
		}

		return $out;
	}

	/**
	 * Sanitizes a posted/submitted set of link rows into the canonical shape,
	 * ready for `wp_json_encode( , JSON_UNESCAPED_UNICODE )` + `update_post_meta()`. Drops rows with an
	 * empty URL, trims to MAX_LINKS. Accepts either a list of row arrays or a
	 * pair of parallel `labels[]` / `urls[]` arrays (whichever the form sends).
	 *
	 * @param mixed $rows  Array of `{label,url}` rows.
	 * @return array<int, array{label: string, url: string}>
	 */
	public static function sanitize( $rows ): array {
		if ( ! is_array( $rows ) ) {
			return [];
		}

		$out = [];
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$url = esc_url_raw( trim( (string) ( $row['url'] ?? '' ) ) );
			if ( '' === $url ) {
				continue;
			}
			$out[] = [
				'label' => sanitize_text_field( (string) ( $row['label'] ?? '' ) ),
				'url'   => $url,
			];
			if ( count( $out ) >= self::MAX_LINKS ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * Derives a readable label from a URL's host (e.g. "instagram.com/x" →
	 * "instagram.com"). Falls back to the raw URL if it can't be parsed.
	 */
	private static function host_label( string $url ): string {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		if ( '' === $host ) {
			return $url;
		}
		return preg_replace( '/^www\./', '', $host );
	}
}
