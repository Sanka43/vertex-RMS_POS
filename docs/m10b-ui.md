# M10b UI brief: QR table ordering (customer page, QR inbox, table QR admin)

For: Pixel. Rules, limits and data: `docs/m10b-security.md` (§ numbers below point there) and `docs/m10-spec.md` §4–§6. Format follows `docs/m10-ui.md`.
Staff screens reuse `shared/ui.tsx`, `useLoad`, `useSubmit`, `useAuth().can / branchesFor`, `ruleMessage`, `shared/realtime.ts` (branch staff channel). The customer page is a **separate Vite entry** (§10): no `shared/api.ts` auth code, no admin/POS imports, its own tiny fetch wrapper inside `features/qr-public/` (the one allowed exception to "no direct fetch", because the public bundle must not pull in auth). No new libraries.

## 0. Shared additions

| Where | Add |
|---|---|
| `qr.html` + `src/qr/main.tsx` (new Vite entry) | Mounts `QrApp` only. Token read from URL, kept in memory, never `localStorage` (§10) |
| `features/qr-public/` | `QrApp.tsx` (state machine), `MenuScreen.tsx`, `ItemSheet.tsx`, `CartSheet.tsx`, `StatusScreen.tsx`, `ServiceButtons.tsx`, `ErrorScreen.tsx`, `publicApi.ts`, `qrMessages.ts` |
| `features/pos/qr/` | `QrInboxDrawer.tsx`, `QrInboxCard.tsx`, `RejectModal.tsx`, `ServiceRequestToasts.tsx` |
| `features/admin/` | `QrCodesPage.tsx`, `QrPrintSheet.tsx`; `AdminLayout` nav `QR codes` (guard `qr.manage` for any branch) |
| `shared/types.ts` | `QrToken`, `QrInboxItem`, `ServiceRequest` (staff side only) |
| `shared/rules.ts` | Staff-side codes from §6 |
| `App.tsx` | `/admin/qr?branch=`, `/admin/qr/print?branch=&ids=` |

## 1. Routes

| Route | Screen | Guard |
|---|---|---|
| `/q/:token` (public bundle) | Customer flow (§2) | none (token + session cookie) |
| POS top bar → `QR inbox` drawer | Approve/reject (§3) | `qr.approve` |
| `/admin/qr?branch=` | Table QR codes (§4) | `qr.manage` |
| `/admin/qr/print?…` | Print sheet (§4.3) | `qr.manage` |

## 2. Customer mobile flow `/q/:token`

Target 360 px wide, one column, thumb zone at bottom, tap targets ≥ 48 px, body 16 px (no iOS zoom), light theme, no login. Loads fast on 3G: menu photos lazy, sized thumbnails, skeleton first. All text from the API rendered as plain text (§10).

### 2.1 Flow (state machine in `QrApp`)
`loading → (error screen | menu) → cart → submitting → status` ; status ↔ menu ("Add more").

### 2.2 Scan / loading
- Full-screen skeleton: branch name bar, 3 grey category chips, 4 item rows. Text "Opening the menu…".
- Slow (> 8 s): add "Still loading. Check your connection." + `Try again`.

### 2.3 Not seated (423 `qr_table_not_seated`, §4 H1) and other 423s
Full-screen friendly card, no menu behind it:
- Icon (chair), title **"Please ask staff to seat you"**, body "Once a staff member seats you at {table name}, scan the code again or tap below."
- `Try again` button (re-calls the same GET; respect limits, disable for 10 s after a tap).
- Other 423 variants, same layout: branch closed → "We're closed right now" / "Ordering opens when the restaurant is open."; table out of service → "This table isn't taking orders. Please ask staff."; module not licensed → "Table ordering isn't available here. Please order with staff."

### 2.4 Menu
- Sticky header: branch display name, table name ("Table T4"), small `Your orders` link (shown once anything is submitted).
- Sticky horizontal category chips; tapping scrolls. Search field optional (skip if < 20 items).
- Item row: photo (64 px, placeholder if none), name, 2-line description, price incl. tax (`LKR 1,250.00`), `Add` button. Unavailable items greyed, label "Not available", no Add.
- `ItemSheet` (bottom sheet): photo, description, variant radio (required if any), modifiers checkboxes with prices, qty stepper 1–20 (§6 cap), note field "Any requests?" 200 chars with counter, `Add · LKR 2,600.00`.
- Sticky cart bar when cart not empty: "3 items · LKR 4,350.00 · View order".
- Cart lives in memory (+ `sessionStorage` keyed by table name for refresh survival; never the token).
- Empty menu: "Nothing to order right now. Please ask staff."

### 2.5 Cart & submit
- `CartSheet`: lines with stepper, edit, remove; order note (200 chars); total marked **"Estimated. Final prices are confirmed by the restaurant."** (server recomputes, §6).
- Cap hints inline before submit: > 30 lines → "Up to 30 items per order. Send this and add more after."; total over branch cap → disable button, "Orders over LKR 50,000 need staff. Please ask a waiter." (also handles 422 `qr_order_too_large`).
- `Send order` (full width). Generates `submit_id` once per cart; retry/double tap reuses it (§6). Submitting: button spinner, sheet locked, "Sending…".
- Success → status screen. Approval on: toast "Sent! Staff will confirm your order shortly." Off: "Sent to the kitchen."
- 422 bad lines (item became unavailable): keep the cart, mark those lines red "No longer available", remove-all-unavailable button, nothing else lost.

### 2.6 Order status (polling every 10 s)
- List of this table session's own lines: qty × name, status chip: `Waiting for staff` (pending), `Confirmed`, `Preparing`, `Served`, `Not accepted` (rejected, with reason if given; "timed out" → "Not confirmed in time — please ask staff").
- "Running total (confirmed items): LKR …". No bill of other tables, no payment (§4, §8).
- Poll `GET /public/qr/session/orders` every 10 s while visible; pause when tab hidden; resume + immediate fetch on focus. Show "Updated 12:04" small. Failed poll: keep last data, subtle "Reconnecting…" after 2 fails; no error modal.
- Buttons: `Add more` (to menu), and service buttons (§2.7).
- Pay message: "Pay at the counter or ask for the bill." (no online payment).

### 2.7 Service requests
- Two buttons, sticky on status screen and in menu header overflow: `Call waiter`, `Request bill`.
- Tap → confirm sheet "Call a waiter to T4?" → sends. Then button shows "Waiter called · 2 min ago" (disabled) until staff ack or 5 min. Duplicate returns existing request — show same state, no error (§5).
- 429 → "You've already asked. Staff are on the way."

### 2.8 Error and end states (`ErrorScreen`, full screen, plain, no technical text)

| Case | HTTP / code | Title / body | Action |
|---|---|---|---|
| Unknown / wrong / malformed token | 404 `qr_token_invalid` | "This code doesn't work" / "Please ask staff for help." | none |
| Rotated / inactive token | 410 `qr_token_rotated` | "This code is no longer valid" / "Please ask staff for a new code." | none |
| Not seated | 423 `qr_table_not_seated` | §2.3 | `Try again` |
| Closed / out of service / unlicensed | 423 `qr_branch_closed` / `qr_table_unavailable` / `qr_not_licensed` | §2.3 variants | `Try again` |
| Session closed (bill paid, staff closed, table moved) | 409 `qr_session_closed` | "This table's order is closed" / "Thanks for visiting! Scan again if staff seat you for a new order." Status stays readable until expiry. | `View my orders` |
| Session expired (4 h idle / 12 h) | 401 `qr_session_expired` | "Your session has ended" / "Scan the table code again." | none |
| Session for another table | 403 `qr_session_wrong_table` | "This code is for another table. Scan the code on your table." | none |
| Rate limit | 429 `rate_limited` + `Retry-After` | Inline banner, not full screen: "Too many tries. Please wait {n} seconds." Countdown, button re-enables at 0. Submit 429: "Lots of orders from this table just now. Wait a moment or ask staff." | auto |
| Too many sessions (M1) | 429 `qr_table_session_limit` | "Too many phones at this table. Please order with a phone already in use, or ask staff." | none |
| Order too large | 422 `qr_order_too_large` | §2.5 | edit cart |
| Missing/invalid lines | 422 `qr_item_unavailable` (`data.menu_item_ids`) / `validation_failed` | §2.5 red lines | edit cart |
| Offline (browser) | client | Top banner "You're offline. We'll keep your order here." `Send order` disabled; polling paused | auto on reconnect |
| Server error | 5xx | "Something went wrong. Please try again or ask staff." | `Try again` |

## 3. Staff: QR inbox (POS)

- PosLayout top bar `QR (2)` button with red badge = pending items count; hidden for users without `qr.approve`; hidden at 0 only when the branch has approval off (then service requests still show as toasts).
- Live via Reverb branch staff channel; fallback polling as KDS (`useKitchenChannel`-style mode pill: live/polling).
- New QR order: soft chime (toggle, default on) + toast "New QR order · T4 · 3 items" with `Open`.
- **Drawer** (right side, 420 px; full screen on < 768 px), oldest first. Card:
  - Table name, age ("4 min", amber > 10 min, red > 20 min, auto-expire at 30 min shown as countdown "Expires in 6 min"), source "QR · phone 2".
  - Lines: qty × name, variant, modifiers, customer note (plain text, max 200, shown in quote style), line price; card total.
  - Actions: `Approve all` (primary, ≥ 56 px), `Reject…`. Per-line checkboxes allow partial approve ("Approve 2 of 3").
  - `RejectModal`: reason chips `Item not available`, `Duplicate order`, `Not our table`, `Kitchen closed`, + free text (`ReasonField`, optional). Customer sees the reason text.
- After approve: card disappears with toast "Sent to kitchen · T4". Lines then show on the POS order normally.
- States: loading skeleton cards; empty "No QR orders waiting."; error `Notice` + Retry; offline POS → drawer shows "QR inbox needs a connection." buttons disabled; already handled by someone else (409) → card removed, toast "Already handled by Nimal."; expired → card greys "Timed out" then drops.
- Order screen for a QR table shows pending lines in a grey "Waiting approval" group (not in totals) with the same Approve/Reject.
- Staff can `Close QR session` from the order `⋯` menu (`qr.approve`) with `ConfirmModal`: "Phones at this table can no longer order."

### 3.1 Service-request toasts
- Toast (sticky until acted on): "🔔 T4 calls a waiter" / "🧾 T4 asks for the bill", buttons `On my way` (ack) and `Dismiss`. Stack max 3, then "+2 more" opens a list.
- Bill request toast has `Open order` link.
- 409 already acked → toast closes with "Nimal is handling it."

## 4. Admin: table QR codes `/admin/qr`

### 4.1 List
- `PageHeader` "Table QR codes" + branch `Select` + `Print selected`.
- Branch settings card on top: `Staff must approve QR orders` `Toggle` (default on, H5); `Max order value per submit (LKR)` default 50,000 (H4). Save with `useSubmit`; changing approval to off asks `ConfirmModal` "QR orders will go straight to the kitchen without staff checking them."
- Table rows: checkbox, Table, Area, QR status (`Active` green / `No code` grey / `Inactive` red), Created/rotated date, open sessions count, actions.
- Actions per row: no code → `Generate`; active → `Rotate`, `Deactivate`, `Close sessions`; inactive → `Generate new`.
- Bulk: `Generate for all without code`.

### 4.2 Generate / rotate / deactivate
- **Generate**: one click; the plain token is returned **once** (§3), so success goes straight to the print sheet with that table preselected and a `Notice`: "Print now. This code can't be shown again; to reprint, rotate it."
- **Rotate**: `ConfirmModal` "Make a new code for T4? The old printed code stops working right away and phones at the table must scan the new one." → then print sheet.
- **Deactivate**: `ConfirmModal` "Turn off QR ordering for T4? The printed code will show 'no longer valid'." Danger style.
- States: loading skeleton; empty branch (no tables) "Add tables first in Admin → Tables." with link; error `Notice` + Retry; 403 hides actions; offline unsupported (existing admin behaviour).

### 4.3 Print sheet `/admin/qr/print`
- Built from tokens just generated/rotated (kept in memory only; leaving the page loses them — warn with `beforeunload` "You haven't printed these codes. Leave anyway?").
- A4, 2×3 cards per page; each card: business logo/name, big QR (≥ 40 mm), table name large, "Scan to order", short URL text under QR, small "Pay at counter". Option toggle: `One per page (A5 tent card)`.
- `Print` button → `window.print()`, print stylesheet hides chrome. If the user refreshes, the sheet shows "These codes are no longer available to print. Rotate to print again."

## 5. Accessibility & layout
- Customer page: contrast ≥ 4.5:1, focus visible, bottom sheets trap focus and close on back-gesture/Esc, status changes announced with `aria-live="polite"`, prices `tabular-nums`, no colour-only status (chip text).
- Staff inbox: ≥ 56 px buttons on POS, chime can be muted, ages in text.

## 6. Error codes → messages

Customer (`qrMessages.ts`): see §2.8 table.

Staff (`shared/rules.ts`):

| Code (HTTP) | Message | UI action |
|---|---|---|
| `qr_lines_already_handled` (409) | "Already handled by {name}." | Remove card |
| expired lines (409/422) | "This order timed out. Ask the table to send it again." | Remove card |
| `qr_session_closed` (409) | "This table's QR session is already closed." | Refresh |
| token not found (404) | "That code no longer exists. Refresh the list." | Refresh |
| no `qr.manage` / `qr.approve` (403) | "You don't have permission for QR ordering." | Hide actions |
| module not licensed (423/403) | "QR ordering isn't on your plan." | Hide nav |
| other | `ruleMessage` fallback | — |

Codes confirmed by Forge 2026-12-22. Approve: `POST .../qr-orders/{order}/approve` `{ line_ids?: uuid[] }` (omit = all pending). Reject: `{ line_ids?: uuid[], reason }`.

## Open questions (defaults used above)
1. Partial approve per line: included; Forge confirmed `line_ids`.
2. Customer cart kept in `sessionStorage` (no token stored) to survive refresh. Default: yes.
3. New QR order chime: on by default, toggle per device.
