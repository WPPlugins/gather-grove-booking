<?php
/**
 * InstructorProfileRenderer — the Elementor-free body of InstructorProfileWidget (works without
 * Elementor, 1.252.0).
 *
 * Moved verbatim out of InstructorProfileWidget::render() and its helpers. It renders from
 * a plain settings array, so three callers share ONE body: the Elementor widget
 * (passing get_settings_for_display()), the shortcode (passing its attributes
 * over {@see self::defaults()}), and the REST fragment endpoints.
 *
 * Original widget notes:
 * Elementor widget — instructor profile.
 *
 * Displays a single instructor's photo, bio, specialties, and a list of
 * upcoming classes they are leading. Used for team pages, instructor
 * spotlights, and about sections.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Render;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;
use GatherGrove\Booking\Utilities\LabelHelper;

final class InstructorProfileRenderer {

	use WidgetRendering;

	/**
	 * The settings a shortcode renders with when an attribute is left out —
	 * the widget's own control defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return Defaults\InstructorProfileDefaults::get();
	}

	/**
	 * Sample placeholder for the editor canvas (Sample-data mode, or the
	 * fallback when Real data can't resolve). Renders ONE state at a time
	 * (Profile / Empty) chosen via Content → Editor Preview → Preview state,
	 * using the live class names so Style controls preview accurately.
	 *
	 * @param array<string, mixed> $settings
	 */
	private function render_editor_placeholder( array $settings ): void {
		$state = $this->gg_preview_state( $settings );

		// Empty (no instructor) state — mirrors render_empty_state()'s markup so
		// the Profile Card section styles it too.
		if ( 'empty' === $state ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
			echo wp_kses( $this->gg_widget_wrapper_open(
				$settings,
				array(
					'base'         => 'gg-booking-widget-inner',
					'marker'       => 'gg-booking--gg',
				)
			), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
			echo '<div class="gg-booking-instructor-profile gg-booking-instructor-profile--empty">';
			echo '<p>' . esc_html__( 'Please select an instructor in the widget settings.', 'gather-grove-booking' ) . '</p>';
			echo '</div>';
			echo '</div>';
			return;
		}

		$show_bio         = ( $settings['show_bio'] ?? 'yes' ) === 'yes';
		$show_video       = ( $settings['show_video'] ?? 'yes' ) === 'yes';
		$show_specialties = ( $settings['show_specialties'] ?? 'yes' ) === 'yes';
		$show_schedule    = ( $settings['show_upcoming_classes'] ?? 'yes' ) === 'yes';
		$show_photo       = ( $settings['show_photo'] ?? 'yes' ) === 'yes';
		$show_name        = ( $settings['show_name'] ?? 'yes' ) === 'yes';
		$show_button      = ( $settings['show_button'] ?? 'yes' ) === 'yes';

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<div class="' . esc_attr( trim( 'gg-booking-instructor-profile ' . $this->gg_interactive_state_class() ) ) . '">';

		// Photo placeholder.
		if ( $show_photo ) {
			echo '<div class="gg-booking-instructor-profile__photo-placeholder" aria-hidden="true">';
			echo '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" width="50%" height="50%"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>';
			echo '</div>';
		}

		// Name.
		if ( $show_name ) {
			echo '<h3 class="gg-booking-instructor-profile__name">' . esc_html__( 'Sarah Johnson', 'gather-grove-booking' ) . '</h3>';
		}

		// Specialties.
		if ( $show_specialties ) {
			echo '<div class="gg-booking-instructor-profile__specialties">';
			foreach ( [
				__( 'Vinyasa', 'gather-grove-booking' ),
				__( 'Restorative', 'gather-grove-booking' ),
				__( 'Yin Yoga', 'gather-grove-booking' ),
			] as $tag ) {
				echo '<span class="gg-booking-tag">' . esc_html( $tag ) . '</span>';
			}
			echo '</div>';
		}

		// Bio.
		if ( $show_bio ) {
			echo '<div class="gg-booking-instructor-profile__bio">';
			echo '<p>' . esc_html__( 'Certified yoga instructor with 10 years of experience leading vinyasa, restorative, and yin classes. Trained in Bali and passionate about making yoga accessible to everyone.', 'gather-grove-booking' ) . '</p>';
			echo '</div>';
		}

		// Intro video (placeholder — the live profile embeds the instructor's Intro Video URL).
		if ( $show_video ) {
			echo '<div class="gg-booking-instructor-profile__video gg-booking-instructor-profile__video--placeholder" aria-hidden="true">';
			echo '<span>' . esc_html__( 'Intro video', 'gather-grove-booking' ) . '</span>';
			echo '</div>';
		}

		// External links (clickable pills).
		if ( ( $settings['show_links'] ?? 'yes' ) === 'yes' ) {
			echo '<div class="gg-booking-instructor-profile__links">';
			foreach ( [ 'Instagram', 'Website', 'YouTube' ] as $link_label ) {
				echo '<a class="gg-booking-instructor-profile__link" href="#" onclick="return false;">' . esc_html( $link_label ) . '</a>';
			}
			echo '</div>';
		}

		// Upcoming classes.
		if ( $show_schedule ) {
			echo '<div class="gg-booking-instructor-profile__schedule">';
			echo '<h4 class="gg-booking-instructor-profile__schedule-title">' . esc_html(
				LabelHelper::term_phrase(
					'class_plural',
					__( 'Upcoming Classes', 'gather-grove-booking' ),
					/* translators: %s: the studio's own plural label e.g. "Gatherings" */
					__( 'Upcoming %s', 'gather-grove-booking' )
				)
			) . '</h4>';
			foreach ( [
				[ __( 'Sunrise Vinyasa', 'gather-grove-booking' ), __( 'Mon · 7:00 AM · Studio A', 'gather-grove-booking' ) ],
				[ __( 'Restorative Flow', 'gather-grove-booking' ), __( 'Wed · 6:30 PM · Studio B', 'gather-grove-booking' ) ],
				[ __( 'Weekend Yin', 'gather-grove-booking' ), __( 'Sat · 10:00 AM · Online', 'gather-grove-booking' ) ],
			] as $class ) {
				echo '<div class="gg-booking-instructor-profile__class-item">';
				echo '<span class="gg-booking-instructor-profile__class-name">' . esc_html( $class[0] ) . '</span>';
				echo '<span class="gg-booking-instructor-profile__class-meta">' . esc_html( $class[1] ) . '</span>';
				echo '</div>';
			}
			echo '</div>';
		}

		// Button.
		if ( $show_button ) {
			echo '<div class="gg-booking-instructor-profile__actions">';
			echo '<a href="#" class="gg-booking-btn gg-booking-btn--secondary">' . esc_html__( 'View Full Schedule', 'gather-grove-booking' ) . '</a>';
			echo '</div>';
		}

		echo '</div>'; // gg-booking-instructor-profile
		echo '</div>'; // gg-booking-widget-inner
	}

	/**
	 * Resolves the instructor ID based on the configured source.
	 *
	 * Auto mode reads the current queried object — works on single-instructor
	 * Theme Builder templates and any page resolving to a ggrove_instructor post.
	 * Manual mode returns the explicitly selected instructor ID.
	 */
	private function resolve_instructor_id( array $settings ): int {
		$source = (string) ( $settings['instructor_source'] ?? 'manual' );

		if ( 'manual' === $source ) {
			return absint( $settings['instructor_id'] ?? 0 );
		}

		$queried = get_queried_object();
		if ( $queried instanceof \WP_Post && 'ggrove_instructor' === $queried->post_type ) {
			return (int) $queried->ID;
		}

		$current = get_post();
		if ( $current instanceof \WP_Post && 'ggrove_instructor' === $current->post_type ) {
			return (int) $current->ID;
		}

		return 0;
	}

	/**
	 * @param array<string, mixed> $settings
	 */
	private function render_empty_state( string $source, array $settings ): void {
		$message = 'auto' === $source
			? __( 'No instructor detected on this page. Place this widget on a single-instructor Theme Builder template, or switch Instructor Source to "Choose manually" in the widget settings.', 'gather-grove-booking' )
			: __( 'Please select an instructor in the widget settings.', 'gather-grove-booking' );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<div class="gg-booking-instructor-profile gg-booking-instructor-profile--empty">';
		echo '<p>' . esc_html( $message ) . '</p>';
		echo '</div>';
		echo '</div>';
	}

	/**
	 * Returns the next $limit upcoming scheduled sessions for an instructor.
	 *
	 * @return array<int, object>
	 */
	private function get_upcoming_sessions( int $instructor_id, int $limit ): array {
		global $wpdb;

		// Show sessions where this instructor is actually teaching — own
		// classes that have NOT been subbed out, plus classes where they
		// are the assigned substitute (rule 51).
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT s.*, p.post_title AS class_name, lp.post_title AS location_name
					FROM %i s
					INNER JOIN {$wpdb->posts} p ON s.class_id = p.ID AND p.post_status = 'publish'
					LEFT JOIN {$wpdb->posts} lp ON s.location_id = lp.ID
					WHERE ( ( s.is_substitute = 0 AND s.instructor_id = %d )
					        OR ( s.is_substitute = 1 AND s.sub_instructor_id = %d ) )
					AND s.status = %s
					AND s.start_datetime > %s
					ORDER BY s.start_datetime ASC
					LIMIT %d",
				DbTables::sessions(),
				$instructor_id,
				$instructor_id,
				'scheduled',
				current_time( 'mysql', true ),
				$limit
			)
		);

		return is_array( $rows ) ? $rows : [];
	}

	private function format_session_when( string $start_datetime_utc ): string {
		try {
			$dt    = DateTimeHelper::from_db( $start_datetime_utc );
			$local = DateTimeHelper::to_local( $dt, DateTimeHelper::get_site_timezone() );
		} catch ( \Throwable $e ) {
			return '';
		}

		$date_format = (string) get_option( 'date_format', 'F j, Y' );
		$time_format = (string) get_option( 'time_format', 'g:i a' );

		return DateTimeHelper::wp_format( $local, $date_format . ' · ' . $time_format );
	}

	public function render(): void {
		$settings  = $this->get_settings_for_display();
		$is_editor = self::is_edit_mode();

		// Editor + Sample data → the sample placeholder for the chosen state.
		// Editor + Real data falls through to the live render path below (the
		// preview iframe is a frontend request, so a picked/auto instructor
		// resolves); if nothing resolves there we fall back to the placeholder
		// (rule 117 — always degrade to the placeholder when real data can't
		// resolve).
		if ( $is_editor && ! $this->gg_preview_real_data( $settings ) ) {
			$this->render_editor_placeholder( $settings );
			return;
		}

		$source        = (string) ( $settings['instructor_source'] ?? 'manual' );
		$instructor_id = $this->resolve_instructor_id( $settings );

		$instructor = $instructor_id > 0 ? get_post( $instructor_id ) : null;
		$valid      = $instructor instanceof \WP_Post
			&& 'ggrove_instructor' === $instructor->post_type
			&& 'publish' === $instructor->post_status;

		if ( ! $valid ) {
			if ( $is_editor ) {
				// Real-data requested but nothing to show — degrade gracefully.
				$this->render_editor_placeholder( $settings );
				return;
			}
			$this->render_empty_state( $source, $settings );
			return;
		}

		$photo_id    = (int) get_post_meta( $instructor_id, 'gg_instructor_photo_id', true );
		$bio         = (string) get_post_meta( $instructor_id, 'gg_instructor_bio', true );

		// Specialties are stored as a JSON string by InstructorMetaBox::save()
		// + InstructorController::update(); the Migrate writer stores a PHP
		// array (WP serializes it). Decode all three forms — raw array, JSON,
		// then legacy serialized. The previous `maybe_unserialize()`-only read
		// silently dropped the JSON form, so specialties entered via the admin
		// metabox never rendered on the frontend (they DID in the editor, which
		// uses hardcoded placeholder samples). Mirrors InstructorSpecialtiesTag.
		$raw_specialties = get_post_meta( $instructor_id, 'gg_instructor_specialties', true );
		$specialties     = [];
		if ( is_array( $raw_specialties ) ) {
			$specialties = $raw_specialties;
		} elseif ( is_string( $raw_specialties ) && '' !== $raw_specialties ) {
			$decoded = json_decode( $raw_specialties, true );
			if ( is_array( $decoded ) ) {
				$specialties = $decoded;
			} else {
				$maybe = maybe_unserialize( $raw_specialties );
				if ( is_array( $maybe ) ) {
					$specialties = $maybe;
				}
			}
		}
		$specialties = array_values(
			array_filter(
				array_map( 'strval', $specialties ),
				static fn( string $value ): bool => '' !== trim( $value )
			)
		);

		$show_classes = 'yes' === ( $settings['show_upcoming_classes'] ?? '' );
		$limit        = max( 1, min( 10, (int) ( $settings['upcoming_classes_limit'] ?? 3 ) ) );
		$sessions     = $show_classes ? $this->get_upcoming_sessions( $instructor_id, $limit ) : [];

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner',
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		echo '<div class="' . esc_attr( trim( 'gg-booking-instructor-profile ' . $this->gg_interactive_state_class() ) ) . '">';

		if ( 'yes' === ( $settings['show_photo'] ?? '' ) ) {
			if ( $photo_id > 0 ) {
				echo '<div class="gg-booking-instructor-profile__photo">';
				echo wp_get_attachment_image( $photo_id, 'medium', false, [ 'class' => 'gg-booking-instructor-profile__photo-img' ] );
				echo '</div>';
			} elseif ( has_post_thumbnail( $instructor_id ) ) {
				echo '<div class="gg-booking-instructor-profile__photo">';
				echo get_the_post_thumbnail( // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
					$instructor_id,
					'medium',
					[ 'class' => 'gg-booking-instructor-profile__photo-img' ]
				);
				echo '</div>';
			} else {
				echo '<div class="gg-booking-instructor-profile__photo-placeholder" aria-hidden="true">';
				echo '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" width="50%" height="50%"><path d="M12 12c2.21 0 4-1.79 4-4s-1.79-4-4-4-4 1.79-4 4 1.79 4 4 4zm0 2c-2.67 0-8 1.34-8 4v2h16v-2c0-2.66-5.33-4-8-4z"/></svg>';
				echo '</div>';
			}
		}

		if ( 'yes' === ( $settings['show_name'] ?? 'yes' ) ) {
			echo '<h3 class="gg-booking-instructor-profile__name">' . esc_html( get_the_title( $instructor ) ) . '</h3>';
		}

		if ( 'yes' === ( $settings['show_specialties'] ?? '' ) && ! empty( $specialties ) ) {
			echo '<div class="gg-booking-instructor-profile__specialties">';
			foreach ( $specialties as $specialty ) {
				echo '<span class="gg-booking-tag">' . esc_html( (string) $specialty ) . '</span>';
			}
			echo '</div>';
		}

		if ( 'yes' === ( $settings['show_bio'] ?? '' ) && '' !== trim( $bio ) ) {
			echo '<div class="gg-booking-instructor-profile__bio">' . wp_kses_post( wpautop( $bio ) ) . '</div>';
		}

		if ( 'yes' === ( $settings['show_video'] ?? '' ) ) {
			$video_url = (string) get_post_meta( $instructor_id, 'gg_instructor_video_url', true );
			if ( '' !== trim( $video_url ) ) {
				// A video file the studio hosts plays in the Gather Grove media
				// player (core's `Player`, 0.74.0), the same player as a course
				// lesson; a YouTube or Vimeo link goes to the provider as before.
				// Before this, a self-hosted file showed nothing at all.
				if ( class_exists( \GatherGrove\Core\Player\Renderer::class ) && \GatherGrove\Core\Player\MediaUrl::is_direct( $video_url ) ) {
					$player = \GatherGrove\Core\Player\Renderer::render( $video_url, 'video', array( 'wrapper_class' => 'gg-booking-instructor-profile__video gg-player-media gg-player-media--video' ) );
					if ( '' !== $player ) {
						\GatherGrove\Core\Player\Assets::enqueue();
						echo wp_kses( $player, \GatherGrove\Core\Player\Renderer::allowed_html() );
					}
					$video_url = '';
				}
			}
			if ( '' !== trim( $video_url ) ) {
				$embed = wp_oembed_get( $video_url );
				if ( is_string( $embed ) && '' !== $embed ) {
					// Provider HTML is filtered at output: WidgetKses::embed() is
					// the widget allow-list plus <iframe> (wp.org Round 14).
					echo wp_kses( '<div class="gg-booking-instructor-profile__video">' . $embed . '</div>', \GatherGrove\Booking\Utilities\WidgetKses::embed() );
				}
			}
		}

		if ( 'yes' === ( $settings['show_links'] ?? 'yes' ) ) {
			$links = \GatherGrove\Booking\Utilities\InstructorLinks::get( $instructor_id );
			if ( ! empty( $links ) ) {
				echo '<div class="gg-booking-instructor-profile__links">';
				foreach ( $links as $link ) {
					printf(
						'<a class="gg-booking-instructor-profile__link" href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
						esc_url( $link['url'] ),
						esc_html( $link['label'] )
					);
				}
				echo '</div>';
			}
		}

		if ( $show_classes ) {
			echo '<div class="gg-booking-instructor-profile__schedule">';
			echo '<h4 class="gg-booking-instructor-profile__schedule-title">' . esc_html(
				LabelHelper::term_phrase(
					'class_plural',
					__( 'Upcoming Classes', 'gather-grove-booking' ),
					/* translators: %s: the studio's own plural label e.g. "Gatherings" */
					__( 'Upcoming %s', 'gather-grove-booking' )
				)
			) . '</h4>';

			if ( empty( $sessions ) ) {
				echo '<p class="gg-booking-instructor-profile__no-classes">' . esc_html(
					sprintf(
						/* translators: %s: plural label e.g. "classes" or "gatherings" */
						__( 'No upcoming %s scheduled.', 'gather-grove-booking' ),
						mb_strtolower( LabelHelper::class_plural() )
					)
				) . '</p>';
			} else {
				foreach ( $sessions as $session ) {
					echo '<div class="gg-booking-instructor-profile__class-item">';

					// Link the class name to its single page so a visitor can act
					// on an upcoming class (was plain text — rule: entity names are
					// clickable). get_permalink is reliable here since the query
					// INNER JOINs only published ggrove_class posts.
					$class_name_html = esc_html( (string) $session->class_name );
					$class_url       = (string) get_permalink( (int) $session->class_id );
					if ( '' !== $class_url ) {
						$class_name_html = '<a href="' . esc_url( $class_url ) . '">' . $class_name_html . '</a>';
					}
					echo wp_kses( '<span class="gg-booking-instructor-profile__class-name">' . $class_name_html . '</span>', \GatherGrove\Booking\Utilities\WidgetKses::allowed() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- parts escaped above.

					$meta_parts = [];
					$when       = $this->format_session_when( (string) $session->start_datetime );
					if ( '' !== $when ) {
						$meta_parts[] = $when;
					}
					if ( ! empty( $session->location_name ) ) {
						$meta_parts[] = (string) $session->location_name;
					}

					if ( ! empty( $meta_parts ) ) {
						echo '<span class="gg-booking-instructor-profile__class-meta">' . esc_html( implode( ' · ', $meta_parts ) ) . '</span>';
					}
					echo '</div>';
				}
			}
			echo '</div>';
		}

		if ( 'yes' === ( $settings['show_button'] ?? 'yes' ) ) {
			$button_text  = (string) ( $settings['view_schedule_text'] ?? '' );

			// v0.7.30: widget custom URL only applies when
			// 'use_custom_schedule_url' switcher is on. Default OFF so
			// changes to GG → Settings → General → Schedule Page URL
			// propagate here automatically.
			$schedule_url = '';
			$use_custom   = 'yes' === ( $settings['use_custom_schedule_url'] ?? '' );
			if ( $use_custom ) {
				$schedule_url = (string) ( $settings['schedule_page_url']['url'] ?? '' );
			}
			if ( '' === $schedule_url ) {
				$schedule_url = (string) \GatherGrove\Booking\Admin\Settings\SettingsManager::get( 'general.schedule_page_url', '' );
			}

			if ( '' !== $schedule_url ) {
				// Pre-filter the Schedule widget to this instructor. ScheduleWidget
				// reads $_GET['ggrove_instructor'] in render() to filter its query.
				$schedule_url = add_query_arg( 'ggrove_instructor', $instructor_id, $schedule_url );
			}

			if ( '' !== $schedule_url && '' !== trim( $button_text ) ) {
				echo '<div class="gg-booking-instructor-profile__actions">';
				printf(
					'<a href="%1$s" class="gg-booking-btn gg-booking-btn--secondary">%2$s</a>',
					esc_url( $schedule_url ),
					esc_html( $button_text )
				);
				echo '</div>';
			}
		}

		echo '</div>';
		echo '</div>';
	}
}
