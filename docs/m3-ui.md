# M3 UI brief: Menu, Branch menu, Floors & tables

For: Pixel. Source of truth for data and errors: `docs/m3-spec.md` (section numbers below point there).
Style: copy the M2 admin pages (`TaxPage.tsx`, `UsersPage.tsx`). No new design system, no new libraries.
Reuse from `shared/ui.tsx`: `PageHeader`, `Button` (primary / secondary / danger), `Field`, `Input`, `Select`, `Status`, `Badge`, `Modal`, `FormError`. From `shared/hooks.ts`: `useLoad`, `useSubmit`. From `shared/api.ts`: `api`, `apiPage`, `ApiError`. Table markup, pagination ("Previous / Page X of Y / Next") and the branch `Select` are copied as they are in M2.

## 0. Shared pieces to add (small, in existing files)

| Where | Add | Notes |
|---|---|---|
| `shared/format.ts` | `formatRs(value: string \| number): string` | Always `"Rs 1,250.00"`: prefix `Rs `, comma thousands, exactly 2 decimals. Do not rely on `Intl` `en-LK` currency output (it varies by browser). Accepts the API's money strings. Keep `formatLkr` for M2 pages. |
| `shared/ui.tsx` | `Badge` tones `red` (`bg-red-100 text-red-800`) and `blue` (`bg-sky-100 text-sky-800`) | Needed for table status. |
| `shared/ui.tsx` | `Toggle({ checked, onChange, label, disabled })` | A checkbox styled like M2's (`<label class="flex items-center gap-2 text-sm"><input type="checkbox">`). No switch graphic. |
| `shared/ui.tsx` | `ConfirmModal({ title, body, confirmLabel, danger, onConfirm, onClose })` | Built on `Modal`. Used for archive. Shows `FormError` for rule errors. |
| `shared/ui.tsx` | `MoneyInput` = `Input type="text" inputMode="decimal"` with `pattern="\d+(\.\d{1,2})?"` and a `Rs` prefix span inside the field | Sends the string as typed. |
| `shared/rules.ts` (new) | `ruleMessage(e: ApiError): string` | Maps the 422 rule codes to the texts in §5. Falls back to `e.message`. Call it in `useSubmit`'s catch (when `e.code` is a known rule code) so every form gets it for free. |
| `shared/types.ts` | `MenuCategory`, `MenuItem`, `ItemVariant`, `ModifierGroup`, `ModifierOption`, `BranchMenu`, `Floor`, `DiningTable` | Shapes exactly as m3-spec §5.1–5.7. Money fields are `string`. |
| `AdminLayout.tsx` `links` | 3 entries, after "Taxes & charges": `Menu` (`/admin/menu`, `menu.view`), `Branch menu` (`/admin/branch-menu`, `menu.view`), `Floors & tables` (`/admin/tables`, `tables.view`) | |
| `App.tsx` | Routes `menu`, `menu/items/:itemId`, `menu/modifiers`, `branch-menu`, `tables`, each wrapped in `Guard` with the permission above | |

### Permission and scope helper (needs a small backend add, ask Forge)

`can('menu.manage')` is flat: it is true for a Kandy-only manager, but that manager gets 403 on the shared menu (spec §4). The UI must know scope, so `/me` needs one extra field:

```json
"scopes": {
  "menu.view": {
    "business_ids": ["<uuid>"],
    "branch_ids": ["<uuid>"],
    "branches": [{ "id": "<uuid>", "business_id": "<uuid>", "name": "Kandy", "branch_code": "KANDY" }]
  },
  "menu.manage":   { "business_ids": [], "branch_ids": [], "branches": [] },
  "tables.view":   { "...same shape..." },
  "tables.manage": { "...same shape..." }
}
```
Shipped (Forge, M3). All four keys are always present; a code the user doesn't hold has three empty arrays. `business_ids` = businesses where the grant is tenant- or business-scoped (tenant scope lists every business); a branch-only grant adds no business here. `branch_ids` = every branch the permission reaches (expanded, same as `Access::branchIds`), and `branches` holds those same branches sorted by name, with `id`, `business_id`, `name`, `branch_code`. These come from the permission itself, not `branches.view`, so a cashier gets a branch picker. Other `/me` fields are unchanged. Add to `auth-context`: `canBusiness(code, businessId)` and `branchesFor(code): Branch[]` (read `scopes[code].branches`).

**Decided:** Forge adds `scopes` to `/me` in M3 (Atlas to assign). Build against it. Safety net only (keep it even after it ships): show edit controls on `can('menu.manage')`, and on a 403 from any menu write show the read-only banner (§1.6) and hide edit controls for the rest of the visit. Branch pickers fall back to `me.branches`.

## 1. Menu editor: `/admin/menu`

Business menu (spec §5.1–5.4). One business at a time.

### 1.1 Layout

- `PageHeader title="Menu"`. Right side (only when `canBusiness('menu.manage', businessId)`): `Add item` (primary), `Add category` (secondary), link-button `Modifier groups` (secondary, to `/admin/menu/modifiers`, shown to viewers too).
- Business `Select` under the header, only if the user can see more than one business (`scopes['menu.view'].business_ids` plus businesses of their branches). Otherwise hidden and the only business is used.
- Two columns on `md+` (`md:grid md:grid-cols-[16rem_1fr] gap-6`), stacked on mobile:
  - **Left: categories list.** White card, `rounded-lg border border-slate-200`. First row "All items". Each row: name, item count in `text-slate-500`, `Badge grey "Archived"` if archived. Selected row `bg-slate-900 text-white` (same as nav). Row menu (manage only): `Edit`, `Archive` / `Restore`. Checkbox under the list: "Show archived" (sets `include_archived=1` on both lists).
  - **Right: items table.** Search `Input` (placeholder "Search items", 300 ms debounce, sends `search=`). Columns: Name (bold; SKU under it, `font-mono text-xs text-slate-500`), Category (only when "All items"), Type (`Food` / `Beverage` / `Other`), Price, Status, actions.
    - Price: one active variant → `formatRs(base_price)`; more → `Rs 1,250.00 – Rs 1,650.00` (min–max of active variants) and `text-xs text-slate-500` "2 sizes".
    - Status: `Badge green "Active"` or `Badge grey "Archived"`.
    - Actions: `Edit` (manage) or `View` (view-only) → `/admin/menu/items/:id`.
  - Pagination under the table as in Users (50 per page).

### 1.2 Category modal (`Add category` / `Edit`)

Fields: Name (required, max 100), Description (optional, max 255), Sort order (number 0–9999, default 0, helper "Lower numbers show first"). Save → close, reload categories. Title "Add category" / "Edit {name}".

### 1.3 Item page: `/admin/menu/items/:itemId` (and `/admin/menu/items/new`)

A full page, not a modal (it has sections). Back link "← Menu" above `PageHeader title={item.name}` (or "New item"). Header right: `Archive` (danger) / `Restore` (secondary), manage only, not on "new".

Sections, each a white card `rounded-lg border border-slate-200 bg-white p-4 mb-4` with an `h2 text-base font-semibold`:

1. **Details.** Name, Category (`Select`, non-archived categories only), SKU (optional; letters, numbers, `-`, `_`), Description (`textarea`, same control class, max 1000), Type (`Select`), "Sent to kitchen" (`Toggle`, `is_kitchen_item`, default on), Sort order. One `Save details` button at the card foot (PATCH item fields).
2. **Sizes and prices** (variants). Small table: Name, Base price, Sort, Active, actions.
   - "Active" is a `Toggle` that PATCHes at once (`is_active`). While saving, disable it. On 422 `last_active_variant` revert the toggle and show the message inline under the table.
   - `Edit` per row → inline edit of name / price / sort with `Save` and `Cancel` on that row.
   - `Add size` button under the table → appends an editable row; `Save` POSTs.
   - Helper text: "A single-price item has one size called Regular."
   - Inactive rows: `text-slate-400`, `Badge grey "Off"`.
3. **Modifier groups.** Ordered list of linked groups: name, rule text (§1.5), up/down arrow buttons (`aria-label="Move up"` / `"Move down"`), `Remove`. `Add group` → `Select` of non-archived, not-yet-linked groups. Nothing saves until `Save groups` (PUT the full ordered list). Empty: "No modifier groups. Add one for choices like spice level or extras."
4. **Tax by branch** (see §2.4; on this page show a note only): "Taxes are set per branch on the Branch menu page." with a link. No editing here.

**New item** (`/items/new`): the Details card plus a Sizes card where rows are local until submit (start with one row "Regular", price empty) and a Modifier groups picker; one `Create item` button sends the single POST (spec §5.2). On 201 navigate to `/admin/menu/items/:id`. Field errors from `variants.0.base_price` style keys show under the matching row.

### 1.4 Modifier groups: `/admin/menu/modifiers`

Back link "← Menu". `PageHeader title="Modifier groups"`, `Add group` (manage). Table: Name, Rule (§1.5), Options (count of active), Used by (`item_count` items), Status, `Edit`. "Show archived" checkbox. Pagination.

Group modal (`Modal`, widen to `max-w-2xl` via a `className` prop if needed, otherwise keep default):
- Name; Min choices (0–20); Max choices (1–20). Helper under them: live rule text.
- Options list (rows): Name, Extra price (`MoneyInput`, "Rs 0.00" means free), Sort, Active `Toggle`. `Add option` adds a row.
- New group: one POST with `options`. Existing group: Save PATCHes the group, then POSTs new options / PATCHes changed ones, in that order; stop at the first error and show it (rows already saved stay saved; reload the group).
- Footer: `Archive` / `Restore` on the left (danger/secondary), `Cancel` `Save` on the right.

### 1.5 Display rules

- Rule text: `min 0, max 1` → "Optional, pick 1"; `min 0, max n` → "Optional, up to n"; `min = max = n` → "Required, pick n"; `min m, max n` → "Pick m to n".
- Option price: `0.00` → "Free"; else `+ Rs 200.00`.
- Archived rows: whole row `text-slate-400`, `Badge grey "Archived"`, actions reduced to `Restore` (manage) or nothing.

### 1.6 Read-only mode

When the user has `menu.view` but not business-level `menu.manage` (cashier, kitchen, or a branch-scoped manager): no Add/Edit/Archive buttons, no toggles (show `Badge` instead), forms render as plain text. Show once under the header, `rounded-md bg-slate-100 p-3 text-sm text-slate-700`:
- branch-scoped manager: "The menu is shared by all branches. You can change prices and availability for your branch on the Branch menu page." (link)
- others: "You can view the menu. Ask an owner or manager to change it."

## 2. Branch menu: `/admin/branch-menu`

Per-branch prices, availability and tax links (spec §5.5). Reads `GET /branches/{b}/menu`.

### 2.1 Layout

- `PageHeader title="Branch menu"`.
- Row of filters: Branch `Select` (only branches in `branchesFor('menu.view')`; hidden if exactly one, with the branch name shown as `text-sm text-slate-500` under the title), Category `Select` ("All categories" + categories from the response), Search `Input` (client-side filter by item name), checkbox "Unavailable only".
- One table grouped by category: a category header row (`bg-slate-50 font-semibold`, colspan all), then one row **per variant**:

| Column | Content |
|---|---|
| Item | Item name on the first variant row of each item; later rows blank. Under it, `text-xs text-slate-500` tax names (e.g. "VAT 18%, Service 10%") or "No tax". |
| Size | Variant name (hide the column text when the item has only "Regular"). |
| Base price | `formatRs(base_price)`, `text-slate-500`. |
| Branch price | View: `formatRs(price)` + `Badge amber "Custom"` when `is_overridden`. Edit mode: `MoneyInput`, placeholder = base price, empty = use base price. |
| Available | View: `Badge green "Available"` / `Badge grey "Unavailable"`. Edit mode: `Toggle`. |
| | `Tax` button on the first row of each item (manage) → tax modal. |

- Money columns right-aligned, `tabular-nums`.

### 2.2 Editing (manage at this branch only: `branchesFor('menu.manage')` includes the branch)

- Header button `Edit prices` → table switches to edit mode; header now shows `Cancel` and `Save changes (n)` where n = changed variant rows. Disable Save at n = 0.
- Save sends one `PUT /branches/{b}/menu-prices` with only changed rows: `{ item_variant_id, price: "1300.00" | null, is_available }`. A price equal to base price is sent as `null`. Clearing a custom price and turning availability on drops the override.
- Success: leave edit mode, reload, show a green note `rounded-md bg-emerald-50 p-3 text-sm text-emerald-800` "Prices updated" for 4 s.
- 422: keep edit mode, red-outline the bad inputs (field keys are `prices.{index}.price`; map index back to the row you sent), show `FormError` at the top.
- Switching branch or leaving the page with unsaved changes: `window.confirm("Discard unsaved price changes?")`.
- A user without manage here sees the same table read-only, no buttons, no banner.

### 2.3 What the branch user cannot change

Show nothing for item names, sizes or base prices editing here. Under the header, for manage users: `text-xs text-slate-500` "Names, sizes and base prices are shared by all branches and set on the Menu page."

### 2.4 Tax modal

Title "Tax for {item} at {branch}". Checkbox list of this branch's **active** tax profiles (`GET /branches/{b}/tax-profiles`), each "VAT · 18% · Added to price". Max 5 (disable further checkboxes at 5). Save → PUT `tax-profiles`. Empty: "This branch has no active taxes. Add them on Taxes & charges." with link. Unchecking all is allowed (item has no tax here).

## 3. Floors & tables: `/admin/tables`

Spec §5.6–5.7. Simple grid, no drag-and-drop, no coordinates.

### 3.1 Layout

- `PageHeader title="Floors & tables"`, right: `Add table` (primary), `Add floor` (secondary): `tables.manage` at the selected branch only.
- Branch `Select` from `branchesFor('tables.view')` (same hiding rule as §2.1). Checkbox "Show archived".
- Floor tabs: a row of pill buttons styled like the nav links (`rounded-md px-3 py-2 text-sm`, selected `bg-slate-900 text-white`), one per floor in sort order, label "Ground floor (8)". Overflow scrolls horizontally on mobile. Last pill (manage): small `Edit floor` secondary button acting on the selected floor.
- Status filter row under the tabs: "All · Available · Occupied · Reserved · Out of service" (sends `status=`).
- **Table grid** for the selected floor: `grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5`. Each card `rounded-lg border border-slate-200 bg-white p-4`:
  - Code large (`text-lg font-semibold font-mono`), seats under it ("4 seats", `text-sm text-slate-500`).
  - Status badge: Available `green`, Occupied `red`, Reserved `blue`, Out of service `grey`. Archived card: `opacity-60` + `Badge grey "Archived"`.
  - Left border accent by status (`border-l-4` same hue) so the grid scans at a glance.
  - Whole card is a button (manage) → table modal. View-only: not clickable.
- Floor list is unpaginated; tables page at 50: if `meta.total > 50` show the M2 pagination under the grid.

### 3.2 Modals

- **Floor** (Add / Edit): Name (max 60), Sort order. Edit modal footer left: `Archive floor` (danger) / `Restore`.
- **Table** (Add / Edit): Floor (`Select`, non-archived floors; defaults to the selected tab), Code (max 20, letters/numbers/`-`/`_`; show it uppercased as typed, `font-mono`), Seats (1–50), Sort order.
  Edit modal also has a **Status** section: four buttons in a segmented row (selected = primary, others secondary). Clicking one PATCHes `/status` at once and updates the badge; it is separate from `Save`. Note under it: "From M4, orders set Occupied and Available automatically."
  Footer left: `Archive table` / `Restore`.

### 3.3 Empty states

- No floors: card with "No floors yet. Add a floor, then add its tables." + `Add floor` (manage) or "No floors yet." (view).
- Floor with no tables: "No tables on this floor." + `Add table` (manage).
- Filter with no matches: "No tables match this filter."

## 4. States on every page

| State | Show |
|---|---|
| Loading | `Status loading` ("Loading…"). On reload after a save keep the old data visible and disable the Save button instead of blanking the page. |
| Load error | `Status error` with "Try again". |
| Empty list | Page-specific line from above; otherwise `Status empty`. Menu with no categories: "No categories yet. Add a category before adding items." + `Add category` (manage). Category with no items: "No items in this category." + `Add item` (category preselected). |
| Saving | Button text "Saving…" and disabled (M2 `useSubmit`). Toggles disabled while their request runs. |
| Success | Modals close and the list reloads. Bulk price save shows "Prices updated". No toasts library. |
| Field errors | Under the field, via `Field error={fields.x}` (Laravel keys, e.g. `name`, `variants.1.base_price`, `options.0.name`). |
| 403 | `useSubmit` already shows "You do not have permission to do this." On menu pages also switch to read-only (§1.6). |
| 404 (item page) | "This item was not found." + link back to Menu. |
| No branches available (§2, §3) | `Status empty` as TaxPage does. |

Money input errors: the browser `pattern` blocks bad formats; text "Enter an amount like 1250 or 1250.50".

## 5. Rule errors (422 with `code`)

Shown with `FormError` at the top of the modal or card that made the request (archive confirms show it inside the `ConfirmModal`, which stays open). Text from `ruleMessage`:

| Code | When | Message shown |
|---|---|---|
| `category_has_items` | Archive category | "This category still has items. Move or archive its items first." + inside the confirm a link "Show items" (filters the list to that category). |
| `floor_has_tables` | Archive floor | "This floor still has tables. Archive its tables first." |
| `table_in_use` | Archive table | "This table is occupied or reserved. Set it to Available or Out of service first." |
| `parent_archived` | Create under archived category/floor/group; set status on archived table | "This is inside an archived {category / floor / group}. Restore it first." (pick the noun from the page; generic fallback "Its parent is archived. Restore it first.") |
| `last_active_variant` | Turn off the last active size | "An item needs at least one active size. Add or turn on another size first." Toggle reverts. |
| `max_select_exceeds_options` | Save group / turn off an option | "Max choices ({max}) is more than the number of active options ({n}). Lower max choices or add options." Use numbers from the form; if unknown, drop the brackets. |

Prevent the obvious ones before sending, but still handle the 422: disable "Archive" with a tooltip when `item_count > 0` (category) or `table_count > 0` (floor); disable the Active toggle on the only active size; disable Archive table when status is Occupied or Reserved.

## 6. Archive confirm copy

- Category: "Archive {name}? It is hidden from menus. You can restore it later." Button "Archive".
- Item: "Archive {name}? It is hidden from every branch menu." 
- Group: "Archive {name}? It is removed from items that use it until restored."
- Floor / table: "Archive {name}? It is hidden from the floor plan."
Restore needs no confirm.

## 7. Accessibility and responsive

- All icon-only buttons have `aria-label`. Toggles have visible labels (in tables, `sr-only` label "Available: Chicken Kottu Regular").
- Status is never colour-only: badge text always present.
- Tables scroll horizontally on small screens (`overflow-x-auto`, as M2). Table grid drops to 2 columns.
- Focus returns to the triggering button after a modal closes (M2 `Modal` does not; acceptable for M3, don't add).

## 8. Out of scope in the UI

Drag-and-drop ordering (use Sort order numbers), floor canvas, images, Sinhala/Tamil, per-branch modifier prices, tax calculation previews on items.
