<?php
/**
 * Welcome empty state for the Gather Grove CPT list tables.
 *
 * Renders above the native WordPress list table on each CPT's edit.php
 * screen when zero posts exist in any status — uses the shared
 * `.gg-empty-state` component (gather-grove-core BEM primitive, vendored
 * at `assets/admin/css/components/empty-state.css`) for consistent
 * styling across plugin pages. One
 * config table per CPT keeps the icon, heading, description, and CTA copy
 * in a single place, so future CPTs can be plugged in by adding one row.
 *
 * Active for every Gather Grove CPT that has an admin list screen:
 * ggrove_class, ggrove_instructor, ggrove_location, ggrove_room, ggrove_service, ggrove_package,
 * ggrove_waiver.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin\Notices;

defined( 'ABSPATH' ) || exit;

final class CptListEmptyNotice {

	/**
	 * Per-CPT welcome card copy. Keys are CPT slugs; values carry the icon
	 * (single emoji), heading, description, and CTA label. The CTA URL is
	 * derived as `post-new.php?post_type={cpt}` — same as the WP default
	 * "Add New" button. Keep copy short — these are first-impression cards.
	 *
	 * @return array<string, array{icon: string, heading: string, description: string, cta: string}>
	 */
	private function configs(): array {
		return [
			'ggrove_class' => [
				'icon'        => '🎨',
				'heading'     => __( 'No classes yet.', 'gather-grove-booking' ),
				'description' => __( 'Set up your first class — recurring or one-time, with capacity, pricing, and an instructor.', 'gather-grove-booking' ),
				'cta'         => __( 'Create Your First Class', 'gather-grove-booking' ),
			],
			'ggrove_instructor' => [
				'icon'        => '👋',
				'heading'     => __( 'No instructors yet.', 'gather-grove-booking' ),
				'description' => __( 'Add the people who teach your classes — bios, photos, and optional login accounts so they can manage their own schedules.', 'gather-grove-booking' ),
				'cta'         => __( 'Add Your First Instructor', 'gather-grove-booking' ),
			],
			'ggrove_location' => [
				'icon'        => '📍',
				'heading'     => __( 'No locations yet.', 'gather-grove-booking' ),
				'description' => __( 'Add the studios, venues, or virtual meeting links where your classes happen.', 'gather-grove-booking' ),
				'cta'         => __( 'Add Your First Location', 'gather-grove-booking' ),
			],
			'ggrove_room' => [
				'icon'        => '🚪',
				'heading'     => __( 'No rooms yet.', 'gather-grove-booking' ),
				'description' => __( 'Optional. Add specific spaces within a location — Studio A, Yoga Room, Pool — so you can detect double-bookings and filter the schedule by room.', 'gather-grove-booking' ),
				'cta'         => __( 'Add Your First Room', 'gather-grove-booking' ),
			],
			'ggrove_waiver' => [
				'icon'        => '📋',
				'heading'     => __( 'No waivers yet.', 'gather-grove-booking' ),
				'description' => __( 'Create the liability or consent documents clients sign before participating. Waivers can be required studio-wide or per class.', 'gather-grove-booking' ),
				'cta'         => __( 'Create Your First Waiver', 'gather-grove-booking' ),
			],
			'ggrove_service' => [
				'icon'        => '🗓️',
				'heading'     => __( 'No services yet.', 'gather-grove-booking' ),
				'description' => __( 'Add appointment-style services — hair, lessons, tours, member hours — with availability windows, pricing, and optional deposits.', 'gather-grove-booking' ),
				'cta'         => __( 'Create Your First Service', 'gather-grove-booking' ),
			],
			'ggrove_package' => [
				'icon'        => '📦',
				'heading'     => __( 'No packages yet.', 'gather-grove-booking' ),
				'description' => __( 'Create class credit packs or recurring membership plans that clients can purchase.', 'gather-grove-booking' ),
				'cta'         => __( 'Create Your First Package', 'gather-grove-booking' ),
			],
		];
	}

	/**
	 * Registers hooks. Called from Admin::init().
	 */
	public function init(): void {
		add_action( 'admin_notices', [ $this, 'maybe_render' ] );
	}

	/**
	 * Renders the empty-state block on the matching CPT list screen when
	 * zero posts exist in any status. "Any status" means draft / trash
	 * presence still suppresses the welcome state — the studio has
	 * started using the feature, they just don't have a published row.
	 */
	public function maybe_render(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return;
		}

		$screen_id = (string) ( $screen->id ?? '' );

		$configs = $this->configs();
		$cpt     = null;
		foreach ( array_keys( $configs ) as $slug ) {
			if ( 'edit-' . $slug === $screen_id ) {
				$cpt = $slug;
				break;
			}
		}

		if ( null === $cpt ) {
			return;
		}

		// The CTA is "Add New" on this post type — ask its own create cap
		// (gg_manage_catalog / gg_manage_waivers, rule 169), not core's.
		$cpt_object = get_post_type_object( $cpt );
		if ( ! $cpt_object || ! current_user_can( $cpt_object->cap->create_posts ) ) {
			return;
		}

		$existing = get_posts( [
			'post_type'        => $cpt,
			'post_status'      => 'any',
			'posts_per_page'   => 1,
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'suppress_filters' => false,
		] );

		if ( ! empty( $existing ) ) {
			return;
		}

		$cfg        = $configs[ $cpt ];
		$create_url = admin_url( 'post-new.php?post_type=' . $cpt );
		?>
		<div class="gg-empty-state">
			<span class="gg-empty-state__icon" aria-hidden="true"><?php echo esc_html( $cfg['icon'] ); ?></span>
			<h3 class="gg-empty-state__title"><?php echo esc_html( $cfg['heading'] ); ?></h3>
			<p class="gg-empty-state__description"><?php echo esc_html( $cfg['description'] ); ?></p>
			<a href="<?php echo esc_url( $create_url ); ?>" class="button button-primary">
				<?php echo esc_html( $cfg['cta'] ); ?>
			</a>
		</div>
		<?php
	}
}
