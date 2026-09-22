<?php
/**
 * Loads and validates the array of ScheduleBlock entries on a class.
 *
 * Source of truth is the gg_class_schedule_blocks post meta — a JSON array
 * of block objects. Pre-PR-1 sites store a single recurrence on
 * gg_class_recurrence_rule; that meta is migrated into a single-block
 * gg_class_schedule_blocks value at upgrade time
 * (see Upgrader::backfill_schedule_blocks()).
 *
 * The runtime fallback in from_post() catches the (rare) edge case of a
 * site that never ran the migration: if gg_class_schedule_blocks is empty
 * but gg_class_recurrence_rule is populated, it materialises a one-shot
 * 'primary' block in memory so SessionGenerator never needs to know about
 * the legacy meta path.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class ScheduleBlocks {

	/**
	 * Returns every ScheduleBlock attached to a class, in declared order.
	 *
	 * @return ScheduleBlock[]
	 *
	 * @throws \InvalidArgumentException When any block fails validation.
	 *                                   Caller (SessionGenerator) should catch
	 *                                   and log per CLAUDE.md Rule 5 ("bad
	 *                                   recurrence rules must fail loudly").
	 */
	public static function from_post( int $class_id ): array {
		$json = get_post_meta( $class_id, 'gg_class_schedule_blocks', true );

		if ( is_string( $json ) && '' !== $json ) {
			$decoded = json_decode( $json, true );
			if ( ! is_array( $decoded ) ) {
				throw new \InvalidArgumentException(
					esc_html( sprintf( 'ScheduleBlocks: malformed JSON on class %d.', $class_id ) )
				);
			}
			return self::build_blocks( $decoded, $class_id );
		}

		// Migration safety net: a site that has not yet run
		// gg_migration_schedule_blocks_v1 still has the legacy single-rule
		// meta. Materialise a one-shot 'primary' block so generation works
		// before the upgrader runs.
		$legacy_rule = (string) get_post_meta( $class_id, 'gg_class_recurrence_rule', true );
		if ( '' === $legacy_rule ) {
			return [];
		}

		$rule_array = json_decode( $legacy_rule, true );
		if ( ! is_array( $rule_array ) ) {
			throw new \InvalidArgumentException(
				esc_html( sprintf( 'ScheduleBlocks: legacy rule on class %d is not valid JSON.', $class_id ) )
			);
		}

		return self::build_blocks(
			[
				[
					'id'    => ScheduleBlock::PRIMARY_ID,
					'label' => '',
					'rrule' => $rule_array,
				],
			],
			$class_id
		);
	}

	/**
	 * Validates parsed block entries. Enforces unique block IDs (so generated
	 * sessions can be unambiguously routed back to the block that produced
	 * them). Empty-array input is valid — represents a class with no
	 * recurrence configured yet.
	 *
	 * @param array<int,array<string,mixed>> $entries
	 * @return ScheduleBlock[]
	 *
	 * @throws \InvalidArgumentException
	 */
	private static function build_blocks( array $entries, int $class_id ): array {
		$blocks   = [];
		$seen_ids = [];

		foreach ( $entries as $i => $entry ) {
			if ( ! is_array( $entry ) ) {
				throw new \InvalidArgumentException(
					esc_html( sprintf( 'ScheduleBlocks: class %d block #%d is not an object.', $class_id, $i ) )
				);
			}

			$block = ScheduleBlock::from_array( $entry );
			$id    = $block->get_id();

			if ( isset( $seen_ids[ $id ] ) ) {
				throw new \InvalidArgumentException(
					esc_html( sprintf( 'ScheduleBlocks: class %d has duplicate block id "%s".', $class_id, $id ) )
				);
			}
			$seen_ids[ $id ] = true;

			$blocks[] = $block;
		}

		return $blocks;
	}
}
