<?php
/**
 * Email deliverability health check.
 *
 * Detects the common "studio emails land in spam / look like WordPress"
 * trap — surfaced passively on the System Status page and via a dismissible
 * admin notice (EmailDeliverabilityNotice). Two heuristics:
 *
 *   1. Is a mail-delivery (SMTP / API) plugin active? Booking does not send
 *      mail over an authenticated transport itself; without one, mail leaves
 *      the host's PHP mail() and is far more likely to be filtered.
 *   2. Does the sender address's domain match the site domain? When it does
 *      not, SPF/DKIM almost certainly will not pass and the mail is treated
 *      as spoofed.
 *
 * It does NOT attempt real SPF/DKIM/DMARC DNS lookups — those need the DKIM
 * selector and are fragile to do at page-load; false confidence is worse than
 * a clear "here's how to set this up" pointer. The sender *branding* itself
 * (From name/email) already ships via NotificationService's global
 * wp_mail_from / wp_mail_from_name filters (1.9.3); this service reports on
 * *deliverability*, the layer above branding.
 *
 * Pure read-only — safe to call anytime. No mutations, no network calls.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Notifications\MarketingMail;
use GatherGrove\Booking\Admin\Settings\SettingsManager;

final class EmailHealthService {

	/**
	 * Known mail-delivery plugins, keyed by display name → a list of PHP
	 * signatures (function / class / constant) that prove the plugin is
	 * active. Any one signature matching is enough. Kept deliberately broad;
	 * an unknown plugin is caught by the generic phpmailer_init fallback in
	 * detect_transport().
	 *
	 * @var array<string, array<int, array{type: string, name: string}>>
	 */
	private const KNOWN_MAIL_PLUGINS = [
		'WP Mail SMTP'    => [
			[ 'type' => 'function', 'name' => 'wp_mail_smtp' ],
			[ 'type' => 'constant', 'name' => 'WPMS_PLUGIN_VER' ],
		],
		'FluentSMTP'      => [
			[ 'type' => 'constant', 'name' => 'FLUENTMAIL' ],
			[ 'type' => 'constant', 'name' => 'FLUENTMAIL_PLUGIN_VERSION' ],
		],
		'Post SMTP'       => [
			[ 'type' => 'class',    'name' => 'PostmanOptions' ],
			[ 'type' => 'constant', 'name' => 'POST_SMTP_VER' ],
		],
		'Easy WP SMTP'    => [
			[ 'type' => 'class',    'name' => 'EasyWPSMTP\\Core' ],
			[ 'type' => 'constant', 'name' => 'EasyWPSMTP_PLUGIN_VERSION' ],
			[ 'type' => 'class',    'name' => 'EasyWPSMTP' ],
		],
		'SMTP2GO'         => [
			[ 'type' => 'constant', 'name' => 'SMTP2GO_PLUGIN_VERSION' ],
		],
		'Brevo (Sendinblue)' => [
			[ 'type' => 'constant', 'name' => 'SENDINBLUE_WP_VERSION' ],
			[ 'type' => 'class',    'name' => 'SIB_Manager' ],
		],
		'WP Offload SES'  => [
			[ 'type' => 'constant', 'name' => 'WPOSES_PLUGIN_VERSION' ],
		],
		'Mailgun'         => [
			[ 'type' => 'class',    'name' => 'Mailgun' ],
		],
		'SendGrid'        => [
			[ 'type' => 'constant', 'name' => 'SENDGRID_PLUGIN_VERSION' ],
		],
		'Gmail SMTP'      => [
			[ 'type' => 'class',    'name' => 'Gmail_SMTP' ],
		],
		'WP SMTP'         => [
			[ 'type' => 'class',    'name' => 'WP_SMTP' ],
		],
	];

	/**
	 * Runs the full check and returns a structured status.
	 *
	 * @return array{
	 *     level: string,
	 *     sender_name: string,
	 *     sender_email: string,
	 *     sender_branded: bool,
	 *     transport: string,
	 *     transport_ok: bool,
	 *     site_domain: string,
	 *     sender_domain: string,
	 *     domain_aligned: bool,
	 *     issues: array<int, array{key: string, label: string, detail: string}>
	 * }
	 */
	public static function check(): array {
		$sender_name  = self::effective_from_name();
		$sender_email = self::effective_from_email();

		// "Branded" = the sender is no longer WordPress's default. With the
		// 1.9.3 filters in place this is true on virtually every install, but
		// we still surface it as the first (reassuring) green row.
		$sender_branded = ( '' !== $sender_name && 'WordPress' !== $sender_name );

		[ $transport_label, $transport_ok ] = self::detect_transport();

		$site_domain   = self::site_domain();
		$sender_domain = self::domain_of( $sender_email );
		$domain_aligned = ( '' !== $sender_domain && $sender_domain === $site_domain );

		$issues = [];

		if ( ! $transport_ok ) {
			$issues[] = [
				'key'    => 'transport',
				'label'  => __( 'No email-delivery service detected', 'gather-grove-booking' ),
				'detail' => __( 'Your site is sending mail with the web server\'s built-in PHP mailer, which inboxes frequently treat as spam. Connect an SMTP / email-delivery service (e.g. Postmark, Brevo, Amazon SES, SendGrid) using a free plugin such as WP Mail SMTP or FluentSMTP.', 'gather-grove-booking' ),
			];
		}

		if ( ! $domain_aligned ) {
			$issues[] = [
				'key'    => 'domain',
				'label'  => __( 'Sender domain does not match your site', 'gather-grove-booking' ),
				'detail' => sprintf(
					/* translators: 1: sender email domain, 2: site domain */
					__( 'Your emails are sent from "%1$s" but your site is "%2$s". Mail providers check that the sender is authorised to send for its domain (SPF / DKIM); a mismatch is usually marked as spoofed. Use a From address on your own domain and set it up with your email-delivery service.', 'gather-grove-booking' ),
					$sender_domain !== '' ? $sender_domain : '—',
					$site_domain !== '' ? $site_domain : '—'
				),
			];
		}

		// Marketing email is switched on but cannot go: no postal address
		// (CAN-SPAM; rule 227, audit CS-6). Informational here — the admin
		// notice (MarketingPostalAddressNotice) carries the link.
		if ( \GatherGrove\Booking\Admin\Notices\MarketingPostalAddressNotice::applies() ) {
			$issues[] = [
				'key'    => 'postal_address',
				'label'  => __( 'Marketing emails need your postal address', 'gather-grove-booking' ),
				'detail' => MarketingMail::no_address_message(),
			];
		}

		// Conservative: only the both-bad combination (no authenticated
		// transport AND a mismatched sender domain) is the high-risk trap that
		// fires the admin notice. A single soft issue stays informational so
		// studios with a less-common-but-valid setup aren't nagged.
		if ( ! $transport_ok && ! $domain_aligned ) {
			$level = 'warning';
		} elseif ( ! empty( $issues ) ) {
			$level = 'attention';
		} else {
			$level = 'ok';
		}

		return [
			'level'          => $level,
			'sender_name'    => $sender_name,
			'sender_email'   => $sender_email,
			'sender_branded' => $sender_branded,
			'transport'      => $transport_label,
			'transport_ok'   => $transport_ok,
			'site_domain'    => $site_domain,
			'sender_domain'  => $sender_domain,
			'domain_aligned' => $domain_aligned,
			'issues'         => $issues,
		];
	}

	/**
	 * The From name mail will actually carry — the plugin's configured value,
	 * falling back to the studio name then the site title (mirrors
	 * NotificationService::filter_default_mail_from_name).
	 */
	public static function effective_from_name(): string {
		$studio = (string) SettingsManager::get( 'branding.studio_name', (string) get_bloginfo( 'name' ) );
		$name   = (string) SettingsManager::get( 'notifications.from_name', $studio );

		return '' !== $name ? $name : $studio;
	}

	/**
	 * The From address mail will actually carry — the plugin's configured
	 * value, falling back to the site admin email.
	 */
	public static function effective_from_email(): string {
		$configured = (string) SettingsManager::get( 'notifications.from_email', '' );
		if ( '' !== $configured && is_email( $configured ) ) {
			return $configured;
		}

		return (string) get_bloginfo( 'admin_email' );
	}

	/**
	 * Detects whether an authenticated mail transport is in play.
	 *
	 * @return array{0: string, 1: bool} [human label, ok flag]
	 */
	private static function detect_transport(): array {
		$plugin = self::detect_known_mail_plugin();
		if ( null !== $plugin ) {
			return [ $plugin, true ];
		}

		// Generic fallback: any callback attached to phpmailer_init means some
		// mailer integration is reconfiguring PHPMailer (WP core attaches
		// nothing here by default). Treat as "configured but unrecognised" so
		// we don't nag studios running a plugin we don't have a signature for.
		if ( has_filter( 'phpmailer_init' ) ) {
			return [ __( 'A mail plugin appears to be active', 'gather-grove-booking' ), true ];
		}

		return [ __( 'WordPress default (PHP mail)', 'gather-grove-booking' ), false ];
	}

	/**
	 * Returns the display name of a detected known mail plugin, or null.
	 */
	private static function detect_known_mail_plugin(): ?string {
		foreach ( self::KNOWN_MAIL_PLUGINS as $label => $signatures ) {
			foreach ( $signatures as $sig ) {
				$matched = match ( $sig['type'] ) {
					'function' => function_exists( $sig['name'] ),
					'class'    => class_exists( $sig['name'] ),
					'constant' => defined( $sig['name'] ),
					default    => false,
				};
				if ( $matched ) {
					return $label;
				}
			}
		}

		return null;
	}

	/**
	 * Site host with any leading "www." stripped, lowercased. Matches the
	 * domain WordPress core derives for its default sender address.
	 */
	private static function site_domain(): string {
		$host = strtolower( (string) wp_parse_url( network_home_url(), PHP_URL_HOST ) );
		if ( str_starts_with( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}

		return $host;
	}

	/**
	 * Extracts the lowercased domain from an email address (after the @),
	 * with any leading "www." stripped so it compares cleanly to site_domain().
	 */
	private static function domain_of( string $email ): string {
		$at = strrpos( $email, '@' );
		if ( false === $at ) {
			return '';
		}

		$domain = strtolower( substr( $email, $at + 1 ) );
		if ( str_starts_with( $domain, 'www.' ) ) {
			$domain = substr( $domain, 4 );
		}

		return $domain;
	}
}
