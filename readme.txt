=== Gather Grove Booking ===
Contributors: gturtle108
Tags: class booking, yoga, studio, appointments, shortcode
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 1.254.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

For yoga studios, teachers and community programs — class booking, waivers, appointments, waitlists and Stripe payments. Any theme or page builder.

== Description ==

Gather Grove Booking runs the schedule for people who teach — yoga and fitness studios, dance and martial arts schools, music teachers, pottery and craft studios, wellness practitioners, and community programs. Put your booking pages on any theme or page builder — or design them visually with Elementor — take drop-in and appointment bookings, and accept card payments with Stripe.

The free version is fully functional for running a real studio:

* **Classes & sessions** — recurring schedules, capacity limits, multiple locations and rooms.
* **Online booking** — a booking form and schedule your clients use to reserve a spot, as shortcodes for any page builder or as Elementor widgets.
* **Appointments** — bookable service slots with availability windows and optional deposits.
* **Waivers & liability forms** — collect a real signature as part of booking, then see your whole roster at a glance: who has signed the current version, who signed an older one, whose signature has expired, and who has never signed at all. Send reminders by hand, record a paper signature, or export the lot to CSV.
* **Passwordless sign-in** — students can sign in with a link emailed to them instead of a password, so nobody is locked out of a booking by a password they never set. Optional, and you choose whether your site offers passwords, magic links, or both.
* **Waitlists** — clients can join a waitlist when a class is full, and open spots are automatically offered to the next person in line.
* **Flexible schedules** — a class can meet on multiple recurring schedule blocks (e.g. Mon/Wed/Fri at different times).
* **Bulk attendance marking** — mark a whole roster present in one action.
* **Payments** — accept cards through Stripe for drop-in bookings.
* **Client accounts** — a self-service dashboard for bookings and profile.
* **Attendance** — front-desk and instructor check-in.
* **Instructors & locations** — profiles, assignments, and per-location schedules.

= Who it's for =

* **Yoga, pilates and fitness studios** — recurring drop-in classes, capacity limits, waitlists, and a signed waiver on file before anyone steps on a mat.
* **Dance and martial arts schools** — several weekly schedule blocks on one class, per-location rooms, and front-desk check-in.
* **Music teachers and schools** — appointment-style lessons with availability windows and optional deposits, alongside recurring group classes.
* **Pottery, craft and maker studios** — small capacities, multiple rooms, and a roster you can mark present in one action.
* **Wellness practitioners** — one-to-one appointments shown in the visitor's own timezone, with a self-service client dashboard.
* **Breathwork, meditation and sound-healing facilitators** — circles, workshops and sound baths with capacity limits, a waitlist when they fill, and a waiver signed before anyone arrives.
* **Coaches, mentors and private sessions** — bookable one-to-one slots with availability windows and optional deposits, so clients pick a time without the back-and-forth.
* **Online facilitators** — virtual classes and appointments, with the Zoom meeting created for you and the join link in every confirmation and reminder.
* **Community programs and co-ops** — free and comp bookings with no payment gateway required, and waiver compliance across a whole roster.

= Any theme, any builder =

The client-facing pages (schedule, booking form, appointment booking, member account, login) come as shortcodes for any theme or page builder — WPBakery, Gutenberg, Divi, a classic theme — and as Elementor widgets if you design with Elementor (3.5 or newer). Elementor Pro is optional: it adds dynamic tags and Theme Builder templates.

= In your language =

Booking ships with an Italian translation, and prices and dates follow your site language: an Italian site shows "22,00 €" and "martedì 20 ottobre", an American one "$22.00" and "Tuesday, October 20". Dates and times use your WordPress date and time format unless you set Booking's own, and the calendar starts the week on your "Week Starts On" day.

= Part of the Gather Grove suite =

Gather Grove Booking works entirely on its own. It is also one part of Gather Grove, a family of plugins for running and growing a creative business on your own WordPress site. The plugins share one admin, one list of people, and one look, so a studio can add what it needs as it grows:

* **Gather Grove Pulse** — email broadcasts, automated sequences and a contact list that knows who booked, joined or enrolled.
* **Gather Grove Communities** — private member spaces with rooms, an activity feed and direct messages.
* **Gather Grove Courses** — self-paced and cohort-based online courses.
* **Gather Grove Forms** — applications, intake forms and RSVPs that feed the rest of the suite.
* **Gather Grove Companion** — an AI assistant for your admin, and a chat helper for your visitors.
* **Gather Grove Notion Sync** — free; sends bookings and form entries to your Notion workspace.

Together they serve creators, mentors, facilitators and anyone running a private community or an online program, as well as studios. Learn more at [gathergrove.io](https://gathergrove.io/).

= Free and Professional =

Everything listed above is free, and stays free. The free plugin has no locked features, never expires, and is not a trial.

**Gather Grove Booking Professional** is a separate plugin, available from gathergrove.io, for studios that sell more than drop-ins. It adds:

* Memberships and class packs
* Gift cards
* Family and household accounts
* Multi-instructor scheduling
* Enrollment-style courses
* Custom email branding
* Advanced reporting drill-downs

Compare every feature, line by line, at [gathergrove.io/docs/pricing](https://gathergrove.io/docs/pricing/).

== Installation ==

1. Optional: install Elementor if you want to design your booking pages visually. Without it, every page is a shortcode.
2. Upload the `gather-grove-booking` folder to `/wp-content/plugins/`, or install the zip via Plugins → Add New → Upload Plugin.
3. Activate **Gather Grove Booking** through the Plugins screen.
4. Go to **Gather Grove → Settings** to configure your studio, then connect Stripe under the Payments tab.
5. Use **Gather Grove → Getting Started** to create your booking and schedule pages.

== Frequently Asked Questions ==

= Do I need Elementor? =

No. Every client page is also a shortcode — see [Using Gather Grove without Elementor](https://gathergrove.io/docs/booking/without-elementor/). Elementor (3.5 or newer) is supported if you prefer to build pages with its editor; if it is older than 3.5 the widgets stay switched off and a notice asks you to update.

= Do I need the other Gather Grove plugins? =

No. Booking is complete on its own. The other Gather Grove plugins are optional and add email, communities, courses, forms and more when you want them.

= Do I need Elementor Pro? =

No. Elementor Pro is optional. It adds dynamic tags and automatic Theme Builder starter pages, but every booking feature works without it — and without Elementor at all.

= How are payments processed? =

Card payments are processed by Stripe. You connect your own Stripe account; Gather Grove never stores card numbers on your site.

= Does it work without a payment gateway? =

Yes. You can run free classes, complimentary (comp) bookings, and offline/invoice payments without connecting Stripe.

= Will my data be deleted if I uninstall? =

No. Uninstalling leaves your studio data intact by default so you can reinstall safely. You can opt in to full data deletion under Settings → General → Danger Zone.

= Does it change anything about my site's login or security? =

Two small protections are on by default, shared by every Gather Grove plugin. Visitors who are not logged in can no longer read your site's list of account names (WordPress normally publishes it at /wp-json/wp/v2/users and through ?author= links). And after 10 failed logins from one address in 15 minutes, that address has to wait before trying again, on the WordPress login page and on Gather Grove's own sign-in form. Logged-in editors are not affected, and sites behind Cloudflare are recognised automatically. If you already use a security plugin, or need the public account list, return false from the `gather_grove/security/throttle_logins` or `gather_grove/security/hide_user_list` filter to turn either off.

= Can I style the widgets using my real classes in the Elementor editor? =

Yes. Gather Grove widgets show a styleable sample by default in the Elementor editor. To style against your actual content, open the widget's Content tab, find the "Editor Preview" section, and set "Preview in editor" to "Real data" (for the Class Card widget, also pick a specific class). The editor canvas then renders your real class so you can style it without switching to the live page. This is rolling out across the widgets — the Class Card and Sessions List widgets have it today, with more on the way. It only affects the editor; your published page always shows live data.

== External services ==

This plugin connects to the following third-party services.

**Stripe** — used to process card payments after you connect a Stripe account and a client pays for a booking or appointment. The booking and payment details required to create the charge (amount, currency, and related metadata) are sent to Stripe at payment time. Stripe.js is loaded from Stripe's servers on pages that display a payment form, as required for PCI compliance.
Terms of service: https://stripe.com/legal — Privacy policy: https://stripe.com/privacy

**Google Maps** — used by the optional Location "Map Embed" and "Directions Link" Elementor dynamic tags. If you place the Map Embed tag on a page, the visitor's browser loads an embedded map from google.com for the location's address (Google receives the visitor's IP address and the studio address, as with any embedded map). The Directions Link tag only builds a link to google.com/maps containing the studio address; nothing is sent unless the visitor clicks it. No data is sent from your server, and neither tag is active unless you add it to a page.
Terms of service: https://policies.google.com/terms — Privacy policy: https://policies.google.com/privacy

**Zoom** — used to automatically create, update, and delete Zoom meetings for virtual class and appointment sessions, only after you connect your own Zoom Server-to-Server OAuth app under Settings → Integrations. When a virtual booking is confirmed (and on reschedule or cancellation), your server sends the session's topic, start time, duration, timezone, and the host's email address to api.zoom.us / zoom.us using your own credentials. Nothing is sent unless you enable the integration, and visitors' browsers never contact Zoom through this plugin.
Terms of service: https://explore.zoom.us/en/terms/ — Privacy policy: https://explore.zoom.us/en/privacy/

**Postmark** — used to send your site's email through your own Postmark account, only after you connect one under Gather Grove → Settings → Email delivery. When connected, your server sends Postmark your key, your sending domain (to register it and check its DNS records), and each email it is asked to send: sender, recipients, subject, body and any attachments. If you also switch on "Send all your site's email through Postmark", every email your site sends goes this way. Postmark then posts delivery, bounce, open, click, spam-complaint and unsubscribe reports back to a secret address on your site. Nothing is sent unless you connect an account.
Terms of service: https://postmarkapp.com/terms-of-service — Privacy policy: https://postmarkapp.com/privacy-policy

**Web push services (Google, Mozilla, Apple, Microsoft)** — when a member turns on phone notifications, their browser registers with its own push service, and your site sends each notification to that service for delivery. The notification carries a short title and a link. The push service receives it with the member's browser subscription address, and with your site's admin email address, which the web push standard requires as a contact for the sending site. Nothing is sent unless a member turns notifications on.
Google privacy policy: https://policies.google.com/privacy — Mozilla privacy policy: https://www.mozilla.org/privacy/ — Apple privacy policy: https://www.apple.com/legal/privacy/ — Microsoft privacy statement: https://privacy.microsoft.com/privacystatement

== Screenshots ==

1. The public schedule — month view, filterable by category, instructor and location, placed with a shortcode or an Elementor widget.
2. Sessions — every scheduled occurrence with capacity, instructor, location and status, with row actions.
3. Class details in one click — date, facilitator, location, price and spots left, with Book Now, from the schedule's list view.
4. Waiver Compliance — who has signed the current version of each waiver and who still owes one, with CSV export and paper-signature recording.
5. Instructors — each instructor is a profile the schedule and class pages link to.
6. Settings — currency, timezone, formats and page URLs, plus the Booking, Notifications, Brand, Email, Payments and Integrations tabs.

== Changelog ==

= 1.254.0 =
* Fixed: when someone unsubscribes from a Pulse email, marks one as spam, or turns marketing email back on, their client record in Booking now shows the same choice straight away, and your email-list exports follow it.
* Fixed: someone who unsubscribed keeps being left out of marketing email after their account is deleted — including if they sign up again later with the same email address. Confirmations, reminders and receipts still go.
* Fixed: a guest who unsubscribes from one of your emails is left out of marketing from every Gather Grove plugin, not only Booking. If they later create an account, it starts unsubscribed.
* Fixed: an email address that permanently bounced, or that marked your email as spam, no longer gets Booking's marketing emails (birthday greeting, win-back and the rest).
* Changed: an automation skipped for these reasons says so in the message log: "This address can't get marketing email (unsubscribed, reported as spam or bounced)".

= 1.253.1 =
* Fixed: on classic themes such as Twenty Twenty-One, Front Desk buttons, payment choices and the client card, and the booking buttons, account tabs and gift card amounts, keep their own colours instead of the theme's dark button style.
* Fixed: the waiver step in the booking popup and the "10 left" on your class packs now appear in your site language.
* Fixed: when the phone number is required, its label no longer says "(optional)" in Italian.
* Fixed: the class card list shows three cards on a desktop, two on a tablet and one on a phone; the package shop fits three packages on a laptop-width row.
* Fixed: a class pack past its expiry date shows under "Expired packages" in the member's account instead of as active.
* Fixed: Front Desk and the instructor dashboard list everyone in a past class, with their check-in, after bookings are marked attended.
* Changed: clearer wording — "Upcoming classes", "All classes", "All instructors", "Show all 9 upcoming classes", "1 / 16 booked" and "7 / 16 booked" in Italian, and the drop-in payment choice now reads "Pay for this class".
* Fixed: Front Desk's date controls fit on a phone, it loads the week once when it opens, and "Last 90 days" on the client card no longer lists future purchases.

= 1.253.0 =
* New: Booking works without Elementor — every client page is also a shortcode, for WPBakery, Gutenberg, Divi and classic themes. Elementor is now optional, and Create studio pages builds ordinary shortcode pages when it is not active.
* New: Italian translation.
* New: prices and dates follow your site language. An Italian site now shows "22,00 €" and "martedì 20 ottobre"; English sites look exactly as before.
* Changed: Booking's date and time format follow your WordPress date and time format unless you set Booking's own under Settings → General.
* Fixed: the schedule calendar and Front Desk calendar show your site language and start the week on your "Week Starts On" day.
* Fixed: Booking's default words (instructor, class, studio) and the default email templates now appear in your site language. Your own wording is never changed.

= 1.252.0 =
* New: before you delete a client, Booking tells you what deleting will end, such as a membership that is still charging or studio credit on their record. WordPress's own delete screen shows the same list.
* Fixed: a deleted client's choice not to get marketing email or texts now stays on their client record.
* Fixed: when someone signs up with the email of a client you deleted, they get a new client record. Before, they silently took over the old one, with its notes, credit and household.

= 1.251.0 =
* Fixed: a gift card refunded in Stripe now loses its value. A full refund voids an unredeemed card and a partial refund lowers its balance. If the card was already added to someone's studio credit, Booking takes back the credit they still have, never below zero, and tells you if they had already spent some of it.
* Fixed: Void & refund on a gift card now takes the refund off your revenue reports, once. A lost chargeback on a gift card voids it the same way.

= 1.250.0 =
* New: chargebacks. When a client disputes a payment with their bank, you get an email and a notice with who it was, what it was for, how much, their reason and the date to respond by, with a link straight to the dispute in Stripe. Their booking, pack or membership carries on while you wait.
* New: a chargeback now comes off your revenue when Stripe takes the money, with Stripe's dispute fee as its own line, so Reports match your Stripe payout. If you win, the money comes back on its own line.
* New: if you lose a chargeback for a class pack, the pack ends as it would after a full refund, and a drop-in booking shows as refunded. The money is never taken off twice.
* Upgrade note: if you connected your Stripe webhook before this version, click Connect Webhook Automatically once on Settings, Payments. Booking reminds you until you do.

= 1.249.0 =
* Fixed: a full refund of a pack from the Refund button now ends the pack and any online course access it gave straight away — before, a card refund waited for Stripe to report back, so on a site whose Stripe connection had a problem a refunded client kept their courses.
* Fixed: a refund made in the Stripe Dashboard — of a pack or of a membership payment — now shows on the client's purchases and comes off your revenue reports. A full refund of a pack from the Dashboard also ends the pack and gives back any studio credit spent on it.
* Changed: when a refund ends a pack, the classes the client had booked with it are cancelled, and they get an email for each.

= 1.248.2 =
* Fixed: fully refunding a pack paid in cash, by check or as a comp — or expiring a pack — now also ends the online course access it gave.
* Fixed: a partial refund made in Stripe no longer ends all the course access a pack gave. Only a full refund does.
* Fixed: when a course paid with two cards is refunded and the second card can't be refunded, the first refund is now recorded, and you're shown how much is still to refund. Click Refund again to finish it.

= 1.248.1 =
* Fixed: a problem in the 1.248.0 free version that could stop the plugin when a member's email address was changed.

= 1.248.0 =
* Fixed: when a client's email is changed (at Front Desk, in wp-admin, or by any Gather Grove plugin), their bookings and waitlist places, pending household invitations and pending free course claims now follow to the new address.
* Fixed: a promo code limited per client no longer starts over when a client changes their email address.
* Fixed: after a staff member changes a client's email, the new address shows as unverified until the client signs in, resets their password or clicks a verification link.
* Fixed: one client's unsubscribe could switch off marketing email for a different client account with the same address on record. Each account's choice now stays its own, and an unsubscribe from a guest's email still stops marketing email to that address.

= 1.247.1 =
* Fixed: deleting a client could move another client's bookings onto the deleted person's name and email. Deleting a client now keeps their bookings, purchases and payments under their name and touches no one else's. A client whose membership is still charging their card can't be deleted until it's cancelled.
* Fixed: class bookings were charged in US dollars even when the studio's currency was set to something else.
* Fixed: Factory Reset (and deleting data on uninstall) removed other Gather Grove plugins' settings — email delivery, brand, Forms payment keys, Notion — and the Gather Grove roles, while leaving Booking's own records behind. It now removes all of Booking's data and nothing that other Gather Grove plugins still use.
* Fixed: a date of birth entered in My Account or the client profile now also counts for household rules (who is a minor, when billing moves to the member at 18), and a correction on the household screen now reaches birthday emails. Existing records are brought into line once on update.
* Fixed: seeding the sample studio could take over a real account that happened to use a demo login name. It now only reuses accounts it created. With Demo Mode off, the demo login gets a random password instead of "demo".

= 1.247.0 =
* New: another client's record with the same email now counts as "already in use" when an email is changed, even if that person has no login yet.
* Developers: carries gather-grove-core 0.79.0 (GatherGrove\Core\Identity\EmailChange and the gather_grove/member/email_changed event). Booking answers core's staff-account, address-in-use, studio-name and email-style questions (Services\MemberEmailBridge).

= 1.246.2 =

= 1.246.1 =

= 1.246.0 =
* Fixed: in Demo Mode, Front Desk no longer charges a real card for a demo class, and real and sample clients are kept out of each other's classes.

= 1.245.1 =
* Fixed: client emails (confirmations, reminders, cancellations, waitlist and course emails) now show the time zone with the class time, e.g. "12:00 PM MDT", so people joining a virtual class from elsewhere read the right time.

= 1.245.0 =
* New: a Front Desk staff role. People with it can run the desk without WordPress admin, and land on the Front Desk page when they log in. Give it to someone on Gather Grove → Team (or Users → Gather Grove Team on a Booking-only site).
* New: card terminal and bank transfer are recorded as their own payment methods in Reports.

= 1.244.1 =
* Fixed: a class booked from the admin and paid at the desk (cash, check or Mark as paid), or extra seats added the same way, now counts in Reports revenue and in the "collected by method" breakdown. Before, that money was marked paid on the booking but never reached Reports.

= 1.244.0 =
* New: when Gather Grove Pulse is asked to merge two member accounts, Booking says whether the account that would be deleted has bookings, memberships or passes, payments or a household. If it does, the merge is stopped, and when the other account has nothing in Booking, Pulse suggests merging the other way round so nothing is lost. Booking never moves or changes anything when asked.

= 1.243.1 =
* Fixed: Find a Sub — instructors could see that a colleague needed cover but had no way to take the class. "Take this class" in the email and the notification bell now opens the Instructor Dashboard, which lists every class needing a sub with its own Take this class button. Previously both links opened the public class page, which could only sign the instructor up as a student.
= 1.243.0 =
* Removed (developers): the deprecated `reports/revenue-series` and `reports/metric-series` REST routes. Reports data is served by the Gather Grove Reports hub.

= 1.242.2 =
* Maintenance: internal test fixes. Nothing changes on your site.

= 1.242.1 =
* Fixed: when Demo Mode's sample classes rolled their schedule forward, the new sessions were saved as real ones. They are now saved as demo sessions like the rest of the class, and sessions already created this way are corrected when you update. A session a real person has booked is never changed.

= 1.242.0 =
* New: the Overview opens on one headline row (revenue, bookings, active clients, active memberships, class fill rate) and the revenue trend for the range you pick.
* Changed: "This week", "This month", "This quarter" and "This year" now compare with the same days of the previous period: on October 7, "This month" compares October 1–7 with September 1–7, and says "vs September". "Last month", "Last quarter" and "Last year" compare with the whole period before.
* Changed: when other Gather Grove plugins are active, Booking → Reports opens Gather Grove → Reports, where their reports join yours.
* Changed: the Email Export is now Reports → Marketing → Email lists. Pick a segment and export the CSV.
* Changed: in Reports, Transactions now lists the client first (a link to them) and still has a Refund button on refundable rows; Instructors can be filtered to one instructor.

= 1.241.0 =
* New (developers): `wp gather-grove billing rehome --household=<id>` or `--membership=<id>` moves a running membership's billing to another account, usually a child's membership onto the household payer. It previews the exact plan and changes nothing unless you add `--yes`. The member keeps the membership, its due day, price, discount, trial, pending late fees and paid-ahead credit; nothing is charged before the next due date, and no "membership ended" email goes out. A membership with an open invoice, or on automatic payments when the payer has no card of their own yet, is queued and moves by itself once that is sorted. `--status` shows every move, `--resume` finishes one that was interrupted.
* New (developers): a gifted membership can be moved to the giver's own account with `--reason=gift`; the giver's card is then removed from the recipient's account.
* New: Pulse and other plugins hear `payment.payer_changed` when a membership's billing moves.

= 1.240.1 =
* Security: when a co-parent signed a child up for a membership, their card was saved on the paying parent's account, where the paying parent could use it. A co-parent now pays for a membership they start from their own account, with their own card, and gets its invoices, receipts and reminders. Studios using co-parents should run `wp gather-grove billing cards --list`, then `--tag --yes`.
* Fix: the person who pays for a household member's membership can now cancel it from their account page (they got "Membership not found").
* New (developers): `wp gather-grove billing cards` lists memberships a co-parent started before 1.240.1 and tags the co-parent's card as theirs.

= 1.240.0 =
* New: Settings, Payments, "Bill children with their own login to the household payer", on by default. When a parent starts a membership for a child in their household, it is billed to the parent's account and the invoices come to the parent, whether or not the child has a login. A child who signs up themselves still pays for it. Memberships already running don't move.
* New: "Billed separately" on a household member now also decides who pays for memberships started for them from now on. Adults linked into a household are billed separately unless you choose otherwise.
* New: the household payer can book for, and start memberships for, a child who has their own login, once the child's date of birth is on file.
* Fix: a parent's card is no longer saved on their child's account when the parent signs the child up.
* New: when a household member's birthday is missing, the parent sees why they can't book or pay for them and who can add it, they appear greyed out (not missing) when booking and at checkout, the Household tab marks the row, and staff get one notice linking to a filtered client list.

= 1.239.1 =
* Security: a person who was given a membership could use the giver's card for their own payments (paying ahead, adding seats, their own memberships). The giver's card is now kept for the gift alone, everywhere. Studios that have sold gifted memberships should run `wp gather-grove billing gifts --list`, then `--tag --yes`.
* Fix: switching a membership to automatic payments asks the member to add their own card when the only one on file belongs to whoever gave them a membership.
* New (developers): `wp gather-grove billing gifts` lists gifted memberships and the giver's card, and tags those cards as the giver's.

= 1.239.0 =
* New: each membership now records who pays for it, so every billing screen, email and report asks the same question. Nothing about who is charged changes on update.
* New: a household member who has their own login sees, on the Household panel of their account, where their billing emails go. Only the household payer or the studio can change it.
* Fix: a child who got their own login after joining keeps their membership on the parent's account, as Stripe has it. The parent now sees and pays it from their account page, and gets its receipts.
* Fix: Reports, Memberships no longer shows a household payer as "Paid by" for a membership billed to the member's own account.
* New (developers): `wp gather-grove billing rehome --list` lists household members whose membership is billed to their own account. Read-only.

= 1.238.0 =
* New: a "Billed separately" checkbox for each household member, on the client's Household tab and in the member's own Household panel. Ticked, that person gets their own billing emails and reminders; unticked, they go to the household payer. It changes who is emailed, not whose card is charged.
* Changed: nothing moves on update. Until someone ticks or unticks the box, a member's billing emails follow their date of birth as before: 18 or over gets their own, anyone younger or with no birthday on file goes to the payer.

= 1.237.0 =
* New: Reports, Memberships — members today (active, waiting on a first payment, past due and in grace) and cancellations this period, each a link to the member list behind it, with CSV export.
* Fix: the Active memberships KPI now counts past-due members; revenue per active member divides by memberships, not by everyone holding a class pack.
* Fix: the Reports transaction-type filter lists every revenue type (invoices, course enrollments, gift cards, payment plan installments, payments at the desk).
* Changed: the transactions table on Reports is now free, alongside the transactions CSV.
* Fix: monthly recurring revenue and renewal amounts take renewal promo codes and Stripe coupons off, until the coupon ends.
* Fix: the email export's Active members segment includes past-due members and reaches a child's paying parent, matching Reports.

= 1.236.0 =
* New: for memberships paid by invoice on a set day, a reminder 2 days before the due date if it is still unpaid, an email the day before a late fee ("pay today to avoid it") and one each time a fee is added. One email per family, all editable under Settings, Emails.
* New: late fees can be sent as their own invoice instead of riding the next one. The membership settings show the terms as members read them and what the cap allows.
* New: Reports, Revenue counts late fees in their own bucket, with a Late fees card (collected, still owed, waived).
* Changed: tuition bills and late-fee emails are always emailed, and billing emails about a child (even one with their own login) go to the parent who pays.
* New: Gather Grove Pulse hears when a membership invoice is issued, falls overdue, gets a late fee, and is paid — including a cheque marked paid in Stripe. Click Connect Webhook Automatically once to add the new Stripe event.

= 1.235.0 =
* New: every client message is reported to Pulse for each channel — email, in-account notice, and any channel skipped with the reason — so Pulse's Message log shows the full picture. Requires Pulse 0.78.0 to see it.
* Changed: vendors gather-grove-core 0.75.0.

= 1.234.0 =
* New: every message to a client also appears in their account Inbox, and clients choose Email and In-account per category (with a per-message drill-down) on their Notifications page; studios set the defaults and can lock categories.
* Changed: essentials stay emailed no matter what — sign-in links, receipts and refunds, confirmations, cancellations and closures, waivers and instructor messages to a class.
* New: a Don't email the client box for staff credit and session corrections.

= 1.233.0 =
* New: when staff mark a late cancel, they choose what happens to the money (per refund terms, no refund, or full refund), shown with the real amounts; the choice is logged.
* New: clients get an email for every money or booking change staff make on their account (refunds, credit and session adjustments, late cancels, voided invoices), each switchable under Settings, Notifications.
* Fix: Remove from Session with refund the card ticked could pay the client back twice.

= 1.232.0 =
* Changed: existing 100-percent-off promo codes now cover 1 seat per use (a notice lists them with a Make Unlimited again button); partial discounts are unchanged.
* New: an On packs setting on each promo code — discount one pack (default for new codes) or every pack in the order.

= 1.231.1 =
* Tweak: clearer wording in the promo code "Seats per use" help text.

= 1.231.0 =
* New: an intro video file uploaded to the Media Library now plays on the Instructor Profile widget (it used to show only YouTube or Vimeo).

= 1.230.0 =
* New: a "Seats per use" setting on every promo code (1 seat by default for new codes, a number, or unlimited); seats past the limit pay full price and checkout says so.
* New: a "Keep me posted about classes and events" checkbox on guest checkouts adds people to your email list (studio setting for the default and the list).

= 1.229.0 =
* New: Refund terms setting (cancellation window, how money comes back — credit, original payment or client's choice — and an optional late-cancel fee), with per-class overrides, shown at checkout, on invoices and in confirmation emails.
* Fix: cancelling a booking or added seat that was paid by invoice now returns the money like any other payment (cancel = money back).
* New: clients are emailed when their added seats are released because an invoice was voided or not paid in time.

= 1.228.0 =

= 1.227.0 =
* New: card on file and invoice are payment options when adding seats (booking form, My Account and admin); invoiced seats are held as unpaid until paid, and any promo code is held until then.
* Changed: instructors get one email per add listing everyone added, instead of one email per seat.

Older releases are listed in changelog.txt, included with the plugin and viewable at https://plugins.svn.wordpress.org/gather-grove-booking/trunk/changelog.txt

