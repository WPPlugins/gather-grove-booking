<?php
/**
 * Collapses WordPress's native "Custom Fields" metabox on Gather Grove
 * edit screens by default. The metabox shows raw postmeta key/value
 * pairs — useful for developers debugging, confusing for studios since
 * it duplicates the structured fields rendered by the per-CPT metaboxes
 * (Class Settings, Instructor Details, etc.).
 *
 * Behavior: adds the `closed` postbox class for the postcustom metabox
 * on first render. WordPress per-user `closed_postboxes_{screen}` user
 * meta wins once a user clicks the toggle, so studios who deliberately
 * expand it keep their preference.
 *
 * Applies to every GG CPT that has 'custom-fields' in its supports
 * array: ggrove_class, ggrove_instructor, ggrove_location, ggrove_room, ggrove_service,
 * ggrove_package.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\MetaBoxes;

defined( 'ABSPATH' ) || exit;

final class CollapseCustomFieldsBox {

	private const CPT_SLUGS = [
		'ggrove_class',
		'ggrove_instructor',
		'ggrove_location',
		'ggrove_room',
		'ggrove_service',
		'ggrove_package',
	];

	/**
	 * Registers the postbox_classes filter for each CPT's postcustom box.
	 * Called from Admin::boot_metaboxes().
	 */
	public function init(): void {
		foreach ( self::CPT_SLUGS as $cpt ) {
			add_filter(
				'postbox_classes_' . $cpt . '_postcustom',
				[ $this, 'add_closed_class' ]
			);
		}
	}

	/**
	 * Appends `closed` to the postbox class array if not already present.
	 *
	 * @param array<int, string> $classes Existing postbox classes.
	 * @return array<int, string>
	 */
	public function add_closed_class( array $classes ): array {
		if ( ! in_array( 'closed', $classes, true ) ) {
			$classes[] = 'closed';
		}
		return $classes;
	}
}
