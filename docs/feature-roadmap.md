# Universal RMS: Feature Roadmap

Source: *Universal RMS Marketing Team Project Brief* v1.0 (8 Dec 2026), §4 "Complete Planned Feature Catalogue" (A–T),
compared with the code at commit `480c73c`. M0–M9 (first release base) is listed done below; M10 onwards was the missing list. Order = build order.
**S. Mobile is last**: it starts only after the first public release.

Legend: `[ ]` not built · `[x]` done · `[~]` partly built (note says what exists)

---

## M0–M9: First release base (done)

### M0–M1. Skeleton & control plane (`00d158c`)
- [x] Laravel + React/Vite project skeleton, Windows native dev setup
- [x] Control-plane database (tenants, plans, platform users)
- [x] Tenant provisioning: one PostgreSQL database per tenant, encrypted DB credentials
- [x] Tenant resolution by `X-Tenant` header or verified domain
- [x] `rms:tenant:*` commands (create, owner, migrate, provision, status)

### M2. Auth, users, business (`0abf5ab`, `6b09f6c`)
- [x] Sign-in with Sanctum, sessions/tokens
- [x] Users, roles and permission catalogue, branch-scoped access (L2)
- [x] Business profile and branches
- [x] Tax setup (VAT / SSCL)
- [x] Audit log with branch scoping

### M3. Menu & tables (`a1aa8fd`)
- [x] Categories, menu items, modifiers
- [x] Branch prices and branch availability
- [x] Floors and tables

### M4. POS & billing (`c1fd9e6`)
- [x] POS orders (dine-in) with lines and modifiers
- [x] Bills with tax, decimal money
- [x] Split payments (cash / card / other)
- [x] Refunds
- [x] Receipts

### M5. Kitchen display (`86221f6`)
- [x] Kitchen stations and item routing
- [x] KDS screen with ticket status flow
- [x] Realtime updates over Reverb

### M6. Offline POS (`64e90a8`, `eb726f2`)
- [x] PWA install, works offline
- [x] IndexedDB order queue
- [x] Sync API with conflict handling
- [x] Sync security hardening, QA tests

### M7. Inventory (`956dda7`)
- [x] Stock items
- [x] Stock deduction on payment, restock on refund
- [x] Stock adjustments
- [x] Low-stock alerts
- [x] Offline "Dismiss" for queued orders

### M8. Customers, reports, platform admin (`04682af`, `b69582a`)
- [x] Customer records, anonymise (business-wide roles only)
- [x] Sales reports and export
- [x] Dashboard
- [x] Platform admin (tenants, plans) API + UI

### M9. Operations & security (`55a8abd`, `480c73c`)
- [x] Backup and restore
- [x] Platform admin 2FA
- [x] Docker / Nginx deploy files
- [x] Load test
- [x] Security review
- [x] Report range limits (366 days)

---

## M10: Professional pack (POS, tables, QR ordering)

### B. POS & billing (gaps)
- [x] Cash drawer & shift management: open shift, opening balance, cash in/out, close shift
- [x] Cash-up report (expected vs counted, per cashier, per payment method)
- [x] Hold / resume order (park bill)
- [x] Table transfer (move an order to another table)
- [x] Table merge / unmerge (one bill for several tables)
- [x] Split bill by item / by seat / equal split (in addition to split payment)
- [x] Pickup and delivery order types in POS (besides dine-in / takeaway)
- [x] Promotions / promotional pricing (time-based, item-based)

### C. Tables, floor & service (gaps)
- [x] Visual floor plan editor (drag tables, shapes, sections)
- [~] Table sections and capacities shown on the plan (capacity on plan; sections = floors)
- [~] Statuses: reserved, cleaning (reserved exists; cleaning not built)
- [~] Combine / split tables for group dining (table merge / unmerge in M10a; not drawn on plan)
- [x] Waiter assignment to tables / sections
- [x] Waiter call, bill request, service requests (from QR or staff)

### D. QR table ordering (all)
- [x] Secure QR token per table; generate, assign, deactivate, replace, print
- [x] Public mobile menu (no app, no login), photos, descriptions, variants, add-ons
- [x] Cart, quantities, notes, submit order
- [x] Table session: several orders from one table, add items to active session
- [x] Orders route to POS and KDS stations (staff approval option)
- [x] Customer order-status tracking page
- [x] Pay at counter / pay at table (online payment comes with R)
- [x] Request waiter, request bill, feedback
- [x] Branch menu, tax, currency respected; language setting (English first)
- [x] Rate limiting / abuse protection on public routes (security design first)

### E. KDS (gaps)
- [x] Hold / recall / prioritise tickets with permissions
- [x] Preparation-time tracking and delay alerts
- [x] "Order ready" notification to front-of-house / waiter
- [x] Kitchen printer (KOT) as alternative/companion to screens

### F. Menu (gaps)
- [~] Menus per meal period / channel / service type (M10d: per-item POS/QR channels; meal periods via item schedules; no separate menu objects or service-type menus)
- [x] Scheduled availability (time of day, days of week)
- [~] Quick sold-out toggle (86) from POS/KDS (branch availability in admin; no POS/KDS button)
- [x] Combos / item combinations
- [x] Menu import / export (CSV/Excel) and bulk editing
- [x] Item images upload

---

## M11: Business pack (recipes, purchasing, inventory+)

### K. Recipes, food costing & production (all)
- [x] Recipe / bill of materials per menu item and variant
- [x] Ingredient quantity, unit, yield, preparation loss
- [x] Food cost and gross margin per item
- [~] Recipe versioning, ingredient substitution (versioning done; substitution not built)
- [x] Production planning and prep records
- [x] Theoretical vs actual usage analysis

### J. Inventory (gaps)
- [x] Item types: ingredient, raw material, packaging, finished product
- [x] Multiple stores / locations per branch
- [x] Stock transfers between branches / stores
- [x] Wastage records
- [x] Stock counts (stock take) with variance
- [x] Reorder thresholds and reorder suggestions
- [x] Batch, expiry, unit-of-measure conversion
- [x] Deduction via recipes (replaces direct item→stock link)
- [~] Inventory valuation (FIFO / average cost) and movement reports (average cost + movement reports done; FIFO out of scope)

### L. Suppliers & purchasing (all)
- [x] Supplier profiles, contacts, payment terms
- [x] Purchase requests and purchase orders
- [x] Approval workflow (branch-level)
- [x] Goods received note (GRN) → stock in
- [x] Supplier invoice records
- [~] Purchase cost history, supplier comparison (cost history done; side-by-side comparison not built)
- [x] Supplier returns, purchase status tracking

---

## M12: Customers, staff, finance

### M. Customers & loyalty (gaps)
- [x] Profiles, order history, anonymise exist
- [x] Consent fields and opt-out handling (M12a)
- [x] Customer preferences / notes (M12a)
- [x] Loyalty points, rewards, tiers, redemption rules (M12a, POS redemption)
- [x] Feedback and service recovery records (M12a)
- [~] Segments and promotional campaigns (segments + CSV export; sending campaigns needs R)

### N. Staff & HR (gaps)
- [x] Users, roles, permissions, login history exist
- [x] Employee profile (job role, branch assignment, contact) (M12b)
- [x] Shift schedules (rota) (M12b)
- [x] Attendance / clock in-out, timesheets (M12b, PIN clock with lockout)
- [x] Cashier shift records (links to M10 shifts) (M12b)
- [x] Staff performance reports (M12b)
- [~] Payroll / HR export or integration (payroll CSV done; no HR integration)

### O. Finance, accounting & cash (all)
- [x] Payment reconciliation (per method, per day) (M12c)
- [x] Expenses and petty cash / cash movements (M12c)
- [x] Tax summaries (VAT, SSCL) for filing (M12c)
- [x] Accounting export (CSV) and account mapping (M12c)
- [x] Period summaries (day close, month close) (M12c, with reopen)
- [ ] Accounting platform connectors (e.g. QuickBooks, Xero) via R

---

## M13: Channels (online ordering, kiosk, reservations)

### G. Online ordering & delivery (all) (`2f26b38`, `6bd24f7`)
- [x] Public online menu and ordering site per branch
- [x] Pickup, takeaway, delivery order types
- [x] Accept → prepare → dispatch → complete workflow (with riders)
- [x] Delivery zones, delivery charge, minimum order
- [x] Customer contact and delivery instructions
- [ ] Third-party delivery connectors (PickMe Food, Uber Eats) via R (open, under R)

### H. Self-service kiosk (all) (`963e9d0`, `509d3c0`, `19d534e`)
- [x] Kiosk ordering UI (touch screen, full-screen mode)
- [x] Browse, customise, cart, submit
- [ ] Payment terminal integration (via R; open, under R)
- [~] Order number / receipt output, KDS routing (order number on screen + KDS routing; no printed receipt)
- [x] Kiosk-specific menu and availability

### I. Reservations & waitlist (all)
- [x] Create, edit, cancel, confirm reservations (M13a)
- [x] Guest count, date/time, contact, special requests (M13a)
- [x] Table allocation and reservation status (links to C) (M13a)
- [x] Waitlist queue with estimated wait (M13a)
- [x] Reservation history, customer notes (M13a)

---

## M14: Integrations, analytics, hotel

### R. Integrations & notifications (all)
- [ ] Payment gateways (Sri Lanka first: PayHere, card terminals)
- [ ] Email, SMS (local SMS gateway), push, in-app notifications
- [ ] Peripherals: receipt printers, cash drawer kick, barcode scanner
- [ ] Public API with API keys, per-plan limits
- [ ] Outgoing webhooks
- [ ] Integration health, logs and failure alerts

### Q. Reports & analytics (gaps)
- [~] Sales reports, dashboard, export exist
- [ ] Sales by channel; peak-hour report; average order value trend
- [x] Inventory, wastage, purchasing, food-cost reports (M11)
- [x] Staff / cashier performance reports (M12b)
- [ ] Multi-branch comparison, consolidated dashboard
- [ ] AI summaries, trends, anomaly flags (labelled as estimates)
- [ ] Forecasts (labelled as estimates)

### P. Hotel & room service (all)
- [ ] Room-service order type, room / guest reference
- [ ] Post charges to guest folio via PMS connector
- [ ] Validate room / guest status through PMS
- [ ] Bar and other F&B outlets as service areas

### A / T. Platform (small gaps)
- [ ] Operating hours in business profile
- [ ] Subscription administration (plans, add-ons, billing) in platform admin
- [ ] Customer data export and offboarding
- [ ] Self-hosted update procedure / installer
- [ ] Monitoring and health dashboard

---

## Post-release (last)

### S. Mobile & native apps
- [~] Responsive web and offline PWA exist
- [ ] Owner / manager mobile app (orders, status, notifications, reports)
- [ ] Waiter mobile app (orders, table service, waiter calls)
- [ ] Optional native customer ordering app
- [ ] Push notifications on mobile
- [ ] Per-role, per-device feature availability

---

## Rules
- One milestone at a time: write `docs/m<N>-spec.md` first, then code, tests pass, commit.
- Each milestone updates the release-status matrix given to marketing.
- New permissions go in `Core/Authorization/PermissionCatalog`; new modules get a licence code.
