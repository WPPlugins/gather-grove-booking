<?php
/**
 * Multi-role dashboard switcher.
 *
 * Adds a "Switch View" dropdown to the WordPress admin bar (visible on both
 * frontend and admin) for users who have access to more than one Gather Grove
 * dashboard — e.g., a studio owner who's also a gg_client, or an instructor
 * who's also taking classes.
 *
 * The login redirect (LoginRedirectService) chooses the initial landing page;
 * this service lets the user move between the dashboards they have access to
 * without manually editing URLs.
 *
 * Destinations are filterable via `gather_grove_role_switcher_destinations`
 * so future ecosystem plugins (Members, etc.) can register their own.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use WP_Admin_Bar;

final class RoleSwitcher {

	public static function register(): void {
		add_action( 'admin_bar_menu', [ self::class, 'add_menu' ], 100 );
	}

	/**
	 * Returns destinations the current user has access to, in display order.
	 *
	 * @return array<int, array{key: string, label: string, url: string}>
	 */
	public static function get_destinations(): array {
		$user = wp_get_current_user();
		if ( ! $user || ! $user->ID ) {
			return [];
		}

		$destinations = [];
		$roles        = (array) $user->roles;

		// WP Admin destination — anyone who can manage bookings (covers WP
		// administrator, gg_admin, gg_manager since all get gg_manage_bookings).
		if ( current_user_can( 'gg_manage_bookings' ) ) {
			$destinations[] = [
				'key'   => 'admin',
				'label' => __( 'WP Admin', 'gather-grove-booking' ),
				'url'   => admin_url( 'admin.php?page=gg-booking-dashboard' ),
			];
		}

		// Instructor Dashboard.
		if ( in_array( 'gg_instructor', $roles, true ) ) {
			$url = (string) SettingsManager::get( 'general.instructor_dashboard_page_url', '' );
			if ( '' !== $url ) {
				$destinations[] = [
					'key'   => 'instructor',
					'label' => __( 'Instructor Dashboard', 'gather-grove-booking' ),
					'url'   => $url,
				];
			}
		}

		// Client / My Account.
		if ( in_array( 'gg_client', $roles, true ) ) {
			$url = (string) SettingsManager::get( 'general.my_account_page_url', '' );
			if ( '' !== $url ) {
				$destinations[] = [
					'key'   => 'client',
					'label' => __( 'My Account', 'gather-grove-booking' ),
					'url'   => $url,
				];
			}
		}

		/**
		 * Allow ecosystem plugins to add their own dashboard destinations.
		 *
		 * @param array<int, array{key: string, label: string, url: string}> $destinations
		 * @param \WP_User $user
		 */
		return (array) apply_filters( 'gather_grove_role_switcher_destinations', $destinations, $user );
	}

	/**
	 * Adds the dropdown to the WordPress admin bar.
	 *
	 * Hidden when the user has fewer than two destinations — a single-
	 * destination switcher is just a confusing no-op.
	 */
	public static function add_menu( WP_Admin_Bar $bar ): void {
		if ( ! is_user_logged_in() ) {
			return;
		}

		$destinations = self::get_destinations();
		if ( count( $destinations ) < 2 ) {
			return;
		}

		$current = self::detect_current( $destinations );

		$title = $current
			? sprintf(
				/* translators: %s: Current dashboard label */
				__( 'View: %s', 'gather-grove-booking' ),
				$current['label']
			)
			: __( 'Switch View', 'gather-grove-booking' );

		$bar->add_node( [
			'id'    => 'gg-booking-role-switcher',
			'title' => '<span class="ab-icon dashicons dashicons-randomize" style="margin-top:2px;"></span><span class="ab-label">' . esc_html( $title ) . '</span>',
			'meta'  => [
				'class' => 'gg-booking-role-switcher',
			],
		] );

		foreach ( $destinations as $dest ) {
			$is_current   = $current && $current['key'] === $dest['key'];
			$marker       = $is_current ? ' ✓' : '';
			$dest_title   = esc_html( $dest['label'] ) . $marker;

			$bar->add_node( [
				'id'     => 'gg-booking-role-switcher-' . $dest['key'],
				'parent' => 'gg-booking-role-switcher',
				'title'  => $dest_title,
				'href'   => $is_current ? false : esc_url( $dest['url'] ),
				'meta'   => $is_current ? [ 'class' => 'gg-booking-role-switcher__current' ] : [],
			] );
		}
	}

	/**
	 * Detects which destination the user is currently viewing.
	 *
	 * Admin context wins immediately. For frontend, matches by URL path prefix.
	 *
	 * @param array<int, array{key: string, label: string, url: string}> $destinations
	 * @return array{key: string, label: string, url: string}|null
	 */
	private static function detect_current( array $destinations ): ?array {
		if ( is_admin() ) {
			foreach ( $destinations as $dest ) {
				if ( 'admin' === $dest['key'] ) {
					return $dest;
				}
			}
			return null;
		}

		$current_path = (string) ( wp_parse_url( self::current_url(), PHP_URL_PATH ) ?? '' );
		if ( '' === $current_path ) {
			return null;
		}

		// Match longest path prefix first so /my-account/bookings matches the
		// My Account destination, not just the home page.
		$matched      = null;
		$best_length  = 0;
		foreach ( $destinations as $dest ) {
			if ( 'admin' === $dest['key'] ) {
				continue;
			}
			$dest_path = (string) ( wp_parse_url( $dest['url'], PHP_URL_PATH ) ?? '' );
			if ( '' === $dest_path || '/' === $dest_path ) {
				continue;
			}
			$dest_path = rtrim( $dest_path, '/' );
			if ( str_starts_with( rtrim( $current_path, '/' ), $dest_path ) && strlen( $dest_path ) > $best_length ) {
				$matched     = $dest;
				$best_length = strlen( $dest_path );
			}
		}

		return $matched;
	}

	private static function current_url(): string {
		$scheme = is_ssl() ? 'https' : 'http';
		$host   = isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		return $scheme . '://' . $host . $uri;
	}
}
