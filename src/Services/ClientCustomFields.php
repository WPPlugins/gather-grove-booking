<?php
/**
 * Custom client fields: which ones show in the Clients list and which ones
 * a search looks in (rule 133 + 248).
 *
 * @package GatherGrove\Booking
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Models\DbTables;

/**
 * The one reader of the custom-field schema outside the client record.
 *
 * 🔑 Veronica (Perform Trieste, an Italian ASD, 2026-11-23): every member has
 * a membership card number (tessera) and the desk looks people up by it. A
 * custom field held it, but only on the client record: not in the Clients
 * list, and no search could find it. Each field now carries two flags set in
 * Settings → General → Custom Client Fields:
 *
 * - `show_in_list` — a column in the Clients list (at most
 *   {@see self::MAX_LIST_COLUMNS}), and a line under the name in the Front
 *   Desk client picker.
 * - `searchable` — the Clients list search, the Front Desk picker, Book a
 *   Client and Enrollments (everything that calls `ClientService::search()`)
 *   also match this field's value.
 *
 * ⚠ Search matches a field's VALUE through `JSON_EXTRACT` on its own slug,
 * never a LIKE over the whole JSON blob — a blob LIKE would match the slugs
 * themselves ("tessera" would find every client) and other fields' values.
 * Matching client ids are resolved first and handed to the fixed list
 * statements as one `FIND_IN_SET` string, the same shape as the "Owes money"
 * filter, so those statements keep their fixed placeholders.
 */
final class ClientCustomFields {

	/** The Clients list gets crowded fast (rule 134 deferred badges for this). */
	public const MAX_LIST_COLUMNS = 3;

	/** Upper bound on ids a custom-field search hands to FIND_IN_SET. */
	public const MAX_MATCHES = 500;

	/**
	 * @return array<int, array{slug:string, label:string, type:string, options:array<int,string>, show_in_list?:bool, searchable?:bool}>
	 */
	public static function schema(): array {
		$schema = SettingsManager::get( 'general.custom_client_fields', [] );

		return is_array( $schema ) ? array_values( array_filter( $schema, 'is_array' ) ) : [];
	}

	/**
	 * Fields shown as Clients list columns, in settings order.
	 *
	 * @return array<int, array{slug:string, label:string, type:string, options:array<int,string>}>
	 */
	public static function list_fields(): array {
		$out = [];
		foreach ( self::schema() as $field ) {
			if ( ! empty( $field['show_in_list'] ) && '' !== (string) ( $field['slug'] ?? '' ) ) {
				$out[] = $field;
			}
			if ( count( $out ) >= self::MAX_LIST_COLUMNS ) {
				break;
			}
		}

		return $out;
	}

	/**
	 * Slugs a search looks in. Only plain values: a Yes / No box holds '1' /
	 * '0' and would match every search for "1".
	 *
	 * @return array<int, string>
	 */
	public static function searchable_slugs(): array {
		$out = [];
		foreach ( self::schema() as $field ) {
			$slug = sanitize_key( (string) ( $field['slug'] ?? '' ) );
			if ( '' === $slug || empty( $field['searchable'] ) || 'checkbox' === ( $field['type'] ?? '' ) ) {
				continue;
			}
			$out[] = $slug;
		}

		return $out;
	}

	/**
	 * Client ids whose searchable fields contain `$search`, comma-separated
	 * for FIND_IN_SET. '' when nothing can match (no search, no searchable
	 * field, no hit) — callers bind it so the clause matches nobody.
	 */
	public static function matching_client_ids( string $search ): string {
		global $wpdb;

		$search = trim( $search );
		$slugs  = self::searchable_slugs();
		if ( '' === $search || [] === $slugs ) {
			return '';
		}

		$like = '%' . $wpdb->esc_like( $search ) . '%';
		$ids  = [];

		// ⚠ One fixed statement per field (at most 10), never a WHERE built
		// from a list: the wp.org scanner refuses interpolated SQL, and the
		// field count is small. The JSON path is bound; the slug is
		// sanitize_key() output, quoted so a hyphen stays part of the key.
		foreach ( $slugs as $slug ) {
			$found = $wpdb->get_col(
				$wpdb->prepare(
					'SELECT id FROM %i WHERE custom_fields IS NOT NULL AND JSON_UNQUOTE( JSON_EXTRACT( custom_fields, %s ) ) LIKE %s ORDER BY id ASC LIMIT %d',
					DbTables::clients(),
					'$."' . $slug . '"',
					$like,
					self::MAX_MATCHES
				)
			);
			foreach ( is_array( $found ) ? $found : [] as $id ) {
				$ids[ (int) $id ] = true;
			}
			if ( count( $ids ) >= self::MAX_MATCHES ) {
				break;
			}
		}
		$ids = array_slice( array_keys( $ids ), 0, self::MAX_MATCHES );

		if ( ! is_array( $ids ) || [] === $ids ) {
			return '';
		}

		return implode( ',', array_map( 'intval', $ids ) );
	}

	/**
	 * A client's values for the given fields, ready to print ('' = blank).
	 *
	 * @param string|null                     $json   The row's `custom_fields`.
	 * @param array<int, array<string,mixed>> $fields From {@see self::list_fields()}.
	 * @return array<string, string> slug => display value.
	 */
	public static function display_values( ?string $json, array $fields ): array {
		$values = '' !== (string) $json ? json_decode( (string) $json, true ) : [];
		if ( ! is_array( $values ) ) {
			$values = [];
		}

		$out = [];
		foreach ( $fields as $field ) {
			$slug  = (string) ( $field['slug'] ?? '' );
			$value = isset( $values[ $slug ] ) && is_scalar( $values[ $slug ] ) ? trim( (string) $values[ $slug ] ) : '';
			if ( 'checkbox' === ( $field['type'] ?? '' ) ) {
				$value = '1' === $value ? __( 'Yes', 'gather-grove-booking' ) : ( '0' === $value ? __( 'No', 'gather-grove-booking' ) : '' );
			}
			$out[ $slug ] = $value;
		}

		return $out;
	}

	/**
	 * "Membership card no. 1234 · Level Gold" for a picker line; '' when the
	 * client has none of the list fields filled in.
	 */
	public static function summary_line( ?string $json ): string {
		$fields = self::list_fields();
		if ( [] === $fields ) {
			return '';
		}

		$parts  = [];
		$values = self::display_values( $json, $fields );
		foreach ( $fields as $field ) {
			$value = $values[ (string) $field['slug'] ] ?? '';
			if ( '' !== $value ) {
				$parts[] = (string) $field['label'] . ' ' . $value;
			}
		}

		return implode( ' · ', $parts );
	}
}
