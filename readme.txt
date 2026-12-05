=== Gather Grove Booking ===
Contributors: gturtle108
Tags: class booking, yoga, pilates, studio, appointments
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.2
Stable tag: 1.295.1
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

= 1.295.1 =
* Fixed: when a course checkout turns someone away, the page now says why. A signed-out buyer is asked to log in (with a link that brings them back), and a signed-in buyer is told an approved application is needed. Before, the page just reloaded.
* Fixed: a package that includes no course no longer ends with "Your course is ready." It says "Thank you! Your payment went through."
* Fixed: the emails for a course given as a gift now say it is a gift, not a "free course".

= 1.295.0 =

= 1.294.0 =
* New: Zoom cloud recordings can reach the course lesson on their own. Turn on Cloud recordings under Settings → Integrations → Zoom Meetings, and after a session whose meeting Booking created, the recording link (with its passcode) is added to the session once Zoom has processed it, so members who missed the class can watch it from the linked live lesson. A recording link you added yourself is never replaced. Your Zoom app needs the recording:read:admin scope.

= 1.293.0 =
* Fixed: buying a membership no longer ends with "Your credits are ready". It says you're in once the first payment clears, or that the payment is processing while it is still pending.

= 1.292.0 =
* New: let clients pay for a class pack in person, by Venmo, Zelle or your own Other method (for example a bank transfer) instead of by card. Choose under Settings, Payments, Other ways to pay, Class packs whether the pack waits until you mark it paid or can be used right away. Off unless you turn it on.

= 1.291.0 =
* New: under Settings, Notifications, "Which emails are sent", turn individual booking emails off and send a hidden copy of any of them to your own addresses. Sign-in, password, invoice, gift card and invitation emails always go out.

= 1.290.0 =
* New: a monthly or two-date pack shows its dates on the client's record and in their account, and staff can change a sold pack's dates from the client's Packages tab.

= 1.289.0 =
* New: a pack can last the calendar month or between two dates instead of a number of days. Such a pack books only classes that take place inside its dates. Bought after a day you choose, a monthly pack is for next month.
* New: at the Front Desk, staff can set the dates of a pack they sell.

= 1.288.0 =
* New: make your site members only. Under Settings, General, "Who Can See the Site", choose "Signed-in people only": visitors are asked to sign in first and then return to the page they wanted. Links from your emails (unsubscribe, invoices, manage my booking, invites) always keep working, and you can list pages that stay open to everyone.

= 1.287.0 =
* New: a custom client field can be a column in the Clients list and can be searched. Tick "Clients list" and "Searchable" next to the field under Settings, General, Custom Client Fields, for example for a membership card number. The Front Desk, Book a Client and Enrollments find clients by it too.
* New: the Clients CSV export includes your custom client fields.
* Fixed: adding a custom client field right after removing one could overwrite another field's settings.

= 1.286.4 =
* Fixed: declining a booking that was paid by card now removes that payment from your revenue reports, and the refund is listed.
* Fixed: declining a booking paid partly with studio credit and partly by card now refunds the card part as well as the credit.
* Fixed: the monthly statement no longer subtracts a refund twice.
* Fixed: after a part refund, cancelling the booking (or cancelling the class) now returns the rest of the payment. The Front Desk can also refund the rest.
* Fixed: when an appointment's deposit was paid by card and the balance at the desk, cancelling it no longer marks the whole booking refunded. Staff are told to hand the desk payment back and can record it.
* Fixed: cancelling a course that was paid in cash, by check, on a terminal or by transfer no longer records a card refund. Staff are told the money still needs to be handed back.
* Fixed: at the Front Desk, pressing Book a second time after a lost connection no longer refunds the card payment for the booking the first press made.
* Fixed: when a card payment is returned as studio credit, a later cancellation still returns the studio credit the client originally spent.

= 1.286.3 =
* Fixed: an internal upgrade step that was only meant for early beta sites no longer runs on other sites.

= 1.286.2 =
* Fixed: saving a client's profile in the admin no longer wipes their date of birth behind the scenes. That had stopped some children from showing up when a parent booked or bought a membership for them. Dates already affected are restored by this update.
* Fixed: editing a session (its note, room or capacity) no longer removes the substitute teaching it.

= 1.286.1 =
* Fixed: someone who was once booked as a named guest and later made their own account is no longer placed in the household of the person who booked them. Accounts already affected are corrected by this update.
* Fixed: a client who has brought a named guest can now be linked or invited into a household.
* Fixed: adding a household member with the same name as a past guest now adds them.

= 1.286.0 =
* Fixed: every-other-week classes no longer skip a week over New Year. They used to jump from 28 December to 18 January and then run a week late.
* New: dates already on your calendar are caught up for you. A class nobody is booked on moves to the right weeks automatically. For a class with bookings, you choose under Gather Grove whether to move the dates (everyone booked is emailed) or keep them.
* Fixed: a morning class or one-off workshop now appears on its start date for studios in time zones ahead of UTC (Europe, Asia, Australia, New Zealand).
* Changed: an every-other-week class now starts the week of its start date.

= 1.285.1 =
* Fixed: a client who holds a session credit and books a class by card is no longer charged as well. The credit pays, the card is not charged, and a promo code is not used up.
* Fixed: one session credit no longer makes a booking of several seats free. The seats are paid for as chosen and the credit is kept.
* Fixed: a purchase that needs the bank's extra security check (3-D Secure) now completes after the buyer passes it, instead of being refused.

= 1.285.0 =
* New: services and appointments can use a sliding scale, like classes. Clients choose what to pay within your range. You set the range for the service's default length, and other lengths scale by their price. Promo codes apply to the amount they choose, and staff can settle a pay-at-the-door appointment for any amount in the range.
* Fixed: a sliding-scale class or service listed at $0 is no longer booked as free when the client chooses to pay.

= 1.284.0 =
* New: when you approve an application, the approval email's button now signs the applicant in and takes them to pay, even if they applied without an account. The link works once, for 14 days, and never signs anyone into an admin or staff account.
* Changed: for a membership or package, that button goes to its application page when you've set one (for example a retreat sold on its own page), instead of always the Memberships page.

= 1.283.1 =
* Fixed: the Request Membership pop-up looks tidy on phones. Every field is full width with space between the fields, and "Already have an account? Sign in" is a plain link instead of a big button.

= 1.283.0 =
* New: someone who isn't signed in can request a membership that needs approval with just their name and email. An account is made for them behind the scenes, and the approval email includes a link to set their password so they can sign in and pay. If the email already has an account, the request is filed under it and the account isn't changed.

= 1.282.0 =
* Security: buying a package that includes a course from the shop now asks the same questions as the course's own checkout (application, prerequisites, waiver). Before, the shop could skip them.
* Security: claiming a free course never signs in a staff or administrator account from an emailed link.
* Security: a guest course checkout records a waiver only for a new account, not for an existing person whose email was typed in.
* Security: looking up gift codes on the course checkout page is limited to 10 tries in 10 minutes.

= 1.281.1 =
* Added: the roster email instructors get before class now shows who has not given a permission, such as photos and video.
* Added: a help page, Photo and video permissions, explaining how to set permissions up and where answers show.

= 1.281.0 =
* Added: My Account now has a Permissions tab. Parents can change an answer for themselves or each child, or withdraw a permission they gave, and see who answered and when.
* Added: staff can record a permission answer given on paper, from the client's record.
* Added: rosters (Front Desk, attendance, the instructor's roster) and the Front Desk card show who has not given a permission, so nobody gets photographed by mistake.
* Added: Gather Grove → Permissions report lists who authorized, who did not, and who has not answered.

= 1.280.0 =
* Added: optional permissions, such as photos and video. Create them under Gather Grove → Permissions. Parents answer Authorize or Do not authorize for each child when they buy a membership or book a class, or leave it for later. A permission never stops anyone booking, and a blank answer never counts as a yes.
* Added: a Permissions card on each client's record shows every answer with who gave it, when and where, plus the history.

= 1.279.0 =
* Added: a course purchase now emails the buyer. "You're in: {course}" has a Go to your course button and says how it was paid (card, studio credit, a payment plan, or free with a code). For a course it replaces the general "Purchase confirmed" receipt, so buyers get one email, not two.
* Added: the studio hears about every course enrollment. "New enrollment: {name} in {course}" goes to the admin alert recipients set under Settings → Notifications, with how it was paid and a link to the client.
* Unchanged: a guest who claims a free course still gets just the one confirm-your-email message, and course access that staff grant by hand sends nothing.

= 1.278.5 =
* Fixed: a course bought with a card is granted once, even when the payment confirmation and the buyer's return to your site arrive at the same moment.
* Fixed: a card that needs an extra bank check (3D Secure) now finishes paying for gift cards and for buy-a-pack-and-book in one go.
* Fixed: a course package checks every course it unlocks before checkout, not only the one in the link.
* Fixed: a household's waiver link stops working once the person it was given to is removed from the household.
* Changed: email sign-in links are for members only. Staff accounts, and accounts with two-step sign-in turned on, sign in with their password.

= 1.278.4 =
* Fix: on sites built with Elementor, the row of section links (Schedule, Community, Classroom) now shows at the top of the member pages Gather Grove created, such as My Account and Schedule.

= 1.278.3 =
* Fix: the thank-you message after a course checkout (and the "nothing was charged" message after a cancelled one) now shows on pages built with Elementor and on the course page itself. The message explaining why a promo code was refused shows there too.

= 1.278.2 =
* Fix: on pages built without Elementor (the appointment shortcode or block, and the class Book pop-up from the schedule and sessions shortcodes), a waiver made in Gather Grove Forms now opens styled, the signature pad works and Submit goes through.
* Fix: with Gather Grove Forms active but no forms made yet, the Intake Form and Application Form fields now say so and link to Forms → Add New, instead of saying Forms is not active.
* Fix: the fonts set in Settings → Brand no longer fall back to Montserrat on pages with a Gather Grove form.
* Fix: a cancellation returned as studio credit now shows "Returned as studio credit" on the booking page, instead of "Refunded" next to a card payment.

= 1.278.1 =
* Fix: after paying for a course, buyers now see a thank-you with a link to start the course. Buyers without an account are told to check their email for the link that sets their password. A cancelled checkout says nothing was charged.

= 1.278.0 =
* Added: sale prices. Give a package or course a sale price, with optional start and end dates. Shoppers see the regular price crossed out next to the sale price, checkout charges the sale price, and it goes back to normal by itself when the sale ends. Show it anywhere with [gather_grove_package_price id="123"].

= 1.277.0 =
* Added: online course checkout now asks for your studio waiver before payment. Buyers tick "I have read and agree" on the checkout page, whether they pay by card, studio credit, a payment plan or a free code. Anyone who already signed isn't asked again.
* Added: people who bought a course before this see a "please sign our waiver" note on My Account until they do, and Booking → Waivers lists course buyers who haven't signed.

= 1.276.1 =
* Fix: a paid course no longer tells search engines it is free. Its course price is published instead of an empty drop-in price.
* Fix: classes without a featured image now give search engines a picture: the class flyer or gallery image, else your site's default share image, logo or icon.
* Fix: private classes no longer appear in Elementor Loop Grid and Posts listings, such as a /classes/ archive page.

= 1.276.0 =
* Added: two-factor login on your site's own sign-in forms. With Wordfence two-factor login turned on, the login form, the login pop-up and the [gather_grove_login] shortcode now ask for the code from the authenticator app after the password, instead of saying the password is wrong. Each form also links to the standard WordPress login page.

= 1.275.1 =
* Fix: the pre-class roster email now names every attendee. Children and anyone else without their own email address showed as "(name not provided)".

= 1.275.0 =
* Added: monthly statements. On My Account → Bookings, clients pick a month (and, in a family account, which child) and get a statement to print or save as a PDF: every class booked that month with its date, the pack or membership used and whether they attended, the payments and refunds made, and totals. Made for reimbursement programs that ask for proof of attendance and receipts. Staff can open the same statement from the client's Bookings tab.
* Changed: check-ins now record which staff member made them. Classes marked attended automatically after they end show as "Attended (not checked in by staff)" on statements.

= 1.274.0 =

= 1.273.0 =
* Fix: in an ongoing group billed on a set day, a class on the billing date now counts toward the new month, not the one ending, so first-month prices and month-by-month bookings line up with the calendar.
* New: "Sessions included per period" on a membership. Set it to 4 and someone joining with 3 classes left in the month pays 3/4 of the fee, while 4 or more pay the full fee.

= 1.272.1 =
* Fix: the account page's Join Online button now stays on an online class or appointment until it ends, marked "Happening now", so someone running late can still get in. It used to disappear at the start time.
* Security: the Zoom Client Secret is no longer printed back into the Integrations settings page (it was masked on screen but readable in the page source). Leave the field blank to keep the saved secret.

= 1.272.0 =
* New: documents that expire, such as a medical certificate. Give an uploaded document an expiry date on the client's Documents tab. The client record and the Front Desk card show whether it's still valid, expires soon or has expired, and clients see a reminder on their account page. The newest date on file counts.
* New: reminder emails before a dated document expires and just after (on by default, once each).
* New: the client's Documents tab shows who opened, uploaded, re-dated or deleted each file, and when.
* New: custom client fields can be a Date.

= 1.271.0 =

= 1.270.0 =
* Clients see what they still owe on a pack on their account page, and can pay all or part of it there by card with Pay balance. Your desk can take the rest in person; both reduce the same balance.

= 1.269.2 =
* Fixed: payments taken at the front desk or the door now read in your site's language with the method's name, for example "Paid at the desk (Card terminal)" (in Italian, "Pagato alla Reception (POS)"), instead of English with an internal code like "card_terminal". Payments recorded before this update read the new way too.

= 1.269.1 =
* Fixed: an ongoing-group membership that charges the first period at sign-up and prorates it now measures the share against the sessions in a whole period. Someone joining with 2 of the month's 5 sessions left pays 2/5 of the fee, not the whole fee.
* Fixed: when someone picks a first session after the next due day, they now pay today for the period that session falls in (prorated if the membership prorates) and are next charged when that period ends. Before, nothing was charged today and the full fee was taken on the earlier due day. With SEPA Direct Debit that €0 sign-up never set up the mandate, so the renewal could not be collected and the membership ended.
* Fixed: a membership paid by SEPA Direct Debit (or another bank debit) whose first payment is nothing today (billing waits for the due day or start date, or credit or a promo covers it) now sets up the bank mandate at checkout, so the first regular payment can be collected. If the account can't be set up, checkout says so and the membership isn't started.
* Changed: the note under "When would you like to start?" now shows what is charged today and until when, for every start, also when the first period is not prorated.

= 1.269.0 =
* Changed (Italian): every package is now a "carnet", the word Italian studios use, so the screens no longer mix "carnet" and "pacchetto".
* Fixed: when we don't know someone's name, greetings now read "Hi!" (Italian "Ciao!") instead of "Hi there" ("Ciao a te"). This covers waivers, receipts, gift cards, space rentals, course claims and instructor messages.
* Fixed: "Credit" and "Joined" can now be translated differently where they mean different things. In Italian, a booking covered by a session credit shows "Ingresso", while the money balance stays "Credito".
* Fixed: on a studio that charges in euros or pounds, amount labels ("Amount Paid", "Fixed", class price limits), minimum-amount messages and editor preview prices showed "$". They now use the studio's currency.
* Fixed: after moving an appointment from the "Manage booking" page, the new date is written in the site's language rather than the browser's.

= 1.268.2 =
* Fixed: the "Go to your course" button on the page you reach after confirming a free course claim had no visible label (dark text on a dark button). The same fix covers the "Log in" button on the link-already-used page.
* Fixed: on iPhone, tapping the promo code box beside a course's Buy or Enroll button no longer zooms the page in.

= 1.268.1 =
* Fixed: on a site whose brand Primary colour is light, the text on primary buttons (Book, the calendar toolbar, checkout and more) could be nearly invisible. Those labels now switch to dark text when the light one cannot be read. Includes Gather Grove core 0.90.0.

= 1.268.0 =

= 1.267.0 =

= 1.266.1 =
* Fixed: when the first payment of a membership checkout fails, the membership no longer goes past due. It stays unstarted (no booking access, and the person can check out again); they get an email with a link to try the payment again, and staff are told the signup payment failed and that Stripe won't retry it. If it isn't paid within about 23 hours, the checkout is closed and the person is told they weren't charged.
* Changed: the Italian translation uses the words Italian studios use: carnet, ingressi (classes left) vs credito (money), cliente, buono regalo, codice sconto, Area riservata, and "tu" throughout.

= 1.266.0 =
* Fixed: studio credit used on a membership's first payment now covers only what is charged that day; the rest stays in the member's credit.

= 1.265.0 =

= 1.264.0 =
* Added: parents can add their child right in the membership checkout ("+ Add a family member" under "Who is this for?") and buy the membership for them without leaving the page.

= 1.263.0 =
* Added: importing from a spreadsheet with Gather Grove Migrate (0.4.0-alpha or later) can put clients' remaining classes onto a pack or membership you already set up in Booking, instead of creating a copy of it.
* Changed: Migrate's import wizard starts with your studio's currency.
* Changed: more of Booking is translated into Italian (sliding scale, bookings export, seats, the waiver step).

= 1.262.1 =
* Fixed: free build packaging (no user-facing change).

Older releases are listed in changelog.txt, included with the plugin and viewable at https://plugins.svn.wordpress.org/gather-grove-booking/trunk/changelog.txt

