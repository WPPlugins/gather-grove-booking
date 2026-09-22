<?php
/**
 * Family-Accounts "Who is this for?" member-selector style controls.
 *
 * @package GatherGrove\Booking
 */

declare(strict_types=1);

namespace GatherGrove\Booking\Elementor\Kit;

defined( 'ABSPATH' ) || exit;

use Elementor\Controls_Manager;
use Elementor\Group_Control_Border;
use Elementor\Group_Control_Typography;

/**
 * Registers a self-contained "Family Picker" Style section for the shared
 * household member selector (`Frontend\HouseholdSelector`) — the same markup the
 * BookingForm and AppointmentBooking widgets both render, so this one trait keeps
 * their controls identical.
 *
 * Covers every sub-element a studio can see: the container card, the "Who is this
 * for?" label, the member option pills, the "+ Add a family member" button, the
 * inline add-member form (box + field labels + inputs), and the "Add member" save
 * button. The two buttons go through the canonical {@see ButtonControls} builder
 * (`gg_register_button_controls`), so the using widget MUST also `use
 * ButtonControls` — both consumers already do.
 *
 * Selectors are `{{WRAPPER}}`-scoped: the selector renders inside the widget DOM
 * (not body-mounted), so the normal scope matches on both the live page and the
 * editor canvas. The section is gated on the widget's `show_household_selector`
 * toggle (rule 117 — style sections follow their show_* key).
 *
 * Composed as a trait so the widget stays `final` (rule 145). See
 * `src/Elementor/Kit/README.md`.
 */
trait MemberSelectorControls {

	/**
	 * Register the "Family Picker" style section. Opens + closes its own
	 * controls section, so the widget calls this once from its style-control
	 * registration.
	 */
	protected function gg_register_member_selector_controls(): void {
		$this->start_controls_section(
			'section_style_member_selector',
			[
				'label'     => esc_html__( 'Family Picker', 'gather-grove-booking' ),
				'tab'       => Controls_Manager::TAB_STYLE,
				'condition' => [ 'show_household_selector' => 'yes' ],
			]
		);

		// --- Container card -------------------------------------------------
		$this->add_control(
			'member_selector_container_heading',
			[
				'label' => esc_html__( 'Container', 'gather-grove-booking' ),
				'type'  => Controls_Manager::HEADING,
			]
		);
		$this->add_control(
			'member_selector_bg',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-member-selector' => 'background-color: {{VALUE}};',
				],
			]
		);
		$this->add_group_control(
			Group_Control_Border::get_type(),
			[
				'name'     => 'member_selector_border',
				'selector' => '{{WRAPPER}} .gg-booking-member-selector',
			]
		);
		$this->add_responsive_control(
			'member_selector_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-member-selector' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);
		$this->add_responsive_control(
			'member_selector_padding',
			[
				'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-member-selector' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);

		// --- "Who is this for?" label --------------------------------------
		$this->add_control(
			'member_selector_label_heading',
			[
				'label'     => esc_html__( 'Label', 'gather-grove-booking' ),
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);
		$this->add_group_control(
			Group_Control_Typography::get_type(),
			[
				'name'     => 'member_selector_label_typography',
				'selector' => '{{WRAPPER}} .gg-booking-member-selector__label',
			]
		);
		$this->add_control(
			'member_selector_label_color',
			[
				'label'     => esc_html__( 'Color', 'gather-grove-booking' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-member-selector__label' => 'color: {{VALUE}};',
				],
			]
		);

		// --- Member option pills -------------------------------------------
		$this->add_control(
			'member_selector_pill_heading',
			[
				'label'     => esc_html__( 'Member Options', 'gather-grove-booking' ),
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);
		$this->add_group_control(
			Group_Control_Typography::get_type(),
			[
				'name'     => 'member_selector_pill_typography',
				'selector' => '{{WRAPPER}} .gg-booking-member-selector__name',
			]
		);
		$this->add_control(
			'member_selector_pill_text',
			[
				'label'     => esc_html__( 'Text Color', 'gather-grove-booking' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-member-selector__name' => 'color: {{VALUE}};',
				],
			]
		);
		$this->add_control(
			'member_selector_pill_bg',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-member-selector__option' => 'background-color: {{VALUE}};',
				],
			]
		);
		$this->add_group_control(
			Group_Control_Border::get_type(),
			[
				'name'     => 'member_selector_pill_border',
				'selector' => '{{WRAPPER}} .gg-booking-member-selector__option',
			]
		);
		$this->add_responsive_control(
			'member_selector_pill_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-member-selector__option' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);
		$this->add_control(
			'member_selector_pill_hover_border',
			[
				'label'     => esc_html__( 'Hover Border Color', 'gather-grove-booking' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-member-selector__option:hover' => 'border-color: {{VALUE}};',
				],
			]
		);

		// --- "+ Add a family member" button --------------------------------
		// Ghost CTA — also the sole control shown in the empty-household state.
		$this->gg_register_button_controls(
			[
				'prefix'    => 'member_add_toggle',
				'selector'  => '{{WRAPPER}} .gg-booking-member-add__toggle',
				'heading'   => esc_html__( '"Add a member" Button', 'gather-grove-booking' ),
				'primary'   => true,
				'is_anchor' => false,
			]
		);

		// --- Add-member form box -------------------------------------------
		$this->add_control(
			'member_add_form_heading',
			[
				'label'     => esc_html__( 'Add-Member Form', 'gather-grove-booking' ),
				'type'      => Controls_Manager::HEADING,
				'separator' => 'before',
			]
		);
		$this->add_control(
			'member_add_form_bg',
			[
				'label'     => esc_html__( 'Background', 'gather-grove-booking' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-member-add__form' => 'background-color: {{VALUE}};',
				],
			]
		);
		$this->add_group_control(
			Group_Control_Border::get_type(),
			[
				'name'     => 'member_add_form_border',
				'selector' => '{{WRAPPER}} .gg-booking-member-add__form',
			]
		);
		$this->add_responsive_control(
			'member_add_form_radius',
			[
				'label'      => esc_html__( 'Border Radius', 'gather-grove-booking' ),
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', '%' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-member-add__form' => 'border-radius: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);
		$this->add_responsive_control(
			'member_add_form_padding',
			[
				'label'      => esc_html__( 'Padding', 'gather-grove-booking' ),
				'type'       => Controls_Manager::DIMENSIONS,
				'size_units' => [ 'px', 'em' ],
				'selectors'  => [
					'{{WRAPPER}} .gg-booking-member-add__form' => 'padding: {{TOP}}{{UNIT}} {{RIGHT}}{{UNIT}} {{BOTTOM}}{{UNIT}} {{LEFT}}{{UNIT}};',
				],
			]
		);
		$this->add_control(
			'member_add_field_label_color',
			[
				'label'     => esc_html__( 'Field Label Color', 'gather-grove-booking' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-member-add__field-label, {{WRAPPER}} .gg-booking-member-add__or' => 'color: {{VALUE}};',
				],
			]
		);
		$this->add_control(
			'member_add_input_text',
			[
				'label'     => esc_html__( 'Input Text Color', 'gather-grove-booking' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-member-add__row input' => 'color: {{VALUE}};',
				],
			]
		);
		$this->add_control(
			'member_add_input_bg',
			[
				'label'     => esc_html__( 'Input Background', 'gather-grove-booking' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-member-add__row input' => 'background-color: {{VALUE}};',
				],
			]
		);
		$this->add_control(
			'member_add_input_border',
			[
				'label'     => esc_html__( 'Input Border Color', 'gather-grove-booking' ),
				'type'      => Controls_Manager::COLOR,
				'selectors' => [
					'{{WRAPPER}} .gg-booking-member-add__row input' => 'border-color: {{VALUE}};',
				],
			]
		);

		// --- "Add member" save button --------------------------------------
		$this->gg_register_button_controls(
			[
				'prefix'    => 'member_save_btn',
				'selector'  => '{{WRAPPER}} .gg-booking-member-add__save',
				'heading'   => esc_html__( '"Add Member" Button', 'gather-grove-booking' ),
				'primary'   => false,
				'is_anchor' => false,
			]
		);

		$this->end_controls_section();
	}
}
