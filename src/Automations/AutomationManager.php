<?php
/**
 * Bootstrap façade for the automations subsystem.
 *
 * Two responsibilities:
 *   1. Register the dispatcher's automation_type → sender-class map.
 *   2. Instantiate and init() each event listener.
 *
 * Called from Plugin::boot_automations() on plugins_loaded. Phase 1.2
 * ships the 5 core lifecycle senders + 3 listeners. Subsequent phases
 * append more rows to register_senders() and add new listeners to
 * register_listeners().
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Automations;

defined( 'ABSPATH' ) || exit;

use GatherGrove\Booking\Automations\Listeners\AttendanceListener;
use GatherGrove\Booking\Automations\Listeners\BookingListener;
use GatherGrove\Booking\Automations\Listeners\ClassListener;
use GatherGrove\Booking\Automations\Listeners\GraceWindowListener;
use GatherGrove\Booking\Automations\Listeners\PackageListener;
use GatherGrove\Booking\Automations\Listeners\SessionListener;
use GatherGrove\Booking\Automations\Senders\BirthdayGreetingSender;
use GatherGrove\Booking\Automations\Senders\BookingAnniversarySender;
use GatherGrove\Booking\Automations\Senders\ClassFullAlertSender;
use GatherGrove\Booking\Automations\Senders\ClassUnderEnrolledAlertSender;
use GatherGrove\Booking\Automations\Senders\ComebackWelcomeSender;
use GatherGrove\Booking\Automations\Senders\FirstClassFollowupSender;
use GatherGrove\Booking\Automations\Senders\FirstClassInTypeSender;
use GatherGrove\Booking\Automations\Senders\InactivityWinbackSender;
use GatherGrove\Booking\Automations\Senders\MembershipGraceEndingSender;
use GatherGrove\Booking\Automations\Senders\MembershipGraceExpiredSender;
use GatherGrove\Booking\Automations\Senders\MembershipRateCheckInSender;
use GatherGrove\Booking\Automations\Senders\MembershipRenewalSender;
use GatherGrove\Booking\Automations\Senders\MilestoneClassCountSender;
use GatherGrove\Booking\Automations\Senders\NewClassAnnouncementSender;
use GatherGrove\Booking\Automations\Senders\NoShowFollowupSender;
use GatherGrove\Booking\Automations\Senders\PackageCompletedSender;
use GatherGrove\Booking\Automations\Senders\PackageExpiringSender;
use GatherGrove\Booking\Automations\Senders\PostClassFollowupSender;
use GatherGrove\Booking\Automations\Senders\PreClassPrepSender;
use GatherGrove\Booking\Automations\Senders\PreClassRosterSender;
use GatherGrove\Booking\Automations\Senders\ReviewRequestSender;
use GatherGrove\Booking\Automations\Senders\SessionChangedSender;
use GatherGrove\Booking\Automations\Senders\SubstituteAssignedClientSender;
use GatherGrove\Booking\Automations\Senders\WaitlistExpiryReminderSender;

final class AutomationManager {

	public function init(): void {
		$this->register_senders();
		$this->register_listeners();
		// Declare Booking's emails to the core message registry + answer the
		// upcoming-messages filter (rule 176). No-op on a core < 0.66.0.
		MessageHandshake::register_hooks();
	}

	private function register_senders(): void {
		// Phase 1.2 — core lifecycle.
		AutomationDispatcher::register_sender( AutomationType::POST_CLASS_FOLLOWUP,         PostClassFollowupSender::class );
		AutomationDispatcher::register_sender( AutomationType::FIRST_CLASS_FOLLOWUP,        FirstClassFollowupSender::class );
		AutomationDispatcher::register_sender( AutomationType::INACTIVITY_WINBACK,          InactivityWinbackSender::class );
		
		// are stripped from the free WordPress.org build; their automation
		// triggers never fire there (no packages), so registration is guarded.
		

		// Phase 1.3 — transactional core.
		
		AutomationDispatcher::register_sender( AutomationType::SESSION_CHANGED,             SessionChangedSender::class );
		AutomationDispatcher::register_sender( AutomationType::SUBSTITUTE_ASSIGNED_CLIENT,  SubstituteAssignedClientSender::class );

		// Phase 1.4 — operational add-ons.
		AutomationDispatcher::register_sender( AutomationType::PRE_CLASS_ROSTER,            PreClassRosterSender::class );
		AutomationDispatcher::register_sender( AutomationType::CLASS_FULL_ALERT,            ClassFullAlertSender::class );
		
		// stripped from the free WordPress.org build (under-enrolment only
		// applies to enrollment courses), so its registration is guarded.
		

		// Phase 1.5 — delight tier.
		AutomationDispatcher::register_sender( AutomationType::BIRTHDAY_GREETING,           BirthdayGreetingSender::class );
		AutomationDispatcher::register_sender( AutomationType::BOOKING_ANNIVERSARY,         BookingAnniversarySender::class );
		AutomationDispatcher::register_sender( AutomationType::COMEBACK_WELCOME,            ComebackWelcomeSender::class );
		AutomationDispatcher::register_sender( AutomationType::FIRST_CLASS_IN_TYPE,         FirstClassInTypeSender::class );
		AutomationDispatcher::register_sender( AutomationType::MILESTONE_CLASS_COUNT,       MilestoneClassCountSender::class );
		AutomationDispatcher::register_sender( AutomationType::NO_SHOW_FOLLOWUP,            NoShowFollowupSender::class );
		AutomationDispatcher::register_sender( AutomationType::PRE_CLASS_PREP,              PreClassPrepSender::class );
		AutomationDispatcher::register_sender( AutomationType::REVIEW_REQUEST,              ReviewRequestSender::class );

		// Phase 1.6 — final tier.
		AutomationDispatcher::register_sender( AutomationType::WAITLIST_EXPIRY_REMINDER,    WaitlistExpiryReminderSender::class );
		AutomationDispatcher::register_sender( AutomationType::NEW_CLASS_ANNOUNCEMENT,      NewClassAnnouncementSender::class );

		// Grace window + sliding scale (pwyw spec §6/§7a). Memberships are
		
		// other package senders.
		
	}

	private function register_listeners(): void {
		( new BookingListener() )->init();
		
		// from the free WordPress.org build.
		
		( new SessionListener() )->init();
		( new AttendanceListener() )->init();
		( new ClassListener() )->init();
	}
}
