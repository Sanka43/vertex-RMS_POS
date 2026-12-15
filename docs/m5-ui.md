# M5 UI brief: Kitchen display (KDS), stations, routing, POS send

For: Pixel. Data and errors: `docs/m5-spec.md` (§ numbers below point there). Style: same as M4 (`features/pos`) and M3 (`features/menu`, `features/tables`). Reuse `shared/ui.tsx` (`PageHeader`, `Button` incl. `size="lg"`, `Field`, `Input`, `Select`, `Status`, `Badge`, `Modal`, `ConfirmModal`, `FormError`, `Toggle`, `Card`, `Notice`), `useLoad`, `useSubmit`, `formatDateTime`, `useAuth().can / branchesFor`, `ruleMessage`. No new libraries except the Reverb client (`laravel-echo` + `pusher-js`, which Bolt/Forge add with Reverb). No new design system.

## 0. Shared additions

| Where | Add |
|---|---|
| `features/kds/` | `KdsLayout.tsx`, `StationPicker.tsx`, `TicketBoard.tsx`, `TicketCard.tsx`, `CompletedDrawer.tsx`, `StationsPage.tsx`, `RoutingPage.tsx`, `kdsShared.ts` (status labels/colours, age maths, sort) |
| `shared/realtime.ts` | `useKitchenChannel(branchId, handlers)` → returns `{ mode: 'live' \| 'polling' \| 'connecting' }`. Owns Echo connect, `/broadcasting/auth` with bearer + `X-Tenant`, the 10 s → 5 s polling fallback (D12) and the refetch on reconnect. Used by KDS and POS. |
| `shared/types.ts` | `KitchenStation`, `KitchenRoute`, `KitchenTicket`, `KitchenTicketItem`, `SendResult` exactly as §5.1–5.3. `OrderLine` gains `station_name`, `kitchen_updated_at` (D13). |
| `shared/rules.ts` | M5 codes and texts from §8 below. |
| `App.tsx` | `/kds` routes (§1); admin routes `/admin/kitchen/stations`, `/admin/kitchen/routing`. `AdminLayout` nav: `Kitchen` (guard `kds.stations.manage` for any branch). |

**Merge rule (all screens):** events are hints. Apply an event only if its `updated_at` is newer than the copy held; `kitchen.ticket.created` inserts; `kitchen.station.updated` refetches stations. Polling responses replace tickets by id the same way. Never re-sort a card the user's finger is on (see §2.4).

## 1. Routes

| Route | Screen | Guard |
|---|---|---|
| `/kds` | Station picker (§2.1); jumps straight to the board if a valid choice is remembered | `kds.view` |
| `/kds/:stationId?branch=` | Ticket board (§2.2) | `kds.view` |
| `/admin/kitchen/stations?branch=` | Stations (§4.1) | `kds.stations.manage` |
| `/admin/kitchen/routing?branch=` | Menu item routing (§4.2) | `kds.stations.manage` |

Login landing: a user whose only module permission is `kds.*` (Kitchen role) goes to `/kds` after sign-in, not `/admin`.

**KdsLayout:** dark full-screen, no sidebar: `bg-slate-900 text-slate-100`, top bar `h-14`: left = station name (`text-xl font-semibold`) + branch name small; centre = counts `New 4 · Cooking 3 · Ready 2`; right = connection pill (§3), `Completed` button, `Change station`, fullscreen toggle (`requestFullscreen`), user menu (`Sign out`). Dark because kitchen screens sit under bright lights and glare less; it is the only dark screen in the app.

## 2. Kitchen display

### 2.1 Station picker `/kds`

- Branch `Select` from `branchesFor('kds.view')`; hidden if one branch.
- Stations from `GET …/kitchen/stations` as large tiles (min 200×120, `text-2xl`), sorted `sort_order`, default station marked `Default`. Each tile shows `active_ticket_count` ("3 active").
- Extra tile **All stations** (expo view: no `station_id` filter, each card shows its station name).
- Choice saved in `localStorage` `rms.kds.choice = { branchId, stationId | 'all' }`. On load, if it still exists and is not archived and the user still has access, redirect to the board; otherwise clear it and show the picker with a `Notice`: "The saved station is no longer available. Pick one."

### 2.2 Ticket board `/kds/:stationId`

Landscape 1280×800 and 1920×1080 kitchen screens. Must be readable from 2 m:

| Element | Size |
|---|---|
| Ticket number `#42` | `text-4xl font-bold` |
| Item rows | `text-2xl` (quantity bold) |
| Modifiers / notes | `text-xl` |
| Age timer | `text-2xl font-mono tabular-nums` |
| Tap targets | ≥ 56 px tall |

**Layout:** horizontal flow of cards, columns `w-80` (1280 px → 4 columns), wrapping into rows; the board scrolls vertically. Order: **rush first, then `received_at` oldest first** (D9). Only `new`, `in_progress`, `ready` (D16).

**Ticket card** (`rounded-xl bg-slate-800`, 4 px left border coloured by age):

```
┌──────────────────────────────────┐
│ #42   RUSH            12:04  ⋯   │  header: number, rush badge, age, menu
│ T4 · Dine-in · 20261208-0042     │  table code or "Takeaway · Kamal"
│ Grill            (All-stations)  │
├──────────────────────────────────┤
│ 2 × Chicken Kottu  Large  [Cook] │  item row = tap to bump
│     + Egg                        │
│     "no onion"                   │
│ 1 × Fried Rice          [Ready✓] │
│ ̶1̶ ̶×̶ ̶I̶c̶e̶d̶ ̶T̶e̶a̶   CANCELLED     │
├──────────────────────────────────┤
│ Note: birthday table             │
│ [      Bump all → Ready      ]   │  ticket bump button
└──────────────────────────────────┘
```

- **Age:** `now − received_at`, `mm:ss` under an hour, `h:mm:ss` after; tick every second from a single board timer. Client clock skew: offset by `meta.server_time − Date.now()` measured at each list response. Colours from station `settings`: under `warn_minutes` = slate border; ≥ warn = amber border + amber timer; ≥ `late_minutes` = red border, red timer, pulsing dot (respect `prefers-reduced-motion`: no pulse).
- **Rush:** red `RUSH` badge and red top border; rush cards also appear first.
- **Item status chip** (right of item row): `pending` → `New` (slate), `preparing` → `Cooking` (amber), `ready` → `Ready ✓` (green), `served` → `Served` (grey, row dimmed), `cancelled` → row `line-through text-slate-500` + red `CANCELLED` label.
- **Cancelled items** (D8) stay struck through until the ticket's next bump or until the ticket completes; a fully cancelled ticket shows a red banner "Order cancelled" and a single `Clear` button (which bumps it off; if it is already `cancelled` status, just hide it locally).
- **Ticket status** shown only by the footer button label: `Start all` (new) → `Bump all → Ready` (in progress) → `Bump all → Served` (ready). The card turns green-tinted (`bg-emerald-950`) when status is `ready`.

### 2.3 Actions (need `kds.update`; users with only `kds.view` see the same board with no buttons and no tap response, and a `View only` pill in the top bar)

| Action | Gesture | Call |
|---|---|---|
| Bump item | Tap the item row | `POST …/ticket-items/{id}/bump` `{from_status}` = status on screen |
| Bump ticket | Footer button | `POST …/tickets/{id}/bump` |
| Recall item | Long-press (600 ms) item row → small menu `Recall` | `POST …/ticket-items/{id}/recall` `{from_status}` |
| Recall ticket | Card `⋯` → `Recall last step`, or from Completed drawer | `POST …/tickets/{id}/recall` |
| Rush toggle | Card `⋯` → `Mark rush` / `Remove rush` | `PATCH …/tickets/{id}/priority` |

- **Optimistic:** change the chip immediately, disable that row (spinner overlay) until the response; the response ticket replaces local state. On error roll back and show the message (§8) as a toast at the bottom of the board for 4 s (`text-xl`, not a modal — kitchen hands are busy).
- **Undo:** after any bump, toast `Bumped Chicken Kottu → Ready  [Undo]` for 5 s; Undo = the recall call. 
- **Completed ticket** (all served) animates out (200 ms fade) and goes to the Completed drawer.
- Debounce: ignore a second tap on the same row within 400 ms (double tap = one bump).
- Sound: one short browser beep on `kitchen.ticket.created` for this station; mute toggle in user menu, saved in `localStorage` `rms.kds.mute`. Browsers block audio until first tap: show `Tap to enable sound` pill until the first interaction.

### 2.4 Re-sort and focus
New tickets append into sort position, but a card the user touched in the last 3 s doesn't move; re-sort happens after. New ticket highlight: 2 s blue ring.

### 2.5 Completed drawer
Right slide-over: `GET …/tickets?status=completed&station_id=` (today), newest first, compact rows `#42 · T4 · 12:04 total · completed 19:14`. Tap → `Recall` (if within `recall_minutes`; else button disabled with "Recall window passed (30 min)").

## 3. Connection state and conflicts

**Pill (top bar, KDS and POS order screen):**

| `mode` | Pill | Behaviour |
|---|---|---|
| `live` | green dot `Live` | events only |
| `connecting` (first 10 s) | grey dot `Connecting…` | initial GET already shown |
| `polling` | amber dot `Checking every 5 s` | `GET …/tickets?updated_since=<last meta.server_time>` every 5 s, keeps trying the socket in background |
| polling failing 3× in a row | red dot `Offline – last update 19:02` | red banner across the board top: "Can't reach the server. Tickets may be out of date." Buttons stay enabled; errors show per action |

Back to `live` → one full refetch (D12), then pill turns green. Tap the pill → small popover explaining the state in one sentence.

**409 `kitchen_status_conflict`:** someone else changed it first. Don't retry. Refetch that ticket (`GET …/tickets/{id}`), replace the card, flash it with a 1 s yellow ring and toast "Already changed on another screen. Showing the latest." If after refetch the item is still where the cook wanted to move it from, they can tap again.

## 4. Admin pages (owner, manager — `kds.stations.manage`, branch-scoped)

Both pages use `AdminLayout`, light theme, M3 style, a branch `Select` from `branchesFor('kds.stations.manage')` in the `PageHeader` actions.

### 4.1 Stations `/admin/kitchen/stations`
Table: Name, Code (`font-mono`), Default (badge), Items (`item_count`, links to routing filtered by station), Active tickets, Order, actions. Toggle `Show archived`.
- `New station` → Modal: Name, Code (auto-upper-case as typed, `A–Z 0–9 _ -` only), Sort order, `Make default` toggle. Edit = same modal.
- Default row: no Archive action; tooltip "The default station gets every unrouted item. Make another station default first."
- Archive → `ConfirmModal`: "Archive Grill? Its {n} items will go to Kitchen (default) from the next send. Tickets already on screen stay." Restore on archived rows.
- Making a station default → `ConfirmModal`: "Make Grill the default? Unrouted items will go here instead of Kitchen."

### 4.2 Menu item routing `/admin/kitchen/routing`
Two panes. Left: station list (default first) with counts. Right: menu items of the business (from M3 `GET menu-items`, active, `is_kitchen_item = true`), grouped by category, search box, each row with a checkbox and its current station as a small badge if routed elsewhere.
- Selecting a station shows its routed items checked; unrouted items show `→ Kitchen (default)` in grey.
- `Save` sends `PUT …/stations/{id}/items` with all checked ids. Checking an item routed elsewhere shows inline "Moves from Grill". Sticky footer: `3 changes · Save · Discard`. Leaving with unsaved changes → confirm.
- Non-kitchen items (`is_kitchen_item = false`) are listed at the bottom, disabled, "Not sent to kitchen (change in Menu)".
- Default station selected: read-only list of unrouted items, no checkboxes, note "Everything not routed elsewhere comes here."

## 5. POS changes (order screen §3 of m4-ui)

- **Send to kitchen** button in the order panel action area, above `Issue bill`: primary `lg`, label `Send to kitchen (3)` = count of live lines with `kitchen_status = pending` that are kitchen items. Hidden without `kds.send`; disabled at 0 with label `All sent`. Long-press or small `▾` beside it → `Send as rush`. Body `{version, priority}` + `Idempotency-Key`. Success toast: "Ticket #42 sent: Grill (2), Kitchen (1)".
- **Issue bill** with pending kitchen lines: the confirm modal adds "3 items haven't gone to the kitchen. They will be sent now." (auto-send, D3).
- Leaving the order screen with pending lines (back to tables) and `kds.send`: confirm "3 items not sent to the kitchen. Send now / Leave unsent".
- **Per-line chips** right under each line name: `Not sent` (slate outline), `Sent · Grill` (blue), `Cooking` (amber), `Ready` (green, bold), `Served` (grey), `Cancelled` (red). Non-kitchen items show nothing after send. Tooltip/tap shows `kitchen_updated_at` time.
- Chips update from `kitchen.item.updated` (match `order_line_id`); same `useKitchenChannel` and connection pill (small) in the order panel header.
- **Void a sent line:** reason modal adds a warning line: "Grill has this item. It will show as cancelled on their screen." For a `served` line: "Already served. The kitchen record stays served; the bill line will be voided."
- Order list (m4 §5): optional `Ready` dot on rows with any ready line — skip if Forge doesn't add it to the list response.

## 6. Roles

| | Owner | Manager (own branches) | Cashier | Kitchen |
|---|---|---|---|---|
| `/kds` board | All branches, can act | Own branches, can act | View only (`View only` pill, no taps) | Own branches, can act |
| Bump / recall / rush | ✓ | ✓ | ✗ hidden | ✓ |
| Stations & routing pages | ✓ | ✓ own branches; nav hidden for others | ✗ nav hidden, route → 403 page | ✗ |
| POS `Send to kitchen` | ✓ | ✓ | ✓ | ✗ (no POS) |
| POS kitchen chips | ✓ | ✓ | ✓ | n/a |

Branch `Select`s list only branches where the user holds the needed permission. A manager with no `kds.stations.manage` on the selected branch never sees the admin pages for it.

## 7. States

| Screen | Loading | Empty | Error |
|---|---|---|---|
| Station picker | 3 grey tile skeletons | "No stations. Ask a manager to set one up." (shouldn't happen — default exists, D18) | `Notice` red + `Retry` |
| Board | skeleton cards (dark) | Large centred "No open tickets" + small "New orders appear here automatically." + clock | First load fails: full-screen message + `Retry`; later failures: connection pill (§3) |
| Completed drawer | row skeletons | "Nothing completed today." | inline error + Retry |
| Stations | table skeleton (M3) | Only default exists: show it + hint "Add stations like Grill or Bar to split the work." | M3 error card |
| Routing | pane skeletons | No kitchen items: "No menu items are sent to the kitchen yet." link to Menu | M3 error card; save errors as `FormError` in footer |
| POS send | button spinner, label `Sending…` | — | toast with §8 message |

## 8. Error messages

| Code | Where | Message |
|---|---|---|
| `validation_failed` | station modal | field errors under fields (name: "A station with this name already exists in this branch."; code: "Use capital letters, numbers, - or _ only." / "This code is already used.") |
| `nothing_to_send` | POS | "Everything is already in the kitchen." (refresh order) |
| `order_not_sendable` | POS | "This order is closed, so it can't be sent to the kitchen." (refresh order) |
| `invalid_kitchen_transition` | KDS | "That item can't move that way any more." (refetch ticket) |
| `recall_window_expired` | KDS | "Too late to recall. Items can be recalled for 30 minutes." (use station `recall_minutes`) |
| `default_station_required` | Stations | "Every branch needs a default station. Make another station default first." |
| `station_archived` | Stations / routing | "That station is archived. Restore it first." |
| `kitchen_status_conflict` (409) | KDS | "Already changed on another screen. Showing the latest." (§3) |
| `order_version_conflict` (409) | POS send | M4 handling: reload order, "This order changed on another device. Check it and send again." |
| `idempotency_key_reused` (409) | POS send | "This send was already used for different items. Try again." (new key) |
| `forbidden` (403) | any action | "You don't have permission to do this at this branch." On channel auth 403: pill red `No access to live updates` and fall back to polling (which will 403 too → full-screen "You don't have access to this branch's kitchen." + `Change station`). |
| network / 5xx | any | "Couldn't reach the server. Try again." |

## 9. Accessibility
Colour is never the only signal: chips carry text, late cards also show a `LATE` label, rush has a word badge. Contrast on dark ≥ 7:1 for item text. Item rows are `button`s with `aria-label="Chicken Kottu, 2, Cooking. Tap to mark ready"`. Board region `aria-live="polite"` announces "New ticket 42".

## 10. Out of scope (UI)
Device pairing, kitchen ticket printing, per-station settings screens, sound picker, course firing, expo-only role, customer "order ready" screen, prep analytics (all deferred per spec §7).
