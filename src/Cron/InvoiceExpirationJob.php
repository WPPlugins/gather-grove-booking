<?php
/**
 * Daily cron job that expires overdue invoices.
 *
 * Finds all invoices with status 'gg_sent' whose gg_invoice_expires_at
 * is in the past, and marks them expired via InvoiceService::mark_expired().
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Cron;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Models\Invoice;
use GatherGrove\Booking\Services\InvoiceService;
use GatherGrove\Booking\Utilities\Logger;

final class InvoiceExpirationJob {

	/**
	 * Runs the expiration sweep.
	 *
	 * Called by WP-Cron via the gather_grove_expire_invoices hook.
	 */
	public function run(): void {
		$expired = Invoice::find_expired_pending();

		if ( empty( $expired ) ) {
			return;
		}

		$count = 0;

		foreach ( $expired as $invoice ) {
			$result = InvoiceService::mark_expired( $invoice->id );
			if ( true === $result ) {
				$count++;
			}
		}

		if ( $count > 0 ) {
			Logger::info( 'InvoiceExpirationJob: expired invoices', [
				'count' => $count,
			] );
		}
	}
}
