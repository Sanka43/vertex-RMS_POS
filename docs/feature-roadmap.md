# Universal RMS: Feature Roadmap (after M9)

Source: *Universal RMS Marketing Team Project Brief* v1.0 (8 Dec 2026), §4 "Complete Planned Feature Catalogue" (A–T),
compared with the code at commit `480c73c`. This file lists **only what is still missing**. Order = build order.
**S. Mobile is last**: it starts only after the first public release.

Legend: `[ ]` not built · `[x]` done · `[~]` partly built (note says what exists)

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
- [~] Profiles, order history, anonymise exist
- [ ] Consent fields and opt-out handling
- [ ] Customer preferences / notes
- [ ] Loyalty points, rewards, tiers, redemption rules
- [ ] Feedback and service recovery records
- [ ] Segments and promotional campaigns

### N. Staff & HR (gaps)
- [~] Users, roles, permissions, login history exist
- [ ] Employee profile (job role, branch assignment, contact)
- [ ] Shift schedules (rota)
- [ ] Attendance / clock in-out, timesheets
- [ ] Cashier shift records (links to M10 shifts)
- [ ] Staff performance reports
- [ ] Payroll / HR export or integration

### O. Finance, accounting & cash (all)
- [ ] Payment reconciliation (per method, per day)
- [ ] Expenses and petty cash / cash movements
- [ ] Tax summaries (VAT, SSCL) for filing
- [ ] Accounting export (CSV) and account mapping
- [ ] Period summaries (day close, month close)
- [ ] Accounting platform connectors (e.g. QuickBooks, Xero) via R

---

## M13: Channels (online ordering, kiosk, reservations)

### G. Online ordering & delivery (all)
- [ ] Public online menu and ordering site per branch
- [ ] Pickup, takeaway, delivery order types
- [ ] Accept → prepare → dispatch → complete workflow
- [ ] Delivery zones, delivery charge, minimum order
- [ ] Customer contact and delivery instructions
- [ ] Third-party delivery connectors (PickMe Food, Uber Eats) via R

### H. Self-service kiosk (all)
- [ ] Kiosk ordering UI (touch screen, full-screen mode)
- [ ] Browse, customise, cart, submit
- [ ] Payment terminal integration (via R)
- [ ] Order number / receipt output, KDS routing
- [ ] Kiosk-specific menu and availability

### I. Reservations & waitlist (all)
- [ ] Create, edit, cancel, confirm reservations
- [ ] Guest count, date/time, contact, special requests
- [ ] Table allocation and reservation status (links to C)
- [ ] Waitlist queue with estimated wait
- [ ] Reservation history, customer notes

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
- [ ] Inventory, wastage, purchasing, food-cost reports
- [ ] Staff / cashier performance reports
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
