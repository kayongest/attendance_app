# Event Timer Management & Role Flexibility Plan

## Overview

Right now, events have a single manual timer (`assigned_roster_json.event_timer`) controlled from the Gate Dashboard **Event Dispatch Board** with `Add`, `Start`, `Pause`, `Stop`, and `Clear` actions. Because live events involve multiple leadership tracks working in parallel (Project Management, Technical Production, Venue Security, and Gate Operations), a single shared timer without role boundaries, live extensions, or cross-screen visibility can easily be overwritten or missed by on-site crew.

This plan outlines a **flexible, role-aware Event Timer system** tailored to every role in **aBility Manager**.

---

## 1. Recommended Role-by-Role Permission Matrix

| Role | Configure / Add Timer | Start / Pause / Resume | Live Extend (`+15m` / `+30m` / `+1h`) | Switch Phase | Stop / End Event | Clear / Reset | Live Visibility |
| :--- | :---: | :---: | :---: | :---: | :---: | :---: | :--- |
| **Administrator** | ✅ Full | ✅ Full | ✅ Full | ✅ Full | ✅ Full | ✅ Full | All Screens + Override |
| **Project Manager / Coordinator** | ✅ Full | ✅ Full | ✅ Full | ✅ Full | ✅ Full (Event Owner) | ✅ Full | Dashboard, Dispatch Flow, Events Hub |
| **Technical Lead** | ✅ Own Events | ✅ Own Events | ✅ Own Events | ✅ Tech Phases | ⚠️ Confirm if PM-started | ❌ (or Request) | Dashboard, Dispatch Flow, Roster Modal |
| **Security Manager** | ✅ Own Events | ✅ Own Events | ✅ Own Events | ✅ Perimeter/Doors | ⚠️ Confirm if PM/TL-started | ❌ | Dashboard, Dispatch Flow, Roll-Call |
| **Stock Mgr / Gate Controller** | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | Live Timer Banner on Gate Terminal & Kiosk |
| **Technicians & Support Staff** | ❌ | ❌ | ❌ | ❌ | ❌ | ❌ | Read-only Live Timer Pill in Crew Workspace & Pass QR |

> [!TIP]
> **Collaborative vs. Strict Ownership Toggle (Admin Setting)**
> Keep **Collaborative Mode** as the default (PM, Tech Lead, and Security Manager can all start/extend/pause their assigned event's timer — matching fast-paced live production), while adding an optional **Strict Command Mode** toggle in Settings where only Admin/PM can *Start/Stop* the master event clock and Tech Lead / Security Manager can *Extend* or run track-specific sub-timers.

---

## 2. Recommended Timer Modes & Flexibility Features

### A. Three Timer Modes (Selectable in `#event-timer-modal`)
1. **Countdown with Overtime (Recommended Default)**
   - Counts down from a target duration (e.g., `4h`, `8h`), showing `%` progress in the circular ring + elapsed/remaining time.
   - When remaining hits `00:00:00`, it does **not** kill the event automatically — it switches the ring and badge into **Overtime (`+00:12:40 OT`)** in amber/red until a leader willingly clicks **■ Stop**.
2. **Open Stopwatch (Count-Up)**
   - For open-ended events (rehearsals, load-ins, or unpredictable show schedules) where no fixed end time is known.
   - Displays live elapsed `HH:MM:SS` with a gentle animated pulse ring and lets the leader click **■ Stop** whenever operations wrap.
3. **Scheduled Auto-Start (Optional Toggle)**
   - Keeps the event synced to `start_date + call_time` → `end_date` automatically, while still allowing manual **Start Early**, **Pause**, **Extend**, or **Stop Early** overrides.

### B. Live In-Flight Adjustments (Without Stopping the Clock)
- **One-Click Extensions** directly on the Ongoing card & timer modal: **`+15m`**, **`+30m`**, **`+1h`** (and **`-15m`** if a show wraps early).
- **Reason / Note Tag on Pause or Stop** (optional 1-line note like *"VIP delay — extended 30m"* or *"Client wrap-up complete"*) recorded directly into `event_dispatch_logs` for post-event billing & shift reports.

### C. Event Run-of-Show Phase Presets (Optional)
Allow leaders to tag or step through operational phases without resetting the total event clock:
```mermaid
flowchart LR
    A["1 · Load-In & Setup"] --> B["2 · Soundcheck / Rehearsal"]
    B --> C["3 · Doors & Security Open"]
    C --> D["4 · Show Live"]
    D --> E["5 · Strike & Load-Out"]
```
- Each phase records a timestamped lap inside `event_timer.laps[]` and appears as a crisp pill inside the blurred Ongoing card (e.g., `● LIVE · Show Live`).
- Great for separating **Tech Lead** production hours from **Security Manager** doors/perimeter hours and **PM** client show hours!

---

## 3. Cross-Screen Visibility & Sync

Currently, the timer is only visible on `#overview-dispatch-requests-card`. Extending lightweight live timer pills across the app gives every role real-time situational awareness:

1. **Gate Dashboard (`#screen-overview`)** — Existing 4-column board (`Ongoing #2A835F`, `Confirmed #500071`, `Pending #BE6C11`, `Ended #830000`) with the blurred circular timer + live `+15m` / `Pause` / `Stop` controls.
2. **Dispatch Flow (`#screen-dispatch-flow`)** — Compact live timer chip right inside `.df-scope-bar` so PM, Tech Lead, and Security Manager can start/pause/extend/stop while managing Tiers 1–4.
3. **Gate Terminal / Kiosk (`#pane-kiosk`)** — Read-only live event countdown/elapsed banner for Gate Controllers scanning crew badges (and warning when an event enters **Overtime**).
4. **Technician & Support Workspace** — Read-only live timer pill on the crew member's active assignment card so deployed technicians and support staff immediately see when the event starts, is paused, enters overtime, or ends.

---

## 4. Safety Guardrails & Auditability

- **Cross-Role Stop Confirmation**: If a timer was started by another role (e.g., started by PM, and Tech Lead clicks **■ Stop**), show the existing custom confirmation modal (`#app-confirm-modal`) displaying *"Started by Joy Kabatesi (Project Manager) · Elapsed 02:14:30 — Stop this live event timer?"* with an optional wrap-up note.
- **Role-Aware Audit Trail**: Every `start`, `pause`, `resume`, `extend`, `phase_change`, and `stop` action writes a structured entry into `event_dispatch_logs` with actor, role, elapsed duration, and note — automatically visible in Tier 5 Audit & exportable for client sign-off reports.
- **No Unintended Timer Resets**: `save_event` (when editing event details or crew rosters) continues to preserve `assigned_roster_json.event_timer` untouched.

---

## 5. Proposed Implementation Steps

1. **Data Model & Backend (`api.php`)**:
   - Extend `save_event_timer` to support:
     - `timer_mode`: `'countdown'` | `'stopwatch'`
     - `timer_action`: `'set'` | `'start'` | `'pause'` | `'extend'` (`delta_minutes`) | `'set_phase'` (`phase_label`) | `'stop'` | `'clear'`
     - `note`: optional pause/stop/extend note
     - `laps[]`: timestamped phase history + `started_by_id` / `started_by_role` / `started_by_name`
     - Role policy enforcement (optional `timer_control_policy` setting in `app_settings`: `'collaborative'` vs `'command_only'`).
2. **Timer Modal & Card Controls (`index.html`, `app.js`, `styles.css`)**:
   - Upgrade `#event-timer-modal` with Mode switcher (`Countdown` vs `Stopwatch`), Phase selector, and quick `+15m / +30m / +1h` extension buttons.
   - Add `+15m` quick-extend chip & phase pill to the blurred Ongoing card overlay, plus cross-role Stop confirmation via `#app-confirm-modal`.
   - Keep Overtime state visually distinct (amber/crimson ring pulse + `+HH:MM:SS OT`) until willingly stopped.
3. **Cross-Screen Live Pills (`app.js`, `styles.css`)**:
   - Render synced live timer chips inside Dispatch Flow `.df-scope-bar`, Gate Terminal header, and Crew Workspace assignment cards using the same lightweight 1-second ticker.
4. **Verification**:
   - Test role permissions (`admin`, `project_manager`, `tech_lead`, `security_manager`, `stock_controller`, `technician`) against `save_event_timer`.
   - Verify countdown → overtime, stopwatch count-up, live `+15m` extend, phase lap recording, cross-role Stop confirmation, and persistence across refreshes.
