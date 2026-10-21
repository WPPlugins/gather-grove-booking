<?php
/**
 * Shared renderer for the `.gg-booking-class-card` markup.
 *
 * Extracted from ClassCardWidget (Discovery arc D2) so the single-class card
 * widget AND the Discovery browse grid render identical cards from one place,
 * driven by the same per-element `show_*` settings vocabulary (rule 117). The
 * caller owns class resolution, the `.gg-booking-widget-inner` wrapper, empty
 * states, and the two widget/Kit-specific strings it passes in — the resolved
 * booking-page URL and the Book-button modal attribute. Everything else
 * (image, badges, title, description, next session, instructor, capacity,
 * price, button) the renderer resolves from the class + settings.
 *
 * All methods static; never instantiated.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\Render;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\CapacityService;
use GatherGrove\Booking\Utilities\ClassColorHelper;
use GatherGrove\Booking\Utilities\ClassMedia;
use GatherGrove\Booking\Utilities\ClassPrice;
use GatherGrove\Booking\Utilities\ClassTerms;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\DurationFormatter;
use GatherGrove\Booking\Elementor\Support\BookHref;

defined( 'ABSPATH' ) || exit;

final class ClassCardRenderer {

	/**
	 * Emits one `.gg-booking-class-card` block (NOT the widget-inner wrapper).
	 *
	 * @param int                  $class_id    Published ggrove_class ID (caller validates).
	 * @param array<string, mixed> $settings    Per-element show_* + image/button settings.
	 * @param string               $booking_url Resolved booking-page URL ('' → class page in modal mode, else a disabled button; booking#281).
	 * @param string               $modal_attr  Book-button modal data-attribute ('' → none).
	 */
	public static function render( int $class_id, array $settings, string $booking_url, string $modal_attr = '' ): void {
		$class = get_post( $class_id );
		if ( ! $class instanceof \WP_Post ) {
			return;
		}

		$color         = ClassColorHelper::resolve( $class_id );
		// A card has room to name a sliding scale: "Sliding scale · $10 – $30"
		// (rule 135). Compact cells show the band alone.
		$price_display = ClassPrice::display( $class_id, null, true );
		$instructor_id = (int) get_post_meta( $class_id, 'gg_class_instructor_id', true );
		$duration      = (int) get_post_meta( $class_id, 'gg_class_duration_minutes', true );

		// The date, capacity, and Book button each gate on their OWN control
		// (rule-117 independence); we still skip the session query when nothing
		// on the card needs it.
		$show_next_session = 'yes' === ( $settings['show_next_session'] ?? '' );
		$show_capacity     = 'yes' === ( $settings['show_capacity'] ?? '' );
		$show_button       = 'yes' === ( $settings['show_button'] ?? 'yes' );

		$session = null;
		if ( $show_next_session || $show_capacity || $show_button ) {
			$session = self::next_session( $class_id );
		}

		$instructor       = null;
		$instructor_photo = 0;
		if ( 'yes' === ( $settings['show_instructor'] ?? '' ) && $instructor_id > 0 ) {
			$instructor = get_post( $instructor_id );
			if ( $instructor ) {
				$instructor_photo = (int) get_post_meta( $instructor_id, 'gg_instructor_photo_id', true );
			}
		}

		$is_full = false;
		if ( $session ) {
			$is_full = CapacityService::is_full( (int) $session->capacity, (int) $session->seats_taken );
		}

		echo '<div class="gg-booking-class-card" style="border-left-style: solid; border-left-color: ' . esc_attr( $color ) . ';">';

		if ( 'yes' === ( $settings['show_featured_image'] ?? '' ) ) {
			$image_source = (string) ( $settings['card_image_source'] ?? ClassMedia::SOURCE_FEATURED );
			$image_id     = ClassMedia::resolve_image_id( $class_id, $image_source );
			if ( $image_id > 0 ) {
				$image_size = (string) ( $settings['image_size'] ?? 'medium' );
				echo '<div class="gg-booking-class-card__image">';
				echo wp_get_attachment_image( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					$image_id,
					$image_size,
					false,
					[ 'class' => 'gg-booking-class-card__img' ]
				);
				echo '</div>';
			}
		}

		echo '<div class="gg-booking-class-card__body">';

		// Badges render above the title (canonical card flow: badges → title → …).
		$show_type     = 'yes' === ( $settings['show_type'] ?? 'yes' );
		$show_level    = 'yes' === ( $settings['show_level'] ?? 'yes' );
		$show_age      = 'yes' === ( $settings['show_age'] ?? 'yes' );
		$show_category = 'yes' === ( $settings['show_category'] ?? 'yes' );

		$show_badges = $show_type || $show_level || $show_age || $show_category;

		$type_term     = null;
		$level_term    = null;
		$age_term      = null;
		$category_term = null;

		if ( $show_type ) {
			$types = ClassTerms::get( $class_id, 'ggrove_class_type' );
			if ( ! empty( $types ) && ! is_wp_error( $types ) ) {
				$type_term = $types[0];
			}
		}

		if ( $show_level ) {
			$levels = ClassTerms::get( $class_id, 'ggrove_class_level' );
			if ( ! empty( $levels ) && ! is_wp_error( $levels ) ) {
				$level_term = $levels[0];
			}
		}

		if ( $show_age ) {
			$ages = ClassTerms::get( $class_id, 'ggrove_class_age' );
			if ( ! empty( $ages ) && ! is_wp_error( $ages ) ) {
				$age_term = $ages[0];
			}
		}

		if ( $show_category ) {
			$cats = ClassTerms::get( $class_id, 'ggrove_class_category' );
			if ( ! empty( $cats ) && ! is_wp_error( $cats ) ) {
				$category_term = $cats[0];
			}
		}

		if ( $show_badges ) {
			echo '<div class="gg-booking-class-card__badges">';
			if ( $show_type && ! empty( $type_term ) ) {
				echo '<span class="gg-badge gg-badge--type">' . esc_html( $type_term->name ) . '</span>';
			}
			if ( $show_level && ! empty( $level_term ) ) {
				echo '<span class="gg-badge gg-badge--level">' . esc_html( $level_term->name ) . '</span>';
			}
			if ( $show_age && ! empty( $age_term ) ) {
				echo '<span class="gg-badge gg-badge--age">' . esc_html( $age_term->name ) . '</span>';
			}
			if ( $show_category && ! empty( $category_term ) ) {
				echo '<span class="gg-badge gg-badge--category">' . esc_html( $category_term->name ) . '</span>';
			}
			echo '</div>';
		}

		if ( 'yes' === ( $settings['show_title'] ?? 'yes' ) ) {
			$title_text = esc_html( get_the_title( $class ) );
			if ( 'yes' === ( $settings['link_title'] ?? 'no' ) ) {
				$title_text = '<a href="' . esc_url( get_permalink( $class_id ) ) . '">' . $title_text . '</a>';
			}
			echo wp_kses( '<h3 class="gg-booking-class-card__title">' . $title_text . '</h3>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- parts escaped above.
		}

		if ( 'yes' === ( $settings['show_description'] ?? '' ) ) {
			$description = (string) get_post_meta( $class_id, 'gg_class_description', true );

			if ( '' === $description ) {
				$description = $class->post_excerpt ?? '';
			}

			if ( '' !== $description ) {
				echo '<div class="gg-booking-class-card__description">' . wp_kses_post( wpautop( $description ) ) . '</div>';
			}
		}

		if ( $show_next_session && $session ) {
			// Per-element date / time / duration toggles (rule 117). Absent keys
			// default to 'yes' so cards saved before these toggles existed keep
			// rendering the full line.
			$when_text = self::format_when(
				(string) $session->start_datetime,
				$duration,
				'yes' === ( $settings['show_date'] ?? 'yes' ),
				'yes' === ( $settings['show_time'] ?? 'yes' ),
				'yes' === ( $settings['show_duration'] ?? 'yes' )
			);
			if ( '' !== $when_text ) {
				echo '<div class="gg-booking-class-card__meta">' . esc_html( $when_text ) . '</div>';
			}
		}

		if ( $instructor ) {
			echo '<div class="gg-booking-class-card__instructor">';
			if ( $instructor_photo > 0 ) {
				echo wp_get_attachment_image( $instructor_photo, [ 40, 40 ], false, [ 'class' => 'gg-booking-class-card__instructor-photo' ] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
			}
			$instructor_url = get_permalink( (int) $instructor->ID );
			if ( $instructor_url ) {
				echo '<a href="' . esc_url( $instructor_url ) . '">' . esc_html( get_the_title( $instructor ) ) . '</a>';
			} else {
				echo '<span>' . esc_html( get_the_title( $instructor ) ) . '</span>';
			}
			// Team Teaching: append "with B & C" when the class has co-instructors.
			$gg_co = \GatherGrove\Booking\Services\SessionInstructors::co_for_class_named( (int) $class_id );
			if ( ! empty( $gg_co ) ) {
				echo ' <span class="gg-booking-class-card__co-instructors">'
					. esc_html( \GatherGrove\Booking\Services\SessionInstructors::with_clause( array_column( $gg_co, 'name' ) ) )
					. '</span>';
			}
			echo '</div>';
		}

		if ( $show_capacity && $session ) {
			if ( $is_full ) {
				echo '<div class="gg-booking-class-card__capacity gg-booking-class-card__capacity--full">' . esc_html__( 'Full', 'gather-grove-booking' ) . '</div>';
			} elseif ( CapacityService::is_unlimited( (int) $session->capacity ) ) {
				echo '<div class="gg-booking-class-card__capacity">' . esc_html__( 'Open', 'gather-grove-booking' ) . '</div>';
			} else {
				$remaining = max( 0, (int) $session->capacity - (int) $session->seats_taken );
				echo '<div class="gg-booking-class-card__capacity">' . esc_html(
					sprintf(
						/* translators: %d: spots remaining */
						_n( '%d spot remaining', '%d spots remaining', $remaining, 'gather-grove-booking' ),
						$remaining
					)
				) . '</div>';
			}
		}

		// '' means no price is configured (ClassPrice::display) — skip the
		// wrapper entirely rather than emit an empty, space-occupying div.
		if ( 'yes' === ( $settings['show_price'] ?? '' ) && '' !== $price_display ) {
			echo '<div class="gg-booking-class-card__price">' . esc_html( $price_display ) . '</div>';
		}

		if ( $show_button ) {
			// A full session offers the waitlist; everything else (including the
			// no-upcoming-session case) shows the standard Book label.
			if ( $session && $is_full ) {
				$label      = (string) ( $settings['full_button_text'] ?? __( 'Join Waitlist', 'gather-grove-booking' ) );
				$class_attr = 'gg-booking-btn gg-booking-btn--secondary';
			} else {
				$label      = (string) ( $settings['book_button_text'] ?? __( 'Book This Class', 'gather-grove-booking' ) );
				$class_attr = 'gg-booking-btn gg-booking-btn--primary';
			}

			echo '<div class="gg-booking-class-card__footer">';
			// booking#281: modal booking needs no booking page — see BookHref.
			$booking_url = BookHref::base( $booking_url, '' !== $modal_attr, $class_id );
			if ( '' === $booking_url ) {
				printf(
					'<button type="button" class="%1$s" disabled title="%2$s">%3$s</button>',
					esc_attr( $class_attr ),
					esc_attr__( 'Booking page not configured', 'gather-grove-booking' ),
					esc_html( $label )
				);
			} else {
				$url = $booking_url;
				if ( $session ) {
					$session_handle = ! empty( $session->uuid ) ? (string) $session->uuid : (int) $session->id;
					$url            = add_query_arg( 'session_id', $session_handle, $url );
				}
				echo wp_kses( sprintf(
					'<a href="%1$s" class="%2$s"%4$s>%3$s</a>',
					esc_url( $url ),
					esc_attr( $class_attr ),
					esc_html( $label ),
					$modal_attr
				), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
			}
			echo '</div>';
		}

		echo '</div>'; // .body
		echo '</div>'; // .card
	}

	/**
	 * Next scheduled session for a class (full row — capacity / seats_taken /
	 * uuid / start_datetime), or null. Mirrors the prior ClassCardWidget query.
	 */
	private static function next_session( int $class_id ): ?object {
		global $wpdb;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM %i
					WHERE class_id = %d
					AND status = %s
					AND start_datetime > %s
					ORDER BY start_datetime ASC
					LIMIT 1",
				DbTables::sessions(),
				$class_id,
				'scheduled',
				current_time( 'mysql', true )
			)
		);

		return $row instanceof \stdClass ? $row : null;
	}

	/**
	 * Formats a UTC session start + duration into the card's "when" line,
	 * honoring the per-element date / time / duration toggles (rule 117).
	 */
	private static function format_when( string $start_datetime_utc, int $duration_minutes, bool $show_date = true, bool $show_time = true, bool $show_duration = true ): string {
		try {
			$dt    = DateTimeHelper::from_db( $start_datetime_utc );
			$local = DateTimeHelper::to_local( $dt, DateTimeHelper::get_site_timezone() );
		} catch ( \Throwable $e ) {
			return '';
		}

		$parts = [];

		// Date and/or time render as a single localized string so the studio's
		// date_format / time_format are preserved; the ' · ' separators are
		// literal (neither char is a PHP date-format token).
		$dt_format = [];
		if ( $show_date ) {
			$dt_format[] = (string) get_option( 'date_format', 'F j, Y' );
		}
		if ( $show_time ) {
			$dt_format[] = (string) get_option( 'time_format', 'g:i a' );
		}
		if ( $dt_format ) {
			$parts[] = DateTimeHelper::wp_format( $local, implode( ' · ', $dt_format ) );
		}

		if ( $show_duration && $duration_minutes > 0 ) {
			$parts[] = DurationFormatter::format( $duration_minutes );
		}

		return implode( ' · ', $parts );
	}
}
