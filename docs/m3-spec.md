# M3 Spec: Menu, Floors, Tables

Status: ready to build. Scope: first release (spec §17.1): Sri Lanka, LKR, English UI.
Builds on M2 patterns: `ApiResponse`, `Access` (`authorize`, `authorizeBranch`, `branchIds`), `Audit::created` / `Audit::saveWithTrail`, `permission:` route middleware, `whereUuid`, tenant connection, UUIDv7 ids, `timestampsTz`.

## 1. Decisions

| # | Decision |
|---|---|
| D1 | The menu (categories, items, variants, modifier groups and options) belongs to a **business**. Prices, availability, tax links, floors and tables belong to a **branch**. |
| D2 | Money is LKR `numeric(12,2)`, `>= 0`. JSON returns money as a string with 2 decimals (`"1250.00"`), using a `decimal:2` cast. Requests accept a number or a numeric string, max 2 decimals. |
| D3 | Categories, items, modifier groups, floors and tables are **archived** (`archived_at`), never hard-deleted. Variants and modifier options have `is_active` instead, because orders (M4) will reference them. No `DELETE` endpoints in M3. |
| D4 | `POST .../archive` and `POST .../restore` change `archived_at`. Lists hide archived rows unless `?include_archived=1`. |
| D5 | Categories are one level only (no parent). An item has exactly one category. |
| D6 | Every item has **at least one variant**. A single-price item has one variant named `Regular`. The base price lives on the variant (`base_price`). Creating an item with no `variants` creates `Regular` with the item's `base_price`. |
| D7 | Branch price override is per **variant** (`branch_menu_prices`). No row means: the variant is available at its base price. A row with `price = null` means base price but with that availability. |
| D8 | Modifier options have one business-level `price_delta` (may be 0, never negative). No per-branch modifier prices in M3. |
| D9 | Modifier groups are reusable; an item links to groups through `menu_item_modifier_groups` with a `sort_order`. `min_select`/`max_select` live on the group. |
| D10 | Item tax: `menu_item_tax_profiles(branch_id, menu_item_id, tax_profile_id)`. The tax profile must belong to that branch. No calculation in M3. An item with no links has no tax at that branch. |
| D11 | Table `status` is stored. In M3 staff set it by hand. In M4, orders will set `occupied` and `available`. `out_of_service` tables cannot be seated (M4 rule). |
| D12 | `code` is unique per branch for tables (e.g. `T1`, `P-04`), case-insensitive stored uppercase. Floor `name` is unique per branch among non-archived floors. Category `name` and item `sku` are unique per business. |
| D13 | Archiving a floor needs all its tables archived first (422 `floor_has_tables`). Archiving a category needs no active items in it (422 `category_has_items`). |
| D14 | `sort_order` is an integer, default 0. Lists sort by `sort_order`, then `name`. No drag-and-drop; clients send numbers. |
| D15 | Lists are paginated, 50 per page (`?page=`), and return `meta.total`, `meta.page`, `meta.per_page` like `UserController`. Nested reads (`GET /menu-items/{id}`, `GET /branches/{b}/menu`) are not paginated. |
| D16 | Audit: every create, update, archive, restore, price change, tax link change and table status change is written with `Audit`. `branch_id` on the audit row is the branch for branch data, `null` for business menu data. |
| D18 | (Dax, schema) "Same business" and "same branch" rules are enforced in the database with composite foreign keys. For this, `menu_item_modifier_groups` also stores `business_id` (filled by the server, never sent by clients), and `branch_tax_profiles` gets a unique `(id, branch_id)`. Name uniqueness for categories and floors uses `lower(name)` indexes; table codes have a CHECK that they are uppercase. Two cross-scope rules are left to the app (no migration): (1) `branch_menu_prices`: the variant's item must belong to the branch's business (422); (2) `menu_item_tax_profiles`: the item must belong to the branch's business (404 otherwise) and each tax profile must be an active profile of that branch (422). |
| D17 | New permission module `menu` (codes `menu.*`) and module `tables` (codes `tables.*`). Routes use `module:foundation` like M2 (no new entitlements in M3). |

## 2. Entities

All tables live in the tenant database. All have `id uuid pk`, `created_at`, `updated_at` (timestamptz). FK columns are indexed.

### menu_categories
| Field | Type | Rules |
|---|---|---|
| business_id | uuid fk businesses | required |
| name | varchar(100) | required, unique per business (case-insensitive) |
| description | varchar(255) | nullable |
| sort_order | int | default 0 |
| archived_at | timestamptz | nullable |

### menu_items
| Field | Type | Rules |
|---|---|---|
| business_id | uuid fk businesses | required |
| category_id | uuid fk menu_categories | required, same business |
| name | varchar(150) | required |
| sku | varchar(40) | nullable, `alpha_dash`, unique per business when set |
| description | text | nullable, max 1000 |
| item_type | varchar(20) | `food` \| `beverage` \| `other`, default `food` (CHECK) |
| is_kitchen_item | boolean | default true (KDS routing in M5) |
| sort_order | int | default 0 |
| archived_at | timestamptz | nullable |

### item_variants
| Field | Type | Rules |
|---|---|---|
| menu_item_id | uuid fk menu_items | required |
| name | varchar(60) | required, unique per item (e.g. `Regular`, `Large`) |
| base_price | numeric(12,2) | required, CHECK `>= 0` |
| sort_order | int | default 0 |
| is_active | boolean | default true; an item needs ≥ 1 active variant |

### modifier_groups
| Field | Type | Rules |
|---|---|---|
| business_id | uuid fk businesses | required |
| name | varchar(100) | required, unique per business |
| min_select | smallint | default 0, `>= 0` |
| max_select | smallint | default 1, `>= 1`, `>= min_select` (CHECK) |
| archived_at | timestamptz | nullable |

`min_select = 0` means optional; `min_select >= 1` means required.

### modifier_options
| Field | Type | Rules |
|---|---|---|
| modifier_group_id | uuid fk modifier_groups | required |
| name | varchar(100) | required, unique per group |
| price_delta | numeric(12,2) | default 0, CHECK `>= 0` |
| sort_order | int | default 0 |
| is_active | boolean | default true |

Rule: a group's `max_select` cannot exceed its count of active options (checked on save of group or options; 422 `max_select_exceeds_options`). A group with no options yet is allowed, so options can be added one at a time; once it has any, the rule holds, and deactivating an option below `max_select` is refused.

### menu_item_modifier_groups (pivot)
`menu_item_id`, `modifier_group_id`, `business_id` (see D18), `sort_order int default 0`; primary key (menu_item_id, modifier_group_id). Both must belong to the same business.

### branch_menu_prices
| Field | Type | Rules |
|---|---|---|
| branch_id | uuid fk branches | required |
| item_variant_id | uuid fk item_variants | required; item must belong to the branch's business |
| price | numeric(12,2) | nullable (null = use base_price), CHECK `>= 0` |
| is_available | boolean | default true |

Unique (branch_id, item_variant_id).

### menu_item_tax_profiles (pivot)
`branch_id`, `menu_item_id`, `tax_profile_id` (fk `branch_tax_profiles`); primary key (branch_id, menu_item_id, tax_profile_id). `tax_profile.branch_id` must equal `branch_id`.

### floors
| Field | Type | Rules |
|---|---|---|
| branch_id | uuid fk branches | required |
| name | varchar(60) | required, unique per branch among non-archived (partial unique index) |
| sort_order | int | default 0 |
| archived_at | timestamptz | nullable |

### tables (`dining_tables` as the DB table name, to avoid the reserved word; API name stays `tables`)
| Field | Type | Rules |
|---|---|---|
| branch_id | uuid fk branches | required (denormalised from floor for scoping) |
| floor_id | uuid fk floors | required, same branch |
| code | varchar(20) | required, `alpha_dash`, stored uppercase, unique per branch |
| seats | smallint | required, 1–50 |
| status | varchar(20) | `available` \| `occupied` \| `reserved` \| `out_of_service`, default `available` (CHECK) |
| sort_order | int | default 0 |
| archived_at | timestamptz | nullable |

Only `available` or `out_of_service` tables can be archived (422 `table_in_use`).

### Effective price (read rule)
At branch B, for variant V: `price = branch_menu_prices.price ?? V.base_price`; `is_available = branch row ? row.is_available : true`, and `false` if the item, category or variant is archived/inactive.

## 3. Permissions

Add to `PermissionCatalog::PERMISSIONS`:

```
'menu'   => ['menu.view' => 'See the menu and branch prices', 'menu.manage' => 'Edit the menu, prices and availability'],
'tables' => ['tables.view' => 'See floors and tables', 'tables.manage' => 'Edit floors and tables and set table status'],
```

| Role | menu.view | menu.manage | tables.view | tables.manage |
|---|---|---|---|---|
| Owner | ✓ | ✓ | ✓ | ✓ |
| Manager | ✓ | ✓ | ✓ | ✓ |
| Cashier | ✓ | | ✓ | |
| Kitchen | ✓ | | | |

`tables.manage` covers table status changes too. Cashiers get status change in M4 through orders, not here.

## 4. Scoping rules

- **Business menu data** (categories, items, variants, modifier groups/options):
  - Read: the user holds `menu.view` at tenant scope, at that business, or at any branch of that business. **Not** `Access::allows(user, 'menu.view', business_id)`: with no branch id it only matches tenant- or business-scoped grants, so a branch-scoped cashier would get 403. Implemented in `MenuScope::viewableBusinessIds` from the grants' `business_id`s (branch assignments carry their business). Lists take `business_id` (required if the user can see more than one business; otherwise default to the only one).
  - Write: `Access::authorize(user, 'menu.manage', business_id)`: business or tenant scope only. A branch-scoped manager **cannot** edit the shared menu (403).
  - Child records (variant, option) are resolved through their parent in the URL; a mismatch is 404.
- **Branch data** (prices, availability, tax links, floors, tables): `authorizeBranch(user, 'menu.view'|'menu.manage'|'tables.view'|'tables.manage', branch)`. Branch-scoped managers can edit their own branch.
- Cross-business ids in a body (`category_id`, `modifier_group_ids`, `item_variant_id`, `tax_profile_ids`, `floor_id`) fail validation with 422, never 403/404, and never leak.
- Archived parents: cannot create children under an archived category/floor/group (422 `parent_archived`).

## 5. API contract

Base `/api/v1`, inside the existing `tenant` + `auth:sanctum` + `module:foundation` group. All ids `whereUuid`. Envelope as M2:

```json
{ "success": true, "message": "OK", "data": {...}, "meta": { "request_id": "..." } }
```
Lists add `"total"`, `"page"`, `"per_page"` to `meta`. Errors use `ApiResponse::error` (`validation_failed` 422 with `details` per field; `forbidden` 403; `not_found` 404; rule errors 422 with the codes named above). Successful create = 201 with message `"<Thing> created"`; update = 200 `"<Thing> updated"`.

### 5.1 Menu categories

| Method | Path | Permission |
|---|---|---|
| GET | `/menu-categories?business_id=&include_archived=0&page=` | menu.view |
| POST | `/menu-categories` | menu.manage |
| PATCH | `/menu-categories/{category}` | menu.manage |
| POST | `/menu-categories/{category}/archive` | menu.manage |
| POST | `/menu-categories/{category}/restore` | menu.manage |

POST body (PATCH: same fields, all `sometimes`, no `business_id`):
```json
{ "business_id": "uuid", "name": "Rice & Curry", "description": null, "sort_order": 10 }
```
Validation: `business_id required|uuid|exists`, `name required|string|max:100|unique per business`, `description nullable|string|max:255`, `sort_order integer|between:0,9999`.

Category object:
```json
{ "id": "uuid", "business_id": "uuid", "name": "Rice & Curry", "description": null,
  "sort_order": 10, "item_count": 4, "archived_at": null,
  "created_at": "2026-12-07T12:00:00+05:30", "updated_at": "..." }
```

### 5.2 Menu items

| Method | Path | Permission |
|---|---|---|
| GET | `/menu-items?business_id=&category_id=&search=&include_archived=0&page=` | menu.view |
| GET | `/menu-items/{item}` | menu.view |
| POST | `/menu-items` | menu.manage |
| PATCH | `/menu-items/{item}` | menu.manage |
| POST | `/menu-items/{item}/archive` | menu.manage |
| POST | `/menu-items/{item}/restore` | menu.manage |
| PUT | `/menu-items/{item}/modifier-groups` | menu.manage |

POST body:
```json
{
  "business_id": "uuid",
  "category_id": "uuid",
  "name": "Chicken Kottu",
  "sku": "KOT-CHK",
  "description": "Chopped roti, chicken, egg",
  "item_type": "food",
  "is_kitchen_item": true,
  "sort_order": 0,
  "variants": [
    { "name": "Regular", "base_price": "1250.00", "sort_order": 0 },
    { "name": "Large", "base_price": "1650.00", "sort_order": 1 }
  ],
  "modifier_group_ids": ["uuid"]
}
```
Validation: `category_id required|uuid` in same business and not archived; `name required|max:150`; `sku nullable|alpha_dash|max:40|unique per business`; `item_type in:food,beverage,other`; `variants sometimes|array|min:1|max:20`, `variants.*.name required|max:60|distinct`, `variants.*.base_price required|numeric|min:0|max:9999999999.99|decimal:0,2`; if `variants` is absent then `base_price` is required and a `Regular` variant is created (D6); `modifier_group_ids array|max:20`, each `uuid|distinct`, same business, not archived. Whole create is one transaction.

PATCH: item fields only (`category_id, name, sku, description, item_type, is_kitchen_item, sort_order`), all `sometimes`. Variants change through §5.3.

PUT modifier-groups (replaces the full list; order = position):
```json
{ "modifier_group_ids": ["uuid-a", "uuid-b"] }
```

Item object (list rows omit `modifier_groups`; `GET /menu-items/{item}` includes them):
```json
{
  "id": "uuid", "business_id": "uuid", "category_id": "uuid", "category_name": "Kottu",
  "name": "Chicken Kottu", "sku": "KOT-CHK", "description": "...", "item_type": "food",
  "is_kitchen_item": true, "sort_order": 0, "archived_at": null,
  "variants": [
    { "id": "uuid", "name": "Regular", "base_price": "1250.00", "sort_order": 0, "is_active": true }
  ],
  "modifier_groups": [
    { "id": "uuid", "name": "Spice level", "min_select": 1, "max_select": 1, "sort_order": 0,
      "options": [ { "id": "uuid", "name": "Mild", "price_delta": "0.00", "sort_order": 0, "is_active": true } ] }
  ],
  "created_at": "...", "updated_at": "..."
}
```

### 5.3 Variants

| Method | Path | Permission |
|---|---|---|
| POST | `/menu-items/{item}/variants` | menu.manage |
| PATCH | `/menu-items/{item}/variants/{variant}` | menu.manage |

Body: `{ "name": "Large", "base_price": "1650.00", "sort_order": 1, "is_active": true }` (PATCH all `sometimes`). Deactivating the last active variant → 422 `last_active_variant`. Returns the variant object.

### 5.4 Modifier groups and options

| Method | Path | Permission |
|---|---|---|
| GET | `/modifier-groups?business_id=&include_archived=0&page=` | menu.view |
| GET | `/modifier-groups/{group}` | menu.view |
| POST | `/modifier-groups` | menu.manage |
| PATCH | `/modifier-groups/{group}` | menu.manage |
| POST | `/modifier-groups/{group}/archive` | menu.manage |
| POST | `/modifier-groups/{group}/restore` | menu.manage |
| POST | `/modifier-groups/{group}/options` | menu.manage |
| PATCH | `/modifier-groups/{group}/options/{option}` | menu.manage |

Group POST:
```json
{ "business_id": "uuid", "name": "Extras", "min_select": 0, "max_select": 3,
  "options": [ { "name": "Extra cheese", "price_delta": "200.00", "sort_order": 0 } ] }
```
Validation: `name required|max:100|unique per business`; `min_select integer|between:0,20`; `max_select integer|between:1,20|gte:min_select`; `options sometimes|array|max:50`, `options.*.name required|max:100|distinct`, `options.*.price_delta numeric|min:0|decimal:0,2`. Then the `max_select_exceeds_options` rule (§2).

Option body: `{ "name": "...", "price_delta": "0.00", "sort_order": 0, "is_active": true }`.

Group object = the `modifier_groups[]` element in §5.2 plus `business_id`, `archived_at`, `item_count`, timestamps. Archiving a group removes nothing; archived groups are left out of item reads and the branch menu.

### 5.5 Branch menu: prices, availability, tax

| Method | Path | Permission |
|---|---|---|
| GET | `/branches/{branch}/menu?category_id=&available_only=0` | menu.view (branch) |
| PUT | `/branches/{branch}/menu-prices` | menu.manage (branch) |
| PUT | `/branches/{branch}/menu-items/{item}/tax-profiles` | menu.manage (branch) |

`GET /branches/{branch}/menu`: the full sellable menu for that branch (not paginated), non-archived only, effective prices applied. This is what POS reads in M4.
```json
{
  "branch_id": "uuid", "currency": "LKR",
  "categories": [
    { "id": "uuid", "name": "Kottu", "sort_order": 0,
      "items": [
        { "id": "uuid", "name": "Chicken Kottu", "item_type": "food", "is_kitchen_item": true,
          "tax_profile_ids": ["uuid"],
          "variants": [
            { "id": "uuid", "name": "Regular", "base_price": "1250.00", "price": "1300.00",
              "is_overridden": true, "is_available": true }
          ],
          "modifier_groups": [ "…same shape as §5.2…" ] }
      ] }
  ]
}
```

`PUT /branches/{branch}/menu-prices` upserts rows (bulk, up to 500, one transaction):
```json
{ "prices": [
  { "item_variant_id": "uuid", "price": "1300.00", "is_available": true },
  { "item_variant_id": "uuid", "price": null, "is_available": false }
] }
```
Validation: `prices required|array|min:1|max:500`; `prices.*.item_variant_id required|uuid|distinct`, variant of an item in the branch's business; `prices.*.price present|nullable|numeric|min:0|decimal:0,2`; `prices.*.is_available required|boolean`. To drop an override send `price: null, is_available: true` (the row is deleted). Response: `data` = the updated rows `[{ "item_variant_id", "price", "is_available", "updated_at" }]`, message `"Prices updated"`. Each changed row writes one audit entry with old/new.

`PUT .../tax-profiles` replaces the item's links at that branch:
```json
{ "tax_profile_ids": ["uuid"] }
```
Validation: `array|max:5`, each `uuid|distinct`, exists in `branch_tax_profiles` with this `branch_id` and `is_active = true`. Response: `{ "menu_item_id", "branch_id", "tax_profile_ids": [...] }`.

### 5.6 Floors

| Method | Path | Permission |
|---|---|---|
| GET | `/branches/{branch}/floors?include_archived=0` | tables.view |
| POST | `/branches/{branch}/floors` | tables.manage |
| PATCH | `/branches/{branch}/floors/{floor}` | tables.manage |
| POST | `/branches/{branch}/floors/{floor}/archive` | tables.manage |
| POST | `/branches/{branch}/floors/{floor}/restore` | tables.manage |

Body: `{ "name": "Ground floor", "sort_order": 0 }`. `name required|max:60|unique per branch (non-archived)`. Floor list is not paginated (a branch has few floors); `meta.total` still set.
Floor object: `{ "id", "branch_id", "name", "sort_order", "table_count", "archived_at", "created_at", "updated_at" }`.

### 5.7 Tables

| Method | Path | Permission |
|---|---|---|
| GET | `/branches/{branch}/tables?floor_id=&status=&include_archived=0&page=` | tables.view |
| POST | `/branches/{branch}/tables` | tables.manage |
| PATCH | `/branches/{branch}/tables/{table}` | tables.manage |
| PATCH | `/branches/{branch}/tables/{table}/status` | tables.manage |
| POST | `/branches/{branch}/tables/{table}/archive` | tables.manage |
| POST | `/branches/{branch}/tables/{table}/restore` | tables.manage |

POST body:
```json
{ "floor_id": "uuid", "code": "T1", "seats": 4, "sort_order": 0 }
```
Validation: `floor_id required|uuid`, floor of this branch, not archived; `code required|alpha_dash|max:20|unique per branch (case-insensitive)`; `seats required|integer|between:1,50`; `sort_order integer|between:0,9999`. PATCH: same, all `sometimes`; `status` is not accepted here.

Status body: `{ "status": "out_of_service" }`, `required|in:available,occupied,reserved,out_of_service`. Cannot set status on an archived table (422 `parent_archived`). Audited.

Table object:
```json
{ "id": "uuid", "branch_id": "uuid", "floor_id": "uuid", "floor_name": "Ground floor",
  "code": "T1", "seats": 4, "status": "available", "sort_order": 0, "archived_at": null,
  "created_at": "...", "updated_at": "..." }
```

## 6. Tests required (minimum)

1. Branch-scoped manager: can set prices/tables on own branch; 403 on another branch; 403 on `POST /menu-items`.
2. Cashier: can `GET /branches/{b}/menu`; 403 on any write.
3. Tenant A token cannot read tenant B menu (reuse M2 test).
4. Item with no `variants` gets one `Regular` variant; money comes back as `"1250.00"` strings.
5. Effective price: override wins; `price: null` keeps base; `is_available: false` hides with `available_only=1`.
6. Cross-business `category_id` / `modifier_group_ids` / `item_variant_id`, and another branch's `tax_profile_id` → 422.
7. `max_select < min_select`, `max_select` above active option count, last active variant → 422.
8. Archive rules: category with items, floor with tables, occupied table → 422; archived rows hidden by default.
9. Every write produces an audit row.

## 7. Out of scope (M3)

Menu images, QR/online menus, drag-and-drop floor canvas or table coordinates, combos/set menus, time-based menus, per-branch modifier prices, recipes/stock links (M7), tax calculation (M4), reservations, table merge/split (M4 at earliest), Sinhala/Tamil names.
