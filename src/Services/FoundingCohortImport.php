<?php
/**
 * Importing a founding cohort — silently.
 *
 * WHY THIS EXISTS: a studio opening a term already has its first families on a
 * list — parent, children, the rate each agreed, and what each has handed over
 * so far. Typing thirty of those in one at a time is a bad evening; doing it
 * with the site's normal machinery running is worse, because **creating an
 * account sends email by default**. `ClientService::get_or_create_by_email()`
 * fires `gather_grove_client_created_for`, which NotificationService turns into
 * a welcome and a verification mail. A bulk import on the site's normal rails
 * would spray "Login Details" at every family weeks before there is anything
 * to log in and see — and the real onboarding mail then arrives second, behind
 * a stale one. That already happened here in miniature: adding one facilitator
 * sent an immediate "[Inspire Roots] Login Details".
 *
 * THE DESIGN POINT: this class invents no new writing paths. Every row is
 * composed from primitives that already exist and are already idempotent —
 * `get_or_create_by_email()`, `create_dependent()`, `create_approved()`,
 * `OfflinePayment::record()`. What it adds is the *posture*: the whole run is
 * wrapped in the Migrate integration's `NotificationSilencer`, which detaches
 * NotificationService + AutomationManager listeners by instance identity and
 * restores them afterwards. Accounts land dormant and one deliberate "we're
 * open" send goes out later, when Rob says go.
 *
 * RE-RUNNING IS SAFE, and that is a requirement rather than a nicety — a
 * half-finished import is the normal case (a typo'd email, a family added
 * late), so the fix has to be "correct the sheet and paste it again". Three of
 * the four primitives were already idempotent; the fourth, an offline payment,
 * had no natural key and would have double-credited on every re-run, so rows
 * carry a deterministic `idempotency_key` derived from the payment's own facts.
 *
 * Full design: docs/pwyw-memberships-spec.md §14.
 *
 * @package GatherGrove\Booking\Services
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Integrations\Migration\Support\NotificationSilencer;
use GatherGrove\Booking\Plugin;
use GatherGrove\Booking\PostTypes\PackagePostType;
use GatherGrove\Booking\Utilities\CurrencyHelper;
use GatherGrove\Booking\Utilities\Logger;

defined( 'ABSPATH' ) || exit;

final class FoundingCohortImport {

	/**
	 * Columns the sheet may carry. Only `parent_email` is structurally
	 * required — everything else describes a family the studio may or may not
	 * know yet, and a row that names only an email is still a useful account.
	 */
	public const COLUMNS = [
		'parent_name',
		'parent_email',
		'children',
		'membership',
		'membership_for',
		'agreed_amount',
		'already_paid',
		'paid_on',
		'paid_method',
		'note',
	];

	/**
	 * Separators accepted inside the `children` cell. Commas are deliberately
	 * absent — the cell already lives inside a CSV, and a spreadsheet exporting
	 * "Robin, Arthur" quotes it in a way that survives parsing but reads as one
	 * child named "Robin, Arthur" to anything splitting on commas.
	 */
	private const CHILD_SEPARATORS = [ ';', '|', "\n" ];

	/**
	 * Parses pasted CSV into rows, without touching the database.
	 *
	 * Header-driven rather than positional: a studio's list arrives in whatever
	 * column order their spreadsheet happened to have, and silently mapping
	 * column 4 to `agreed_amount` when it holds a phone number would write
	 * wrong money into real memberships.
	 *
	 * @return array{rows: array<int, array<string, string|array>>, errors: array<int, string>}
	 */
	public static function parse( string $csv ): array {
		$csv = trim( $csv );

		if ( '' === $csv ) {
			return [ 'rows' => [], 'errors' => [ __( 'Nothing to import — paste the list first.', 'gather-grove-booking' ) ] ];
		}

		$lines = preg_split( '/\r\n|\r|\n/', $csv );
		$lines = array_values( array_filter( (array) $lines, static fn( $line ): bool => '' !== trim( (string) $line ) ) );

		if ( count( $lines ) < 2 ) {
			return [ 'rows' => [], 'errors' => [ __( 'That looks like a header with no families under it.', 'gather-grove-booking' ) ] ];
		}

		$header = self::parse_line( array_shift( $lines ) );
		$map    = [];

		foreach ( $header as $index => $label ) {
			$key = strtolower( trim( str_replace( [ ' ', '-' ], '_', $label ) ) );
			if ( in_array( $key, self::COLUMNS, true ) ) {
				$map[ $key ] = $index;
			}
		}

		if ( ! isset( $map['parent_email'] ) ) {
			return [
				'rows'   => [],
				'errors' => [
					sprintf(
						/* translators: %s: comma-separated list of recognised column names */
						__( 'The list needs a parent_email column. Recognised columns: %s', 'gather-grove-booking' ),
						implode( ', ', self::COLUMNS )
					),
				],
			];
		}

		$rows   = [];
		$errors = [];

		foreach ( $lines as $offset => $line ) {
			$cells = self::parse_line( $line );
			$value = static function ( string $key ) use ( $map, $cells ): string {
				return isset( $map[ $key ] ) ? trim( (string) ( $cells[ $map[ $key ] ] ?? '' ) ) : '';
			};

			// +2: humans count the header as line 1 and the first family as 2.
			$line_number = $offset + 2;
			$email       = strtolower( $value( 'parent_email' ) );

			if ( '' === $email || ! is_email( $email ) ) {
				$errors[] = sprintf(
					/* translators: 1: line number in the pasted list, 2: the unusable value */
					__( 'Line %1$d: "%2$s" is not an email address — skipped.', 'gather-grove-booking' ),
					$line_number,
					$value( 'parent_email' )
				);
				continue;
			}

			$rows[] = [
				'line'           => $line_number,
				'parent_name'    => $value( 'parent_name' ),
				'parent_email'   => $email,
				'children'       => self::split_children( $value( 'children' ) ),
				'membership'     => $value( 'membership' ),
				'membership_for' => $value( 'membership_for' ),
				'agreed_amount'  => $value( 'agreed_amount' ),
				'already_paid'   => $value( 'already_paid' ),
				'paid_on'        => $value( 'paid_on' ),
				'paid_method'    => $value( 'paid_method' ),
				'note'           => $value( 'note' ),
			];
		}

		return [ 'rows' => $rows, 'errors' => $errors ];
	}

	/**
	 * Says what a run would do, writing nothing.
	 *
	 * The import moves real money and creates real accounts for real families,
	 * so it is preview-first by construction: `run()` is only ever reached from
	 * a screen that has already shown this.
	 *
	 * @return array{rows: array<int, array<string, mixed>>, errors: array<int, string>, totals: array<string, float|int>}
	 */
	public static function preview( string $csv ): array {
		$parsed = self::parse( $csv );
		$report = [];

		foreach ( $parsed['rows'] as $row ) {
			$package_id = self::resolve_package( $row['membership'] );
			$notes      = [];

			$existing_client = ClientService::find_by_email( $row['parent_email'] );

			$notes[] = $existing_client > 0
				? __( 'Parent already has an account — reused.', 'gather-grove-booking' )
				: __( 'Creates a parent account (no email sent).', 'gather-grove-booking' );

			if ( ! empty( $row['children'] ) ) {
				$notes[] = sprintf(
					/* translators: %s: comma-separated child names */
					__( 'Household members: %s', 'gather-grove-booking' ),
					implode( ', ', $row['children'] )
				);
			}

			if ( '' !== $row['membership'] && $package_id <= 0 ) {
				$notes[] = sprintf(
					/* translators: %s: the membership name as written in the list */
					__( '⚠ No membership matches "%s" — the row is imported without one.', 'gather-grove-booking' ),
					$row['membership']
				);
			} elseif ( $package_id > 0 ) {
				$notes[] = sprintf(
					/* translators: 1: membership name, 2: formatted agreed rate or "the published rate" */
					__( 'Approves %1$s at %2$s.', 'gather-grove-booking' ),
					get_the_title( $package_id ),
					self::to_amount( $row['agreed_amount'] ) > 0.0
						? self::money( self::to_amount( $row['agreed_amount'] ) )
						: __( 'the published rate', 'gather-grove-booking' )
				);
			}

			$paid = self::to_amount( $row['already_paid'] );
			if ( $paid > 0.0 ) {
				$notes[] = sprintf(
					/* translators: %s: formatted amount already received */
					__( 'Credits %s already received.', 'gather-grove-booking' ),
					self::money( $paid )
				);
			}

			$report[] = [
				'line'         => $row['line'],
				'parent'       => $row['parent_name'] ?: $row['parent_email'],
				'email'        => $row['parent_email'],
				'children'     => $row['children'],
				'membership'   => $package_id > 0 ? get_the_title( $package_id ) : '',
				'agreed'       => self::to_amount( $row['agreed_amount'] ),
				'already_paid' => $paid,
				'notes'        => $notes,
			];
		}

		return [
			'rows'   => $report,
			'errors' => $parsed['errors'],
			'totals' => [
				'families'     => count( $report ),
				'children'     => array_sum( array_map( static fn( array $r ): int => count( $r['children'] ), $report ) ),
				'already_paid' => array_sum( array_column( $report, 'already_paid' ) ),
			],
		];
	}

	/**
	 * Applies the import, with every notification listener detached.
	 *
	 * The silencer is acquired from the container rather than constructed here
	 * so it detaches *the* live NotificationService and AutomationManager —
	 * discovery is by instance identity, and a freshly built pair would match
	 * nothing while the real listeners kept firing.
	 *
	 * `finally` guarantees the restore: an import that dies halfway through a
	 * row must not leave the studio permanently unable to email anyone. The
	 * silencer's own `admin_init` crash net covers the harder case where the
	 * process dies outright.
	 *
	 * @param int $actor_user_id The staff user credited with the approvals.
	 *
	 * @return array{imported: int, skipped: int, errors: array<int, string>, lines: array<int, string>}
	 */
	public static function run( string $csv, int $actor_user_id = 0 ): array {
		$parsed   = self::parse( $csv );
		$errors   = $parsed['errors'];
		$lines    = [];
		$imported = 0;
		$skipped  = 0;

		if ( empty( $parsed['rows'] ) ) {
			return [ 'imported' => 0, 'skipped' => 0, 'errors' => $errors, 'lines' => [] ];
		}

		$silencer = Plugin::instance()->get( NotificationSilencer::class );
		$silencer->silence();

		Logger::info( 'Founding cohort import started', [
			'families' => count( $parsed['rows'] ),
			'actor'    => $actor_user_id,
		] );

		try {
			foreach ( $parsed['rows'] as $row ) {
				$outcome = self::import_row( $row, $actor_user_id );

				if ( ! empty( $outcome['error'] ) ) {
					$errors[] = $outcome['error'];
					++$skipped;
					continue;
				}

				++$imported;
				$lines[] = $outcome['summary'];
			}
		} finally {
			$silencer->restore();
		}

		Logger::info( 'Founding cohort import finished', [
			'imported' => $imported,
			'skipped'  => $skipped,
		] );

		return [
			'imported' => $imported,
			'skipped'  => $skipped,
			'errors'   => $errors,
			'lines'    => $lines,
		];
	}

	/**
	 * One family: parent account, household members, the agreed membership,
	 * and any money already handed over.
	 *
	 * @param array<string, string|array> $row
	 *
	 * @return array{summary?: string, error?: string}
	 */
	private static function import_row( array $row, int $actor_user_id ): array {
		$email = (string) $row['parent_email'];
		$name  = (string) $row['parent_name'];

		$parent_client_id = ClientService::get_or_create_by_email(
			$email,
			$name,
			'package',
			false,
			'founding_cohort_import'
		);

		if ( $parent_client_id <= 0 ) {
			return [
				'error' => sprintf(
					/* translators: 1: line number, 2: email address */
					__( 'Line %1$d: could not create an account for %2$s.', 'gather-grove-booking' ),
					$row['line'],
					$email
				),
			];
		}

		$dependents = [];
		foreach ( (array) $row['children'] as $child_name ) {
			$dependent_id = ClientService::create_dependent( $parent_client_id, $child_name );

			if ( $dependent_id instanceof \WP_Error ) {
				// A failed child must not abort the family — the parent account
				// and their membership are the load-bearing part, and a name
				// the household screen can add in ten seconds is not worth
				// losing the rest of the row over.
				Logger::warning( 'Founding cohort import: dependent skipped', [
					'parent_client_id' => $parent_client_id,
					'name'             => $child_name,
					'error'            => $dependent_id->get_error_message(),
				] );
				continue;
			}

			$dependents[ $child_name ] = (int) $dependent_id;
		}

		$summary_parts = [
			sprintf(
				/* translators: 1: parent name or email, 2: number of household members added */
				_n( '%1$s (+%2$d household member)', '%1$s (+%2$d household members)', count( $dependents ), 'gather-grove-booking' ),
				$name ?: $email,
				count( $dependents )
			),
		];

		$package_id = self::resolve_package( (string) $row['membership'] );

		if ( $package_id > 0 ) {
			$subject_id = self::resolve_subject( (string) $row['membership_for'], $parent_client_id, $dependents );
			$approved   = MembershipRequestService::create_approved(
				$subject_id,
				$package_id,
				[
					'agreed_amount' => self::to_amount( (string) $row['agreed_amount'] ),
					'studio_note'   => (string) $row['note'],
					'user_id'       => $actor_user_id,
					// Silent regardless — create_approved() already defaults to
					// notify:false, and being explicit here documents that the
					// import's silence does not depend on that default holding.
					'notify'        => false,
				]
			);

			if ( $approved instanceof \WP_Error ) {
				// 'gg_already_owned' is the re-run case, not a failure.
				if ( 'gg_already_owned' !== $approved->get_error_code() ) {
					return [
						'error' => sprintf(
							/* translators: 1: line number, 2: error message */
							__( 'Line %1$d: %2$s', 'gather-grove-booking' ),
							$row['line'],
							$approved->get_error_message()
						),
					];
				}

				$summary_parts[] = __( 'membership already held', 'gather-grove-booking' );
			} else {
				$summary_parts[] = sprintf(
					/* translators: %s: membership name */
					__( 'approved for %s', 'gather-grove-booking' ),
					get_the_title( $package_id )
				);
			}
		}

		$paid = self::to_amount( (string) $row['already_paid'] );

		if ( $paid > 0.0 ) {
			$credited = OfflinePayment::record(
				$parent_client_id,
				$paid,
				[
					'description'     => (string) $row['note'] ?: __( 'Received before launch', 'gather-grove-booking' ),
					'method'          => (string) $row['paid_method'],
					'received_on'     => (string) $row['paid_on'],
					'package_id'      => $package_id,
					'idempotency_key' => self::payment_key( $row, $parent_client_id ),
				]
			);

			if ( $credited instanceof \WP_Error ) {
				return [
					'error' => sprintf(
						/* translators: 1: line number, 2: error message */
						__( 'Line %1$d: account and membership are in, but the payment did not record — %2$s', 'gather-grove-booking' ),
						$row['line'],
						$credited->get_error_message()
					),
				];
			}

			$summary_parts[] = 'skipped' === ( $credited['status'] ?? '' )
				? __( 'payment already on file', 'gather-grove-booking' )
				: sprintf(
					/* translators: %s: formatted amount credited */
					__( 'credited %s', 'gather-grove-booking' ),
					self::money( $paid )
				);
		}

		return [ 'summary' => implode( ' — ', $summary_parts ) ];
	}

	/**
	 * A stable name for one payment, so importing the same sheet twice credits
	 * it once.
	 *
	 * Built from the facts a studio would use to say two lines are the same
	 * payment: who, how much, when, by what method. Deliberately NOT the line
	 * number — rows move when a family is added above them, and a key that
	 * changes on re-paste is no key at all.
	 *
	 * @param array<string, string|array> $row
	 */
	private static function payment_key( array $row, int $client_id ): string {
		return 'fci_' . md5(
			implode(
				'|',
				[
					(string) $client_id,
					self::to_amount( (string) $row['already_paid'] ),
					strtolower( trim( (string) $row['paid_on'] ) ),
					strtolower( trim( (string) $row['paid_method'] ) ),
				]
			)
		);
	}

	/**
	 * Who the membership is for. Defaults to the payer.
	 *
	 * A family-set rate is one rate for the household, held by the person who
	 * pays it — approving it per child would multiply an agreed $650 by the
	 * number of children in the family. Naming a child in `membership_for` is
	 * the deliberate opt-out for a studio that really does bill per child.
	 *
	 * @param array<string, int> $dependents Child name => client_id.
	 */
	private static function resolve_subject( string $membership_for, int $parent_client_id, array $dependents ): int {
		$wanted = trim( $membership_for );

		if ( '' === $wanted || 0 === strcasecmp( $wanted, 'parent' ) ) {
			return $parent_client_id;
		}

		foreach ( $dependents as $child_name => $client_id ) {
			if ( 0 === strcasecmp( trim( (string) $child_name ), $wanted ) ) {
				return $client_id;
			}
		}

		return $parent_client_id;
	}

	/**
	 * Finds a membership by post ID, exact title, or slug.
	 *
	 * Returns 0 rather than guessing when nothing matches: a fuzzy match here
	 * would approve a family onto the wrong membership at the wrong price, and
	 * the import reports the miss instead.
	 */
	private static function resolve_package( string $membership ): int {
		$membership = trim( $membership );

		if ( '' === $membership ) {
			return 0;
		}

		if ( ctype_digit( $membership ) ) {
			$post = get_post( (int) $membership );

			return ( $post && PackagePostType::POST_TYPE === $post->post_type ) ? (int) $post->ID : 0;
		}

		$by_slug = get_page_by_path( sanitize_title( $membership ), OBJECT, PackagePostType::POST_TYPE );

		if ( $by_slug instanceof \WP_Post ) {
			return (int) $by_slug->ID;
		}

		$matches = get_posts(
			[
				'post_type'              => PackagePostType::POST_TYPE,
				'title'                  => $membership,
				'posts_per_page'         => 1,
				'post_status'            => [ 'publish', 'draft', 'private' ],
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			]
		);

		return ! empty( $matches ) ? (int) $matches[0] : 0;
	}

	/**
	 * Formats an amount in the studio's own currency rather than
	 * CurrencyHelper's USD default — the preview is read by the person about to
	 * commit real money, and "$650" in front of a studio billing in pounds is
	 * a number they cannot check.
	 */
	private static function money( float $amount ): string {
		return CurrencyHelper::format(
			$amount,
			strtoupper( (string) SettingsManager::get( 'general.currency', 'USD' ) )
		);
	}

	/**
	 * Reads a money cell the way a person wrote it — "$650", "650.00", "1,200".
	 */
	private static function to_amount( string $raw ): float {
		$clean = preg_replace( '/[^0-9.\-]/', '', $raw );

		return round( (float) $clean, 2 );
	}

	/**
	 * @return array<int, string>
	 */
	private static function split_children( string $raw ): array {
		if ( '' === trim( $raw ) ) {
			return [];
		}

		$normalised = str_replace( self::CHILD_SEPARATORS, ';', $raw );
		$names      = array_map( 'trim', explode( ';', $normalised ) );

		return array_values( array_filter( $names, static fn( string $name ): bool => '' !== $name ) );
	}

	/**
	 * Splits one CSV line, honouring quoted cells.
	 *
	 * @return array<int, string>
	 */
	private static function parse_line( string $line ): array {
		// All four arguments are explicit: PHP 8.4 deprecates relying on the
		// default $escape, and the empty string is both the value PHP is
		// moving to and the right one here — a backslash in a name is a
		// backslash, not an escape character.
		$cells = str_getcsv( rtrim( $line, "\r\n" ), ',', '"', '' );

		return array_map( static fn( $cell ): string => trim( (string) $cell ), (array) $cells );
	}
}
