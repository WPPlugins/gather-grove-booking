<?php
/**
 * Bridge a Gather Grove plugin's UI to the studio's brand palette.
 *
 * @package GatherGrove\Core
 */

declare(strict_types=1);

namespace GatherGrove\Core\Brand;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the studio's brand overrides from the `gather_grove_style` WP
 * option (set in Booking → Settings → Brand) and emits them as inline
 * `:root { --gg-color-*: <value> }` CSS so every Gather Grove plugin
 * on the page feels like a sibling product.
 *
 * This is the canonical implementation (ADR 0001 payload 3). It replaces the
 * three former per-plugin copies in Forms, Notion Sync, and Companion — each
 * consumer now vendors this class and reads it as `GatherGrove\Core\Brand\StyleBridge`.
 *
 * Resolution cascade (highest priority first; canonical 4-tier per
 * `docs/ecosystem-conventions.md` §7):
 *
 *   1. **Booking's `gather_grove_style` option** — this class. Emits
 *      ONLY keys the studio has actually set, so unset values fall
 *      through to the lower tiers cleanly instead of clobbering them.
 *   2. **Elementor global** — `--e-global-color-*` referenced in
 *      `tokens.css`'s `var()` cascade. Picked up automatically when
 *      Elementor is active — on the FRONT END. In wp-admin nothing prints
 *      those variables, so {@see admin_vars()} reads the kit server-side
 *      through `ElementorGlobals::colors()` for the identity hues.
 *   3. **Plugin-shipped GG default** — the hardcoded earth-tones in
 *      each consumer's `tokens.css`.
 *   4. **Inline `var()` fallback** — defense-in-depth; rare.
 */
final class StyleBridge {

	/**
	 * WP option key written by Booking → Settings → Brand. The studio
	 * sets brand colors there; every plugin reads from this same key.
	 */
	private const BOOKING_OPTION = 'gather_grove_style';

	/**
	 * The wp-admin card/table ground. The substrate every admin accent is
	 * clamped against — a constant, because WP's admin chrome is light and
	 * is not the studio's to re-colour. {@see admin_vars()}.
	 */
	private const ADMIN_SURFACE = '#ffffff';

	/**
	 * The label the suite lays on an accent FILL — `--gg-color-text-inverse`,
	 * a warm off-white, NOT pure white.
	 *
	 * 🚨 Clamping against {@see ADMIN_SURFACE} alone was optimistic by a hair
	 * and shipped a real AA failure: Booking's "Create studio pages" button
	 * paints `#fefaf7` on the clamped accent and measured **4.47:1** while the
	 * guard believed it had bought 4.64. Because this is darker than white,
	 * clearing 4.5 against IT also clears 4.5 against white — so it is the
	 * correct single ground to clamp against for both roles the accent plays
	 * (accent-as-text on a card, inverse-as-text on an accent fill).
	 */
	private const ADMIN_ON_ACCENT = '#fefaf7';

	/**
	 * The rest of wp-admin's own chrome, used to RESET the substrate tokens on
	 * admin screens. {@see admin_vars()} for why resetting beats withholding.
	 */
	private const ADMIN_SURFACE_RAISED = '#f6f7f7';
	private const ADMIN_BACKGROUND     = '#f0f0f1';
	private const ADMIN_TEXT           = '#1d2327';
	private const ADMIN_TEXT_MUTED     = '#50575e';
	private const ADMIN_BORDER         = '#c3c4c7';

	/**
	 * GG's own forest primary — the accent an unbranded studio gets. Already
	 * clears 4.5:1 on white, so branded and unbranded take the same path.
	 */
	private const DEFAULT_PRIMARY = '#254032';

	/**
	 * Maps Booking-side option keys to our canonical categorized token
	 * names. Booking historically uses flat names (`primary`, `text_light`,
	 * etc.); we emit the categorized form (`color-primary`,
	 * `color-text-muted`) that our tokens.css defines.
	 *
	 * Only keys present in this map get emitted. New brand fields added
	 * in Booking land here as well.
	 *
	 * Note: Booking's `primary_dark` key is the SECONDARY brand color (its
	 * Brand-tab label is "Secondary"; it maps to the gg-brand-secondary
	 * Variable + drives the named palettes' secondary tone) — NOT a darker
	 * primary. So it maps to `color-secondary`. The darker `color-primary-strong`
	 * (used by admin chrome hover/active/dark accents) has no Booking field;
	 * {@see inline_css()} derives it from `primary` so it follows the brand
	 * palette instead of reverting to the hardcoded default.
	 *
	 * @var array<string, string>
	 */
	private const KEY_MAP = array(
		'primary'      => 'color-primary',
		'primary_dark' => 'color-secondary',
		'accent'       => 'color-accent',
		'background'   => 'color-background',
		'text'         => 'color-text',
		'text_light'   => 'color-text-muted',
		'border'       => 'color-border',
		'success'      => 'color-success',
		'error'        => 'color-error',
		'warning'      => 'color-warning',
	);

	/**
	 * The studio's explicit overrides only. Empty/missing keys are
	 * omitted on purpose — the cascade in tokens.css then falls through
	 * to Elementor globals or the GG default naturally.
	 *
	 * @return array<string, string> Booking key => hex value
	 */
	public function resolve_palette(): array {
		$stored = get_option( self::BOOKING_OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}

		$palette = array();
		foreach ( self::KEY_MAP as $booking_key => $_canonical ) {
			$value = isset( $stored[ $booking_key ] ) ? trim( wp_strip_all_tags( (string) $stored[ $booking_key ] ) ) : '';
			if ( '' === $value || ! self::is_safe_value( $value ) ) {
				continue;
			}
			$palette[ $booking_key ] = $value;
		}
		return $palette;
	}

	/**
	 * A stored value may only carry what a CSS colour token needs: hex,
	 * `rgb()`/`hsl()` functions, keywords, `var()`. Anything that could close
	 * the declaration or the `:root{}` block (`;`, `{`, `}`, `\`, a newline,
	 * a comment opener) drops the value so the cascade falls through to the
	 * next tier — defence in depth, since core is not the writer of this option.
	 */
	private static function is_safe_value( string $value ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9#(),.%\s-]+$/', $value ) && false === strpos( $value, '/*' );
	}

	/**
	 * The studio's `--gg-color-*` custom-property declarations WITHOUT a
	 * selector wrapper, e.g. `--gg-color-primary: #6e3f2e; --gg-color-secondary: …`.
	 * Returns `''` when the studio hasn't set anything.
	 *
	 * Use this when the declarations need to land somewhere other than a
	 * `:root` rule — e.g. an inline `style="…"` attribute on a Shadow-DOM host
	 * element, where inline custom properties override the shadow tree's own
	 * `:host` token defaults (so a bubble follows the studio palette).
	 * {@see inline_css()} wraps this in `:root { … }` for `wp_add_inline_style()`.
	 */
	public function inline_vars(): string {
		$palette = $this->resolve_palette();
		if ( array() === $palette ) {
			return '';
		}

		$rules = array();
		foreach ( $palette as $booking_key => $value ) {
			$canonical = self::KEY_MAP[ $booking_key ] ?? null;
			if ( null === $canonical ) {
				continue;
			}
			// Both the studio-set value and the canonical name are
			// trusted (one is admin-only, one is our constant); still
			// run the value through wp_strip_all_tags to be safe.
			$rules[] = sprintf(
				'--gg-%s: %s;',
				$canonical,
				wp_strip_all_tags( $value )
			);
		}

		// Derive a darker "primary-strong" from the studio's primary so the
		// components that use --gg-color-primary-strong (admin chrome hover /
		// active / dark accents) follow the chosen brand palette. Booking has no
		// dedicated primary-strong field, and tokens.css hardcodes it (no var
		// cascade), so without this the dark accents would stay the default
		// deep-forest green on a Stone / River / Hearth theme.
		if ( isset( $palette['primary'] ) ) {
			$strong = $this->darken( $palette['primary'] );
			if ( '' !== $strong ) {
				$rules[] = sprintf( '--gg-color-primary-strong: %s;', $strong );
			}
		}

		$rules = array_merge( $rules, $this->dark_surface_rules( $palette ) );

		return implode( ' ', $rules );
	}

	/**
	 * A dark page needs dark CARDS.
	 *
	 * 🚨 The bug this exists to prevent: a studio picks a near-black
	 * `background` and cream `text` in the Brand tab, and every card drawn on
	 * top stays `#ffffff` — so the account menu, the checkout inputs and the
	 * agreement box render cream-on-white and are literally unreadable.
	 *
	 * 🔑 `tokens.css` grew `--gg-brand-surface` / `-raised` / `-border` slots
	 * so the sheet CAN follow a brand, but **nothing writes them**: there is no
	 * `surface` field in Booking → Settings → Brand, and {@see KEY_MAP} has
	 * nothing to map. The seam alone therefore fixes nothing for the studio who
	 * hit this — only for a developer hand-writing CSS. So we derive it here,
	 * exactly as {@see inline_vars()} already derives `primary-strong` for the
	 * same reason (a token the studio needs and has no field to say).
	 *
	 * ⚠ Gated on a DARK background, so a light-brand site emits nothing new and
	 * stays byte-identical. Surfaces LIGHTEN off the page rather than darken:
	 * a raised card sits above a dark ground, so it moves toward the light.
	 *
	 * `border` and `text_light` DO have Brand-tab fields, so they are derived
	 * only when the studio left them empty — an explicit choice always wins.
	 *
	 * @param array<string, string> $palette Booking key => hex, set keys only.
	 * @return string[] Declarations, empty when the background is unset or light.
	 */
	private function dark_surface_rules( array $palette ): array {
		if ( ! isset( $palette['background'] ) || ! $this->is_dark( $palette['background'] ) ) {
			return array();
		}

		$background = $palette['background'];
		$rules      = array();

		// No Brand-tab field exists for either, so there is nothing to respect.
		$surfaces = array(
			'color-surface'        => 0.07,
			'color-surface-raised' => 0.12,
		);
		foreach ( $surfaces as $token => $amount ) {
			$shade = $this->lighten( $background, $amount );
			if ( '' !== $shade ) {
				$rules[] = sprintf( '--gg-%s: %s;', $token, $shade );
			}
		}

		// A fixed warm sand reads as a bright scratch once the page goes dark.
		if ( ! isset( $palette['border'] ) ) {
			$edge = $this->lighten( $background, 0.20 );
			if ( '' !== $edge ) {
				$rules[] = sprintf( '--gg-color-border: %s;', $edge );
				$strong  = $this->lighten( $background, 0.32 );
				if ( '' !== $strong ) {
					$rules[] = sprintf( '--gg-color-border-strong: %s;', $strong );
				}
			}
		}

		// Muted text is derived from the studio's own text colour rather than a
		// grey, so it stays in the brand's family; the default #6b675f against a
		// near-black page is roughly 2:1 and fails outright.
		if ( ! isset( $palette['text_light'] ) && isset( $palette['text'] ) ) {
			$muted = $this->mix( $palette['text'], $background, 0.40 );
			if ( '' !== $muted ) {
				$rules[] = sprintf( '--gg-color-text-muted: %s;', $muted );
			}
		}

		return $rules;
	}

	/**
	 * Booking keys whose tokens describe the **substrate** a UI is drawn on
	 * (the page, the cards, the body copy, the rules between them) rather than
	 * the studio's identity.
	 *
	 * 🚨 These are the keys that must NEVER reach wp-admin. See
	 * {@see admin_vars()} for the failure they caused.
	 */
	private const SUBSTRATE_KEYS = array( 'background', 'text', 'text_light', 'border' );

	/**
	 * The studio's brand, reduced to what is safe on **wp-admin's permanently
	 * light chrome**, plus the `--gg-admin-*` layer that admin CSS consumes.
	 *
	 * 🚨 The bug this exists to prevent (found on tribalvision.earth, the
	 * suite's first dark-brand studio, 2026-08-31): the shell used to emit
	 * {@see inline_css()} — the studio's FRONT-END palette — into wp-admin.
	 * A dark brand therefore set `--gg-color-text:#F2F1ED` and
	 * `--gg-color-surface:#363636` at `:root` on an admin page whose chrome is
	 * `#f0f0f1`, and `admin-chrome.css` consumed those tokens directly. Measured
	 * result: the page `<h1>` rendered at **1.01:1** (invisible) and every
	 * secondary button at **2.30:1** (it read as disabled).
	 *
	 * 🔑 wp-admin chrome is light and is not ours to re-theme, so the substrate
	 * is a CONSTANT here, not a brand value — {@see SUBSTRATE_KEYS} are dropped
	 * outright. Only identity hues cross the boundary, and each is first
	 * clamped by {@see ensure_contrast()} so a studio cannot brand itself into
	 * an unreadable admin no matter what it picks. "Beautiful by default"
	 * (Rob, 2026-08-31) means the default has to be the guarded one.
	 *
	 * ⚠ The identity tokens keep their `--gg-color-*` names as well as gaining
	 * `--gg-admin-*` aliases: sibling plugins' own admin CSS already reads
	 * `--gg-color-primary` on these screens, and silently dropping it would
	 * strip the studio's brand out of every sibling admin surface at once.
	 *
	 * @return string Declarations without a selector wrapper; '' when unset.
	 */
	public function admin_vars(): string {
		$palette = $this->resolve_palette();

		foreach ( self::SUBSTRATE_KEYS as $key ) {
			unset( $palette[ $key ] );
		}

		// 🔑 **Tier 2, read server-side.** On the front end the site's own
		// palette reaches the tokens through `var(--e-global-color-*)`, which
		// Elementor prints there. It prints nothing in wp-admin, and this
		// method computes `--gg-admin-accent` from the palette in hand — so a
		// studio with an Elementor kit and an empty Brand tab got Grove green
		// on every shell and Pulse screen while Booking's own stylesheet,
		// reading `--gg-color-primary` through a chain something else had
		// filled, showed their coral. The site palette fills only the keys the
		// Brand tab left unset; a set key still wins.
		$palette += $this->site_palette();

		// 🔑 RESET the substrate rather than merely withholding it.
		//
		// Withholding stops US leaking, but it cannot undo a leak someone else
		// already caused, and on a real site someone has: Companion's
		// TokensEnqueue inlines the full front-end palette on EVERY wp-admin
		// screen (`admin_enqueue_scripts`, unscoped), so `--gg-color-text` is
		// already cream at `:root` before any of our screens render. A consumer
		// that reads that token then still paints cream on WP's light chrome
		// even though this class was careful.
		//
		// Re-pointing the same names at WP's own admin values makes this
		// emission corrective instead of merely polite: any GG component
		// reading `--gg-color-*` on an admin screen gets a light-appropriate
		// value, whoever set it last. The names are the front-end ones ON
		// PURPOSE — those are what existing sibling admin CSS already reads.
		$rules = array(
			sprintf( '--gg-color-text: %s;', self::ADMIN_TEXT ),
			sprintf( '--gg-color-text-muted: %s;', self::ADMIN_TEXT_MUTED ),
			sprintf( '--gg-color-background: %s;', self::ADMIN_BACKGROUND ),
			sprintf( '--gg-color-surface: %s;', self::ADMIN_SURFACE ),
			sprintf( '--gg-color-surface-raised: %s;', self::ADMIN_SURFACE_RAISED ),
			sprintf( '--gg-color-border: %s;', self::ADMIN_BORDER ),
		);
		foreach ( $palette as $booking_key => $value ) {
			$canonical = self::KEY_MAP[ $booking_key ] ?? null;
			if ( null === $canonical ) {
				continue;
			}
			$safe = $this->ensure_contrast( $value, self::ADMIN_ON_ACCENT );
			if ( '' === $safe ) {
				continue;
			}
			$rules[] = sprintf( '--gg-%s: %s;', $canonical, $safe );
		}

		// The admin accent layer. Derived from the studio's primary when set,
		// else GG's own forest default — which is already dark enough to pass,
		// so an unbranded studio and a branded one take the identical path.
		$primary = isset( $palette['primary'] ) ? $palette['primary'] : self::DEFAULT_PRIMARY;
		$accent  = $this->ensure_contrast( $primary, self::ADMIN_ON_ACCENT );
		if ( '' === $accent ) {
			$accent = self::DEFAULT_PRIMARY;
		}

		// One token serves both roles: accent-as-text on white and white-as-text
		// on an accent fill are the SAME assertion — ratio( accent, #fff ) >= 4.5.
		$rules[] = sprintf( '--gg-admin-accent: %s;', $accent );
		$rules[] = sprintf( '--gg-color-primary-strong: %s;', $this->accent_strong( $accent ) );
		$rules[] = sprintf( '--gg-admin-accent-strong: %s;', $this->accent_strong( $accent ) );

		// Hover/selected grounds. Mixed hard toward white so they stay a light
		// tint of the brand — the accent above is guaranteed legible on white,
		// so it stays legible on a 90%-white tint of itself.
		$soft = $this->mix( $accent, self::ADMIN_SURFACE, 0.90 );
		if ( '' !== $soft ) {
			$rules[] = sprintf( '--gg-admin-accent-soft: %s;', $soft );
		}

		return implode( ' ', $rules );
	}

	/**
	 * {@see admin_vars()} wrapped in `:root { … }` for `wp_add_inline_style()`.
	 * Never returns '' — the admin accent layer is emitted even for a studio
	 * that has set no brand at all, because the guarded default is what makes
	 * the admin correct out of the box.
	 */
	public function admin_css(): string {
		// 🔑 `body.wp-admin`, NOT `:root`.
		//
		// At `:root` this block only wins by source order, and it loses that
		// race on a real site: Companion's TokensEnqueue emits the front-end
		// palette at `:root` from its own handle, and whichever prints last
		// takes the tokens it declares. Measured on prod with an earlier
		// `:root` version of this method: `--gg-admin-accent` landed (Companion
		// does not set it) while `--gg-color-text` stayed cream (Companion
		// does) — a half-applied fix, which is worse than an obvious one.
		//
		// (0,1,1) beats every `:root` (0,1,0) regardless of order. Custom
		// properties inherit, so everything inside <body> still resolves them;
		// wp-admin always carries this class. Same reasoning as the substrate
		// block in admin-chrome.css: this must WIN the race, not sit in it.
		return 'body.wp-admin { ' . $this->admin_vars() . ' }';
	}

	/**
	 * The site's own identity colours, for the keys the Brand tab left unset.
	 *
	 * Elementor's active kit today; the filter is the seam for a theme that
	 * carries a palette some other way, and for tests.
	 *
	 * @return array<string, string> Booking-shaped keys: primary, primary_dark, accent.
	 */
	private function site_palette(): array {
		$site   = array();
		$colors = class_exists( ElementorGlobals::class ) && method_exists( ElementorGlobals::class, 'colors' )
			? ElementorGlobals::colors()
			: array();

		foreach ( array( 'primary' => 'primary', 'secondary' => 'primary_dark', 'accent' => 'accent' ) as $kit_id => $booking_key ) {
			$value = isset( $colors[ $kit_id ] ) ? trim( (string) $colors[ $kit_id ] ) : '';

			if ( '' !== $value && self::is_safe_value( $value ) ) {
				$site[ $booking_key ] = $value;
			}
		}

		/**
		 * The site palette the admin cascade falls back to when the Brand tab
		 * is unset — tier 2 of ecosystem-conventions.md §7, in wp-admin.
		 *
		 * @param array<string, string> $site Booking-shaped keys (primary, primary_dark, accent) => colour.
		 */
		$site = apply_filters( 'gather_grove/brand/site_palette', $site );

		if ( ! is_array( $site ) ) {
			return array();
		}

		// ⚠ Identity keys only, whatever the filter returned. Substrate is
		// WP's on an admin screen and never the site's — see SUBSTRATE_KEYS.
		$out = array();

		foreach ( array( 'primary', 'primary_dark', 'accent' ) as $key ) {
			if ( isset( $site[ $key ] ) && is_string( $site[ $key ] ) && '' !== $site[ $key ] && self::is_safe_value( $site[ $key ] ) ) {
				$out[ $key ] = $site[ $key ];
			}
		}

		return $out;
	}

	/**
	 * The hover/active partner for an already-guarded accent: darker, so it
	 * reads as "more pressed", and re-clamped so darkening can never overshoot
	 * into something that fails against a light ground for a different reason.
	 */
	private function accent_strong( string $accent ): string {
		$strong = $this->darken( $accent, 0.78 );
		if ( '' === $strong ) {
			return $accent;
		}
		return $strong;
	}

	/**
	 * Darkens $hex until it clears $min against $against, and returns it.
	 *
	 * 🔑 This is the assertion the brand cascade never had. Everything else in
	 * this class is a *shade heuristic* — {@see darken()}, {@see lighten()},
	 * {@see mix()} all move a colour by a fixed amount and hope. That is why
	 * the suite looked correct on every light brand and inverted on the first
	 * dark one: nothing anywhere in core ever asked "is this pair legible?".
	 *
	 * Channel-scaling preserves hue, so a studio's teal stays a teal — it
	 * simply arrives dark enough to read. Gives up at 24 steps (~x0.92 each,
	 * i.e. down to ~13% of the original) and returns the darkest tried rather
	 * than '' so a caller always has something to paint.
	 *
	 * @param string $hex      Studio colour.
	 * @param string $against  Ground it will be seen against.
	 * @param float  $min      WCAG ratio to clear. 4.5 = AA body text.
	 * @return string Hex, or '' when $hex is unparseable.
	 */
	private function ensure_contrast( string $hex, string $against, float $min = 4.5 ): string {
		if ( null === $this->to_rgb( $hex ) || null === $this->to_rgb( $against ) ) {
			return '';
		}

		$candidate = $hex;
		for ( $i = 0; $i < 24; $i++ ) {
			if ( $this->contrast_ratio( $candidate, $against ) >= $min ) {
				return $candidate;
			}
			$darker = $this->darken( $candidate, 0.92 );
			if ( '' === $darker || $darker === $candidate ) {
				break;
			}
			$candidate = $darker;
		}

		return $candidate;
	}

	/**
	 * WCAG 2.x contrast ratio between two colours, 1.0–21.0.
	 *
	 * ⚠ Unlike {@see is_dark()}, this IS the real thing — per-channel gamma
	 * expansion and all — because it backs an accessibility assertion rather
	 * than the coarse "does this studio want a dark UI" question.
	 */
	private function contrast_ratio( string $a, string $b ): float {
		$la = $this->relative_luminance( $a );
		$lb = $this->relative_luminance( $b );
		if ( null === $la || null === $lb ) {
			return 0.0;
		}

		$light = max( $la, $lb );
		$dark  = min( $la, $lb );

		return ( $light + 0.05 ) / ( $dark + 0.05 );
	}

	/**
	 * WCAG relative luminance, or null when the hex is unparseable.
	 */
	private function relative_luminance( string $hex ): ?float {
		$rgb = $this->to_rgb( $hex );
		if ( null === $rgb ) {
			return null;
		}

		$channels = array();
		foreach ( $rgb as $value ) {
			$c          = $value / 255;
			$channels[] = $c <= 0.03928 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
		}

		return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
	}

	/**
	 * Inline `<style>` block ready for `wp_add_inline_style()`. Returns
	 * `''` when the studio hasn't set anything — caller can skip the
	 * add_inline_style call without checking.
	 */
	public function inline_css(): string {
		$vars = $this->inline_vars();
		if ( '' === $vars ) {
			return '';
		}
		return ':root { ' . $vars . ' }';
	}

	/**
	 * Returns a darker shade of a hex color (each RGB channel scaled by
	 * $factor). Used to derive --gg-color-primary-strong from the studio's
	 * primary. Returns '' if the input isn't a usable 3- or 6-digit hex (the
	 * value is admin-set + sanitized upstream, so this is defence in depth).
	 */
	private function darken( string $hex, float $factor = 0.72 ): string {
		$rgb = $this->to_rgb( $hex );
		if ( null === $rgb ) {
			return '';
		}

		return sprintf(
			'#%02x%02x%02x',
			min( 255, (int) round( $rgb[0] * $factor ) ),
			min( 255, (int) round( $rgb[1] * $factor ) ),
			min( 255, (int) round( $rgb[2] * $factor ) )
		);
	}

	/**
	 * Returns a lighter shade, each channel moved $amount of the way to white.
	 * Lightening a near-black this way keeps its hue (a forest-green page
	 * yields forest-tinted cards), which scaling channels up cannot do.
	 * Returns '' if the input isn't a usable 3- or 6-digit hex.
	 */
	private function lighten( string $hex, float $amount ): string {
		$rgb = $this->to_rgb( $hex );
		if ( null === $rgb ) {
			return '';
		}

		return sprintf(
			'#%02x%02x%02x',
			(int) round( $rgb[0] + ( 255 - $rgb[0] ) * $amount ),
			(int) round( $rgb[1] + ( 255 - $rgb[1] ) * $amount ),
			(int) round( $rgb[2] + ( 255 - $rgb[2] ) * $amount )
		);
	}

	/**
	 * Blends $hex toward $toward by $weight (0 = all $hex, 1 = all $toward).
	 * Returns '' if either input isn't a usable 3- or 6-digit hex.
	 */
	private function mix( string $hex, string $toward, float $weight ): string {
		$from = $this->to_rgb( $hex );
		$to   = $this->to_rgb( $toward );
		if ( null === $from || null === $to ) {
			return '';
		}

		return sprintf(
			'#%02x%02x%02x',
			(int) round( $from[0] + ( $to[0] - $from[0] ) * $weight ),
			(int) round( $from[1] + ( $to[1] - $from[1] ) * $weight ),
			(int) round( $from[2] + ( $to[2] - $from[2] ) * $weight )
		);
	}

	/**
	 * Whether a colour is dark enough that content drawn on it must invert.
	 *
	 * Rec. 709 luma against a 0.5 midpoint — green weighted heaviest because
	 * the eye is. Deliberately NOT full WCAG relative luminance (which needs
	 * per-channel gamma expansion): this decides "does this studio want a dark
	 * UI", a coarse question, not a contrast-ratio assertion.
	 *
	 * An unparseable hex is treated as NOT dark, so a malformed value can never
	 * flip a light site into deriving dark cards.
	 */
	private function is_dark( string $hex ): bool {
		$rgb = $this->to_rgb( $hex );
		if ( null === $rgb ) {
			return false;
		}

		$luma = ( 0.2126 * $rgb[0] + 0.7152 * $rgb[1] + 0.0722 * $rgb[2] ) / 255;

		return $luma < 0.5;
	}

	/**
	 * Parses a 3- or 6-digit hex (with or without `#`) into [r, g, b], or null
	 * when it isn't one. The single parse every colour helper here shares.
	 *
	 * @return array{0:int,1:int,2:int}|null
	 */
	private function to_rgb( string $hex ): ?array {
		$hex = ltrim( trim( $hex ), '#' );

		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}

		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return null;
		}

		return array(
			(int) hexdec( substr( $hex, 0, 2 ) ),
			(int) hexdec( substr( $hex, 2, 2 ) ),
			(int) hexdec( substr( $hex, 4, 2 ) ),
		);
	}
}
