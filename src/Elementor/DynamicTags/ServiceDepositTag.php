<?php
/**
 * Elementor dynamic tag — outputs the deposit summary for the current
 * ggrove_service post. Reads gg_service_deposit_type / _value and renders a
 * human-readable phrase like "$25 deposit + $75 at appointment" or "Pay
 * in full at booking" depending on configuration.
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Elementor\DynamicTags;

use GatherGrove\Booking\Admin\Settings\SettingsManager;
use GatherGrove\Booking\Services\DepositCalculator;
use GatherGrove\Booking\Utilities\CurrencyHelper;

defined( 'ABSPATH' ) || exit;

final class ServiceDepositTag extends \Elementor\Core\DynamicTags\Tag {

	public function get_name(): string {
		return 'gg_service_deposit';
	}

	public function get_title(): string {
		return esc_html__( 'Service: Deposit Summary', 'gather-grove-booking' );
	}

	public function get_group(): string {
		return 'gather-grove-booking';
	}

	public function get_categories(): array {
		return [ \Elementor\Modules\DynamicTags\Module::TEXT_CATEGORY ];
	}

	protected function register_controls(): void {
		$this->add_control( 'no_deposit_text', [
			'label'       => esc_html__( 'No-Deposit Text', 'gather-grove-booking' ),
			'type'        => \Elementor\Controls_Manager::TEXT,
			'default'     => esc_html__( 'Pay in full at booking', 'gather-grove-booking' ),
			'description' => esc_html__( 'Shown when the service has no deposit configured (or price = 0).', 'gather-grove-booking' ),
		] );
	}

	public function get_placeholder(): string {
		return esc_html( sprintf( /* translators: 1: sample deposit, 2: sample balance */ __( '%1$s deposit + %2$s at appointment', 'gather-grove-booking' ), \GatherGrove\Booking\Utilities\CurrencyHelper::format_short( 25, \GatherGrove\Booking\Utilities\CurrencyHelper::site_currency() ), \GatherGrove\Booking\Utilities\CurrencyHelper::format_short( 75, \GatherGrove\Booking\Utilities\CurrencyHelper::site_currency() ) ) );
	}

	protected function render(): void {
		if ( \Elementor\Plugin::$instance->editor->is_edit_mode() ) {
			echo esc_html( $this->get_placeholder() );
			return;
		}

		$post_id = ServiceTagHelper::resolve_post_id();
		if ( 0 === $post_id ) {
			return;
		}

		$price    = (float) get_post_meta( $post_id, 'gg_service_price', true );
		$currency = (string) SettingsManager::get( 'general.currency', 'USD' );
		$deposit  = DepositCalculator::for_service( $post_id, $price );

		if ( ! $deposit['has_deposit'] ) {
			echo esc_html( (string) $this->get_settings( 'no_deposit_text' ) );
			return;
		}

		echo esc_html( sprintf(
			/* translators: 1: deposit amount, 2: balance due at appointment */
			__( '%1$s deposit + %2$s at appointment', 'gather-grove-booking' ),
			CurrencyHelper::format( $deposit['deposit_amount'], $currency ),
			CurrencyHelper::format( $deposit['balance_due'], $currency )
		) );
	}
}
