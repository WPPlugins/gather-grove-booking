<?php
/**
 * Canonical demo-studio content catalog.
 *
 * Single source of truth for the demo studio's *identity, copy, and config* —
 * instructor bios, class descriptions + schedule, location/room/package/service
 * descriptions, and the enrollment course. Both seeders read from here so the
 * copy can never drift between them:
 *
 *   - {@see \GatherGrove\Booking\Services\DemoSeeder} — the in-plugin Demo Mode
 *     seeder (admin "Seed sample studio" button + nightly reset). Ships in the
 *     plugin. Consumes this catalog for FULL BREADTH but generates a BOUNDED
 *     volume sized for a single web request.
 *   - `bin/seed-demo-content.php` — the CLI seeder for the gathergrove.io demo
 *     SITE. Does NOT ship (excluded from the distributable zip). Consumes the
 *     same catalog and generates the full ~4-month, ~4k-booking showroom volume.
 *
 * **What lives here vs. in the seeders.** This catalog owns *what the studio is*
 * — names, descriptions, per-class config (instructor, category/type/level,
 * duration, capacity, price, schedule blocks, room, feature flags) plus
 * per-class "character" hints (`fill` / `no_show` / `unlimited_target`) that
 * each seeder applies at its own scale. The seeders own *how much data to
 * generate* (client count, history window, booking volume) and how images are
 * sourced (the CLI seeder side-loads real photos on the demo site; the shipped
 * DemoSeeder generates lightweight placeholders).
 *
 * **Images are intentionally NOT in this catalog** — they're never bundled in
 * the plugin (install-size), so image assignment stays seeder-specific.
 *
 * @package GatherGrove\Booking
 */

declare( strict_types=1 );

namespace GatherGrove\Booking\Services\Demo;

defined( 'ABSPATH' ) || exit;

/**
 * Static demo-content definitions. Pure data — no WordPress calls, so it is
 * cheap to load and safe to read from either seeder context (CLI or web).
 */
final class DemoContent {

	/**
	 * Instructors as `name => bio`, in display order.
	 *
	 * The bio is written to both the `ggrove_instructor` post_content and the
	 * `gg_instructor_bio` meta by the seeders.
	 *
	 * @return array<string, string>
	 */
	public static function instructors(): array {
		return [
			'Wren Ashfeather'   => 'Wren brings a grounded and nurturing approach to movement, blending mindful yoga flow with steady breath awareness. Her classes invite students to slow down, reconnect to the body, and cultivate a deeper sense of ease through simple intentional practice.',
			'Sable Moonweaver'  => 'Sable guides reflective breathwork experiences centered around emotional spaciousness, nervous system balance, and quiet inner listening. Her sessions create supportive environments for rest, release, and gentle self-exploration.',
			'Juno Wildriver'    => 'Juno’s teaching style is playful, energizing, and deeply embodied. Drawing inspiration from nature, rhythm, and creative movement, their classes encourage freedom, curiosity, and joyful connection through breath and flow.',
			'Cedar Hollowfern'  => 'Cedar specializes in restorative and slow-paced practices designed to support recovery, stillness, and nervous system care. His calming presence and grounded teaching style help students settle into deeper states of rest and reflection.',
			'Indra Brightleaf'  => 'Indra offers meditation and mindfulness practices rooted in simplicity, presence, and clarity. Her sessions focus on cultivating awareness through gentle guidance, intentional breathing, and grounded contemplative practice.',
			'Oakley Driftbloom' => 'Oakley blends movement, creativity, and mindful connection into relaxed community-centered experiences. Their welcoming approach encourages exploration, self-expression, and finding comfort within the unfolding process of practice.',
		];
	}

	/**
	 * Locations, keyed by a stable slug the catalog uses to wire rooms/classes
	 * to a location without depending on post IDs.
	 *
	 * @return array<string, array{title: string, description: string, city: string}>
	 */
	public static function locations(): array {
		return [
			'grove'      => [
				'title'       => 'The Grove Studio',
				'description' => 'A warm modern wellness studio designed for movement, mindfulness, and meaningful community gatherings.',
				'city'        => 'Treaphort',
			],
			'riverstone' => [
				'title'       => 'Riverstone Retreat',
				'description' => 'A peaceful nature-inspired retreat space offering immersive workshops, restorative experiences, and quiet reflection.',
				'city'        => 'Treaphort',
			],
		];
	}

	/**
	 * Rooms as `title => { location, description }`. `location` is a
	 * {@see self::locations()} key.
	 *
	 * @return array<string, array{location: string, description: string}>
	 */
	public static function rooms(): array {
		return [
			'Main Hall'    => [ 'location' => 'grove', 'description' => 'A spacious light-filled practice room designed for movement classes, workshops, and community gatherings.' ],
			'Garden Room'  => [ 'location' => 'grove', 'description' => 'An intimate grounding space surrounded by plants, soft textures, and calming natural light.' ],
			'Willow Room'  => [ 'location' => 'riverstone', 'description' => 'A cozy restorative room designed for meditation, breathwork, and quiet private sessions.' ],
			'The Overlook' => [ 'location' => 'riverstone', 'description' => 'An elevated contemplative space with open views, soft lighting, and a calm spacious atmosphere.' ],
		];
	}

	/**
	 * Drop-in / workshop classes (the enrollment course is {@see self::course()}).
	 *
	 * Each entry's keys:
	 *   - title / instructor / category / type / level — identity + taxonomy.
	 *   - duration (min) / capacity (0 = unlimited) / price (drop-in).
	 *   - desc — public class description.
	 *   - fill / no_show — per-class "character" ratios the seeders apply at
	 *     their own volume (popularity + no-show rate).
	 *   - group (bool) / free (bool) / pwyw ([min,max]) / unlimited_target (int)
	 *     — optional feature flags / hints (absent = off).
	 *   - blocks — schedule blocks: `[ [ [byday...], hour, minute, ?per_block_instructor, ?freq ], ... ]`.
	 *     A second instructor name overrides that block's teacher; a 5th element
	 *     'MONTHLY' marks a monthly cadence (default WEEKLY).
	 *   - room — {@see self::rooms()} title.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function classes(): array {
		return [
			[
				'title' => 'Hollow Reed Vinyasa', 'instructor' => 'Juno Wildriver',
				'category' => 'Yoga', 'type' => 'Class', 'level' => 'All levels',
				'duration' => 60, 'capacity' => 24, 'price' => 20.0,
				'fill' => 0.80, 'no_show' => 0.07, 'group' => true,
				'desc' => 'An energizing yet grounded yoga flow focused on breath-led movement, balance, and fluid transitions.',
				'blocks' => [ [ [ 'MO', 'TH' ], 18, 0 ] ],
				'room' => 'Main Hall',
			],
			[
				'title' => 'Emberlight Yoga', 'instructor' => 'Oakley Driftbloom',
				'category' => 'Yoga', 'type' => 'Class', 'level' => 'All levels',
				'duration' => 60, 'capacity' => 22, 'price' => 22.0,
				'fill' => 0.85, 'no_show' => 0.08, 'group' => true,
				// Team Teaching: co-taught alongside the lead (showcases the feature).
				'co_instructors' => [ 'Sable Moonweaver' ],
				'desc' => 'A warming all-levels practice designed to cultivate steady energy, mobility, and inner calm.',
				'blocks' => [ [ [ 'TU' ], 19, 0 ], [ [ 'SA' ], 9, 0 ] ],
				'room' => 'Main Hall',
			],
			[
				'title' => 'Moonpetal Flow', 'instructor' => 'Sable Moonweaver',
				'category' => 'Yoga', 'type' => 'Class', 'level' => 'All levels',
				'duration' => 75, 'capacity' => 18, 'price' => 25.0,
				'fill' => 0.72, 'no_show' => 0.06,
				'desc' => 'Gentle evening movement paired with mindful breathing and soft restorative pacing.',
				'blocks' => [ [ [ 'TH' ], 9, 30 ], [ [ 'FR' ], 19, 0 ] ],
				'room' => 'Main Hall',
			],
			[
				'title' => 'Sunbarrow Restorative', 'instructor' => 'Indra Brightleaf',
				'category' => 'Yoga', 'type' => 'Class', 'level' => 'All levels',
				'duration' => 75, 'capacity' => 14, 'price' => 24.0,
				'fill' => 0.62, 'no_show' => 0.05,
				'desc' => 'A personalized restorative yoga session designed to support nervous system regulation, recovery, and deep relaxation.',
				'blocks' => [ [ [ 'TU' ], 9, 30 ] ],
				'room' => 'Garden Room',
			],
			[
				'title' => 'Wildwater Breathwork', 'instructor' => 'Wren Ashfeather',
				'category' => 'Breathwork', 'type' => 'Class', 'level' => 'Experienced',
				'duration' => 120, 'capacity' => 12, 'price' => 55.0,
				'fill' => 0.75, 'no_show' => 0.03,
				'desc' => 'An immersive guided breathwork experience exploring emotional release, embodied awareness, and grounded expansion.',
				'blocks' => [ [ [ 'WE' ], 18, 30 ] ],
				'room' => 'The Overlook',
			],
			[
				'title' => 'Deepwell Breathing Circle', 'instructor' => 'Cedar Hollowfern',
				'category' => 'Breathwork', 'type' => 'Circle', 'level' => 'All levels',
				'duration' => 75, 'capacity' => 16, 'price' => 15.0,
				'fill' => 0.58, 'no_show' => 0.10,
				'desc' => 'A slower community-centered breath practice focused on presence, connection, and nervous system restoration.',
				'blocks' => [ [ [ 'SU' ], 10, 0 ] ],
				'room' => 'Willow Room',
			],
			[
				'title' => 'Stillstone Meditation', 'instructor' => 'Indra Brightleaf',
				'category' => 'Meditation', 'type' => 'Class', 'level' => 'All levels',
				'duration' => 30, 'capacity' => 0, 'price' => 0.0, // unlimited cap, free / donation
				'fill' => 0.0, 'no_show' => 0.22, 'free' => true, 'unlimited_target' => 16,
				'desc' => 'A calming meditation class centered around stillness, breath awareness, and gentle mindfulness techniques.',
				'blocks' => [
					[ [ 'MO', 'WE' ], 7, 0 ],                 // Indra
					[ [ 'FR' ], 7, 0, 'Sable Moonweaver' ],   // Friday led by Sable (per-block instructor)
				],
				'room' => 'Garden Room',
			],
			[
				'title' => 'Feather & Flame Flow', 'instructor' => 'Juno Wildriver',
				'category' => 'Movement', 'type' => 'Workshop', 'level' => 'All levels',
				'duration' => 120, 'capacity' => 20, 'price' => 50.0,
				'fill' => 0.78, 'no_show' => 0.04,
				'desc' => 'An expressive movement workshop balancing softness and strength through creative guided flow sequences.',
				'blocks' => [ [ [ 'SA' ], 11, 0 ] ],
				'room' => 'Main Hall',
			],
			[
				'title' => 'Roots & Rising Breath', 'instructor' => 'Wren Ashfeather',
				'category' => 'Breathwork', 'type' => 'Workshop', 'level' => 'All levels',
				'duration' => 90, 'capacity' => 14, 'price' => 45.0,
				'fill' => 0.70, 'no_show' => 0.04,
				'desc' => 'A grounding breathwork workshop exploring the relationship between stability, openness, and emotional resilience.',
				'blocks' => [ [ [ 'SA' ], 16, 0 ] ],
				'room' => 'Main Hall',
			],
			[
				'title' => 'The Quiet Grove', 'instructor' => 'Cedar Hollowfern',
				'category' => 'Ceremony', 'type' => 'Circle', 'level' => 'All levels',
				'duration' => 120, 'capacity' => 10, 'price' => 35.0,
				'fill' => 0.65, 'no_show' => 0.02,
				'pwyw' => [ 20.0, 50.0 ], // sliding scale $20–$50
				'desc' => 'A reflective ceremonial circle blending meditation, silence, tea, journaling, and intentional conversation.',
				'blocks' => [ [ [ 'SU' ], 17, 0, null, 'MONTHLY' ] ], // ~monthly
				'room' => 'Willow Room',
			],
		];
	}

	/**
	 * The enrollment course (rules 109/110/114). Drop-in classes are
	 * {@see self::classes()}.
	 *
	 * @return array<string, mixed>
	 */
	public static function course(): array {
		return [
			'title'          => 'Roots of Practice — 8-Week Foundations',
			'description'    => 'A welcoming foundational series introducing mindful movement, breath awareness, and simple grounding practices for beginners and returning students alike.',
			'category'       => 'Series',
			'type'           => 'Course',
			'level'          => 'All levels',
			'instructor'     => 'Indra Brightleaf',
			'location'       => 'grove',
			'room'           => 'Garden Room',
			'duration'       => 75,
			'capacity'       => 12,
			'total_sessions' => 8,
			'price'          => 180.00,
			'recurrence'     => 'WEEKLY',
			'hour'           => 18, // 6:00 PM local
		];
	}

	/**
	 * Packages, keyed by a stable slug. `type` is the `gg_package_type`.
	 * Class packs carry `sessions` + `validity_days`; memberships carry
	 * `billing_interval` + `membership_sessions`.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function packages(): array {
		return [
			'class_pack' => [
				'title'         => '8-Class Pass',
				'description'   => 'A flexible class pack designed for consistent practice at your own pace.',
				'type'          => 'class_pack',
				'price'         => '160.00',
				'sessions'      => 8,
				'validity_days' => 90,
			],
			'membership' => [
				'title'               => 'Unlimited Monthly',
				'description'         => 'Unlimited access to weekly classes, community gatherings, and ongoing studio experiences.',
				'type'                => 'membership',
				'price'               => '130.00',
				'billing_interval'    => 'month',
				'membership_sessions' => 'unlimited',
			],
			'trial'      => [
				'title'         => 'Intro Trial — 3 Classes',
				'description'   => 'A welcoming introduction to the studio with access to any three classes of your choice.',
				'type'          => 'class_pack',
				'price'         => '40.00',
				'sessions'      => 3,
				'validity_days' => 30,
			],
		];
	}

	/**
	 * Appointment services (rule 127). Mirrors the seed-services def shape:
	 *   - title / desc — identity + description.
	 *   - price / duration (min) / capacity.
	 *   - guest — '1' guest-allowed, '0' login-required.
	 *   - deposit_type ('none'|'percent'|'fixed') / deposit_value.
	 *   - policy — cancellation policy text.
	 *   - days — array of day-of-week ints (0=Sun .. 6=Sat).
	 *   - window — [ 'HH:MM:SS' start, 'HH:MM:SS' end ] availability window.
	 *   - slot — [ slot_duration_min, slot_interval_min ].
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function services(): array {
		$weekdays = [ 1, 2, 3, 4, 5 ];
		$weekend  = [ 0, 6 ];

		return [
			[
				'title'         => 'Reiki Healing Session',
				'desc'          => 'A gentle one-on-one energy healing session designed to support relaxation, clarity, and emotional balance.',
				'price'         => 90.0,
				'duration'      => 60,
				'capacity'      => 1,
				'guest'         => '1',
				'deposit_type'  => 'percent',
				'deposit_value' => 50.0,
				'policy'        => 'Free rescheduling up to 24 hours before your appointment.',
				'days'          => $weekdays,
				'window'        => [ '10:00:00', '16:00:00' ],
				'slot'          => [ 60, 60 ],
			],
			[
				'title'         => 'Discovery Call',
				'desc'          => 'A relaxed introductory conversation to explore goals, offerings, and personalized pathways for support.',
				'price'         => 0.0,
				'duration'      => 20,
				'capacity'      => 1,
				'guest'         => '1',
				'deposit_type'  => 'none',
				'deposit_value' => 0.0,
				'policy'        => '',
				'days'          => $weekdays,
				'window'        => [ '09:00:00', '17:00:00' ],
				'slot'          => [ 20, 30 ],
			],
			[
				'title'         => 'Private Coaching',
				'desc'          => 'Individualized guidance sessions blending mindfulness, reflection, and practical support for personal growth.',
				'price'         => 70.0,
				'duration'      => 45,
				'capacity'      => 1,
				'guest'         => '0', // login required (no guest toggle).
				'deposit_type'  => 'none',
				'deposit_value' => 0.0,
				'policy'        => '24-hour cancellation policy applies.',
				'days'          => [ 2, 4 ], // Tue / Thu.
				'window'        => [ '09:00:00', '17:00:00' ],
				'slot'          => [ 45, 60 ],
			],
			[
				'title'         => 'Group Sound Bath',
				'desc'          => 'An immersive sound experience using bowls, chimes, and ambient tones to encourage deep relaxation and presence.',
				'price'         => 35.0,
				'duration'      => 90,
				'capacity'      => 8,
				'guest'         => '1',
				'deposit_type'  => 'none',
				'deposit_value' => 0.0,
				'policy'        => 'Non-refundable within 48 hours of the session.',
				'days'          => $weekend,
				'window'        => [ '11:00:00', '12:30:00' ], // single 90-min slot.
				'slot'          => [ 90, 120 ],
			],
		];
	}
}
