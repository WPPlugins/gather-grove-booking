<?php
/**
 * Booking's emails, manageable from Pulse → Messages (core 0.69.0,
 * `ManageableMessages`; rule 180).
 *
 * The object core's `MessageRegistry::manager( 'booking.<id>' )` hands to the
 * managing plugin. Every write lands in BOOKING's own storage (Rob, decision
 * 1): wording in `gather_grove_email.templates.{tpl}` through
 * {@see TemplateStore}, on/off in `gather_grove_automations.{type}.enabled`
 * (or the three transactional settings) through {@see AutomationSwitch} —
 * so an edit survives Pulse being switched off. Both record core's EditLog
 * and fire `MessageRegistry::ACTION_CHANGED`.
 *
 * 🚨 This class implements core's interface, so it must never be LOADED
 * unless that interface exists (a stale sibling can win core arbitration
 * with a copy older than 0.69.0). {@see register()} checks
 * `interface_exists` before naming it — MessageHandshake calls that, never
 * `new BookingMessages` directly.
 *
 * @package GatherGrove\Booking\Integrations\Messages
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Integrations\Messages;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Automations\AutomationSwitch;
use GatherGrove\Booking\Automations\AutomationType;
use GatherGrove\Booking\Automations\MessageCatalog;
use GatherGrove\Booking\Automations\MessageHandshake;
use GatherGrove\Booking\Admin\Settings\EmailSettings;
use GatherGrove\Booking\Notifications\EmailNotification;
use GatherGrove\Booking\Notifications\EmailPreview;
use GatherGrove\Booking\Notifications\TemplateStore;
use GatherGrove\Booking\Notifications\TokenCatalog;
use GatherGrove\Core\Messages\ManageableMessages;

final class BookingMessages implements ManageableMessages {

	/** The capability a user needs on top of the managing plugin's own. */
	public const CAPABILITY = 'gg_manage_settings';

	public function plugin(): string {
		return MessageHandshake::PLUGIN;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	public function describe( string $key ): ?array {
		$id = MessageCatalog::id_from_key( $key );
		if ( null === $id ) {
			return null;
		}

		$tpl    = MessageCatalog::template( $id );
		$locked = MessageCatalog::locked( $id );
		$fields = [];
		if ( null !== $tpl ) {
			$labels = self::field_labels();
			foreach ( EmailSettings::template_fields( $tpl ) as $field ) {
				$entry = [
					'label'     => $labels[ $field ] ?? $field,
					'multiline' => in_array( $field, [ 'body', 'extra_info', 'signoff' ], true ),
					'locked'    => isset( $locked[ $field ] ),
				];
				if ( isset( $locked[ $field ] ) ) {
					$entry['locked_reason'] = $locked[ $field ];
				}
				$fields[ $field ] = $entry;
			}
		}

		return [
			'capability'  => self::CAPABILITY,
			'switch'      => MessageCatalog::switch( $id ),
			'editable'    => null !== $tpl,
			'fields'      => $fields,
			'fixed_parts' => MessageCatalog::fixed_parts( $id ),
			'tokens'      => null !== $tpl ? TokenCatalog::for_template( $tpl ) : [],
			'overrides'   => $this->overrides( $id ),
			'settings'    => $this->settings_link( $id ),
			'manage_url'  => $this->manage_url( $id ),
		];
	}

	public function set_enabled( string $key, bool $on, array $by ): true|\WP_Error {
		$id = MessageCatalog::id_from_key( $key );
		if ( null === $id ) {
			return self::unknown();
		}
		return AutomationSwitch::set( $id, $on, $by );
	}

	/**
	 * @return array{fields: array<string, array{value:string, default:string}>, revision:string}|null
	 */
	public function template( string $key ): ?array {
		$tpl = $this->tpl( $key );
		return null === $tpl ? null : TemplateStore::get( $tpl );
	}

	public function save_template( string $key, array $fields, string $revision, array $by ): true|\WP_Error {
		$tpl = $this->tpl( $key );
		if ( null === $tpl ) {
			return self::unknown();
		}
		return TemplateStore::save( $tpl, $fields, $revision, $by );
	}

	public function reset_template( string $key, array $by ): true|\WP_Error {
		$tpl = $this->tpl( $key );
		if ( null === $tpl ) {
			return self::unknown();
		}
		return TemplateStore::reset( $tpl, $by );
	}

	/**
	 * @return array{subject:string, html:string}|\WP_Error
	 */
	public function preview( string $key, array $fields = [] ): array|\WP_Error {
		if ( null === MessageCatalog::id_from_key( $key ) ) {
			return self::unknown();
		}
		$tpl = $this->tpl( $key );
		if ( null === $tpl ) {
			return new \WP_Error( 'gg_message_no_preview', __( 'Booking cannot show this email yet.', 'gather-grove-booking' ) );
		}
		$rendered = EmailPreview::render( $tpl, $fields );
		if ( is_wp_error( $rendered ) ) {
			return new \WP_Error( 'gg_message_no_preview', $rendered->get_error_message() );
		}
		return [
			'subject' => (string) $rendered['subject'],
			'html'    => (string) $rendered['html'],
		];
	}

	/**
	 * A test send: sample data, `[Test]` subject, the test tag (so it never
	 * counts as sent) and no gg_notifications_log row (wp_mail directly —
	 * not the throttle, which writes one).
	 */
	public function send_test( string $key, string $to, array $fields = [] ): true|\WP_Error {
		$to = trim( $to );
		if ( '' === $to || ! is_email( $to ) ) {
			return new \WP_Error( 'gg_message_bad_address', __( 'That is not an email address.', 'gather-grove-booking' ) );
		}
		$preview = $this->preview( $key, $fields );
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}

		$headers  = EmailNotification::sender_headers();
		$registry = MessageHandshake::REGISTRY;
		if ( MessageHandshake::available() && method_exists( $registry, 'tag' ) ) {
			$headers = array_merge( $headers, (array) $registry::tag( $key, [ 'test' => true ] ) );
		}

		/* translators: %s: the email's subject line */
		$subject = sprintf( __( '[Test] %s', 'gather-grove-booking' ), $preview['subject'] );
		if ( ! wp_mail( $to, $subject, $preview['html'], $headers ) ) {
			return new \WP_Error( 'gg_message_send_failed', __( 'The test email could not be sent.', 'gather-grove-booking' ) );
		}
		return true;
	}

	// ---------------------------------------------------------------------
	// Internals
	// ---------------------------------------------------------------------

	/**
	 * The field labels, translated.
	 *
	 * @return array<string, string>
	 */
	private static function field_labels(): array {
		return [
			'subject'    => __( 'Subject', 'gather-grove-booking' ),
			'heading'    => __( 'Heading', 'gather-grove-booking' ),
			'body'       => __( 'Message', 'gather-grove-booking' ),
			'extra_info' => __( 'Tip box', 'gather-grove-booking' ),
			'signoff'    => __( 'Sign-off', 'gather-grove-booking' ),
			'cta_label'  => __( 'Button label', 'gather-grove-booking' ),
			'cta_url'    => __( 'Button link', 'gather-grove-booking' ),
		];
	}

	private function tpl( string $key ): ?string {
		$id = MessageCatalog::id_from_key( $key );
		return null === $id ? null : MessageCatalog::template( $id );
	}

	private static function unknown(): \WP_Error {
		return new \WP_Error( 'gg_message_unknown', __( 'Booking does not send that email.', 'gather-grove-booking' ) );
	}

	/**
	 * Booking's own screen for this message.
	 */
	private function manage_url( string $id ): string {
		if ( AutomationType::exists( $id ) ) {
			return MessageHandshake::manage_url( $id );
		}
		$tpl = MessageCatalog::template( $id );
		$url = admin_url( 'admin.php?page=gg-booking-settings&tab=email&subtab=templates' );
		return null !== $tpl ? $url . '#gg-tpl-row-' . $tpl : $url;
	}

	/**
	 * Where the rest of this message's settings live (timing, extras).
	 *
	 * @return array{label:string, url:string}|null
	 */
	private function settings_link( string $id ): ?array {
		if ( AutomationType::exists( $id ) ) {
			return [
				'label' => __( 'Timing and other settings for this email stay in Booking → Settings → Email → Automated.', 'gather-grove-booking' ),
				'url'   => MessageHandshake::manage_url( $id ),
			];
		}
		switch ( $id ) {
			case 'document_expiry_reminder':
				return [
					'label' => __( 'Its other settings are in Booking → Settings → Booking → Medical certificates.', 'gather-grove-booking' ),
					'url'   => admin_url( 'admin.php?page=gg-booking-settings&tab=booking' ),
				];
			case 'waiver_reminder':
			case 'email_verification':
				return [
					'label' => __( 'Its other settings are in Booking → Settings → General.', 'gather-grove-booking' ),
					'url'   => admin_url( 'admin.php?page=gg-booking-settings&tab=general' ),
				];
			case 'monthly_instructor_report':
			case 'reminder':
			case 'booking_late_cancelled':
			case 'refund_issued':
			case 'credit_adjusted':
			case 'sessions_adjusted':
			case 'invoice_voided':
				return [
					'label' => __( 'Its other settings are in Booking → Settings → Notifications.', 'gather-grove-booking' ),
					'url'   => admin_url( 'admin.php?page=gg-booking-settings&tab=notifications' ),
				];
		}
		return null;
	}

	/**
	 * "On for 2 classes · Off for 1 class" when classes switch a per-class
	 * automation for themselves (shown read-only — the switch here never
	 * overrides them, G6). One bounded query.
	 *
	 * @return array{label:string, url:string}|null
	 */
	private function overrides( string $id ): ?array {
		global $wpdb;

		if ( ! AutomationType::is_per_class( $id ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.meta_value AS v, COUNT(*) AS n
				 FROM {$wpdb->postmeta} pm
				 JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				 WHERE pm.meta_key = %s
				   AND pm.meta_value IN ('0','1')
				   AND p.post_type = %s
				   AND p.post_status NOT IN ('trash','auto-draft')
				 GROUP BY pm.meta_value",
				'gg_class_notif_' . $id . '_enabled',
				'ggrove_class'
			)
		);
		$on  = 0;
		$off = 0;
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( '1' === (string) $row->v ) {
				$on = (int) $row->n;
			} else {
				$off = (int) $row->n;
			}
		}
		if ( 0 === $on && 0 === $off ) {
			return null;
		}

		$parts = [];
		if ( $on > 0 ) {
			/* translators: %d: number of classes */
			$parts[] = sprintf( _n( 'On for %d class', 'On for %d classes', $on, 'gather-grove-booking' ), $on );
		}
		if ( $off > 0 ) {
			/* translators: %d: number of classes */
			$parts[] = sprintf( _n( 'Off for %d class', 'Off for %d classes', $off, 'gather-grove-booking' ), $off );
		}

		return [
			'label' => implode( ' · ', $parts ),
			'url'   => admin_url( 'edit.php?post_type=ggrove_class' ),
		];
	}
}
