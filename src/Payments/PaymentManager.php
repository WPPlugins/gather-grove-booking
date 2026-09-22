<?php
/**
 * Payment gateway registry.
 *
 * Static registry pattern — gateways are registered once during plugin boot
 * via PaymentManager::init() and retrieved anywhere via the static helpers.
 *
 * Third-party gateways hook in via the gather_grove_register_payment_gateways
 * action fired at the end of init().
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Payments;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Payments\Contracts\PaymentGatewayInterface;
use GatherGrove\Booking\Payments\Gateways\StripeGateway;

final class PaymentManager {

	/** @var array<string, PaymentGatewayInterface> */
	private static array $gateways = [];

	private static ?PaymentGatewayInterface $active_gateway = null;

	// ---------------------------------------------------------------------------
	// Boot
	// ---------------------------------------------------------------------------

	/**
	 * Registers built-in gateways and fires the extension action.
	 *
	 * Called once by Plugin::boot_payments() during plugins_loaded.
	 */
	public static function init(): void {
		self::register( new StripeGateway() );

		/**
		 * Fires after built-in gateways are registered.
		 *
		 * Third-party code may call PaymentManager::register() here to add
		 * additional gateway adapters.
		 *
		 * @since 0.1.0
		 */
		do_action( 'gather_grove_register_payment_gateways' );
	}

	// ---------------------------------------------------------------------------
	// Registry
	// ---------------------------------------------------------------------------

	/**
	 * Adds a gateway adapter to the registry, keyed by its ID.
	 */
	public static function register( PaymentGatewayInterface $gateway ): void {
		self::$gateways[ $gateway->get_id() ] = $gateway;
		// Reset the cached active gateway whenever the registry changes.
		self::$active_gateway = null;
	}

	/**
	 * Returns a registered gateway by its ID, or null if not registered.
	 *
	 * @param string $gateway_id  Gateway identifier, e.g. 'stripe'.
	 */
	public static function get( string $gateway_id ): ?PaymentGatewayInterface {
		return self::$gateways[ $gateway_id ] ?? null;
	}

	// ---------------------------------------------------------------------------
	// Active gateway
	// ---------------------------------------------------------------------------

	/**
	 * Returns the currently active and available gateway.
	 *
	 * Reads 'payments.active_gateway' from SettingsManager (default: 'stripe').
	 * Returns null if the configured gateway is not registered or not available.
	 */
	public static function get_active(): ?PaymentGatewayInterface {
		if ( null !== self::$active_gateway ) {
			return self::$active_gateway;
		}

		$gateway_id = (string) SettingsManager::get( 'payments.active_gateway', 'stripe' );
		$gateway    = self::get( $gateway_id );

		if ( null === $gateway || ! $gateway->is_available() ) {
			return null;
		}

		self::$active_gateway = $gateway;

		return self::$active_gateway;
	}
}
