<?php
/**
 * Who a registration belongs to, for {@see ClassResults} (rule 178).
 *
 * Loads one page's clients, their household payers and those payers'
 * managers in three queries, then answers per registration:
 *
 *   - `user_ids` — the registrant's WP user plus every adult who can act for
 *     them. Candidates are the household payer and its managers; each is kept
 *     only when {@see ClientService::can_manage()} agrees — the same helper
 *     `ClassPromotable::is_registered()` answers through (via
 *     `manageable_client_ids()`), so "registered" and "who registered" can
 *     never disagree about a household. Plus the booker, when given.
 *   - `email` — the registrant's own address, else the payer's (the
 *     `ClientService::deliverable_email()` order), else the guest email.
 *   - `name` — "Mia R." or "Mia R. (booked by Dana R.)".
 *
 * @package GatherGrove\Booking\Integrations\Promotable
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Promotable;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\DbTables;
use GatherGrove\Booking\Services\ClientService;

final class ResultsPeople {

	/**
	 * Client rows by id.
	 *
	 * @var array<int, object>
	 */
	private array $clients = [];

	/**
	 * Manager client ids by payer client id.
	 *
	 * @var array<int, list<int>>
	 */
	private array $managers = [];

	/**
	 * @param list<int> $client_ids Registrant client ids on this page.
	 */
	public function __construct( array $client_ids ) {
		$this->load( $client_ids );

		$parents = [];
		foreach ( $client_ids as $id ) {
			$parent = (int) ( $this->clients[ $id ]->household_parent_id ?? 0 );
			if ( $parent > 0 ) {
				$parents[ $parent ] = $parent;
			}
		}
		if ( [] === $parents ) {
			return;
		}
		$this->load( array_values( $parents ) );

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, user_id, name, email, household_parent_id
				 FROM %i
				 WHERE FIND_IN_SET( household_parent_id, %s )
				   AND household_manager = 1
				   AND user_id IS NOT NULL',
				DbTables::clients(),
				implode( ',', $parents )
			)
		);
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$this->clients[ (int) $row->id ]                          = $row;
			$this->managers[ (int) $row->household_parent_id ][] = (int) $row->id;
		}
	}

	/**
	 * @return array{user_ids:list<int>, email:string, name:string}
	 */
	public function describe( int $client_id, int $booker_user_id, string $guest_name, string $guest_email ): array {
		$user_ids = [];
		$email    = '';
		$name     = '';
		$by       = '';

		$client = $client_id > 0 ? ( $this->clients[ $client_id ] ?? null ) : null;

		if ( null !== $client ) {
			$own_user = (int) ( $client->user_id ?? 0 );
			if ( $own_user > 0 ) {
				$user_ids[] = $own_user;
			}

			$parent_id = (int) ( $client->household_parent_id ?? 0 );
			$parent    = $parent_id > 0 ? ( $this->clients[ $parent_id ] ?? null ) : null;

			// Adults who can act for this person — kept only when the
			// management gate agrees (the same one is_registered() uses).
			if ( $parent_id > 0 ) {
				$candidates = array_merge( [ $parent_id ], $this->managers[ $parent_id ] ?? [] );
				foreach ( $candidates as $adult_id ) {
					if ( $adult_id === $client_id || ! ClientService::can_manage( $adult_id, $client_id ) ) {
						continue;
					}
					$adult_user = (int) ( $this->clients[ $adult_id ]->user_id ?? 0 );
					if ( $adult_user > 0 ) {
						$user_ids[] = $adult_user;
					}
				}
			}

			$email = self::own_email( $client );
			if ( '' === $email && null !== $parent ) {
				$email = self::own_email( $parent );
			}

			$name = self::client_name( $client );
			if ( $booker_user_id > 0 && $booker_user_id !== $own_user ) {
				$by = self::user_name( $booker_user_id );
			} elseif ( $own_user <= 0 && null !== $parent ) {
				// A login-less dependent is booked by their household.
				$by = self::client_name( $parent );
			}
		} else {
			$email = strtolower( trim( $guest_email ) );
			$name  = trim( $guest_name );
			if ( '' !== $email ) {
				// The account behind a guest email, as is_registered()
				// matches a guest seat by email.
				$match = ClientService::find_by_email( $email );
				if ( $match > 0 ) {
					$this->load( [ $match ] );
				}
				$user = $match > 0 ? (int) ( $this->clients[ $match ]->user_id ?? 0 ) : 0;
				if ( $user > 0 ) {
					$user_ids[] = $user;
				}
			}
			if ( $booker_user_id > 0 ) {
				$by = self::user_name( $booker_user_id );
			}
		}

		if ( $booker_user_id > 0 ) {
			$user_ids[] = $booker_user_id;
		}

		$name = self::short( $name );
		if ( '' === $name ) {
			$name = '' !== $email ? $email : __( 'Someone', 'gather-grove-booking' );
		}
		$by = self::short( $by );
		if ( '' !== $by && $by !== $name ) {
			/* translators: 1: who is registered, e.g. "Mia R.", 2: who booked them, e.g. "Dana R.". */
			$name = sprintf( __( '%1$s (booked by %2$s)', 'gather-grove-booking' ), $name, $by );
		}

		return [
			'user_ids' => array_values( array_unique( array_filter( $user_ids, static fn( int $id ): bool => $id > 0 ) ) ),
			'email'    => $email,
			'name'     => $name,
		];
	}

	/**
	 * "Mia Rodriguez" → "Mia R."; one word stays as it is.
	 */
	public static function short( string $full ): string {
		$parts = preg_split( '/\s+/u', trim( $full ) );
		$parts = is_array( $parts ) ? array_values( array_filter( $parts, static fn( string $p ): bool => '' !== $p ) ) : [];
		if ( [] === $parts ) {
			return '';
		}
		if ( 1 === count( $parts ) ) {
			return $parts[0];
		}
		$last    = (string) end( $parts );
		$initial = function_exists( 'mb_substr' ) ? mb_substr( $last, 0, 1 ) : substr( $last, 0, 1 );
		$initial = function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $initial ) : strtoupper( $initial );
		return $parts[0] . ' ' . $initial . '.';
	}

	/**
	 * @param list<int> $ids
	 */
	private function load( array $ids ): void {
		$ids = array_values( array_filter( array_map( 'intval', $ids ), fn( int $id ): bool => $id > 0 && ! isset( $this->clients[ $id ] ) ) );
		if ( [] === $ids ) {
			return;
		}

		global $wpdb;
		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT id, user_id, name, email, household_parent_id FROM %i WHERE FIND_IN_SET( id, %s )',
					DbTables::clients(),
					implode( ',', $chunk )
				)
			);
			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				$this->clients[ (int) $row->id ] = $row;
			}
		}
	}

	/**
	 * A client's own address: WP user first, then the stored copy.
	 */
	private static function own_email( object $client ): string {
		$user_id = (int) ( $client->user_id ?? 0 );
		if ( $user_id > 0 ) {
			$user = get_userdata( $user_id );
			if ( $user && is_email( $user->user_email ) ) {
				return strtolower( (string) $user->user_email );
			}
		}
		$stored = (string) ( $client->email ?? '' );
		return '' !== $stored && is_email( $stored ) ? strtolower( $stored ) : '';
	}

	private static function client_name( object $client ): string {
		$name = trim( (string) ( $client->name ?? '' ) );
		if ( '' !== $name ) {
			return $name;
		}
		$user_id = (int) ( $client->user_id ?? 0 );
		return $user_id > 0 ? self::user_name( $user_id ) : '';
	}

	private static function user_name( int $user_id ): string {
		$user = get_userdata( $user_id );
		if ( ! $user ) {
			return '';
		}
		$full = trim( (string) $user->first_name . ' ' . (string) $user->last_name );
		return '' !== $full ? $full : (string) $user->display_name;
	}
}
