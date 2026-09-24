<?php
/**
 * The shared admin primitives, rendered one way.
 *
 * @package GatherGrove\Booking\Admin
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Cards, badges, banners, empty states and tables — core's component layer
 * (`gather-grove-core/docs/components.md`), as the handful of helpers every
 * Booking admin screen renders through.
 *
 * ## 🔑 Why a helper and not a convention
 *
 * Fourteen screens each hand-echoed their own header, their own empty
 * state, their own inline-styled status text, and eight of them wrapped a
 * `WP_List_Table` whose chrome fights every card around it. Pulse 0.35.0
 * showed the fix is not a stylesheet but every screen emitting the same
 * markup for the same idea — which a helper guarantees and a convention
 * hopes for (`pulse-admin-component-adoption-spec-draft.md` §6).
 *
 * Every string is escaped here, at the point of echo. A caller passes plain
 * text; the documented exceptions are the `*_html` parameters, which carry
 * already-escaped markup because a button or a link is markup.
 *
 * 🔑 **Echoed, not returned.** A helper that returns escaped markup is safe
 * and reads as unescaped at every `printf( '%s', Ui::badge() )` — exactly
 * the shape wp.org's automated pass flags. Echoing means the escape and the
 * output are one statement.
 *
 * `AdminComponentParityTest` asserts that every screen under
 * `src/Admin/Pages/` calls into here and that every public helper has at
 * least one caller — a screen or a component that is missed fails the suite.
 *
 * @since 1.159.0
 */
final class Ui {

	/**
	 * Opens a screen: the `.wrap`, the heading, its count pill, the header
	 * action and the intro line. Pair with {@see page_close()}.
	 *
	 * @param string   $title       Screen heading.
	 * @param string   $action_html Already-escaped markup beside the heading (a `.page-title-action`).
	 * @param int|null $count       Shown as a pill beside the heading when known.
	 * @param string   $intro       One-sentence purpose line under the heading.
	 * @param string   $extra_class Extra classes on the wrap.
	 */
	public static function page_open( string $title, string $action_html = '', ?int $count = null, string $intro = '', string $extra_class = '' ): void {
		printf( '<div class="wrap gg-booking-screen%s">', '' !== $extra_class ? ' ' . esc_attr( $extra_class ) : '' );
		printf( '<h1 class="wp-heading-inline">%s</h1>', esc_html( $title ) );

		if ( null !== $count ) {
			printf( '<span class="gg-page-count">%s</span>', esc_html( number_format_i18n( $count ) ) );
		}

		if ( '' !== $action_html ) {
			echo ' ' . wp_kses( $action_html, \GatherGrove\Booking\Utilities\WidgetKses::allowed() );
		}

		echo '<hr class="wp-header-end">';

		if ( '' !== $intro ) {
			printf( '<p class="gg-page-intro">%s</p>', esc_html( $intro ) );
		}
	}

	public static function page_close(): void {
		echo '</div>';
	}

	/**
	 * A `.page-title-action` link for {@see page_open()}'s `$action_html`.
	 * Returned (not echoed) because it is an argument, not output — it is
	 * escaped here and only ever handed to a helper that echoes it verbatim.
	 */
	public static function page_action( string $label, string $url, string $extra_class = '' ): string {
		return sprintf(
			'<a href="%s" class="page-title-action%s">%s</a>',
			esc_url( $url ),
			'' !== $extra_class ? ' ' . esc_attr( $extra_class ) : '',
			esc_html( $label )
		);
	}

	/**
	 * Opens a card. Pair with {@see card_close()}.
	 *
	 * @param string $title        Heading, or '' for a plain surface.
	 * @param string $help         Muted line under the heading.
	 * @param string $actions_html Already-escaped markup for the head's right side.
	 * @param string $extra_class  Extra classes on the section — `gg-booking-card--table`
	 *                             for a card whose only content is a table.
	 * @param string $id           Optional element id.
	 */
	public static function card_open( string $title = '', string $help = '', string $actions_html = '', string $extra_class = '', string $id = '' ): void {
		printf(
			'<section class="gg-card gg-booking-card%s"%s>',
			'' !== $extra_class ? ' ' . esc_attr( $extra_class ) : '',
			'' !== $id ? ' id="' . esc_attr( $id ) . '"' : ''
		);

		if ( '' !== $title || '' !== $actions_html ) {
			echo '<header class="gg-booking-card__head">';

			if ( '' !== $title ) {
				printf( '<h2 class="gg-card__title">%s</h2>', esc_html( $title ) );
			}

			if ( '' !== $actions_html ) {
				echo '<div class="gg-booking-card__actions">' . wp_kses( $actions_html, \GatherGrove\Booking\Utilities\WidgetKses::allowed() ) . '</div>';
			}

			echo '</header>';
		}

		if ( '' !== $help ) {
			printf( '<p class="gg-card__help">%s</p>', esc_html( $help ) );
		}
	}

	public static function card_close(): void {
		echo '</section>';
	}

	/**
	 * A status pill.
	 *
	 * @param string $label   Text.
	 * @param string $variant A semantic variant (success | warning | error | info |
	 *                        neutral | muted | accent | violet) or one of Booking's
	 *                        status aliases (confirmed, cancelled, paid, comp, …) —
	 *                        the stylesheet maps every alias to a semantic pair.
	 * @param string $title   Optional tooltip.
	 */
	public static function badge( string $label, string $variant = 'neutral', string $title = '' ): void {
		printf(
			'<span class="gg-badge gg-badge--%s"%s>%s</span>',
			esc_attr( sanitize_html_class( str_replace( '_', '-', $variant ) ) ),
			'' !== $title ? ' title="' . esc_attr( $title ) . '"' : '',
			esc_html( $label )
		);
	}

	/**
	 * A status pill whose label is the status itself — `pending_approval`
	 * reads "Pending Approval", `paid` reads "Paid". The status doubles as the
	 * variant, so the stylesheet's alias map colours it.
	 *
	 * @param string $status A booking / session / payment status value.
	 * @param string $label  Optional display text; defaults to the humanised status.
	 */
	public static function status_badge( string $status, string $label = '' ): void {
		if ( '' === $label ) {
			$label = ucwords( str_replace( '_', ' ', $status ) );
		}

		self::badge( $label, $status );
	}

	/**
	 * An inline banner — for state that belongs to a section, not the page.
	 *
	 * A warning or error is `role="alert"`, the rest `role="status"`, so a
	 * screen reader announces a change of state the way core's component
	 * docs ask.
	 *
	 * @param string $message      Body text.
	 * @param string $variant      success | warning | error | info.
	 * @param string $title        Short lead, announced first.
	 * @param string $actions_html Already-escaped markup for the right side.
	 * @param string $icon         Optional glyph, decorative.
	 */
	public static function banner( string $message, string $variant = 'info', string $title = '', string $actions_html = '', string $icon = '' ): void {
		printf(
			'<div class="gg-banner gg-banner--%1$s" role="%2$s">%3$s<div class="gg-banner__body">%4$s%5$s</div>%6$s</div>',
			esc_attr( $variant ),
			in_array( $variant, array( 'warning', 'error' ), true ) ? 'alert' : 'status',
			'' !== $icon ? '<span class="gg-banner__icon" aria-hidden="true">' . esc_html( $icon ) . '</span>' : '',
			'' !== $title ? '<span class="gg-banner__title">' . esc_html( $title ) . '</span>' : '',
			esc_html( $message ),
			'' !== $actions_html ? '<div class="gg-banner__actions">' . wp_kses( $actions_html, \GatherGrove\Booking\Utilities\WidgetKses::allowed() ) . '</div>' : ''
		);
	}

	/**
	 * The nothing-here-yet state, with the way out of it.
	 *
	 * @param string $title        Heading.
	 * @param string $description  What will appear here and how.
	 * @param string $actions_html Already-escaped markup, usually one button.
	 * @param string $icon         Decorative glyph.
	 * @param bool   $compact      Inline variant for inside a card or table.
	 */
	public static function empty_state( string $title, string $description = '', string $actions_html = '', string $icon = '', bool $compact = false ): void {
		printf( '<div class="gg-empty-state%s">', $compact ? ' gg-empty-state--compact' : '' );

		if ( '' !== $icon ) {
			printf( '<span class="gg-empty-state__icon" aria-hidden="true">%s</span>', esc_html( $icon ) );
		}

		printf( '<h3 class="gg-empty-state__title">%s</h3>', esc_html( $title ) );

		if ( '' !== $description ) {
			printf( '<p class="gg-empty-state__description">%s</p>', esc_html( $description ) );
		}

		if ( '' !== $actions_html ) {
			echo '<div class="gg-empty-state__actions">' . wp_kses( $actions_html, \GatherGrove\Booking\Utilities\WidgetKses::allowed() ) . '</div>';
		}

		echo '</div>';
	}

	/**
	 * Opens a table. Pair with {@see table_close()}.
	 *
	 * ⚠ Not `wp-list-table`. That markup fights the card around it and reads
	 * as a settings page; these rows are purpose-built and sit inside a card.
	 *
	 * Headings: a string is a plain heading ('' for an unlabelled column); an
	 * array is `[ 'label' => string, 'sort' => string|null, 'class' => string,
	 * 'check' => bool ]` — `sort` names the orderby key and renders a sortable
	 * link against `$sort`; `check` renders the select-all checkbox. `$sort` is
	 * `[ 'orderby' => …, 'order' => …, 'base_url' => … ]` from
	 * {@see sort_state()}, or null when nothing sorts.
	 *
	 * @param array<int|string, string|array<string, mixed>> $headings    Column headings; empty for a key/value table with no heading row.
	 * @param array<string, string>|null                     $sort        Current sort, or null.
	 * @param string                                         $id          Optional table id (a script may hang off it).
	 * @param string                                         $extra_class Extra classes on the table.
	 */
	public static function table_open( array $headings, ?array $sort = null, string $id = '', string $extra_class = '' ): void {
		printf(
			'<div class="gg-booking-table__scroll"><table class="gg-booking-table%s"%s>',
			'' !== $extra_class ? ' ' . esc_attr( $extra_class ) : '',
			'' !== $id ? ' id="' . esc_attr( $id ) . '"' : ''
		);

		// A key/value table (a status readout) has no heading row at all.
		if ( empty( $headings ) ) {
			echo '<tbody>';

			return;
		}

		echo '<thead><tr>';

		foreach ( $headings as $heading ) {
			if ( ! is_array( $heading ) ) {
				printf( '<th scope="col">%s</th>', esc_html( (string) $heading ) );

				continue;
			}

			$class = isset( $heading['class'] ) ? (string) $heading['class'] : '';

			if ( ! empty( $heading['check'] ) ) {
				printf(
					'<td class="gg-booking-table__check%s"><input type="checkbox" class="gg-booking-table__select-all" aria-label="%s"></td>',
					'' !== $class ? ' ' . esc_attr( $class ) : '',
					esc_attr__( 'Select all', 'gather-grove-booking' )
				);

				continue;
			}

			$label = isset( $heading['label'] ) ? (string) $heading['label'] : '';
			$key   = isset( $heading['sort'] ) ? (string) $heading['sort'] : '';

			if ( '' !== $key && null !== $sort ) {
				$is_current = ( $sort['orderby'] ?? '' ) === $key;
				$direction  = $is_current && 'asc' === ( $sort['order'] ?? '' ) ? 'desc' : 'asc';
				$url        = add_query_arg(
					array(
						'orderby' => $key,
						'order'   => $direction,
						'paged'   => false,
					),
					$sort['base_url'] ?? ''
				);

				printf(
					'<th scope="col"%s%s><a class="gg-booking-sort%s" href="%s">%s<span class="gg-booking-sort__arrow"></span></a></th>',
					'' !== $class ? ' class="' . esc_attr( $class ) . '"' : '',
					$is_current ? ' aria-sort="' . ( 'asc' === $sort['order'] ? 'ascending' : 'descending' ) . '"' : '',
					$is_current ? ' is-' . esc_attr( (string) $sort['order'] ) : '',
					esc_url( $url ),
					esc_html( $label )
				);

				continue;
			}

			printf(
				'<th scope="col"%s>%s</th>',
				'' !== $class ? ' class="' . esc_attr( $class ) . '"' : '',
				esc_html( $label )
			);
		}

		echo '</tr></thead><tbody>';
	}

	public static function table_close(): void {
		echo '</tbody></table></div>';
	}

	/**
	 * One row that says the table is empty.
	 */
	public static function empty_row( string $message, int $columns ): void {
		printf( '<tr><td colspan="%d" class="gg-booking-table__empty">%s</td></tr>', (int) $columns, esc_html( $message ) );
	}

	/**
	 * A row's select checkbox, for a bulk form.
	 *
	 * @param string $name  Input name, e.g. `booking_ids[]`.
	 * @param int    $value Row id.
	 * @param string $label Accessible label naming the row.
	 */
	public static function row_check( string $name, int $value, string $label ): void {
		printf(
			'<td class="gg-booking-table__check"><input type="checkbox" name="%s" value="%d" class="gg-booking-table__select" aria-label="%s"></td>',
			esc_attr( $name ),
			(int) $value,
			esc_attr( $label )
		);
	}

	/**
	 * A row's inline actions, spaced like words.
	 *
	 * @param string $links_html Already-escaped anchors/buttons.
	 */
	public static function row_actions( string $links_html ): void {
		echo '<div class="gg-booking-table__actions">' . wp_kses( $links_html, \GatherGrove\Booking\Utilities\WidgetKses::allowed() ) . '</div>';
	}

	/**
	 * The bulk-action bar: a select and its Apply button, inside the caller's form.
	 *
	 * @param array<string, string> $actions      value => label.
	 * @param string                $select_name  Input name.
	 * @param string                $button_label Apply button label.
	 */
	public static function bulk_bar( array $actions, string $select_name = 'bulk_action', string $button_label = '' ): void {
		if ( '' === $button_label ) {
			$button_label = __( 'Apply', 'gather-grove-booking' );
		}

		$id = 'gg-booking-bulk-' . sanitize_html_class( $select_name );

		printf( '<div class="gg-booking-bulk-bar"><label class="screen-reader-text" for="%1$s">%2$s</label><select name="%3$s" id="%1$s">', esc_attr( $id ), esc_html__( 'Bulk action', 'gather-grove-booking' ), esc_attr( $select_name ) );
		printf( '<option value="">%s</option>', esc_html__( 'Bulk actions', 'gather-grove-booking' ) );

		foreach ( $actions as $value => $label ) {
			printf( '<option value="%s">%s</option>', esc_attr( (string) $value ), esc_html( (string) $label ) );
		}

		printf( '</select><button type="submit" class="button">%s</button></div>', esc_html( $button_label ) );
	}

	/**
	 * Page links and the count, for a table that pages.
	 *
	 * @param int    $total    Rows across every page.
	 * @param int    $per_page Rows per page.
	 * @param int    $current  1-based current page.
	 * @param string $base_url URL carrying every current filter; `paged` is set here.
	 */
	public static function pager( int $total, int $per_page, int $current, string $base_url ): void {
		$per_page = max( 1, $per_page );
		$pages    = (int) max( 1, ceil( $total / $per_page ) );
		$current  = min( max( 1, $current ), $pages );

		echo '<nav class="gg-booking-pager" aria-label="' . esc_attr__( 'Pagination', 'gather-grove-booking' ) . '">';
		/* translators: %s: row count */
		$count_text = sprintf( _n( '%s item', '%s items', $total, 'gather-grove-booking' ), number_format_i18n( $total ) );

		printf( '<span class="gg-booking-pager__count">%s</span>', esc_html( $count_text ) );

		if ( $pages > 1 ) {
			echo '<span class="gg-booking-pager__links">';

			$link = static function ( int $page, string $label, string $aria, bool $disabled = false ) use ( $base_url ): void {
				if ( $disabled ) {
					printf( '<span class="gg-booking-pager__link is-disabled" aria-hidden="true">%s</span>', esc_html( $label ) );

					return;
				}

				printf(
					'<a class="gg-booking-pager__link" href="%s" aria-label="%s">%s</a>',
					esc_url( add_query_arg( 'paged', $page, $base_url ) ),
					esc_attr( $aria ),
					esc_html( $label )
				);
			};

			$link( 1, '«', __( 'First page', 'gather-grove-booking' ), 1 === $current );
			$link( $current - 1, '‹', __( 'Previous page', 'gather-grove-booking' ), 1 === $current );
			/* translators: 1: current page, 2: page count */
			$current_text = sprintf( __( '%1$s of %2$s', 'gather-grove-booking' ), number_format_i18n( $current ), number_format_i18n( $pages ) );

			printf( '<span class="gg-booking-pager__current">%s</span>', esc_html( $current_text ) );
			$link( $current + 1, '›', __( 'Next page', 'gather-grove-booking' ), $pages === $current );
			$link( $pages, '»', __( 'Last page', 'gather-grove-booking' ), $pages === $current );

			echo '</span>';
		}

		echo '</nav>';
	}

	/**
	 * Muted secondary text — an email under a name, a note under a value.
	 */
	public static function muted( string $text ): void {
		printf( '<span class="gg-booking-muted">%s</span>', esc_html( $text ) );
	}

	/**
	 * Opens a filter toolbar — selects, a search box, an Apply button — inside
	 * the caller's `<form method="get">`. Pair with {@see toolbar_close()}.
	 */
	public static function toolbar_open( string $extra_class = '' ): void {
		printf( '<div class="gg-booking-toolbar%s">', '' !== $extra_class ? ' ' . esc_attr( $extra_class ) : '' );
	}

	public static function toolbar_close(): void {
		echo '</div>';
	}

	/**
	 * A stat tile — the four-up numbers at the top of a screen.
	 *
	 * @param string $label Small caption.
	 * @param string $value The number, already formatted.
	 * @param string $hint  Muted line under the value.
	 * @param string $url   Makes the tile a link when set.
	 */
	public static function stat( string $label, string $value, string $hint = '', string $url = '' ): void {
		$tag = '' !== $url ? 'a' : 'div';

		printf(
			'<%1$s class="gg-card gg-card--accent gg-booking-stat"%2$s><span class="gg-booking-stat__label">%3$s</span><span class="gg-booking-stat__value">%4$s</span>%5$s</%1$s>',
			tag_escape( $tag ),
			'' !== $url ? ' href="' . esc_url( $url ) . '"' : '',
			esc_html( $label ),
			esc_html( $value ),
			'' !== $hint ? '<span class="gg-booking-stat__hint">' . esc_html( $hint ) . '</span>' : ''
		);
	}

	/**
	 * The current sort, read from the request and clamped to what the screen allows.
	 *
	 * @param array<int, string> $allowed         Sortable orderby keys.
	 * @param string             $default_orderby Fallback key.
	 * @param string             $default_order   'asc' | 'desc'.
	 * @param string             $base_url        URL carrying every current filter, for the heading links.
	 * @return array{orderby: string, order: string, base_url: string}
	 */
	public static function sort_state( array $allowed, string $default_orderby, string $default_order, string $base_url ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only sort of a list screen.
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : '';
		$order   = isset( $_GET['order'] ) ? strtolower( sanitize_key( wp_unslash( $_GET['order'] ) ) ) : '';
		// phpcs:enable

		if ( ! in_array( $orderby, $allowed, true ) ) {
			$orderby = $default_orderby;
		}

		if ( ! in_array( $order, array( 'asc', 'desc' ), true ) ) {
			$order = 'desc' === strtolower( $default_order ) ? 'desc' : 'asc';
		}

		return array(
			'orderby'  => $orderby,
			'order'    => $order,
			'base_url' => $base_url,
		);
	}

	/**
	 * The requested page number, 1-based.
	 */
	public static function page_number(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only paging of a list screen.
		return isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
	}
}
