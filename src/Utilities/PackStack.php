<?php
/**
 * A client's packs of the SAME package, treated as one stack (rule 168).
 *
 * A client can own several gg_client_packages rows of one package: they buy
 * a second 8-pack before the first is used up, or a cancel hands a seat back
 * to an older pack and revives it. Each row keeps its own balance, because a
 * cancel returns a seat to the row it came from. When the client books,
 * though, those rows are one supply:
 *
 *  - spend order is FIFO: soonest `expires_at` first (no expiry last), then
 *    oldest `purchased_at`, then lowest id ({@see fifo_compare()});
 *  - "sessions left" is the SUM over the usable rows, and NULL (unlimited)
 *    when any of them is unlimited ({@see combined_remaining()});
 *  - a group booking larger than the first row spans rows in that order
 *    ({@see plan_draws()}).
 *
 * dashboard groups its cards with {@see group_by_package()}; PackageService
 * uses the rest to choose and debit rows.
 *
 * @package GatherGrove\Booking\Utilities
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class PackStack {

	/**
	 * FIFO comparator over gg_client_packages rows: soonest expires_at first,
	 * rows with no expiry last, then the oldest purchased_at, then the lowest id.
	 *
	 * The same order the SQL spells as
	 * `ORDER BY ( expires_at IS NULL ) ASC, expires_at ASC, purchased_at ASC, id ASC`.
	 * Both use the DATETIME strings as stored (UTC, 'Y-m-d H:i:s'), which
	 * sort correctly as strings.
	 */
	public static function fifo_compare( object $a, object $b ): int {
		$a_exp = self::datetime_or_empty( $a->expires_at ?? null );
		$b_exp = self::datetime_or_empty( $b->expires_at ?? null );

		if ( '' === $a_exp && '' !== $b_exp ) {
			return 1;
		}
		if ( '' !== $a_exp && '' === $b_exp ) {
			return -1;
		}
		if ( $a_exp !== $b_exp ) {
			return strcmp( $a_exp, $b_exp );
		}

		$a_bought = self::datetime_or_empty( $a->purchased_at ?? null );
		$b_bought = self::datetime_or_empty( $b->purchased_at ?? null );
		if ( $a_bought !== $b_bought ) {
			return strcmp( $a_bought, $b_bought );
		}

		return (int) ( $a->id ?? 0 ) <=> (int) ( $b->id ?? 0 );
	}

	/**
	 * Returns the rows in FIFO spend order (see {@see fifo_compare()}).
	 *
	 * @param object[] $rows gg_client_packages rows.
	 *
	 * @return object[]
	 */
	public static function sort_fifo( array $rows ): array {
		$rows = array_values( $rows );
		usort( $rows, [ self::class, 'fifo_compare' ] );

		return $rows;
	}

	/**
	 * Sessions left across the rows: the sum, or NULL (unlimited) when any
	 * row is unlimited. An empty stack has 0 left.
	 *
	 * @param object[] $rows gg_client_packages rows (usable ones only).
	 */
	public static function combined_remaining( array $rows ): ?int {
		$total = 0;
		foreach ( $rows as $row ) {
			if ( null === ( $row->sessions_remaining ?? null ) ) {
				return null;
			}
			$total += max( 0, (int) $row->sessions_remaining );
		}

		return $total;
	}

	/**
	 * Which rows pay for $seats seats, in FIFO order.
	 *
	 * Walks the rows in spend order and takes what each one has, until the
	 * seats are covered. An unlimited row (NULL) covers whatever is left. A
	 * row with nothing left is skipped.
	 *
	 * @param object[] $rows  gg_client_packages rows (usable ones).
	 * @param int      $seats Seats to pay for (the booking's group_size).
	 *
	 * @return list<array{client_package_id:int, seats:int}>|null The draws in
	 *         spend order, or null when the stack cannot cover $seats.
	 */
	public static function plan_draws( array $rows, int $seats ): ?array {
		$need  = max( 1, $seats );
		$draws = [];

		foreach ( self::sort_fifo( $rows ) as $row ) {
			$id = (int) ( $row->id ?? 0 );
			if ( $id <= 0 ) {
				continue;
			}

			$raw  = $row->sessions_remaining ?? null;
			$take = null === $raw ? $need : min( $need, max( 0, (int) $raw ) );
			if ( $take <= 0 ) {
				continue;
			}

			$draws[] = [ 'client_package_id' => $id, 'seats' => $take ];
			$need   -= $take;
			if ( 0 === $need ) {
				return $draws;
			}
		}

		return null;
	}

	/**
	 * How many seats go back to each row when a booking is retired.
	 *
	 * Returns what each draw still owes, in the order the draws were made,
	 * capped at $cap seats in total. The cap is the booking's CURRENT
	 * group_size: cancelling one named guest shrinks the parent by a seat and
	 * returns nothing (rule 130), so a later cancel of the parent must not
	 * hand that guest's seat back too.
	 *
	 * @param list<object> $draws gg_package_draws rows (id, client_package_id, seats, restored_seats).
	 * @param int          $cap   Most seats to hand back.
	 *
	 * @return list<array{draw_id:int, client_package_id:int, seats:int}>
	 */
	public static function plan_restore( array $draws, int $cap ): array {
		$left = max( 0, $cap );
		$out  = [];

		foreach ( $draws as $draw ) {
			if ( $left <= 0 ) {
				break;
			}
			$owed = max( 0, (int) ( $draw->seats ?? 0 ) - (int) ( $draw->restored_seats ?? 0 ) );
			$give = min( $owed, $left );
			if ( $give <= 0 ) {
				continue;
			}
			$out[] = [
				'draw_id'           => (int) ( $draw->id ?? 0 ),
				'client_package_id' => (int) ( $draw->client_package_id ?? 0 ),
				'seats'             => $give,
			];
			$left -= $give;
		}

		return $out;
	}

	/**
	 * Groups rows of the same package (and the same owner) into one stack.
	 *
	 * Used by the My Account "Active Packages" section: one card per package
	 * per household member, with the combined total and the individual packs
	 * underneath. Groups keep the order in which each package first appears
	 * in $rows; the packs inside a group are in FIFO spend order.
	 *
	 * @param object[] $rows gg_client_packages rows (each with client_id + package_id).
	 *
	 * @return list<array{package_id:int, client_id:int, rows:list<object>, remaining:?int, total:?int}>
	 *         `remaining` / `total` are NULL when any row is unlimited.
	 */
	public static function group_by_package( array $rows ): array {
		$groups = [];
		foreach ( $rows as $row ) {
			$key = (int) ( $row->client_id ?? 0 ) . ':' . (int) ( $row->package_id ?? 0 );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = [
					'package_id' => (int) ( $row->package_id ?? 0 ),
					'client_id'  => (int) ( $row->client_id ?? 0 ),
					'rows'       => [],
				];
			}
			$groups[ $key ]['rows'][] = $row;
		}

		$out = [];
		foreach ( $groups as $group ) {
			$group['rows']      = self::sort_fifo( $group['rows'] );
			$group['remaining'] = self::combined_remaining( $group['rows'] );

			$total = 0;
			foreach ( $group['rows'] as $row ) {
				if ( null === ( $row->sessions_remaining ?? null ) || null === ( $row->sessions_total ?? null ) ) {
					$total = null;
					break;
				}
				$total += (int) $row->sessions_total;
			}
			$group['total'] = $total;

			$out[] = $group;
		}

		return $out;
	}

	/**
	 * Builds one pack's usage history: purchase, every draw a booking made,
	 * every seat handed back, and every staff adjustment — oldest first.
	 *
	 * The balance is walked BACKWARDS from the pack's live
	 * `sessions_remaining`, so the last line always agrees with the table,
	 * even for a pack imported part-used (a migrated MindBody balance) or
	 * one whose history predates the draw ledger. `opening` is the balance
	 * the history implies the pack started with; when it differs from
	 * `sessions_total` some usage was not recorded, and the screen says so.
	 * An unlimited pack, or a membership whose allowance resets each period,
	 * has no running balance (NULL throughout).
	 *
	 * @param object             $pack   gg_client_packages row.
	 * @param list<array<string, mixed>> $events Unordered events, each with
	 *        `at` (UTC 'Y-m-d H:i:s'), `kind` (draw|restore|adjustment),
	 *        `delta` (signed seats) and any display fields the caller wants
	 *        carried through.
	 *
	 * @return array{events:list<array<string, mixed>>, opening:?int, tracks_balance:bool}
	 *         Each event gains `balance` (after the event, or NULL).
	 */
	public static function history_timeline( object $pack, array $events ): array {
		$kind_order = [
			'purchase'   => 0,
			'draw'       => 1,
			'adjustment' => 2,
			'restore'    => 3,
		];

		usort(
			$events,
			static function ( array $a, array $b ) use ( $kind_order ): int {
				$cmp = strcmp( (string) ( $a['at'] ?? '' ), (string) ( $b['at'] ?? '' ) );
				if ( 0 !== $cmp ) {
					return $cmp;
				}
				$cmp = ( $kind_order[ $a['kind'] ?? '' ] ?? 9 ) <=> ( $kind_order[ $b['kind'] ?? '' ] ?? 9 );
				if ( 0 !== $cmp ) {
					return $cmp;
				}

				return (int) ( $a['seq'] ?? 0 ) <=> (int) ( $b['seq'] ?? 0 );
			}
		);

		$tracks = null !== ( $pack->sessions_remaining ?? null )
			&& null === ( $pack->sessions_monthly_allowance ?? null );

		if ( ! $tracks ) {
			foreach ( $events as $i => $event ) {
				$events[ $i ]['balance'] = null;
			}

			return [ 'events' => $events, 'opening' => null, 'tracks_balance' => false ];
		}

		$balance = (int) $pack->sessions_remaining;
		for ( $i = count( $events ) - 1; $i >= 0; $i-- ) {
			$events[ $i ]['balance'] = $balance;
			$balance                -= (int) ( $events[ $i ]['delta'] ?? 0 );
		}

		return [ 'events' => $events, 'opening' => $balance, 'tracks_balance' => true ];
	}

	private static function datetime_or_empty( mixed $value ): string {
		$value = null === $value ? '' : trim( (string) $value );

		return ( '' === $value || str_starts_with( $value, '0000-00-00' ) ) ? '' : $value;
	}
}
