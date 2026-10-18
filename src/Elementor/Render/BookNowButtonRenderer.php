<?php
/**
 * Renderer for the Book Now button (`.gg-booking-book-now-*` markup).
 *
 * Extracted from BookNowButtonWidget per core ADR 0015 ("Elementor V4
 * widgets: prepare now, port later"): the widget keeps its controls, its
 * wrapper, and the Elementor-only concerns (edit-mode detection, preview
 * state, modal-runtime enqueue); everything that turns plain settings into
 * the button lives here, so a future atomic widget, a Companion ability, or
 * an MCP widget map can drive the same output from the same settings.
 *
 * Three steps, kept apart so the markup is testable without WordPress:
 *   1. live_view() / sample_view() resolve settings (+ the class and session
 *      rows) into a flat view array;
 *   2. markup() turns a view into HTML — pure, escaping only;
 *   3. the caller wraps it and runs it through WidgetKses.
 *
 * The live render and the editor sample share markup(), which is what keeps
 * the placeholder mirroring the live render exactly (rule 117).
 *
 * All methods static; never instantiated.
 *
 * @package GatherGrove\Booking\Elementor\Render
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\Render;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Elementor\Support\BookHref;

defined( 'ABSPATH' ) || exit;

final class BookNowButtonRenderer {

	/** Valid class-name positions; anything else falls back to the first. */
	public const POSITIONS = array( 'above', 'below', 'inside' );

	/**
	 * JSON Schema for the content settings this renderer reads.
	 *
	 * Style controls are deliberately absent — they are CSS on the classes
	 * below, not inputs. So are the palette and Book-button-behaviour
	 * settings, which the widget's Kit traits own. Elementor stores selects as
	 * numeric strings, so the id fields accept either type; the renderer
	 * coerces with absint().
	 *
	 * @return array<string, mixed>
	 */
	public static function settings_schema(): array {
		return array(
			'$schema'              => 'https://json-schema.org/draft/2020-12/schema',
			'type'                 => 'object',
			'additionalProperties' => true,
			'properties'           => array(
				'class_id'               => array(
					'type'        => array( 'integer', 'string' ),
					'description' => 'Published ggrove_class post ID the button books. 0 = none picked.',
					'default'     => '0',
				),
				'session_id'             => array(
					'type'        => array( 'integer', 'string' ),
					'description' => 'Pins the button to one upcoming session (overrides class_id). 0 = next upcoming session of the class.',
					'default'     => '0',
				),
				'button_text'            => array(
					'type'        => 'string',
					'description' => 'Button label. Blank = "Book Now".',
				),
				'unavailable_text'       => array(
					'type'        => 'string',
					'description' => 'Label on the disabled button when the class has no upcoming sessions. Blank = "No Upcoming Sessions".',
				),
				'link_target'            => array(
					'type'    => 'string',
					'enum'    => array( '_self', '_blank' ),
					'default' => '_self',
				),
				'show_class_name'        => array(
					'type'        => 'string',
					'enum'        => array( 'yes', 'no', '' ),
					'description' => 'Show the class title (plus the session date when session_id is set).',
					'default'     => 'no',
				),
				'class_name_position'    => array(
					'type'    => 'string',
					'enum'    => self::POSITIONS,
					'default' => 'above',
				),
				'book_button_behavior'   => array(
					'type'        => 'string',
					'enum'        => array( 'modal', 'navigate' ),
					'description' => 'modal opens the booking form in a popup (and needs no booking page); navigate goes to the booking page.',
					'default'     => 'modal',
				),
				'use_custom_booking_url' => array(
					'type'        => 'string',
					'enum'        => array( 'yes', '' ),
					'description' => 'Use booking_page_url instead of the site-wide booking page.',
					'default'     => '',
				),
				'booking_page_url'       => array(
					'type'       => 'object',
					'properties' => array(
						'url' => array( 'type' => 'string' ),
					),
				),
			),
		);
	}

	/**
	 * Resolves the live button, or null when there is nothing to book — no
	 * class picked, or the class isn't a published ggrove_class. The caller
	 * decides what null means (the editor shows sample_view(); the front end
	 * shows nothing).
	 *
	 * @param array<string, mixed> $settings Widget settings.
	 * @return array<string, mixed>|null View for markup().
	 */
	public static function live_view( array $settings ): ?array {
		$texts           = self::texts( $settings );
		$show_class_name = 'yes' === ( $settings['show_class_name'] ?? 'no' );

		// Explicit session picker wins over class_id. When it resolves, we also
		// pull class_id from the session row so the label matches.
		$class_id               = absint( $settings['class_id'] ?? 0 );
		$explicit_session_id    = absint( $settings['session_id'] ?? 0 );
		$effective_session_id   = 0;
		$effective_session_uuid = '';
		$explicit_session_when  = '';

		if ( $explicit_session_id > 0 ) {
			$session_row = self::fetch_upcoming_session( $explicit_session_id );
			if ( $session_row ) {
				$effective_session_id   = (int) $session_row->id;
				$effective_session_uuid = (string) ( $session_row->uuid ?? '' );
				$class_id               = (int) $session_row->class_id;
				$explicit_session_when  = self::format_session_datetime_short( (string) $session_row->start_datetime );
			}
		}

		if ( $class_id <= 0 ) {
			return null;
		}

		$class_post = get_post( $class_id );
		if ( ! $class_post || 'ggrove_class' !== $class_post->post_type || 'publish' !== $class_post->post_status ) {
			return null;
		}

		if ( 0 === $effective_session_id ) {
			$next_row = self::next_session( $class_id );
			if ( $next_row ) {
				$effective_session_id   = (int) $next_row->id;
				$effective_session_uuid = (string) ( $next_row->uuid ?? '' );
			}
		}

		// Prefer uuid for the URL handle (Session D alignment); fall back to
		// int id for any session row that pre-dates the uuid backfill.
		$session_handle = '' !== $effective_session_uuid ? $effective_session_uuid : $effective_session_id;

		// booking#281: in modal mode the button needs no booking page — the
		// interceptor reads session_id off the href. See BookHref.
		$booking_url = BookHref::base(
			self::booking_page_url( $settings ),
			'modal' === ( $settings['book_button_behavior'] ?? 'modal' ),
			$class_id
		);
		$has_link    = '' !== $booking_url && $effective_session_id > 0;

		// When the user picked a specific session, append its date/time so
		// visitors know exactly what they're booking.
		$class_label = get_the_title( $class_post );
		if ( $show_class_name && '' !== $explicit_session_when ) {
			$class_label .= ' — ' . $explicit_session_when;
		}

		return array(
			'sample'          => false,
			'enabled'         => $has_link,
			'href'            => $has_link ? add_query_arg( 'session_id', $session_handle, $booking_url ) : '',
			'target'          => self::target( $settings ),
			'label'           => $has_link ? $texts['button'] : $texts['unavailable'],
			'disabled_title'  => '' === $booking_url
				? __( 'Booking page not configured', 'gather-grove-booking' )
				: $texts['unavailable'],
			'show_class_name' => $show_class_name,
			'position'        => self::position( $settings ),
			'class_label'     => $class_label,
		);
	}

	/**
	 * Editor-only sample, rendered when no bookable class is picked so the
	 * studio can style the button without configuring a real session first.
	 *
	 * @param array<string, mixed> $settings Widget settings.
	 * @param string               $state    Editor preview state; 'disabled'
	 *                                       shows the no-upcoming-sessions
	 *                                       button, anything else the active one.
	 * @return array<string, mixed> View for markup().
	 */
	public static function sample_view( array $settings, string $state ): array {
		$texts   = self::texts( $settings );
		$enabled = 'disabled' !== $state;

		return array(
			'sample'          => true,
			'enabled'         => $enabled,
			'href'            => '#',
			'target'          => self::target( $settings ),
			'label'           => $enabled ? $texts['button'] : $texts['unavailable'],
			'disabled_title'  => '',
			'show_class_name' => 'yes' === ( $settings['show_class_name'] ?? 'no' ),
			'position'        => self::position( $settings ),
			'class_label'     => __( 'Sunrise Vinyasa — Mon · 7:00 AM', 'gather-grove-booking' ),
		);
	}

	/**
	 * Turns a view into the button markup (class name + button). Pure: no
	 * WordPress beyond the esc_* functions. Not wrapped — the caller owns
	 * `.gg-booking-widget-inner` and the kses pass.
	 *
	 * @param array<string, mixed> $view       From live_view() or sample_view().
	 * @param string               $modal_attr Book-button modal data-attribute
	 *                                         (live link only; '' → none).
	 */
	public static function markup( array $view, string $modal_attr = '' ): string {
		$show        = (bool) $view['show_class_name'];
		$position    = (string) $view['position'];
		$class_label = (string) $view['class_label'];
		$sample      = (bool) $view['sample'];
		$target      = (string) $view['target'];

		$class_name = static function ( string $pos ) use ( $show, $position, $class_label ): string {
			if ( ! $show || $pos !== $position ) {
				return '';
			}
			return sprintf(
				'<div class="gg-booking-book-now__class-name gg-booking-book-now__class-name--%1$s">%2$s</div>',
				esc_attr( $pos ),
				esc_html( $class_label )
			);
		};

		$inner = '';
		if ( $show && 'inside' === $position ) {
			$inner .= '<span class="gg-booking-book-now__class-name gg-booking-book-now__class-name--inside">' . esc_html( $class_label ) . '</span>';
		}
		$inner .= '<span class="gg-booking-book-now__label">' . esc_html( (string) $view['label'] ) . '</span>';

		if ( ! $view['enabled'] ) {
			$button = $sample
				? sprintf(
					'<button type="button" class="gg-booking-btn gg-booking-book-now-button gg-booking-book-now-button--disabled gg-booking-book-now-button--editor-sample" disabled>%1$s</button>',
					$inner
				)
				: sprintf(
					'<button type="button" class="gg-booking-btn gg-booking-book-now-button gg-booking-book-now-button--disabled" disabled title="%1$s">%2$s</button>',
					esc_attr( (string) $view['disabled_title'] ),
					$inner
				);
		} elseif ( $sample ) {
			// A no-op anchor so the hover/link styling targets preview.
			$button = sprintf(
				'<a href="#" class="gg-booking-btn gg-booking-btn--primary gg-booking-book-now-button gg-booking-book-now-button--editor-sample" aria-disabled="true" target="%1$s">%2$s</a>',
				esc_attr( $target ),
				$inner
			);
		} else {
			$button = sprintf(
				'<a href="%1$s" class="gg-booking-btn gg-booking-btn--primary gg-booking-book-now-button" target="%2$s"%3$s%5$s>%4$s</a>',
				esc_url( (string) $view['href'] ),
				esc_attr( $target ),
				'_blank' === $target ? ' rel="noopener noreferrer"' : '',
				$inner,
				$modal_attr
			);
		}

		return $class_name( 'above' ) . $button . $class_name( 'below' );
	}

	/**
	 * Button and unavailable labels, falling back to the defaults when blank.
	 *
	 * @param array<string, mixed> $settings Widget settings.
	 * @return array{button: string, unavailable: string}
	 */
	public static function texts( array $settings ): array {
		$button      = trim( (string) ( $settings['button_text'] ?? '' ) );
		$unavailable = trim( (string) ( $settings['unavailable_text'] ?? '' ) );

		return array(
			'button'      => '' !== $button ? (string) $settings['button_text'] : __( 'Book Now', 'gather-grove-booking' ),
			'unavailable' => '' !== $unavailable ? (string) $settings['unavailable_text'] : __( 'No Upcoming Sessions', 'gather-grove-booking' ),
		);
	}

	/**
	 * The class-name position, falling back to 'above' for unknown values.
	 *
	 * @param array<string, mixed> $settings Widget settings.
	 */
	public static function position( array $settings ): string {
		$raw = (string) ( $settings['class_name_position'] ?? 'above' );
		return in_array( $raw, self::POSITIONS, true ) ? $raw : self::POSITIONS[0];
	}

	/**
	 * The link target: '_blank' or '_self'.
	 *
	 * @param array<string, mixed> $settings Widget settings.
	 */
	public static function target( array $settings ): string {
		return '_blank' === ( $settings['link_target'] ?? '_self' ) ? '_blank' : '_self';
	}

	/**
	 * Resolves the URL of the page that hosts the booking form.
	 *
	 * Widget setting (only when use_custom_booking_url is on) → Settings →
	 * General → Booking Page URL → booking.booking_page_id → ''.
	 *
	 * @param array<string, mixed> $settings Widget settings.
	 */
	public static function booking_page_url( array $settings ): string {
		// v0.7.30: widget custom URL only applies when 'use_custom_booking_url'
		// switcher is on. Default OFF so changing the global Settings →
		// General → Booking Page URL propagates here automatically.
		if ( 'yes' === ( $settings['use_custom_booking_url'] ?? '' ) ) {
			$widget_url = isset( $settings['booking_page_url']['url'] )
				? trim( (string) $settings['booking_page_url']['url'] )
				: '';

			if ( '' !== $widget_url ) {
				return $widget_url;
			}
		}

		$global_url = trim( (string) SettingsManager::get( 'general.booking_page_url', '' ) );
		if ( '' !== $global_url ) {
			return $global_url;
		}

		$page_id = (int) SettingsManager::get( 'booking.booking_page_id', 0 );
		if ( $page_id > 0 ) {
			$url = get_permalink( $page_id );
			if ( $url ) {
				return (string) $url;
			}
		}

		return '';
	}

	/**
	 * "<date> · <time>" in the site timezone, or '' when the value won't parse.
	 */
	public static function format_session_datetime_short( string $start_datetime_utc ): string {
		try {
			$dt    = DateTimeHelper::from_db( $start_datetime_utc );
			$local = DateTimeHelper::to_local( $dt, DateTimeHelper::get_site_timezone() );
		} catch ( \Throwable $e ) {
			return '';
		}

		$date_format = (string) get_option( 'date_format', 'M j' );
		$time_format = (string) get_option( 'time_format', 'g:i a' );

		return DateTimeHelper::wp_format( $local, $date_format . ' · ' . $time_format );
	}

	/**
	 * Loads a specific upcoming session row, or null if it's past / cancelled / missing.
	 */
	private static function fetch_upcoming_session( int $session_id ): ?object {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, uuid, class_id, start_datetime FROM %i
					WHERE id = %d AND status = %s AND start_datetime > %s LIMIT 1',
				DbTables::sessions(),
				$session_id,
				'scheduled',
				current_time( 'mysql', true )
			)
		);

		return $row instanceof \stdClass ? $row : null;
	}

	/**
	 * Next scheduled session for a class. Returns the row so callers get both
	 * the int id and the uuid handle in one query; null when none is upcoming.
	 */
	private static function next_session( int $class_id ): ?object {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT id, uuid FROM %i
					WHERE class_id = %d
					AND status = %s
					AND start_datetime > %s
					ORDER BY start_datetime ASC
					LIMIT 1',
				DbTables::sessions(),
				$class_id,
				'scheduled',
				current_time( 'mysql', true )
			)
		);

		return $row instanceof \stdClass ? $row : null;
	}
}
