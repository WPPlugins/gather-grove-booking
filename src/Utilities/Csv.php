<?php
/**
 * CSV cell neutralisation (audit B20).
 *
 * Every export writes member-controlled text (display names, phones, tags)
 * with fputcsv, which quotes but does not neutralise. A value beginning with
 * = + - @ is executed as a formula the moment the studio opens the file in
 * Excel / Sheets / Numbers ("=cmd|…", "=HYPERLINK(…)"), and a leading tab or
 * carriage return is the classic way to smuggle one past a naive check.
 *
 * @package GatherGrove\Booking\Utilities
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class Csv {

	/**
	 * Returns a value safe to hand to fputcsv: a leading formula trigger is
	 * prefixed with an apostrophe, which spreadsheets render as literal text.
	 * Numbers and empty values pass through untouched; non-strings are cast.
	 *
	 * @param mixed $value Any scalar.
	 */
	public static function cell( $value ): string {
		$value = (string) ( is_scalar( $value ) || null === $value ? $value : '' );
		if ( '' === $value || is_numeric( $value ) ) {
			return $value; // A number (even a negative one) is data, not a formula.
		}
		// Strip the whitespace a formula can hide behind, then look at the
		// first REAL character.
		$lead = ltrim( $value, " \t\r\n" );
		if ( '' !== $lead && false !== strpos( "=+-@\t\r", $lead[0] ) ) {
			return "'" . $value;
		}

		return $value;
	}

	/**
	 * Streams a CSV download to the browser and exits: sends the headers,
	 * writes the heading row, then every data row through {@see row()}.
	 *
	 * php://output is the response stream, not a file on disk — WP_Filesystem
	 * does not apply to a download. Every exporter (rule 59) shares this one
	 * loop so the neutralisation cannot be skipped by a new screen.
	 *
	 * @param string                             $filename Attachment filename.
	 * @param array<int, string>                 $header   Heading row; empty to omit.
	 * @param iterable<array<int|string, mixed>> $rows     Data rows.
	 */
	public static function stream( string $filename, array $header, iterable $rows ): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . sanitize_file_name( $filename ) );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- response stream, not a file.

		if ( ! empty( $header ) ) {
			fputcsv( $out, $header );
		}

		foreach ( $rows as $row ) {
			fputcsv( $out, self::row( (array) $row ) );
		}

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- response stream, not a file.
		exit;
	}

	/**
	 * Neutralises every cell of a row.
	 *
	 * @param array<int|string, mixed> $row
	 * @return array<int|string, string>
	 */
	public static function row( array $row ): array {
		return array_map( [ self::class, 'cell' ], $row );
	}
}
