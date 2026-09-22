<?php
/**
 * Immutable value object representing one schedule block on a class.
 *
 * A class with multiple schedule blocks runs on multiple recurrence patterns
 * with potentially different instructors, locations, or capacities — for
 * example "Mon/Wed/Fri 6:30 PM with Pam" and "Tues/Fri/Sat 9:30 AM with Jon"
 * are two blocks on the same class.
 *
 * Each block wraps a RecurrenceRule (the date/time grid) and a small set of
 * optional overrides. Override fields default to null, in which case the
 * generator falls back to the class-level meta.
 *
 * Strict validation is intentional: bad blocks must fail loudly at parse
 * time (see ScheduleBlocks::from_post()) rather than silently insert wrong
 * sessions.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Utilities;

defined( 'ABSPATH' ) || exit;

final class ScheduleBlock {

	/** Sentinel ID used by the v1 migration for the single existing block. */
	public const PRIMARY_ID = 'primary';

	/** @var string Stable per-block identifier. Used to tag generated sessions. */
	private string $id;

	/** @var string Optional human label (e.g. "Mon/Wed/Fri 6:30 PM with Pam"). */
	private string $label;

	/** @var RecurrenceRule The block's date/time grid. */
	private RecurrenceRule $rule;

	/** @var int|null Override for class-level instructor. Null = inherit. */
	private ?int $instructor_id;

	/** @var int|null Override for class-level location. Null = inherit. */
	private ?int $location_id;

	/** @var int|null Override for class-level room. Null = inherit. Rooms are
	 * a separate axis from location — a block can override one without the
	 * other. Phase 3 Stage 2 addition. */
	private ?int $room_id;

	/** @var int|null Override for class-level capacity. Null = inherit. */
	private ?int $capacity;

	/** @var string|null Per-block start date (Y-m-d) or null = inherit class start. */
	private ?string $start_date;

	private function __construct(
		string $id,
		string $label,
		RecurrenceRule $rule,
		?int $instructor_id,
		?int $location_id,
		?int $room_id,
		?int $capacity,
		?string $start_date
	) {
		$this->id            = $id;
		$this->label         = $label;
		$this->rule          = $rule;
		$this->instructor_id = $instructor_id;
		$this->location_id   = $location_id;
		$this->room_id       = $room_id;
		$this->capacity      = $capacity;
		$this->start_date    = $start_date;
	}

	/**
	 * Builds a ScheduleBlock from one entry of a gg_class_schedule_blocks
	 * JSON array.
	 *
	 * Expected shape:
	 * {
	 *   "id":            "primary",
	 *   "label":         "Mon/Wed/Fri 6:30 PM with Pam",
	 *   "rrule":         { freq, byday, byhour, byminute, duration_minutes, until },
	 *   "instructor_id": 42        | null,
	 *   "location_id":   5         | null,
	 *   "capacity":      20        | null,
	 *   "start_date":    "2026-05-04" | null
	 * }
	 *
	 * Only `id` and `rrule` are required.
	 *
	 * @throws \InvalidArgumentException When the entry or its embedded rrule
	 *                                   fails validation.
	 */
	public static function from_array( array $data ): self {
		$id = isset( $data['id'] ) ? (string) $data['id'] : '';
		if ( '' === $id ) {
			throw new \InvalidArgumentException( 'ScheduleBlock: id is required.' );
		}

		$label = isset( $data['label'] ) ? (string) $data['label'] : '';

		$rrule = $data['rrule'] ?? null;
		if ( ! is_array( $rrule ) ) {
			throw new \InvalidArgumentException(
				esc_html( sprintf( 'ScheduleBlock %s: rrule must be an object.', $id ) )
			);
		}

		// Re-encode and hand off to RecurrenceRule so a single parser owns
		// validation of the date/time grid. Throws InvalidArgumentException
		// on any bad field — bubbles up to the caller.
		$rule = RecurrenceRule::from_json( (string) wp_json_encode( $rrule ) );

		$instructor_id = self::nullable_int( $data, 'instructor_id', $id );
		$location_id   = self::nullable_int( $data, 'location_id',   $id );
		$room_id       = self::nullable_int( $data, 'room_id',       $id );
		$capacity      = self::nullable_int( $data, 'capacity',      $id );

		$start_date = $data['start_date'] ?? null;
		if ( null !== $start_date ) {
			if ( ! is_string( $start_date ) ) {
				throw new \InvalidArgumentException(
					esc_html( sprintf( 'ScheduleBlock %s: start_date must be a string or null.', $id ) )
				);
			}
			$start_date = '' === $start_date ? null : $start_date;
			if ( null !== $start_date ) {
				$parsed = \DateTimeImmutable::createFromFormat( 'Y-m-d', $start_date, new \DateTimeZone( 'UTC' ) );
				if ( false === $parsed ) {
					throw new \InvalidArgumentException(
						esc_html( sprintf( 'ScheduleBlock %s: start_date "%s" is not a valid Y-m-d date.', $id, $start_date ) )
					);
				}
			}
		}

		return new self( $id, $label, $rule, $instructor_id, $location_id, $room_id, $capacity, $start_date );
	}

	/**
	 * Reads an optional integer field, returning null when absent or
	 * literal null.
	 */
	private static function nullable_int( array $data, string $key, string $block_id ): ?int {
		if ( ! array_key_exists( $key, $data ) || null === $data[ $key ] ) {
			return null;
		}
		if ( ! is_int( $data[ $key ] ) && ! ctype_digit( (string) $data[ $key ] ) ) {
			throw new \InvalidArgumentException(
				esc_html( sprintf( 'ScheduleBlock %s: %s must be an integer or null.', $block_id, $key ) )
			);
		}
		$value = (int) $data[ $key ];
		return $value > 0 ? $value : null;
	}

	// -------------------------------------------------------------------------
	// Resolution helpers — apply the class-level fallback for unset overrides.
	// -------------------------------------------------------------------------

	public function resolved_instructor_id( int $class_default ): int {
		return null !== $this->instructor_id ? $this->instructor_id : $class_default;
	}

	public function resolved_location_id( int $class_default ): int {
		return null !== $this->location_id ? $this->location_id : $class_default;
	}

	/**
	 * Returns the resolved room ID for this block, or 0 (no room assigned)
	 * if neither the block nor the class default carries a room. NULL is
	 * the legitimate "no room assigned" state at every level — rule 122 —
	 * so 0 here flows through to `gg_sessions.room_id = NULL` at insert.
	 */
	public function resolved_room_id( int $class_default ): int {
		return null !== $this->room_id ? $this->room_id : $class_default;
	}

	public function resolved_capacity( int $class_default ): int {
		return null !== $this->capacity ? $this->capacity : $class_default;
	}

	public function resolved_start_date( string $class_default ): string {
		return null !== $this->start_date ? $this->start_date : $class_default;
	}

	// -------------------------------------------------------------------------
	// Getters
	// -------------------------------------------------------------------------

	public function get_id(): string {
		return $this->id;
	}

	public function get_label(): string {
		return $this->label;
	}

	public function get_rule(): RecurrenceRule {
		return $this->rule;
	}

	public function get_instructor_override(): ?int {
		return $this->instructor_id;
	}

	public function get_location_override(): ?int {
		return $this->location_id;
	}

	public function get_room_override(): ?int {
		return $this->room_id;
	}

	public function get_capacity_override(): ?int {
		return $this->capacity;
	}

	public function get_start_date_override(): ?string {
		return $this->start_date;
	}
}
