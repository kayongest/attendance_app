# aBility Manager — UX Simplification & 1-Click WhatsApp Dispatch Plan

This plan captures all decisions agreed during the `/grill-me` architecture review.

---

## 1. Streamlined 6-Item Sidebar & Unified Hubs

Reduce the sidebar from **22 items** (including 8 duplicated Settings sub-items and 4 single-action routes) down to **6 clear destinations** (role-filtered per user, with a clean one-time DB migration in `api.php` so existing databases upgrade seamlessly):

| # | Sidebar Item | Unified Hub Structure | Absorbed Legacy Routes |
| :-: | :--- | :--- | :--- |
| 1 | **Dashboard** | Role-tailored overview: Admin keeps KPIs + 4-stage Dispatch Board + collapsible Timeline/Insights/Roster sections; PM / Tech Lead / Security Manager get Top Metric Cards + 4-stage Dispatch Board | `overview` |
| 2 | **Events & Dispatch** | **Tab 1:** Dispatch Flow (default) · **Tab 2:** Events & Venues Directory · **Header CTA:** `+ Create Event` (opens Create Event view/panel and lands directly on the new event's Dispatch Flow on save) | `dispatch-flow`, `events`, `create-event` |
| 3 | **Gates & Terminals** | **Tab 1:** Live Scanner (`#pane-kiosk` / Crew Workspace) · **Tab 2:** Gates & Venues Portals · **Tab 3:** Shift Relief · **Header Quick-Actions:** `Call Time`, `Site PINs`, `Reset Scans` (modals/drawers) | `terminals`, `standalone-portals`, `shift-relief`, `calltime`, `station-lock`, `reset-scans` |
| 4 | **Crew & Badges** | **Tab 1:** Users & Roles (CRUD, Excel import, Departments) · **Tab 2:** Staff ID Badges & Verification | `users`, `attendees` |
| 5 | **Roll-Call** | Live On-Site Random Roll-Call sessions & resolution | `rollcall` |
| 6 | **Settings** | **4 Admin tabs only:** `Navigation & Widgets`, `Branding & Theme`, `Security & Roles/Clearance`, `System & Offline/PWA` | `settings` (removes 8 sidebar sub-items & duplicate `Dispatch`, `Relief`, and `Shared Links` settings tabs) |

> [!NOTE]
> All existing internal screen switchers (`switchScreen(...)`) and URL hashes (`#pane-kiosk`) will transparently map to the correct parent hub and tab so zero deep links or shortcuts break.

---

## 2. Admin Dashboard Decluttering

- Wrap the secondary Admin Dashboard panels (**User Activity Timeline & Traffic/Allocation Split Row** and **Production Crew & Staff Roster**) in clean, state-remembered collapsible section headers so the Admin Dashboard stays fast to scan—keeping **Top KPIs** and the **4-stage Event Dispatch Board (with Admin Timer Controls)** front and center.

---

## 3. 1-Click WhatsApp Crew Dispatch & Signed 1-Tap Confirm Page (`confirm.php`)

### A. Secure Signed Token Endpoint (`api.php` + `confirm.php`)
- **Token Generation (`api.php?action=get_whatsapp_dispatch_links`)**:
  - Authorized for Admin, Project Manager, Event Coordinator, Tech Lead (own events), and Security Manager (own events).
  - Generates an HMAC-SHA256 signed, URL-safe token per `(event_id, user_id, expiry)` using a server-side secret stored in `app_settings` (auto-generated on first use, valid through `end_date + 2 days`).
  - Normalizes Rwanda phone numbers (`078...` / `079...` / `072...` / `073...` → `2507...`) for `https://wa.me/<digits>?text=<encoded>` deep links.
  - Also builds a clean **Group Broadcast Message** summarizing Event, Venue, Dates, Call Time, Brief Notes, and assigned crew roster for one-click copy into WhatsApp groups.
- **Standalone Mobile Confirmation Page (`confirm.php?t=<token>`)**:
  - Branded using `renderBrandingHeadHtml($pdo)` (respects custom logo, fonts, light/dark theme).
  - Verifies HMAC signature + expiry + active `event_crew_assignments` row — **no password required** for the crew member on mobile.
  - Displays Event Title, Venue, Dates, Call Time, Assigned Department/Role, Lead Name, and Brief Notes.
  - **1-Tap Actions**:
    - **`✓ Confirm My Deployment`** → marks `event_crew_assignments.confirmation_status = 'confirmed'`, recalculates `events.dispatch_status`, logs `crew_confirmed` (tagged `via WhatsApp 1-tap`) to `event_dispatch_logs`, and shows a direct **`Open My Pass QR →`** button.
    - **`✕ Decline (with reason)`** → marks `declined` with reason, recalculates status, and notifies the Tech Lead / Security Manager via the dispatch audit trail.
  - Gracefully handles expired/invalid tokens or already-confirmed slots (showing current confirmed status + Pass QR link).

### B. UI Integration Points (`app.js` & `styles.css`)
- **Dispatch Flow Tier 3 (Tech Lead / Admin)** & **Tier 4 (Security Manager / Admin)**:
  - Compact **`💬 WhatsApp`** button next to each assigned technician/support staff member (opens pre-filled `wa.me` chat with their personal 1-tap `confirm.php?t=...` link, or falls back to Copy Message if no phone is on file).
  - **`📋 Copy Group Broadcast`** button to paste the full dispatch call sheet into a WhatsApp crew group.
- **Event Crew Roster Modal (`#venue-crud-modal`)**:
  - Quick **`💬 Send via WhatsApp`** action after saving assigned crew.

---

## 4. Phased Execution & Verification

| Phase | Scope | Verification |
| :--- | :--- | :--- |
| **Phase 1** | 6-item sidebar migration (`api.php`), unified hub tab bars (`Events & Dispatch`, `Gates & Terminals`, `Crew & Badges`), 4-tab Settings cleanup, and collapsible Admin Dashboard (`index.html`, `app.js`, `styles.css`) | Verify every role (`admin`, `project_manager`, `tech_lead`, `security_manager`, `stock_controller`, `technician`) sees clean scoped tabs with zero broken links |
| **Phase 2** | `confirm.php` mobile 1-tap page + `get_whatsapp_dispatch_links` API + Tier 3 / Tier 4 / Roster WhatsApp & Group Broadcast buttons | `php -l confirm.php api.php`, end-to-end signed token confirm/decline + expired/tampered token rejection tests (restoring DB cleanly), commit & push to `origin/main` |
