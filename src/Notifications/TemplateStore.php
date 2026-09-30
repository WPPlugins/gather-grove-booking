<?php
/**
 * The ONE writer of email wording from outside Booking's own settings form
 * (rule 180, 1.210.0).
 *
 * Wording lives in `gather_grove_email.templates.{tpl}.{field}` — a nested
 * option Booking's Settings → Email form also saves, and whose sanitizer
 * rebuilds the array. Every write here is a read-modify-write of the WHOLE
 * option, through `SettingsManager::replace_group()`:
 *
 *   1. refuse locked and unknown fields (`gg_message_locked`);
 *   2. sanitise with `EmailSettings::sanitize_template_row()` — the same
 *      function the form uses;
 *   3. re-read the stored row and compare its revision (`gg_message_conflict`
 *      when someone else saved first);
 *   4. write the whole option;
 *   5. drop stray FLAT `templates.*` keys (what `SettingsManager::set()` of a
 *      dotted key leaves behind — they shadow the nested value). Each is
 *      folded into the nested row first: it is the value in force, so the
 *      write changes nothing a member sees except the edited field;
 *   6. record `EditLog` and fire `MessageRegistry::ACTION_CHANGED`.
 *
 * 🚨 Never `SettingsManager::set( 'email.templates.x.subject', … )`: it
 * stores a flat key the settings screens cannot see.
 *
 * A value equal to the default is stored blank ("use the default"), so a
 * later change to the shipped default reaches the studio. The exception is a
 * `notice_default` callout (the reminder's tips box), where blank means
 * HIDDEN: equal-to-default removes the key (never saved → default shows).
 *
 * The owner's own form writes the option through the Settings API; the
 * `update_option_gather_grove_email` hook ({@see on_option_updated()}) turns
 * those saves into EditLog entries with `source: owner` — skipped while this
 * class is writing, so every path logs exactly once.
 *
 * @package GatherGrove\Booking\Notifications
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Notifications;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\EmailSettings;
use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Automations\MessageCatalog;
use GatherGrove\Booking\Automations\MessageHandshake;

final class TemplateStore {

	/** Core's edit log, by name (core 0.69.0; feature-detected). */
	public const EDIT_LOG = 'GatherGrove\\Core\\Messages\\EditLog';

	/** True while this class writes the option, so the owner hook stays quiet. */
	private static bool $writing = false;

	private static bool $hooked = false;

	private function __construct() {
	}

	/**
	 * Wires the owner-save hook. Idempotent.
	 */
	public static function register_hooks(): void {
		if ( self::$hooked ) {
			return;
		}
		self::$hooked = true;
		add_action( 'update_option_' . EmailSettings::OPTION, [ self::class, 'on_option_updated' ], 10, 2 );
	}

	/**
	 * Tests only.
	 */
	public static function reset_for_tests(): void {
		self::$hooked  = false;
		self::$writing = false;
	}

	/**
	 * The template's wording: each field's stored value and default, plus the
	 * revision a save must hand back. Null for an unknown template.
	 *
	 * `value` is what the studio has saved ('' = the default is used). For a
	 * `notice_default` callout never saved, `value` is the default text (it
	 * shows); saved blank, it is '' (hidden).
	 *
	 * @return array{fields: array<string, array{value:string, default:string}>, revision:string}|null
	 */
	public static function get( string $tpl ): ?array {
		$fields = EmailSettings::template_fields( $tpl );
		if ( [] === $fields ) {
			return null;
		}

		$row      = self::stored_row( $tpl );
		$defaults = self::defaults( $tpl );
		$out      = [];
		foreach ( $fields as $field ) {
			if ( self::is_notice( $tpl, $field ) && ! array_key_exists( $field, $row ) ) {
				$value = $defaults[ $field ];
			} else {
				$value = is_scalar( $row[ $field ] ?? null ) ? (string) $row[ $field ] : '';
			}
			$out[ $field ] = [
				'value'   => $value,
				'default' => $defaults[ $field ],
			];
		}

		return [
			'fields'   => $out,
			'revision' => self::revision_of( $row ),
		];
	}

	/**
	 * The shipped wording of each field.
	 *
	 * @return array<string, string>
	 */
	public static function defaults( string $tpl ): array {
		$info = EmailSettings::get_template_keys()[ $tpl ] ?? [];
		$out  = [];
		foreach ( EmailSettings::template_fields( $tpl ) as $field ) {
			$out[ $field ] = self::is_notice( $tpl, $field )
				? EmailSettings::default_notice( $tpl )
				: (string) ( $info[ $field ] ?? '' );
		}
		return $out;
	}

	/**
	 * Save new wording for the fields in `$fields` (the others are kept).
	 *
	 * @param array<string, mixed>              $fields   field → new value.
	 * @param array{user_id?:int, source?:string} $by     Who, from where.
	 * @return true|\WP_Error
	 */
	public static function save( string $tpl, array $fields, string $revision, array $by ): true|\WP_Error {
		$allowed = EmailSettings::template_fields( $tpl );
		$id      = MessageCatalog::id_for_template( $tpl );
		if ( [] === $allowed || null === $id ) {
			return new \WP_Error( 'gg_message_unknown', __( 'That email has no wording to edit.', 'gather-grove-booking' ) );
		}

		$locked = MessageCatalog::locked( $id );
		foreach ( array_keys( $fields ) as $field ) {
			$field = (string) $field;
			if ( ! in_array( $field, $allowed, true ) || isset( $locked[ $field ] ) ) {
				return new \WP_Error(
					'gg_message_locked',
					/* translators: %s: field id */
					sprintf( __( 'The "%s" part of this email cannot be changed here.', 'gather-grove-booking' ), $field ),
					[ 'field' => $field ]
				);
			}
			if ( ! is_scalar( $fields[ $field ] ) && null !== $fields[ $field ] ) {
				return new \WP_Error( 'gg_message_locked', __( 'Each part of the wording must be text.', 'gather-grove-booking' ), [ 'field' => $field ] );
			}
		}

		$option = self::read_option();
		$row    = self::row_from( self::without_flat_keys( $option ), $tpl );
		if ( ! hash_equals( self::revision_of( $row ), $revision ) ) {
			return self::conflict( $tpl );
		}

		$defaults = self::defaults( $tpl );
		$clean    = EmailSettings::sanitize_template_row( $tpl, array_map( 'strval', $fields ), $row );
		$new_row  = $row;
		$before   = [];
		foreach ( array_keys( $fields ) as $field ) {
			$field     = (string) $field;
			$value     = (string) ( $clean[ $field ] ?? '' );
			$old_value = self::field_value( $tpl, $row, $field );
			if ( self::is_notice( $tpl, $field ) && trim( $value ) === trim( $defaults[ $field ] ) ) {
				unset( $new_row[ $field ] ); // Never saved → the default shows.
			} else {
				$new_row[ $field ] = ( '' !== $defaults[ $field ] && $value === $defaults[ $field ] ) ? '' : $value;
			}
			if ( self::field_value( $tpl, $new_row, $field ) !== $old_value ) {
				$before[ $field ] = $old_value;
			}
		}

		if ( [] === $before && self::without_flat_keys( $option ) === $option ) {
			return true;
		}

		self::write( $option, $tpl, $new_row );

		if ( [] !== $before ) {
			self::announce( $id, 'wording', $before, $by );
		}
		return true;
	}

	/**
	 * Back to the shipped wording: every field blank, a notice callout back to
	 * never-saved (its default text shows again).
	 *
	 * @param array{user_id?:int, source?:string} $by Who, from where.
	 * @return true|\WP_Error
	 */
	public static function reset( string $tpl, array $by ): true|\WP_Error {
		$fields = EmailSettings::template_fields( $tpl );
		$id     = MessageCatalog::id_for_template( $tpl );
		if ( [] === $fields || null === $id ) {
			return new \WP_Error( 'gg_message_unknown', __( 'That email has no wording to reset.', 'gather-grove-booking' ) );
		}

		$option  = self::read_option();
		$row     = self::row_from( self::without_flat_keys( $option ), $tpl );
		$locked  = MessageCatalog::locked( $id );
		$new_row = [];
		$before  = [];
		foreach ( $fields as $field ) {
			$old = self::field_value( $tpl, $row, $field );
			if ( isset( $locked[ $field ] ) ) {
				// A locked field is not ours to change from here — keep it.
				if ( array_key_exists( $field, $row ) ) {
					$new_row[ $field ] = $row[ $field ];
				}
				continue;
			}
			if ( ! self::is_notice( $tpl, $field ) ) {
				$new_row[ $field ] = '';
			}
			if ( self::field_value( $tpl, $new_row, $field ) !== $old ) {
				$before[ $field ] = $old;
			}
		}

		if ( [] === $before ) {
			return true;
		}

		self::write( $option, $tpl, $new_row );
		self::announce( $id, 'reset', $before, $by );
		return true;
	}

	/**
	 * `update_option_gather_grove_email`: a save from Booking's own form (or
	 * any writer other than this class). Records one EditLog entry per
	 * template whose wording changed, `source: owner`.
	 *
	 * @param mixed $old Old option value.
	 * @param mixed $new New option value.
	 */
	public static function on_option_updated( $old, $new ): void {
		if ( self::$writing ) {
			return;
		}
		$old = is_array( $old ) ? $old : [];
		$new = is_array( $new ) ? $new : [];

		$by = [
			'user_id' => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
			'source'  => 'owner',
		];

		foreach ( array_keys( EmailSettings::get_template_keys() ) as $tpl ) {
			$id = MessageCatalog::id_for_template( (string) $tpl );
			if ( null === $id ) {
				continue;
			}
			$old_row = self::row_from( $old, (string) $tpl );
			$new_row = self::row_from( $new, (string) $tpl );
			$before  = [];
			foreach ( EmailSettings::template_fields( (string) $tpl ) as $field ) {
				$was = self::field_value( (string) $tpl, $old_row, $field );
				if ( self::field_value( (string) $tpl, $new_row, $field ) !== $was ) {
					$before[ $field ] = $was;
				}
			}
			if ( [] !== $before ) {
				self::announce( $id, 'wording', $before, $by );
			}
		}
	}

	/**
	 * The revision token of a stored row.
	 *
	 * @param array<string, mixed> $row
	 */
	public static function revision_of( array $row ): string {
		ksort( $row );
		return md5( (string) wp_json_encode( $row ) );
	}

	// ---------------------------------------------------------------------
	// Internals
	// ---------------------------------------------------------------------

	/**
	 * What a field SAYS for the purpose of "did it change": the stored value,
	 * except a never-saved notice callout, which says its default.
	 *
	 * @param array<string, mixed> $row
	 */
	private static function field_value( string $tpl, array $row, string $field ): string {
		if ( self::is_notice( $tpl, $field ) && ! array_key_exists( $field, $row ) ) {
			return self::defaults( $tpl )[ $field ] ?? '';
		}
		return is_scalar( $row[ $field ] ?? null ) ? (string) $row[ $field ] : '';
	}

	private static function is_notice( string $tpl, string $field ): bool {
		$info = EmailSettings::get_template_keys()[ $tpl ] ?? [];
		return 'extra_info' === $field && ! empty( $info['notice_default'] );
	}

	/**
	 * The option as stored right now (not SettingsManager's request cache).
	 *
	 * @return array<string, mixed>
	 */
	private static function read_option(): array {
		$option = get_option( EmailSettings::OPTION, [] );
		return is_array( $option ) ? $option : [];
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function stored_row( string $tpl ): array {
		return self::row_from( self::without_flat_keys( self::read_option() ), $tpl );
	}

	/**
	 * @param array<string, mixed> $option
	 * @return array<string, mixed>
	 */
	private static function row_from( array $option, string $tpl ): array {
		$templates = is_array( $option['templates'] ?? null ) ? $option['templates'] : [];
		return is_array( $templates[ $tpl ] ?? null ) ? $templates[ $tpl ] : [];
	}

	/**
	 * The option with stray flat dotted keys folded into the nested shape
	 * (the flat value is the one in force — it wins) and removed.
	 *
	 * @param array<string, mixed> $option
	 * @return array<string, mixed>
	 */
	private static function without_flat_keys( array $option ): array {
		return SettingsManager::fold_flat_keys( $option );
	}

	/**
	 * Write the whole option with one row replaced.
	 *
	 * @param array<string, mixed> $option  The option as read.
	 * @param array<string, mixed> $new_row The template's new row.
	 */
	private static function write( array $option, string $tpl, array $new_row ): void {
		$option = self::without_flat_keys( $option );
		if ( ! is_array( $option['templates'] ?? null ) ) {
			$option['templates'] = [];
		}
		$option['templates'][ $tpl ] = $new_row;

		self::$writing = true;
		try {
			SettingsManager::replace_group( 'email', $option );
		} finally {
			self::$writing = false;
		}
	}

	/**
	 * `gg_message_conflict`, carrying the fresh wording.
	 */
	private static function conflict( string $tpl ): \WP_Error {
		$edits = self::edit_log_available() ? ( self::EDIT_LOG )::for( MessageHandshake::key( (string) MessageCatalog::id_for_template( $tpl ) ) ) : [];
		return new \WP_Error(
			'gg_message_conflict',
			__( 'Someone else changed this email since you opened it.', 'gather-grove-booking' ),
			[
				'current'   => self::get( $tpl ),
				'last_edit' => $edits[0] ?? null,
			]
		);
	}

	/**
	 * EditLog + ACTION_CHANGED for one message.
	 *
	 * @param array<string, string>               $before Field → value before the change.
	 * @param array{user_id?:int, source?:string} $by     Who, from where.
	 */
	private static function announce( string $id, string $what, array $before, array $by ): void {
		$key = MessageHandshake::key( $id );
		$by  = [
			'user_id' => (int) ( $by['user_id'] ?? 0 ),
			'source'  => (string) ( $by['source'] ?? 'owner' ),
		];
		if ( self::edit_log_available() ) {
			( self::EDIT_LOG )::record( $key, $what, $before, $by );
		}
		$registry = MessageHandshake::REGISTRY;
		if ( MessageHandshake::available() && defined( $registry . '::ACTION_CHANGED' ) ) {
			do_action( $registry::ACTION_CHANGED, $key, $what, $by );
		}
	}

	private static function edit_log_available(): bool {
		return class_exists( self::EDIT_LOG );
	}
}
