# Gather Grove Elementor Widget Kit

> Status: **extracted to `gather-grove-core`** (Core 0.3.0, ADR 0001 payload 2).
> Lives at `GatherGrove\Core\Elementor\Kit\` and ships in every plugin's vendored
> core copy. Prototyped on `BookingFormWidget` (the Phase 3b reference) inside
> Booking, adopted across all of Booking's registered widgets (v1.1.54), then
> moved here. Booking's widgets compose these traits straight from the core
> namespace — no shim layer, since the traits are an internal control-builder
> surface, not a cross-plugin API (a trait can't be referenced without editing
> the consuming class). **`BookButtonBehavior` stayed in Booking** — it enqueues
> the booking runtime (GGModal/Stripe) and is booking-domain, not a generic UI
> builder. Forms can adopt this Kit from core next (ADR 0001 "Kit convergence").
> The history/rationale below is preserved from Booking; "Booking vX" tags are
> the origin context, not the current home.

## Why this exists

Every Gather Grove Elementor widget hand-rolled hundreds of `add_control()`
calls, and the canonical widget model (rule 117 in `src/Elementor/CLAUDE.md`)
was **prose only** — so widgets drifted: dead controls, fighting selectors,
inconsistent button styling, missing previews, and theme-color bugs that had to
be re-fixed per widget. The Kit makes the canonical model **executable**: a set
of parameterized control-builder traits a widget composes in, so consistency is
*structural*, not aspirational — and each widget file shrinks by more than half.

Rule 117 stays the human spec / rationale; the Kit is the enforcement. They
co-evolve in lockstep (change a builder → update rule 117, same discipline as
the FEATURE_TO_PLANS "update N locations together" rule).

## How a widget uses it

Each builder is a **trait** (not a base class) so the widget keeps extending
`\Elementor\Widget_Base` and stays `final` (rule 145 — traits compose in, no
hierarchy). Builders are **parameterized** (`prefix` + `selector` + options) so
a complex widget adds an *option*, never a fork.

```php
final class FooWidget extends \Elementor\Widget_Base {
    use \GatherGrove\Core\Elementor\Kit\ButtonControls;

    protected function register_controls(): void {
        $this->start_controls_section( 'section_cta', [ 'label' => 'Button', 'tab' => …STYLE ] );
        $this->gg_register_button_controls( [
            'prefix'    => 'cta',
            'selector'  => '{{WRAPPER}} .foo-cta',
            'primary'   => true,   // full Normal/Hover state set vs simple secondary
            'is_anchor' => true,   // theme link-color text defense (see below)
        ] );
        $this->end_controls_section();
    }
}
```

## Builders

| Builder | Status | Replaces (hand-rolled) | Notes |
|---|---|---|---|
| `gg_register_button_controls()` | ✅ seeded | per-widget TEXT button state tabs | rule 117 button classes (see below); `<a>` theme-link text defense; `with_border` (full Border group on **every** state tab — Normal/Hover/Selected — **default true**, value-safe), `with_selected`, and **`bg_selector`** (shared-skin / split-background: skin targets `selector`, Normal+Hover background targets `bg_selector` — lets one section drive a primary+secondary variant pair, e.g. SessionsList Book/Waitlist) options; editor force-state pairing (see below); no press-`:active` |
| `gg_register_icon_button_controls()` | ✅ seeded | per-widget ICON button state tabs | icon (glyph) buttons — Icon Size drives `font-size`; same Normal-Hover set as text buttons, `with_border` (full Border group on Normal + Hover, **default true**) + box-shadow + editor force-hover pairing; consumer: ScheduleWidget popover close, LoginWidget modal close |
| `gg_register_layout_controls()` | ✅ seeded | the Layout section: **Frame** (Max Width + Alignment) + content/element alignment + width | the v0.7.161 BookingForm model, now also the home of the **Widget Frame standard** (rule 122). Consumers: every registered widget except BookNowButton. **`'frame' => true`** adds the universal pair — a **Max Width** slider (sets `--gg-widget-max-width` on `{{WRAPPER}} .gg-booking-widget-inner`; no default → the per-type base-CSS cap shows) + an **Alignment** chooser (flex `align-self` on `{{WRAPPER}}` — same as Elementor's Advanced → Align Self, default Center) that SIZE + POSITION the outer block, distinct from Content Alignment (the `container` / `items`, which align what's INSIDE). Pass `'frame' => [ 'max_width' => { key?, selector?, css?, range?, size_units?, default? }, 'align' => { key?, selector?, default? } ]` so a widget reuses its own keys / frame element — the form/auth widgets (frame = the form card) + AppointmentBooking do this, value-preserving. Renders FIRST in the section. Per-item modes: `text` / `self` / `justify` / `items` / `var` / `margin`, plus an optional **`'spread' => true`** that adds a 4th **Spread** (space-between) choice for `justify` / `var` rows (or supply a `between` key in a custom `dictionary`). |
| `gg_register_tab_controls()` | ✅ seeded | per-widget tab-bar style sections (the ~15-control bar/tab/active set) | one standard for the dashboard tab bar — underline bar (color/width/gap/margin), tab typography + 3 paddings, inactive/hover color, active color/indicator/width/background. Pass the 3 selectors (`tabs_selector` / `tab_selector` / `active_selector`); keys are the FIXED `tabs_*`/`tab_*` set so a widget switching to it keeps every saved value. Consumers: ClientDashboard + InstructorDashboard. |
| `gg_register_editor_preview_controls()` | ✅ seeded | per-widget editor-preview state SELECT **+ Live Data Preview** | the "Editor Preview" Content section: **"Preview in editor" Sample/Real** (renders the studio's real data in the editor canvas — Loop-Grid-style — instead of the dummy placeholder) + an optional **"Preview state"** SELECT for sample-data states (absorbs the planned `preview_state_switcher`). Helpers `gg_preview_real_data()` / `gg_preview_state()`. Default Sample; consumer must fall back to the placeholder when real data can't resolve (nothing picked / empty / no page context in the editor). The "Preview state" SELECT is conditioned to Sample mode (a sample-state picker can't override real data). |
| `gg_register_interactive_state_control()` | ✅ seeded | (new — no hand-rolled predecessor) | **editor force-state preview.** Same `EditorPreviewControls` trait. A `Preview: Interactive State` SELECT (Normal / Hover / Focus / Selected — subset via `states`); the widget reads `gg_interactive_state_class()` (no-arg = self-fetches settings, so it's scope-free) and adds the returned `gg-force-{state}` class to its placeholder/inner root **in the editor only**. The Kit builders pair their hover/focus/selected selectors with a `.gg-force-*` ancestor variant, and the base hover/focus CSS is paired too — so the state's look (defaults **and** control overrides) previews in-canvas without interaction; `''` off-editor (inert on the live page) and it also covers real-data preview. **On all 13 registered widgets** (states per widget: forms = Hover+Focus, toggle widgets = +Selected, button-only = Hover). (v1.1.53–54) |
| `gg_register_image_controls()` | ✅ seeded | the appearance-only image model (rule 117) | consumers: PackageShop, ClassCard, ScheduleWidget (card/list/popover). **Appearance only** — alignment is NOT here; it lives in Layout (`with_alignment` defaults false). Box-shadow is canonical (default off). Optional `with_padding=true` adds an Image Padding control on the wrapper (full-bleed = 0). Size supports `%`+`px` (`default_size_unit`) for fixed-px thumbnails. `condition` passthrough applies one Elementor condition to every control (multi-context surfaces, e.g. view-gated images). |
| `gg_register_session_meta_controls()` | ✅ seeded | per-widget Show Date / Time / Duration toggles | content-tab visibility toggles for a session's date · time · duration; all default `yes` (back-compat). Keys default `show_date`/`show_time`/`show_duration` (`prefix` to namespace); `condition` passthrough + per-part `defaults` override (e.g. duration off for an enrollment view — feedback #4). First consumer: ScheduleWidget (card / list / calendar popover). The popover gates via JS flags (`showDate`/`showTime`/`showDuration`) against the split `date_local`/`time_local` calendar-REST props (`start_local` kept for back-compat). |
| `gg_register_field_controls()` | ✅ seeded | per-widget form-field (input/select/textarea) appearance + focus | the input/select/textarea **appearance** set: Typography, Text Color, Background, Border (full Border group — style+width+colour — on **both Normal and Focus** by default via `with_border`, **default true**; pass `false` for bare colour), Border Radius, Padding, optional Placeholder Color, and a Focus state (border / background / box-shadow / transition) with editor force-focus pairing. Field **width is NOT here** — that's the form's concern (a Form Max Width in Layout; fields are full-width by default). Labels are a separate element (per-widget). Extracted from BookingForm's "Fields" section — `prefix => 'field'` reproduces its exact keys (the Border group's colour sub-field reuses `{prefix}_border_color` so the with_border default flip is value-safe). **Now on all 7 form-bearing widgets**: BookingForm, Login, PasswordReset, AppointmentBooking, ClientDashboard, PackageShop, InstructorDashboard. (v1.1.52–54) |
| `gg_register_grid_controls()` | ✅ seeded | per-widget card-grid Columns control | the card-grid columns standard. ONE responsive Columns SELECT (`Auto` first, then 1…N) driving `grid-template-columns` via a `selectors_dictionary`: **Auto** = `repeat(auto-fit, minmax(min(100%, var(--gg-grid-card-width, Wpx)), var(--gg-grid-card-width, Wpx)))` + `justify-content: var(--gg-grid-justify, center)` — FIXED-width cards (one **Card Width** slider) that fold across rows, the pack positioned by the widget's master **Content Alignment** (container-alignment model, NOT per-element; `min(100%, W)` guards narrow viewports — no full-bleed stretch); a fixed count = `repeat(N, minmax(0,1fr))`. **Value-preserving by construction** — reuse the widget's existing columns `key` so saved counts survive; only new/untouched widgets get Auto. **Wiring:** the consuming widget's `content_alignment` dictionary must set `--gg-grid-justify` (flex-start/center/flex-end) on the grid or an ancestor. Configurable `selector`/`key`/`width_var`/`align_var`/`fit`/`max_columns`/width range/`condition`. Consumers: PackageShop (first-ever Columns control), ServicesShowcase (`columns`), SessionsList + ScheduleWidget card view (`grid_columns`, `view_mode=card`). (v1.1.58) |
| `gg_register_book_button_behavior()` | ✅ seeded | per-widget "Book Button Behavior" SELECT + the modal `data-*` emit + conditional booking-runtime enqueue | the on-page-popup option (rule 49 / Modal Arc). One SELECT (`modal` default / `navigate`) + two render helpers: `gg_book_button_modal_attr()` returns ` data-gg-modal="1"` in modal mode (splice into a Book / Waitlist / Enroll `<a>` that links to `?session_id=`), `gg_maybe_enqueue_booking_modal()` loads `gather-grove-booking` (GGModal + GGBookingForm + Stripe + config) in modal mode. The core JS intercepts on capture, fetches the gate-aware booking-form fragment over REST (enrollment-mode sessions short-circuit to the enrollment panel), and opens GGModal; the real href is the JS-off / no-runtime / no-`session_id` fallback. Key defaults `book_button_behavior` (ScheduleWidget's persisted key — preserved). Does NOT need a BookingForm host on the page (the runtime self-fetches); a host only adds its per-instance Style skin. **Consumers (all 4 widgets with a session Book button): ScheduleWidget, SessionsList, ClassCard, BookNowButton.** (v1.1.68) |
| `gg_register_container_skin()` | ⏳ planned | bg / border / radius / shadow / padding | |
| `gg_register_typography_controls()` | ⏳ planned | title / body / button typography group | |
| `gg_register_empty_state_controls()` | ⏳ planned | empty-state text + color | |
| `gg_register_element_manifest()` | ⏳ planned | the per-element **toggle + alignment + style** triad, today assembled by hand from `SessionMetaControls` + `LayoutControls` items + hand-rolled toggles/typography | **The executable form of "manifest-driven element controls" (rule 117).** Takes ONE declarative element list — each `{ key, label, selector, toggle?, align(mode)?, typography?, color? }` — and fans it out across the right tabs: a Content visibility toggle, a Layout Element-Alignment control, and a Style typography/colour group, each landing in its section automatically. The element list becomes the single source of truth, so adding "Room" is one array entry instead of edits in three sections + render + placeholder. `LayoutControls`' `items` array is the first concrete slice of the manifest shape (alignment facet only); `SessionMetaControls` is the date/time/duration toggle slice. Prototype-then-extract: hand-compose the three facets to spec per widget (SessionsList v1.1.31 is the reference body of evidence), then extract this builder. |

## Button classes (canonical — standard locked 2026-05-29)

Every button in every Gather Grove widget is one of **four classes**. This is
the global vocabulary — a studio learns the controls once and they behave the
same everywhere. Pick the class; don't hand-roll.

| Class | Builder + args | Examples | States | Controls |
|---|---|---|---|---|
| **Primary CTA** | `gg_register_button_controls` (`primary=true`) | Book, Buy, Submit, gate Log-in, Filter | Normal / Hover | typography, radius, padding, per-state colour + bg + box-shadow, hover transition. `with_border` (**default true**) → full Border group (style+width+colour) on **every** state tab (Normal/Hover/Selected); pass `false` for a bare border-colour. Value-safe (the group's colour sub-field reuses `{prefix}_border_color`). |
| **Secondary** | `gg_register_button_controls` (`primary=false`) | cancel, logout, leave-waitlist, save-profile | Normal / Hover | typography, radius, padding, Normal (text + border + box-shadow) / Hover (text + bg + border + box-shadow) tabs. `with_border` default true → full Border group on Normal + Hover. (v1.1.49 — same Normal/Hover organization as Primary + box-shadow; v1.1.53 — border group on every state by default; secondary buttons are fully customizable too) |
| **Toggle / Selectable** | `gg_register_button_controls` (`primary=true`, `with_selected=true`, `selected_selector`) | pagination pages, calendar view toggles, date-range buttons | Normal / Hover / **Selected** | Primary set + a Selected tab (full Border group too) targeting the persistent selected-state class. The editor `Preview: Interactive State = Selected` forces this look in-canvas. |
| **Icon** | `gg_register_icon_button_controls` | popover close (×), future close/dismiss glyphs | Normal / Hover | **Icon Size** (`font-size`), padding, radius, border, per-state colour + bg + border-colour + box-shadow, hover transition |

**No press-`:active` tab — anywhere.** The CSS `:active` pseudo (the momentary
mouse-down state) is never seen in our flows and is **not** part of the
standard. "Selected" above is a *persistent class* (`.is-active` / `--active` /
`.fc-button-active`), NOT the `:active` pseudo — they were historically
conflated under the name "active"; they are different things. (Locked during the
ScheduleWidget Kit migration; the old per-widget `*_active_*` press controls
were retired in favour of `*_selected_*` keys on toggle buttons.)

**Each distinct element gets its own control of the right type.** A
button-typography control styles *buttons only* — never let it bleed onto a
neighbouring non-button text element (e.g. the calendar toolbar *title* gets its
own `*_title_typography`, not the button typography). An icon button is its own
class precisely because its "size" is a glyph `font-size`, not text typography.

## Conventions baked in

- **Theme link-color defense.** `<a>`-based buttons (gates, Book Now, package
  CTAs) are vulnerable to a theme's global `a { color }` overriding button text
  on a fill (the fill applies; the text doesn't — themes don't set link
  backgrounds). When `is_anchor => true`, the builder qualifies its colour
  selectors with the anchor element + link states so the button text wins
  without `!important`. `<button>` surfaces are immune and don't need it.
- **Image wrapper must NOT clip.** `gg_register_image_controls()` includes a
  Box Shadow control that renders the shadow on the `<img>` itself. If the
  wrapper element (the one carrying the `__img-wrap` class targeted by the
  Alignment control) has `overflow: hidden`, the shadow gets sliced at the
  wrapper's edge — visible only inside the rounded-corner notches when
  border-radius is applied. Wrapper CSS should be `display: flex` +
  `justify-content: center` only; no `overflow` rule. The image's own
  `border-radius` renders cleanly without needing the wrap to clip it,
  and the Size slider is capped at 100% so horizontal overflow can't
  occur. (Established v0.7.167 on PackageShop.)
- **Editor placeholder paired-selector pattern.** The builder's `selector`
  arg should pair an `img.X` (live) with a `.X--placeholder` class (editor
  preview div), e.g. `'{{WRAPPER}} img.gg-foo__img, {{WRAPPER}} .gg-foo__img--placeholder'`.
  Without this pairing, the editor placeholder `<div>` doesn't match the
  type selector `img.` and the studio's Aspect / Size / Radius / Shadow
  changes silently don't preview. The wrapper class stays consistent across
  live + editor so Alignment always works either way.
- **Token cascade by construction (rule 46/150).** Control defaults and base
  values resolve through the `--gg-*` cascade — no hardcoded hex in a control
  default or selector value.
- **`{{WRAPPER}}`-scoped selectors** except documented out-of-DOM exceptions
  (e.g. the calendar popover, rule 117).
- **Body-mounted / out-of-DOM elements use PAIRED selectors** —
  `{{WRAPPER}} .gg-foo, .gg-foo`. Some elements render *outside* the widget
  wrapper at runtime (the calendar popover is `document.body.appendChild`-ed),
  so their live selector must be **unscoped** (`.gg-foo`). But Elementor's editor
  **only repaints `{{WRAPPER}}`-scoped selectors live** as a control changes — a
  purely-unscoped selector won't update in the editor preview (and can bleed
  across widgets). The fix is to pair both: the `{{WRAPPER}} .gg-foo` half makes
  the *in-widget editor preview* live-update (the editor renders a preview copy
  of the popover inside the widget), and the bare `.gg-foo` half styles the real
  body-mounted element on the front end. Pass the paired selector to any Kit
  builder — the builders thread it through verbatim, and the button/icon suffix
  helpers append pseudo-classes per comma-segment, so hover/selected stay
  correct. **Corollary:** the editor *preview* markup must use the SAME class
  names as the live element (e.g. the popover preview must carry
  `.gg-booking-cal-popover__image`, not a `__placeholder__popover-image` alias),
  or the `{{WRAPPER}}` half has nothing to match. (Established v1.0.8 during the
  ScheduleWidget popover image migration.)
- **Body-mounted base defaults MUST be zero-specificity (`:where()`).** This is
  the load-bearing corollary to the paired-selector rule above — without it the
  pairing *looks* correct but silently fails on the live front end. The unscoped
  live half of a paired selector (`.gg-foo`) has specificity **(0,1,0)**. The
  plugin's own base stylesheet defines the element's defaults at the **same
  (0,1,0)** (`.gg-foo { padding: … }`). Equal specificity → **load order
  decides**, and the base sheet typically loads last → the live element reverts
  to its default padding / radius / colour *even though the editor preview is
  perfect* (the editor's `{{WRAPPER}}` half is (0,2,0) and always wins). The fix:
  wrap every control-targeted base default for a body-mounted surface in
  `:where(...)` so it carries **zero** specificity — the default still applies
  when no control is set, but ANY control (editor 0,2,0 OR live 0,1,0) wins
  regardless of load order. This is "beautiful by default, fully customizable"
  expressed in the cascade. **Audit rule:** every base rule whose property a
  control can set — container bg/border/radius/shadow, close-button padding/size,
  text colour/typography — must be `:where()`-wrapped (keep real specificity only
  on state modifiers like `--open` / `--drawer` / `--preview`, which must still
  beat the zeroed base). Reach for a CSS var instead when the base already reads
  one (e.g. a gap default `gap: var(--gg-foo-gap, 6px)` that a control sets) —
  vars resolve per-element with no specificity tie at all. (Established v1.1.2 on
  the ScheduleWidget calendar popover, where the close button + container styling
  previewed correctly in the editor but reverted to default on the live,
  body-mounted popover.)
- **Editor-mock ↔ live parity via a shared var.** When a widget renders a static
  HTML *mock* in the editor placeholder for a runtime-generated surface (e.g. the
  FullCalendar toolbar, which the editor can't boot), any spacing/layout value the
  mock hardcodes WILL drift from the real runtime markup. Drive both from ONE CSS
  var with a shared default (`--gg-cal-toolbar-button-gap`), read by both the live
  selector and the mock selector, and expose a control that sets the var on
  `{{WRAPPER}}` so it cascades to both. The mock must never hardcode a value the
  live surface derives differently. (Established v1.1.2 — the toolbar button-gap
  control.)
- **The control var must be the SINGLE SOURCE OF TRUTH — neutralise the wrapped
  library's competing default so the var's full range (esp. `0`/min) is reachable.**
  The load-bearing corollary to the shared-var bullet above. A shared var keeps the
  mock and live in sync, but if the wrapped JS library *also* sets that property by
  default, the two STACK on the live page and the library's value becomes an
  invisible floor. The toolbar button-gap var fed a flex `gap`, yet FullCalendar v6
  injects `.fc-toolbar > * > :not(:first-child){margin-left:.75em}` at runtime, so
  the slider's effective minimum was ~12px and items never touched — the control
  could not reach `0` (v1.1.26). Fix: zero the library's default for that property
  at a selector that **beats the injected rule on specificity** (FC's was (0,3,0);
  `.gg-booking-calendar.fc .fc-toolbar > * > :not(:first-child)` is (0,4,0)) so it
  wins regardless of stylesheet load order — **never `!important`** — and cover the
  RTL mirror (`margin-right`). Side benefit: it realigns editor↔live, since the
  editor mock never carried the library default to begin with. **Audit rule:** for
  any widget wrapping a third-party render target, every control-driven spacing/size
  property must be checked for a vendor default silently added on top of our value.
  (Established v1.1.26 — the calendar toolbar gap reaching a true 0.)
- **Badge/chip taxonomy: name + toggle + style per family; status ≠ content.**
  A widget often renders more than one badge/chip family, and they fall into two
  kinds: **status** badges (driven by runtime state — "You own this", "Active
  Membership", capacity "Full"/"Available") and **content** chips (informational
  data the studio chose to surface — a package's "Valid for: [Class]" tags). Every
  family gets all three of: an unambiguous **section name** (not a bare "Badges" —
  name the family, e.g. "Owned Badges" / "Valid-Class Tags"), a **content toggle**
  (yes, status badges are togglable too — a studio may not want to show ownership
  state), and a **style section** gated on that toggle. The mirror-gap to audit:
  a family with a toggle but no styling, or styling but no toggle, reads as
  inconsistent — give it both. (Established v1.1.10 on PackageShop, where "Owned
  Badges" had styling-no-toggle and "Valid Classes" had toggle-no-styling.)
- **Split controls when defaults meaningfully differ.** If two elements styled by
  one control have *distinct, intentional* base looks (e.g. the solid brand-primary
  "You own this" ribbon vs the soft-info "Active Membership" pill), a single shared
  control collapses them to identical on the first edit — destroying the default
  design. Split into per-element controls (group them under `HEADING`s in one
  section) so each keeps its default AND is independently tunable. Conversely, do
  NOT split elements that share one look — that's needless surface. The test:
  "do their *defaults* differ on purpose?" → split. (Established v1.1.10 — the
  owned-badge split.)
- **Per-entity colour adoption via CSS-var layering.** To let a rendered chip adopt
  a *per-row* colour (e.g. each "Valid for: [Class]" tag taking that class's own
  `gg_class_color`) while STILL honouring a studio's uniform override: set the
  colour as a custom prop **inline per element** (`style="--gg-tag-class-color:#…;
  --gg-tag-class-text:#…;"`), have the base CSS read it with the default as
  fallback (`background-color: var(--gg-tag-class-color, var(--gg-color-success-soft))`),
  and point the Elementor override control at the property *directly*
  (`{{WRAPPER}} .gg-tag => background-color: {{VALUE}}`). Unset control → per-entity
  colour; set control → uniform override wins (Elementor's per-widget CSS loads
  after the base sheet). Resolve the colour with the entity's authority helper and
  pick legible text with **`ClassColorHelper::contrast_text()`** (the shared
  perceived-luminance contrast helper — never re-roll the luminance math). Document
  the per-entity default in the override control's description so studios know
  setting it replaces the per-row colours. (Established v1.1.10 — valid-class tags
  adopt class colour.)
- **Unrestricted lists get a positive indicator, not a hidden row.** When a widget
  renders a chip list scoped by a restriction (a package's allowed classes, a
  service's eligible memberships, …) and the restriction is empty (= valid
  everywhere), do NOT hide the row — render a single explicit "All {entities}" chip
  so the "use it anywhere" selling point is visible. Make the label a control with a
  **label-aware default** (rule 124 — `LabelHelper::class_plural()` etc.) so a
  renamed studio gets "All workshops" for free. (Established v1.1.10 — PackageShop
  unrestricted-package label.)
- **Bespoke buttons need the native-chrome reset + a background-agnostic hover.**
  Any interactive `<button>` that is NOT a `.gg-booking-btn` (e.g. the appointment
  day cells, time slots, month-nav arrows) must reset `appearance: none` +
  `box-shadow: none` on its base — otherwise the browser / Elementor-atomic native
  button chrome (white face + drop-shadow) bleeds through, most visibly on hover in
  the editor canvas. AND its default hover must be **background-agnostic**: a
  `filter: brightness(0.95)` nudge + border emphasis, NOT a swap to a fixed light
  token (`--gg-surface-hover`). A fixed light-bg hover white-outs the instant a
  studio sets white text on a dark fill (the classic "hovered slot text vanishes"
  bug); `filter` darkens whatever the button currently is, stays readable under ANY
  bg/text override, and — since `filter` isn't a property the Kit sets — layers
  cleanly over a studio-set hover. `.gg-booking-btn` already bakes this in; bespoke
  buttons must replicate it. **Glyph/text colour on hover, same root cause:** the
  Kit's global `button:hover` also sets the text *colour* (often white), so a
  glyph button (the ‹ › month-nav arrows) loses its arrow colour on hover and
  vanishes into the background. Drive the glyph colour through a CSS var both the
  base and `:hover` read (`--gg-cal-nav-color`) and hold it on `:hover` at a
  specificity that beats the Kit (the `:hover:not(:disabled)` selector already
  clears it); point the colour control at the var so a studio override holds in
  both states. (Established v1.1.47 — appointment slot/day/nav buttons.)
- **Shared button class: share COLOUR/state, decouple the BOX-MODEL per layout.**
  When two layouts reuse one button class so they inherit a single Kit control set
  (the appointment day strip's pills and the calendar's grid cells both carry
  `.gg-booking-appointment-day` to share the Day Button Kit's colour / hover /
  selected styling), the shared control may only govern what's genuinely shared —
  colour and state. Layout-specific **box-model** (padding, min-width, sizing) is
  NOT shared: a padding value sized for a horizontal pill bloats a square grid cell
  (and pushed cells out of alignment / into the next column). Decouple the divergent
  layout's box-model at higher specificity — e.g. the calendar cell overrides
  padding/min-width at `(0,3,0)` (3 classes), beating the Kit's `{{WRAPPER}}` control
  `(0,2,0)`, **no `!important`** — and size that layout from its container instead
  (`grid-template-columns: repeat(N, minmax(0, 1fr))` + `aspect-ratio` for a uniform
  square grid). Net: the studio's Day Button padding affects only the strip, and the
  calendar cells stay uniform regardless. (Established v1.1.47 — appointment calendar
  month grid sharing the Day Button.)
- **Editor force-state preview = `.gg-force-*` ancestor pairing.** Hover/focus/selected
  normally need real interaction, which is awkward in the editor (clicking an input
  focuses it; you can't "hold" a state while styling). The fix: an editor-only
  `gg-force-{hover|focus|selected}` class on the widget's inner/placeholder root
  (from `gg_interactive_state_class()`), and **every Kit builder pairs its state
  selectors with a matching `.gg-force-*` ancestor variant** — `sel:hover` becomes
  `sel:hover, {{WRAPPER}} .gg-force-hover sel`. So the studio picks a state from the
  `Preview: Interactive State` control and sees it without interacting. Two
  load-bearing details: (1) the **base** hover/focus CSS (the beautiful-by-default
  look, e.g. `.gg-booking-btn--primary:hover`) must ALSO be paired with `.gg-force-*`
  so the *default* state previews, not just control overrides; (2) call
  `gg_interactive_state_class()` **with no argument** (it self-fetches settings) so it
  works regardless of `$settings` scope and returns `''` off-editor — inert on the
  live page, and it also lights up the real-data editor preview. Only
  `{{WRAPPER}}`-scoped segments get a force variant (the class lives under
  `{{WRAPPER}}`). (Established v1.1.53; rolled to all 13 widgets v1.1.54.)
- **Default field focus ring tracks the Brand primary.** A form field's default
  focus ring (when no Focus Box Shadow control is set) must derive from
  `--gg-primary`, not a hardcoded colour (rule 46). Use
  `box-shadow: 0 0 0 3px color-mix(in srgb, var(--gg-primary) 20%, transparent)`
  with a plain `rgba(...)` line first as the no-`color-mix` fallback. Applied to
  EVERY form-field `:focus` base rule (booking form, login/password-reset inputs,
  selects, modal inputs, walk-in) so an unstyled focus is always on-brand; the
  per-field Focus Box Shadow control out-specifies it for full customization.
  (Established v1.1.53.)
- **Elementor's Box Shadow group defaults to a black/gray colour — not your brand.**
  When a studio enables any Kit Box Shadow control (button or field focus), its
  Color sub-field starts at translucent black, NOT the brand colour. That's
  Elementor's group default, not a bug — surface it in the control's context (or
  expect the "why is my shadow gray" question). The brand-derived default ring above
  only applies when the control is left unset.

## Rollout

**Phase 3b sweep complete (v1.1.54).** Every registered widget is on the Kit:
all buttons via `ButtonControls`/`IconButtonControls` (none hand-rolled), all 7
form-bearing widgets' fields via `FieldControls`, and the `Preview: Interactive
State` control on all 13. The migration was always **key-preserving** — a builder
adopts a widget's surface only when its generated control names match the
established keys (so saved studio styling survives); where a default flipped
(e.g. `with_border` true), it was verified value-safe (the Border group's colour
sub-field reuses the prior `{prefix}_border_color` key). The original
prototype-then-extract discipline still governs any NEW builder: hand-compose to
spec on a widget first, then extract.

Remaining planned builders (`gg_register_container_skin`,
`gg_register_typography_controls`, `gg_register_empty_state_controls`,
`gg_register_element_manifest`) are consolidations of patterns still hand-rolled
per widget — extract them the same way as widgets need them.
