<?php
/**
 * ServicesShowcaseRenderer — the Elementor-free body of ServicesShowcaseWidget (works without
 * Elementor, 1.252.0).
 *
 * Moved verbatim out of ServicesShowcaseWidget::render() and its helpers. It renders from
 * a plain settings array, so three callers share ONE body: the Elementor widget
 * (passing get_settings_for_display()), the shortcode (passing its attributes
 * over {@see self::defaults()}), and the REST fragment endpoints.
 *
 * Original widget notes:
 * Elementor widget — Services Showcase (Modal Arc PR-A2; Phase 3b Kit pass v1.1.44).
 *
 * Renders a grid / list / featured card surface of published ggrove_service posts.
 * Each card's CTA opens the appointment booking modal in place — it dispatches
 * the `gather-grove-booking:open-appointment-modal` event, which an
 * AppointmentBookingWidget in modal-host mode (rule 147) listens for and turns
 * into a GGModal-hosted booking form. No tight coupling: the two widgets talk
 * only through the event bus (spec §5), exactly like Schedule + BookingForm.
 *
 * Fallback: when no modal host is present on the page (or JS is off), each
 * card is a real `<a href>` to the service's permalink, so the click still
 * lands somewhere sensible.
 *
 * Free-tier (services-widget-spec §11): this is a display widget; the value
 *
 * Category filtering (spec §3 "By category") is deferred — ggrove_service has no
 * category taxonomy yet. Sources are All + Hand-picked.
 *
 * Phase 3b Kit pass (rule 117): CTA → ButtonControls (Primary, is_anchor) on a
 * shared `.gg-booking-btn gg-booking-btn--primary` base; image → ImageControls
 * (six/seven-control model); per-element alignment → LayoutControls; editor
 * Preview-state switcher + real-data toggle → EditorPreviewControls; Empty-State
 * style section; placeholder mirrors live (respects every toggle + length).
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Render;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Services\DepositCalculator;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\LabelHelper;
use GatherGrove\Booking\Utilities\ServiceDescription;
use GatherGrove\Booking\Utilities\DurationFormatter;

final class ServicesShowcaseRenderer {

	use WidgetRendering;

	/**
	 * The settings a shortcode renders with when an attribute is left out —
	 * the widget's own control defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return Defaults\ServicesShowcaseDefaults::get();
	}

	/**
	 * Build the showcase container classes, including the List-mode image-side
	 * modifier (`--img-right` / `--img-alt`). Shared by the live render + the
	 * editor placeholder so both reflect the Image Position setting.
	 */
	private function showcase_classes( string $mode, array $settings ): string {
		$classes = 'gg-services-showcase gg-services-showcase--' . $mode;
		if ( 'list' === $mode ) {
			$pos = (string) ( $settings['list_image_position'] ?? 'left' );
			if ( 'right' === $pos ) {
				$classes .= ' gg-services-showcase--img-right';
			} elseif ( 'alt' === $pos ) {
				$classes .= ' gg-services-showcase--img-alt';
			}
		}
		return $classes;
	}

	/**
	 * @return int[] Ordered service IDs.
	 */
	private function query_services( array $settings ): array {
		$source = (string) ( $settings['source'] ?? 'all' );

		if ( 'handpicked' === $source ) {
			$ids = array_map( 'absint', (array) ( $settings['handpicked_ids'] ?? [] ) );
			$ids = array_values( array_filter( $ids ) );
			// Keep only published ggrove_service posts, preserving the picked order.
			return array_values( array_filter( $ids, static function ( $id ) {
				return 'ggrove_service' === get_post_type( $id ) && 'publish' === get_post_status( $id );
			} ) );
		}

		$limit = max( 1, min( 50, (int) ( $settings['limit'] ?? 12 ) ) );
		return get_posts( [
			'post_type'      => 'ggrove_service',
			'post_status'    => 'publish',
			'posts_per_page' => $limit,
			'orderby'        => 'title',
			'order'          => 'ASC',
			'fields'         => 'ids',
		] );
	}

	private function render_card( int $service_id, array $settings, string $on_click ): void {
		$service = get_post( $service_id );
		if ( ! $service ) {
			return;
		}

		$currency  = (string) SettingsManager::get( 'general.currency', 'USD' );
		$price     = (float) get_post_meta( $service_id, 'gg_service_price', true );
		$duration  = (int) get_post_meta( $service_id, 'gg_service_duration_min', true );
		$slug      = (string) $service->post_name;
		$permalink = (string) get_permalink( $service_id );

		echo '<article class="gg-service-card">';

		// Image — wrapper is always `.gg-service-card__media`; the live <img> and
		// the no-thumb placeholder share the `__img` styling target so the Image
		// controls preview both.
		if ( 'yes' === ( $settings['show_image'] ?? 'yes' ) ) {
			echo '<div class="gg-service-card__media">';
			$thumb = get_the_post_thumbnail_url( $service_id, 'medium_large' );
			if ( $thumb ) {
				printf(
					'<img class="gg-service-card__img" src="%s" alt="%s" loading="lazy">',
					esc_url( $thumb ),
					esc_attr( $service->post_title )
				);
			} else {
				echo '<div class="gg-service-card__img gg-service-card__img--placeholder"></div>';
			}
			echo '</div>';
		}

		echo '<div class="gg-service-card__body">';

		printf( '<h3 class="gg-service-card__name">%s</h3>', esc_html( $service->post_title ) );

		// Meta line: duration · price · deposit.
		$meta = [];
		if ( 'yes' === ( $settings['show_duration'] ?? 'yes' ) && $duration > 0 ) {
			$meta[] = DurationFormatter::format( $duration );
		}
		if ( 'yes' === ( $settings['show_price'] ?? 'yes' ) ) {
			// Sliding scale (rule 135, 1.285.0): the default length's range.
			$band   = \GatherGrove\Booking\Utilities\ServicePrice::display( $service_id, $currency, true );
			$meta[] = '' !== $band
				? $band // Escaped once, on output, with the rest of the line.
				: ( $price > 0 ? CurrencyHelper::format( $price, $currency ) : esc_html__( 'Free', 'gather-grove-booking' ) );
		}
		if ( 'yes' === ( $settings['show_deposit'] ?? 'yes' ) && $price > 0 && ! \GatherGrove\Booking\Utilities\ServicePrice::is_sliding( $service_id ) ) {
			$deposit = DepositCalculator::for_service( $service_id, $price );
			if ( $deposit['has_deposit'] ) {
				$meta[] = sprintf(
					/* translators: %s: deposit amount */
					esc_html__( 'Deposit %s', 'gather-grove-booking' ),
					CurrencyHelper::format( $deposit['deposit_amount'], $currency )
				);
			}
		}
		if ( ! empty( $meta ) ) {
			echo '<div class="gg-service-card__meta">' . esc_html( implode( ' · ', $meta ) ) . '</div>';
		}

		// Short description.
		if ( 'yes' === ( $settings['show_description'] ?? 'yes' ) ) {
			$len  = max( 20, (int) ( $settings['description_length'] ?? 120 ) );
			// Meta-first with post_content fallback — the admin Description
			// field is the authoring surface (ServiceDescription resolver).
			$desc = wp_strip_all_tags( ServiceDescription::resolve( $service_id, $service ) );
			if ( '' !== $desc ) {
				printf(
					'<p class="gg-service-card__desc">%s</p>',
					esc_html( $this->truncate( $desc, $len ) )
				);
			}
		}

		// CTA — always a real link to the service page (the no-JS / no-host
		// fallback). In modal mode the data-* attributes are the JS hook;
		// gg-services-showcase.js intercepts and opens the popup when a host is
		// present. Carries the shared `.gg-booking-btn` base classes (rule 117).
		echo '<a class="gg-booking-btn gg-booking-btn--primary gg-service-card__cta" href="' . esc_url( $permalink ) . '"'
			. ( 'modal' === $on_click
				? ' data-gg-service-slug="' . esc_attr( $slug ) . '" data-gg-service-id="' . (int) $service_id . '"'
				: ''
			) . '>' . esc_html( $this->cta_label( $service_id, $settings ) ) . '</a>';

		echo '</div>'; // .gg-service-card__body
		echo '</article>';
	}

	private function render_single_cta( int $service_id, array $settings, string $on_click ): void {
		$service = get_post( $service_id );
		if ( ! $service ) {
			return;
		}
		$slug      = (string) $service->post_name;
		$permalink = (string) get_permalink( $service_id );

		echo '<div class="gg-services-showcase gg-services-showcase--single">';
		echo '<a class="gg-booking-btn gg-booking-btn--primary gg-service-card__cta gg-service-card__cta--single" href="' . esc_url( $permalink ) . '"'
			. ( 'modal' === $on_click
				? ' data-gg-service-slug="' . esc_attr( $slug ) . '" data-gg-service-id="' . (int) $service_id . '"'
				: ''
			) . '>' . esc_html( $this->cta_label( $service_id, $settings ) ) . '</a>';
		echo '</div>';
	}

	/**
	 * Resolve the CTA label: studio override → "Book {service_label_singular}".
	 */
	private function cta_label( int $service_id, array $settings ): string {
		$label = trim( (string) ( $settings['cta_label'] ?? '' ) );
		if ( '' !== $label ) {
			return $label;
		}
		return sprintf(
			/* translators: %s: service label e.g. "Appointment" */
			esc_html__( 'Book %s', 'gather-grove-booking' ),
			LabelHelper::service_singular_for( $service_id )
		);
	}

	private function truncate( string $text, int $len ): string {
		$text = trim( $text );
		if ( mb_strlen( $text ) <= $len ) {
			return $text;
		}
		return rtrim( mb_substr( $text, 0, $len ) ) . '…';
	}

	private function render_editor_placeholder( array $settings ): void {
		$state = $this->gg_preview_state( $settings );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner gg-services-showcase-widget',
				'extra'        => $this->gg_interactive_state_class(),
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );

		if ( 'empty' === $state ) {
			echo '<div class="gg-services-showcase__empty">' . esc_html( (string) ( $settings['empty_state'] ?? '' ) ) . '</div>';
			echo '</div>';
			return;
		}

		$cta_label = trim( (string) ( $settings['cta_label'] ?? '' ) );
		if ( '' === $cta_label ) {
			$cta_label = esc_html__( 'Book', 'gather-grove-booking' );
		}

		if ( 'single' === $state ) {
			echo '<div class="gg-services-showcase gg-services-showcase--single">';
			printf(
				'<span class="gg-booking-btn gg-booking-btn--primary gg-service-card__cta gg-service-card__cta--single">%s</span>',
				esc_html( $cta_label )
			);
			echo '</div></div>';
			return;
		}

		// grid / list / featured — sample cards in the chosen layout. The default
		// 'auto' state follows the live Display Mode so the canvas tracks the
		// studio's setting naturally; an explicit grid/list/featured state pins
		// the sample layout for focused styling. Display Mode also rules the live
		// render + the Real-data editor preview.
		$mode = ( 'auto' === $state )
			? (string) ( $settings['display_mode'] ?? 'grid' )
			: ( in_array( $state, [ 'grid', 'list', 'featured' ], true ) ? $state : 'grid' );
		printf( '<div class="%s">', esc_attr( $this->showcase_classes( $mode, $settings ) ) );

		$samples = [
			[ 'name' => 'Reiki Session',  'duration' => DurationFormatter::format( 60 ), 'price' => '$90',  'deposit' => 'Deposit $45', 'desc' => 'A restorative energy-balancing session in a calm, private room with a certified practitioner who tailors each visit to you.' ],
			[ 'name' => 'Private Lesson', 'duration' => DurationFormatter::format( 45 ), 'price' => '$70',  'deposit' => '',            'desc' => 'One-on-one coaching tailored to your goals and pace, building real skills step by step.' ],
			[ 'name' => 'Discovery Call', 'duration' => DurationFormatter::format( 20 ), 'price' => 'Free', 'deposit' => '',            'desc' => 'A quick intro chat to see if we are a good fit before you book anything.' ],
		];
		$count = ( 'featured' === $mode ) ? 1 : 3;
		for ( $i = 0; $i < $count; $i++ ) {
			$this->render_placeholder_card( $samples[ $i ], $settings, $cta_label );
		}

		echo '</div></div>';
	}

	/**
	 * One sample card for the editor placeholder, respecting the content toggles
	 * + Description Length exactly as the live render does.
	 *
	 * @param array{name:string,duration:string,price:string,deposit:string,desc:string} $s
	 */
	private function render_placeholder_card( array $s, array $settings, string $cta_label ): void {
		echo '<article class="gg-service-card">';

		if ( 'yes' === ( $settings['show_image'] ?? 'yes' ) ) {
			echo '<div class="gg-service-card__media"><div class="gg-service-card__img gg-service-card__img--placeholder"></div></div>';
		}

		echo '<div class="gg-service-card__body">';
		printf( '<h3 class="gg-service-card__name">%s</h3>', esc_html( $s['name'] ) );

		$meta = [];
		if ( 'yes' === ( $settings['show_duration'] ?? 'yes' ) && '' !== $s['duration'] ) {
			$meta[] = $s['duration'];
		}
		if ( 'yes' === ( $settings['show_price'] ?? 'yes' ) && '' !== $s['price'] ) {
			$meta[] = $s['price'];
		}
		if ( 'yes' === ( $settings['show_deposit'] ?? 'yes' ) && '' !== $s['deposit'] ) {
			$meta[] = $s['deposit'];
		}
		if ( ! empty( $meta ) ) {
			printf( '<div class="gg-service-card__meta">%s</div>', esc_html( implode( ' · ', $meta ) ) );
		}

		if ( 'yes' === ( $settings['show_description'] ?? 'yes' ) && '' !== $s['desc'] ) {
			$len = max( 20, (int) ( $settings['description_length'] ?? 120 ) );
			printf( '<p class="gg-service-card__desc">%s</p>', esc_html( $this->truncate( $s['desc'], $len ) ) );
		}

		printf(
			'<span class="gg-booking-btn gg-booking-btn--primary gg-service-card__cta">%s</span>',
			esc_html( $cta_label )
		);

		echo '</div></article>';
	}

	public function render(): void {
		$settings = $this->get_settings_for_display();

		// Editor: sample placeholder unless the studio opted into Real data.
		if ( self::is_edit_mode() && ! $this->gg_preview_real_data( $settings ) ) {
			$this->render_editor_placeholder( $settings );
			return;
		}

		$services = $this->query_services( $settings );

		// Real-data editor preview with nothing to show → fall back to the
		// styleable sample placeholder (rule 117: always degrade gracefully).
		if ( empty( $services ) && self::is_edit_mode() ) {
			$this->render_editor_placeholder( $settings );
			return;
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seam builds an escaped <div …> open tag.
		echo wp_kses( $this->gg_widget_wrapper_open(
			$settings,
			array(
				'base'         => 'gg-booking-widget-inner gg-services-showcase-widget',
				'extra'        => $this->gg_interactive_state_class(),
				'marker'       => 'gg-booking--gg',
			)
		), \GatherGrove\Booking\Utilities\WidgetKses::allowed() );

		if ( empty( $services ) ) {
			echo '<div class="gg-services-showcase__empty">' . esc_html( (string) ( $settings['empty_state'] ?? '' ) ) . '</div>';
			echo '</div>';
			return;
		}

		$on_click = (string) ( $settings['on_click'] ?? 'modal' );

		// Single-service shortcut (spec §9): one big CTA, no grid.
		if ( 'yes' === ( $settings['single_service_shortcut'] ?? 'yes' ) && 1 === count( $services ) ) {
			$this->render_single_cta( (int) $services[0], $settings, $on_click );
			echo '</div>';
			return;
		}

		$mode = (string) ( $settings['display_mode'] ?? 'grid' );
		if ( 'featured' === $mode ) {
			$services = array_slice( $services, 0, 1 );
		}

		printf( '<div class="%s">', esc_attr( $this->showcase_classes( $mode, $settings ) ) );
		foreach ( $services as $sid ) {
			$this->render_card( (int) $sid, $settings, $on_click );
		}
		echo '</div>';

		echo '</div>';
	}
}
