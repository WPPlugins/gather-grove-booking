<?php
/**
 * Resolves the active image attachment ID for a ggrove_class post given a
 * widget/tag "source" preference (featured | flyer | auto).
 *
 * Single source of truth for the Class Media source toggle across
 * widgets (ClassCardWidget, ScheduleWidget, SessionsListWidget) and
 * dynamic tags (Stage 3). All callers go through this helper so the
 * "auto" fallback semantics stay consistent.
 *
 * The three sources:
 *   - featured: WP-native _thumbnail_id
 *   - flyer:    gg_class_flyer_id post meta
 *   - auto:     flyer if present, else featured
 *
 * See ClassMetaBox::save() and Absolute Rule 118 for the writer side.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class ClassMedia {

	public const SOURCE_FEATURED = 'featured';
	public const SOURCE_FLYER    = 'flyer';
	public const SOURCE_AUTO     = 'auto';

	/**
	 * Returns the attachment ID for the chosen source, or 0 if none.
	 *
	 * Unknown / empty sources fall back to 'featured' so a missing widget
	 * setting on an older saved layout cannot break the render.
	 */
	public static function resolve_image_id( int $class_id, string $source = self::SOURCE_FEATURED ): int {
		if ( $class_id <= 0 ) {
			return 0;
		}

		switch ( $source ) {
			case self::SOURCE_FLYER:
				return self::flyer_id( $class_id );

			case self::SOURCE_AUTO:
				$flyer = self::flyer_id( $class_id );
				return $flyer > 0 ? $flyer : self::featured_id( $class_id );

			case self::SOURCE_FEATURED:
			default:
				return self::featured_id( $class_id );
		}
	}

	/**
	 * Returns the option list widgets/tags should expose on their
	 * Image Source control. Keys are stored values, values are
	 * translated labels — call from inside the widget's
	 * register_controls() so the strings stay translatable.
	 *
	 * @return array<string, string>
	 */
	public static function source_options(): array {
		return [
			self::SOURCE_FEATURED => __( 'Featured Image', 'gather-grove-booking' ),
			self::SOURCE_FLYER    => __( 'Flyer Image', 'gather-grove-booking' ),
			self::SOURCE_AUTO     => __( 'Auto (Flyer if set, else Featured)', 'gather-grove-booking' ),
		];
	}

	private static function featured_id( int $class_id ): int {
		return (int) get_post_thumbnail_id( $class_id );
	}

	private static function flyer_id( int $class_id ): int {
		return (int) get_post_meta( $class_id, 'gg_class_flyer_id', true );
	}
}
