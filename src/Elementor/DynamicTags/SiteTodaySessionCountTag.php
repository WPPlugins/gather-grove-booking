<?php
/**
 * Elementor dynamic tag — outputs the count of scheduled sessions occurring
 * today (in the site's timezone). Useful for hero sections like
 * "12 classes today".
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Utilities\DateTimeHelper;

defined( 'ABSPATH' ) || exit;

final class SiteTodaySessionCountTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_site_today_session_count';
	}

	public function get_title(): string {
		return esc_html__( "Site: Today's Session Count", 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [
			\Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY,
			\Elementor\Modules\DynamicTags\Module::NUMBER_CATEGORY,
		];
	}

	public function get_placeholder(): string {
		return '12';
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
			return;
		}

		$tz        = DateTimeHelper::get_site_timezone();
		$now_local = DateTimeHelper::to_local( DateTimeHelper::now_utc(), $tz );

		$start_local = $now_local->setTime( 0, 0, 0 );
		$end_local   = $now_local->setTime( 23, 59, 59 );

		$start_utc = DateTimeHelper::local_to_utc( $start_local->format( 'Y-m-d H:i:s' ), $tz );
		$end_utc   = DateTimeHelper::local_to_utc( $end_local->format( 'Y-m-d H:i:s' ), $tz );

		global $wpdb;
		$count = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i
				 WHERE status = 'scheduled'
				   AND start_datetime BETWEEN %s AND %s",
				DbTables::sessions(),
				DateTimeHelper::format_for_db( $start_utc ),
				DateTimeHelper::format_for_db( $end_utc )
			)
		);

		echo esc_html( (string) $count );
	}
}
