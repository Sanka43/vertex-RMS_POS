UNIVERSAL RMS
Complete Product, Technical Architecture
& Database Design Specification
A reusable Restaurant Management System for independent restaurants,
restaurant groups, cafés, hotels and food-service businesses
Version 1.0  |  7 December 2026
# Document purpose
This document consolidates the Universal RMS product scope, architecture decisions, database design, offline POS approach, deployment models, security requirements, APIs, implementation structure, operations and development roadmap. It is intended to serve as the primary engineering reference for product planning and implementation.
The specification is a production-oriented baseline. Before commercial release, the team must convert the logical schema into reviewed migrations, define exact transaction boundaries, complete API contracts, test concurrency and tenant isolation, and validate applicable tax, privacy and payment requirements.
# Table of contents
1. Product vision and business scope
2. Final architecture decisions
3. Product modules and functional scope
4. System architecture and technology stack
5. Multi-tenant model and control plane
6. Tenant database design (17 domains)
7. Relationships and data integrity
8. Offline POS and synchronization
9. Module licensing and dependencies
10. Deployment architecture
11. API architecture
12. Security and privacy
13. Codebase structure and engineering standards
14. Provisioning and migrations
15. Monitoring, backups and disaster recovery
16. Testing strategy
17. Implementation roadmap
18. Production readiness checklist
19. Important design decisions and open items
# 1. Product vision and business scope
Universal RMS is a configurable restaurant and food-service management platform designed to serve different business sizes and operating models through one product. It must support a small café, a standalone restaurant, a multi-branch restaurant group, a hotel restaurant, and larger hospitality operators without requiring a separate codebase for each customer.
## 1.1 Target business types
Independent restaurants and cafés
Quick-service restaurants and takeaway outlets
Fine-dining and table-service restaurants
Food courts and multi-outlet operators
Hotel restaurants and room-service operations
Restaurant groups with multiple brands and branches
Businesses offering dine-in, takeaway, delivery and online ordering
## 1.2 Business model
The product supports both SaaS subscriptions and self-hosted customer installations. Revenue can come from subscription plans, individually licensed modules, setup and migration services, support agreements and enterprise deployment arrangements.
## 1.3 Supported client applications
| Application | Primary users and purpose |
| Web management dashboard | Owners, administrators, managers, accountants and supervisors |
| POS application | Cashiers and front-of-house staff, including offline operation |
| Kitchen Display System (KDS) | Kitchen teams and preparation stations |
| Customer mobile/web ordering | Customers placing orders, viewing menus and tracking orders |
| QR ordering | Dine-in customers ordering from a table using a QR code |
| Self-service kiosk | Walk-in customers placing and paying for counter orders |
| Staff/manager mobile app | Managers and staff performing approved operational tasks |
| Platform administration | RMS operator managing tenants, plans, modules, provisioning and support |
# 2. Final architecture decisions
| Decision | Final choice | Implication |
| Tenant database strategy | Isolated database per tenant | Each customer organization has its own operational PostgreSQL database. |
| Deployment | Hybrid: SaaS + self-hosted | Same product codebase supports centrally hosted and customer-owned deployments. |
| Module activation | Both subscription bundles and individually selected modules | Entitlements are calculated from plans, add-ons, dependencies and tenant status. |
| Application architecture | Modular monolith initially | Domain boundaries are enforced inside one deployable backend. |
| Backend | Laravel | REST API, business workflows, queues, authentication and integrations. |
| Web frontend | React + TypeScript | Management dashboard, POS and web ordering interfaces. |
| Mobile | Flutter | Customer and staff-facing mobile applications. |
| Database | PostgreSQL | Transactional data, constraints, JSONB configuration and reporting foundations. |
| Cache/queues | Redis + Laravel Queue | Caching, asynchronous jobs and event processing. |
| Real-time | Laravel Reverb or compatible WebSocket service | Kitchen updates, order status and live dashboards. |
## 2.1 Tenant hierarchy
RMS Platform
├── Tenant A (Restaurant Company)
│   ├── Business A
│   │   ├── Branch 01
│   │   ├── Branch 02
│   │   └── Branch 03
│   └── Business B
│       ├── Branch 01
│       └── Branch 02
├── Tenant B (Hotel Group)
│   └── Business A
│       ├── Hotel Restaurant
│       ├── Cafe
│       └── Rooftop Restaurant
└── Tenant C (Independent Cafe)
    └── Business A
        └── Branch 01
A tenant represents the customer organization and is the isolation boundary. A tenant may own one or more businesses. Each business may operate multiple branches. A tenant database can initially run on a shared PostgreSQL cluster while remaining logically and credential-isolated. Large enterprise tenants can later be moved to dedicated database clusters.
## 2.2 Important boundary
The central control plane stores platform-level records only. Restaurant operational data, customer details, orders, payments, inventory and financial transactions remain inside the relevant tenant database. Avoid copying detailed tenant transactions into the control plane.
# 3. Product modules and functional scope
| Module | Functional scope |
| Platform and tenant administration | Tenant registration, provisioning, tenant status, domains, deployment registration, platform operators, support tickets, usage metrics and platform announcements. |
| Business and branch management | Business profiles, legal details, branches, operating hours, time zones, currencies, languages, tax profiles and branch settings. |
| Identity and access control | Users, employees, roles, permissions, branch access, sessions, devices, two-factor settings and login history. |
| Food and menu management | Categories, translated item names, variants, modifiers, branch prices, menu schedules, allergens, dietary tags and availability. |
| Floor, table and room management | Floors, dining areas, table layouts, table combinations, QR codes, private dining rooms and restaurant room-service accounts. |
| Reservations and waitlists | Table/room bookings, guest counts, deposits, booking status, waitlists, notifications and conflict prevention. |
| POS and order management | Dine-in, takeaway, delivery, counter and room-service orders; bills; split/partial payments; discounts; taxes; service charges; cancellations and refunds. |
| Kitchen Display System | Kitchen stations, device registration, ticket routing, preparation status, priority, item-level events and kitchen performance. |
| Inventory and stock | Stock locations, items, units, conversions, batches, expiry, stock balances, movements, adjustments, transfers, counts and wastage. |
| Recipes and food costing | Recipe versions, ingredient quantities, sub-recipes, yields, wastage, cost snapshots and menu item cost history. |
| Suppliers and purchasing | Supplier records, purchase orders, goods receipts, supplier invoices, supplier payments and supplier returns. |
| Customers, loyalty and marketing | Customer profiles, addresses, preferences, loyalty memberships, tiers, points ledger, cards, rewards, coupons, promotions, segments and campaigns. |
| Online ordering, QR and kiosk | Online store, QR sessions, kiosks, ordering channels, delivery zones, pickup settings, delivery assignments and tracking. |
| HR and employee management | Departments, positions, contracts, documents, branch assignments, shifts, attendance, leave and payroll records. |
| Finance and accounting | Chart of accounts, periods, journal entries, expenses, cash/bank accounts, reconciliations, tax transactions and period closures. |
| Integrations and notifications | Payment gateways, accounting systems, hotel PMS, external references, webhooks, sync jobs, notification templates and delivery logs. |
| Offline sync and system operations | Registered devices, local event queues, idempotency, conflict resolution, audit logs, outbox events, exports and scheduled tasks. |
| Analytics and AI | Daily sales, item sales, stock snapshots, customer metrics, branch KPIs, forecasts, recommendations and controlled AI conversations. |
# 4. System architecture and technology stack
## 4.1 Logical architecture
CLIENTS
  Web dashboard | POS/PWA | Flutter apps | QR web | Kiosk | KDS
                         |
                 API / Application Gateway
       TLS | Authentication | Rate limiting | Validation
                         |
                 Laravel Application
       Core: Tenant resolver | Identity | Authorization
       Domains: POS | Orders | Menu | Stock | Kitchen
               Customers | Loyalty | Finance | Analytics
               Integrations | Reservations | HR
                         |
       +-----------------+------------------+
       |                 |                  |
 Control Plane DB   Tenant PostgreSQL    Redis / Queues
       |                 |                  |
 Tenant registry    Operational data   Jobs / Cache / Events
                         |
             Object storage / Integrations
## 4.2 Technology baseline
| Layer | Recommended technology | Notes |
| Backend | Laravel 12+ / PHP 8.3+ | Pin a supported version and verify dependencies before production. |
| Web | React + TypeScript | Management dashboard, POS and browser-based ordering. |
| UI styling | Tailwind CSS | Shared design system and reusable components. |
| Mobile | Flutter | Customer, manager and staff applications. |
| Database | PostgreSQL 17+ | Confirm hosting and extension compatibility. |
| Cache | Redis | Cache, rate limits and queue coordination. |
| Background jobs | Laravel Queue | Separate queues by workload and priority. |
| Real-time | Laravel Reverb / WebSockets | Kitchen and order status updates. |
| Offline storage | IndexedDB for web; SQLite for native | Local data and synchronization queue. |
| Object storage | S3-compatible storage | Images, documents, exports and backups. |
| Web server | Nginx | TLS termination/reverse proxy and static assets. |
| Containers | Docker / Docker Compose | Repeatable SaaS and self-hosted environments. |
| Monitoring | OpenTelemetry-compatible stack | Logs, metrics, traces and alerting. |
| CI/CD | GitHub Actions | Automated checks, tests and controlled deployment. |
## 4.3 Why modular monolith first
Start with one Laravel application divided into clear business domains. Keep controllers thin and place rules in application services/actions. Use domain events and queues for asynchronous work. This keeps deployment and transactions manageable. Extract a high-load domain into a separate service only when real operational needs justify it.
# 5. Multi-tenant model and control plane
## 5.1 Control plane database
Database name: rms_control. It stores platform users, tenants, tenant domains, database connection metadata, provisioning jobs, plans, subscriptions, modules, licenses, invoices, usage metrics, support and backup records.
## 5.1.1 Platform administration
Platform operator identity and permissions.
| Table | Key columns / purpose |
| platform_users | id, name, email, password_hash, status |
| platform_roles | id, name, description |
| platform_permissions | id, name, description |
| platform_role_permissions | role_id, permission_id |
| platform_user_roles | user_id, role_id |
| platform_audit_logs | user_id, action, entity_type, entity_id, metadata, created_at |
## 5.1.2 Tenant management
Tenant registration and isolated database connection registry.
| Table | Key columns / purpose |
| tenants | id, tenant_code, name, slug, status, deployment_type, created_at |
| tenant_domains | tenant_id, domain, is_primary, verified_at |
| tenant_database_connections | tenant_id, driver, host, port, database_name, encrypted credentials, ssl_mode |
| tenant_provisioning_jobs | tenant_id, status, step, error_message, completed_at |
| tenant_settings | tenant_id, setting_key, setting_value |
| tenant_status_history | tenant_id, old_status, new_status, reason, changed_by |
## 5.1.3 Subscription and licensing
Plan entitlements and individually purchased modules.
| Table | Key columns / purpose |
| subscription_plans | id, name, code, billing_cycle, base_price, currency, status |
| plan_modules | plan_id, module_id, included |
| plan_limits | plan_id, limit_key, limit_value |
| tenant_subscriptions | tenant_id, plan_id, status, start_date, end_date, trial_ends_at |
| subscription_invoices | tenant_id, subscription_id, invoice_number, amount, currency, status |
| subscription_payments | invoice_id, provider, transaction_reference, amount, status |
| subscription_events | subscription_id, event_type, metadata, created_at |
| platform_modules | id, code, name, description, version, status |
| module_dependencies | module_id, required_module_id |
| tenant_module_licenses | tenant_id, module_id, status, starts_at, expires_at |
| tenant_module_settings | tenant_id, module_id, setting_key, setting_value |
| tenant_licenses | tenant_id, license_key_hash, license_type, issued_at, expires_at, status |
| license_activations | license_id, installation_id, activated_at, last_seen_at |
## 5.1.4 Platform operations
Operational support, usage and platform backup metadata.
| Table | Key columns / purpose |
| platform_announcements | title, content, status, published_at |
| support_tickets | tenant_id, subject, priority, status, assigned_to |
| tenant_usage_metrics | tenant_id, metric_key, metric_value, recorded_at |
| platform_webhooks | tenant_id, event_name, endpoint, status |
| platform_backup_records | tenant_id, backup_location, size_bytes, status, created_at |
Protect tenant database credentials with encryption backed by a managed key or secure secret store. Never return credentials to clients or write them to application logs. Apply least-privilege database roles.
# 6. Tenant database design
Database template: rms_tenant_template. Every tenant database is created from the same versioned migration set. The following 17 domains define the logical schema and core table responsibilities. Column lists are representative key fields. Detailed migrations must add exact SQL types, nullability, defaults, foreign keys, indexes, constraints and retention rules.
## 6.1 Common schema standards
| Element | Standard |
| Primary keys | UUIDv7 |
| Foreign keys | UUID, with explicit tenant/business/branch consistency constraints |
| Money | NUMERIC(19,4), plus ISO 4217 currency code |
| Quantity | NUMERIC(18,6) |
| Percentage | NUMERIC(9,4) |
| Date/time | TIMESTAMPTZ, stored in UTC |
| Flexible settings | JSONB only where schema flexibility is appropriate |
| Audit columns | created_at, updated_at; created_by/updated_by where needed |
| Soft delete | Only for suitable master data; not for posted financial or stock ledgers |
| Currency and country | ISO 4217 and ISO 3166-1 codes |
| Language | BCP 47 language tags |
id UUID PRIMARY KEY,
created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
## 6.2 Domain 01 — Organization and business
Defines tenant-owned businesses, branches and their operating configuration.
| Table | Key columns / purpose |
| businesses | name, legal_name, business_code, registration_number, country_code, base_currency, timezone, status |
| business_settings | business_id, setting_key, setting_value |
| branches | business_id, branch_code, name, address, phone, email, timezone, currency, status |
| branch_settings | branch_id, setting_key, setting_value |
| branch_operating_hours | branch_id, day_of_week, open_time, close_time, is_closed |
| business_tax_profiles | business_id, tax_name, tax_number, registration_status |
| branch_tax_profiles | branch_id, tax_name, rate, tax_type, is_inclusive, is_active |
| business_currencies | business_id, currency_code, is_base, exchange_rate |
| business_languages | business_id, language_code, is_default |
| business_sequences | business_id, branch_id, sequence_type, prefix, current_number |
## 6.3 Domain 02 — Identity, users and permissions
Supports employee accounts, configurable roles and branch-scoped authorization.
| Table | Key columns / purpose |
| users | name, email, phone, password_hash, status, email_verified_at |
| employees | user_id, employee_code, first_name, last_name, hire_date, employment_status |
| roles | business_id, name, description, is_system |
| permissions | module_code, permission_code, description |
| role_permissions | role_id, permission_id |
| user_roles | user_id, role_id, business_id, branch_id |
| user_branch_access | user_id, branch_id |
| user_sessions | user_id, device_id, last_activity_at, expires_at |
| user_devices | user_id, device_name, device_type, device_identifier, last_seen_at |
| user_preferences | user_id, preference_key, preference_value |
| login_history | user_id, ip_address, device_info, login_status, created_at |
| password_reset_tokens | email, token_hash, created_at |
| user_two_factor_settings | user_id, method, secret_encrypted, enabled_at |
Example permission naming: inventory.view, inventory.create, inventory.update, inventory.adjust, inventory.transfer, inventory.approve and inventory.export. A user may have different access at different branches. Enforce authorization on the server, not only in the UI.
## 6.4 Domain 03 — Food and menu management
Supports multilingual menus, variants, modifiers, branch pricing and availability.
| Table | Key columns / purpose |
| menu_categories | business_id, parent_id, name, description, image, sort_order, status |
| menu_category_translations | category_id, language_code, name, description |
| menu_items | business_id, item_code, name, description, item_type, image, preparation_time, status |
| menu_item_translations | item_id, language_code, name, description |
| menu_item_categories | item_id, category_id |
| menu_variants | item_id, variant_name, sku, price, cost_price, status |
| modifier_groups | business_id, name, selection_type, min_select, max_select, is_required |
| modifier_options | modifier_group_id, name, additional_price, status |
| menu_item_modifier_groups | item_id, modifier_group_id |
| menu_item_branch_prices | item_id, branch_id, variant_id, selling_price, status |
| menus | business_id, name, menu_type, valid_from, valid_until, status |
| menu_items_mapping | menu_id, item_id, branch_id, sort_order |
| menu_availability_schedules | item_id, branch_id, day_of_week, start_time, end_time |
| menu_item_allergens | item_id, allergen_code |
| menu_item_dietary_tags | item_id, tag_code |
Example: Chicken Fried Rice can have Regular, Large and Family variants, with optional extra chicken, egg or cheese modifiers. Preserve item name, SKU, variant, modifier and price snapshots on order lines so later menu edits do not rewrite historical sales.
## 6.5 Domain 04 — Floor, table and room management
Models restaurant dining layouts, tables, private dining rooms and hotel room-service references.
| Table | Key columns / purpose |
| floors | branch_id, name, floor_number |
| dining_areas | branch_id, floor_id, name, description |
| restaurant_tables | branch_id, floor_id, area_id, table_number, capacity, pos_x, pos_y, width, height, shape, status |
| table_combinations | branch_id, combination_code, status |
| table_combination_items | combination_id, table_id |
| table_qr_codes | table_id, token_hash, status, expires_at |
| table_status_history | table_id, old_status, new_status, changed_by, created_at |
| room_types | business_id, name, description, default_charge |
| rooms | branch_id, room_code, room_name, room_type_id, capacity, status |
| room_reservations | branch_id, room_id, customer_id, start_at, end_at, guest_count, status |
| room_service_accounts | branch_id, room_id, external_guest_reference, account_status |
| room_service_charges | account_id, order_id, amount, currency, status |
A restaurant room can mean a private dining room. Full hotel accommodation inventory, check-in/out and guest folios should normally remain in a hotel PMS integrated through a defined adapter. A room-service account can reference a PMS guest or folio.
## 6.6 Domain 05 — Reservations and waitlists
Provides booking lifecycle, table/room assignment, deposits and notifications.
| Table | Key columns / purpose |
| reservations | business_id, branch_id, customer_id, reservation_number, reservation_type, reservation_date, start_at, end_at, guest_count, status, notes |
| reservation_tables | reservation_id, table_id |
| reservation_rooms | reservation_id, room_id |
| reservation_deposits | reservation_id, amount, currency, payment_id, status |
| reservation_status_history | reservation_id, old_status, new_status, changed_by, created_at |
| reservation_waitlists | branch_id, customer_id, guest_count, preferred_time, status |
| reservation_notifications | reservation_id, channel, scheduled_at, sent_at, status |
Prevent conflicting reservations with transaction-safe booking logic and PostgreSQL range exclusion constraints where appropriate.
## 6.7 Domain 06 — POS, orders and payments
Core transaction domain. Separate order, bill, payment, allocation and refund lifecycles.
| Table | Key columns / purpose |
| pos_terminals | branch_id, terminal_code, terminal_name, device_id, status |
| pos_shifts | branch_id, terminal_id, cashier_id, opened_at, closed_at, opening_cash, closing_cash, status |
| pos_cash_movements | shift_id, movement_type, amount, reason, created_by |
| orders | business_id, branch_id, order_number, order_type, source, customer_id, table_id, room_id, status, subtotal, discount_total, tax_total, service_charge, grand_total, currency_code, placed_at |
| order_items | order_id, menu_item_id, variant_id, item_name_snapshot, sku_snapshot, quantity, unit_price, discount_amount, tax_amount, total_amount, kitchen_status |
| order_item_modifiers | order_item_id, modifier_option_id, name_snapshot, price_snapshot, quantity |
| order_item_notes | order_item_id, note |
| order_status_history | order_id, old_status, new_status, changed_by, changed_at |
| order_discounts | order_id, discount_type, discount_value, discount_amount, reason |
| order_taxes | order_id, tax_profile_id, tax_name_snapshot, tax_rate, tax_amount |
| order_service_charges | order_id, charge_name, rate, amount |
| order_tables | order_id, table_id |
| order_transfers | order_id, from_branch_id, to_branch_id, transferred_by |
| bills | order_id, bill_number, subtotal, tax_total, discount_total, grand_total, status, issued_at |
| bill_items | bill_id, order_item_id, quantity, unit_price, total_amount |
| payments | business_id, branch_id, order_id, payment_number, payment_method_id, amount, currency_code, exchange_rate, base_currency_amount, status, paid_at |
| payment_methods | business_id, name, method_type, status |
| payment_transactions | payment_id, provider, provider_reference, transaction_type, amount, status, response_data |
| payment_allocations | payment_id, bill_id, allocated_amount |
| refunds | payment_id, refund_number, amount, reason, status, approved_by |
| order_cancellations | order_id, reason, cancelled_by, approved_by |
| order_idempotency_keys | branch_id, terminal_id, idempotency_key, request_hash, response_reference, created_at |
Order types: dine_in, takeaway, delivery, room_service, counter. Order sources: pos, qr, customer_app, website, kiosk, staff_app, external_api. Order state, kitchen item state and payment state are separate state machines.
An order can create multiple bills. A bill can receive partial payments. A payment can be allocated across multiple bills. Refunds reference original payments. A completed payment must have a traceable cash or provider transaction reference. Never store raw card numbers or CVV.
## 6.8 Domain 07 — Kitchen Display System
Routes order items to kitchen stations and tracks preparation at item level.
| Table | Key columns / purpose |
| kitchen_stations | branch_id, name, station_code, status |
| kitchen_station_menu_items | station_id, menu_item_id |
| kitchen_devices | station_id, device_name, device_identifier, status |
| kitchen_tickets | order_id, branch_id, ticket_number, status, priority, received_at, completed_at |
| kitchen_ticket_items | ticket_id, order_item_id, station_id, quantity, status, started_at, completed_at |
| kitchen_ticket_events | ticket_item_id, event_type, user_id, created_at |
| kitchen_station_settings | station_id, setting_key, setting_value |
A single order may produce separate tickets for grill, beverages and dessert. Kitchen item state should be independently tracked from the overall order state.
## 6.9 Domain 08 — Inventory and stock management
Uses a stock movement ledger with a current balance projection.
| Table | Key columns / purpose |
| inventory_locations | branch_id, name, location_type, status |
| inventory_categories | business_id, name, parent_id |
| units_of_measure | business_id, name, abbreviation, unit_type |
| unit_conversions | from_unit_id, to_unit_id, conversion_factor |
| inventory_items | business_id, item_code, name, category_id, base_unit_id, tracking_type, minimum_stock, status |
| inventory_item_branch_settings | inventory_item_id, branch_id, reorder_level, reorder_quantity |
| inventory_batches | inventory_item_id, batch_number, expiry_date, received_quantity |
| stock_balances | inventory_item_id, location_id, batch_id, quantity_on_hand, quantity_reserved |
| stock_movements | inventory_item_id, location_id, batch_id, movement_type, quantity, unit_cost, reference_type, reference_id, created_at |
| stock_adjustments | branch_id, adjustment_number, reason, status, approved_by |
| stock_adjustment_items | adjustment_id, inventory_item_id, quantity_before, quantity_after |
| stock_transfers | from_location_id, to_location_id, transfer_number, status, requested_by, approved_by |
| stock_transfer_items | transfer_id, inventory_item_id, quantity |
| stock_counts | location_id, count_number, status, counted_by, approved_by |
| stock_count_items | stock_count_id, inventory_item_id, system_quantity, counted_quantity, variance |
| stock_wastage | location_id, inventory_item_id, quantity, reason, recorded_by |
stock_movements is the authoritative history. stock_balances is a current balance projection. Update both atomically. Use row locking or atomic conditional updates for concurrent sales. Do not permit direct edits to movement history.
## 6.10 Domain 09 — Recipes and food costing
Connects menu items to stock ingredients and preserves historical recipe costs.
| Table | Key columns / purpose |
| recipes | menu_item_id, recipe_code, version, yield_quantity, yield_unit_id, status |
| recipe_ingredients | recipe_id, inventory_item_id, quantity, unit_id, wastage_percentage |
| recipe_subrecipes | recipe_id, subrecipe_id, quantity |
| recipe_versions | recipe_id, version_number, effective_from, created_by |
| recipe_cost_snapshots | recipe_id, calculated_cost, currency_code, calculated_at |
| menu_item_cost_history | menu_item_id, branch_id, unit_cost, effective_at |
A completed sale can deduct ingredients using the applicable recipe version. Recipe changes must not rewrite historical order costs. Preserve version and cost snapshots for audit and margin reporting.
## 6.11 Domain 10 — Suppliers and purchasing
Covers procurement from purchase request/order through receiving, invoicing and returns.
| Table | Key columns / purpose |
| suppliers | business_id, supplier_code, name, contact_person, phone, email, address, tax_number, status |
| supplier_branch_settings | supplier_id, branch_id, payment_terms |
| purchase_orders | branch_id, supplier_id, po_number, order_date, expected_date, status, subtotal, tax_total, total |
| purchase_order_items | purchase_order_id, inventory_item_id, quantity, unit_cost, total |
| goods_receipts | purchase_order_id, receipt_number, received_date, status, received_by |
| goods_receipt_items | goods_receipt_id, inventory_item_id, quantity_received, batch_id |
| supplier_invoices | supplier_id, purchase_order_id, invoice_number, invoice_date, due_date, total, status |
| supplier_payments | supplier_invoice_id, amount, payment_method, paid_at, reference |
| supplier_returns | supplier_id, return_number, reason, status |
| supplier_return_items | return_id, inventory_item_id, quantity, unit_cost |
A purchase order does not increase stock. Receiving goods creates the relevant stock movements. Supplier payments and invoice balances must be reconciled.
## 6.12 Domain 11 — Customers, loyalty and marketing
Provides customer relationship records, loyalty ledger, rewards and campaigns.
| Table | Key columns / purpose |
| customers | business_id, customer_code, first_name, last_name, email, phone, date_of_birth, status |
| customer_addresses | customer_id, address_type, address, city, district, country_code |
| customer_preferences | customer_id, preference_type, preference_value |
| customer_notes | customer_id, note, created_by |
| loyalty_programs | business_id, name, points_rule, redemption_rule, status |
| loyalty_memberships | customer_id, program_id, card_number, tier_id, joined_at, status |
| loyalty_tiers | program_id, name, minimum_points, benefits |
| loyalty_transactions | membership_id, transaction_type, points, reference_type, reference_id, created_at |
| loyalty_rewards | program_id, name, points_required, reward_type, reward_value |
| loyalty_redemptions | membership_id, reward_id, points_used, status, redeemed_at |
| loyalty_cards | membership_id, card_token_hash, card_type, status |
| coupons | business_id, coupon_code, discount_type, discount_value, starts_at, expires_at, usage_limit, status |
| coupon_redemptions | coupon_id, customer_id, order_id, redeemed_at |
| promotions | business_id, name, promotion_type, start_at, end_at, status |
| promotion_rules | promotion_id, rule_type, rule_configuration |
| customer_segments | business_id, name, criteria |
| campaigns | business_id, name, channel, status, scheduled_at |
| campaign_recipients | campaign_id, customer_id, delivery_status, sent_at |
Use a points transaction ledger as the source of truth. A cached points balance is only a projection. Add consent, opt-out, retention and communication preference controls before sending marketing messages.
## 6.13 Domain 12 — Online ordering, QR and kiosk
Supports digital order channels and delivery configuration.
| Table | Key columns / purpose |
| ordering_channels | business_id, channel_code, name, status |
| online_store_settings | branch_id, store_name, domain, delivery_enabled, pickup_enabled |
| qr_order_sessions | branch_id, table_id, token_hash, expires_at, status |
| qr_order_session_events | session_id, event_type, created_at |
| kiosks | branch_id, kiosk_code, device_identifier, status |
| kiosk_sessions | kiosk_id, session_token_hash, started_at, ended_at |
| online_order_settings | branch_id, minimum_order, delivery_enabled, pickup_enabled |
| delivery_zones | branch_id, name, boundary, delivery_fee, status |
| delivery_orders | order_id, delivery_zone_id, address_id, rider_id, status, estimated_delivery_at |
| delivery_status_history | delivery_order_id, old_status, new_status, created_at |
| delivery_assignments | delivery_order_id, employee_id, assigned_at, accepted_at |
QR tokens should be unguessable and revocable. Public URLs must not expose internal customer or database identifiers. Validate order totals and availability on the server.
## 6.14 Domain 13 — HR and employee management
Supports workforce administration. Country-specific payroll rules are configurable.
| Table | Key columns / purpose |
| departments | business_id, name |
| job_positions | business_id, department_id, name |
| employee_contracts | employee_id, employment_type, start_date, end_date, salary |
| employee_documents | employee_id, document_type, file_path, expiry_date |
| employee_branch_assignments | employee_id, branch_id, start_date, end_date |
| work_shifts | branch_id, name, start_time, end_time |
| employee_shift_assignments | employee_id, shift_id, shift_date, status |
| attendance_records | employee_id, branch_id, check_in_at, check_out_at, status |
| leave_types | business_id, name |
| leave_requests | employee_id, leave_type_id, start_date, end_date, status, approved_by |
| payroll_periods | business_id, start_date, end_date, status |
| payroll_records | employee_id, payroll_period_id, basic_salary, allowances, deductions, net_salary |
Do not hardcode one country's statutory deductions or tax rules into the core application. Treat payroll as configurable and validate local legal requirements before enabling it commercially.
## 6.15 Domain 14 — Finance and accounting
Uses a double-entry ledger and controlled posting lifecycle.
| Table | Key columns / purpose |
| chart_of_accounts | business_id, account_code, name, account_type, parent_id, status |
| financial_periods | business_id, period_name, start_date, end_date, status |
| journal_entries | business_id, branch_id, journal_number, transaction_date, description, source_type, source_id, status |
| journal_entry_lines | journal_entry_id, account_id, debit, credit, currency_code |
| expense_categories | business_id, name |
| expenses | branch_id, expense_number, category_id, description, amount, currency_code, expense_date, status |
| expense_attachments | expense_id, file_path |
| cash_accounts | branch_id, name, account_type, currency_code, status |
| cash_transactions | cash_account_id, transaction_type, amount, reference_type, reference_id |
| bank_accounts | business_id, bank_name, account_name, encrypted_account_number, currency_code |
| bank_reconciliations | bank_account_id, statement_date, opening_balance, closing_balance, status |
| bank_reconciliation_items | reconciliation_id, transaction_reference, amount, matched |
| tax_transactions | business_id, transaction_type, reference_id, tax_profile_id, tax_amount |
| accounting_period_closures | financial_period_id, closed_by, closed_at, status |
Every posted journal must balance: total debits equal total credits. Posted journals are not silently edited. Corrections use reversal entries. Financial reports use posted entries. Store transaction currency, original amount, exchange rate and functional-currency amount where multi-currency accounting is supported.
## 6.16 Domain 15 — Integrations and notifications
Uses provider adapters and durable integration event records.
| Table | Key columns / purpose |
| integration_providers | provider_code, name, integration_type |
| tenant_integrations | provider_id, business_id, branch_id, encrypted_configuration, status |
| integration_credentials | integration_id, credential_type, encrypted_value |
| integration_sync_jobs | integration_id, sync_type, status, started_at, completed_at |
| integration_sync_logs | sync_job_id, request_reference, response_summary, status |
| external_reference_mappings | integration_id, entity_type, internal_id, external_id |
| webhook_endpoints | business_id, endpoint_url, encrypted_secret, status |
| webhook_deliveries | endpoint_id, event_id, status, attempts, delivered_at |
| notification_templates | business_id, template_code, channel, content |
| notification_logs | customer_id, channel, recipient, status, sent_at |
| integration_events | integration_id, event_type, payload, status |
Use retries with exponential backoff, request signatures, idempotency, timeout policies and dead-letter handling. Never log raw credentials or sensitive payment data.
## 6.17 Domain 16 — Audit, offline sync and system operations
Captures user actions, device sync events and durable application events.
| Table | Key columns / purpose |
| audit_logs | user_id, branch_id, action, entity_type, entity_id, old_values, new_values, ip_address, created_at |
| activity_logs | user_id, activity_type, description, created_at |
| devices | branch_id, device_code, device_type, status |
| offline_sync_devices | device_id, last_sync_at, sync_version, status |
| offline_sync_events | device_id, event_uuid, event_type, entity_type, entity_id, payload, status |
| offline_sync_conflicts | device_id, event_id, conflict_type, server_version, client_version, resolution_status |
| idempotency_records | device_id, idempotency_key, request_hash, response_reference, expires_at |
| outbox_events | event_uuid, event_type, payload, status, created_at, published_at |
| scheduled_tasks | task_type, payload, scheduled_at, status |
| system_settings | setting_key, setting_value |
| data_exports | requested_by, export_type, file_path, status, expires_at |
## 6.18 Domain 17 — Analytics and AI
Uses authorized, aggregated data for dashboards, forecasting and recommendations.
| Table | Key columns / purpose |
| analytics_daily_sales | business_id, branch_id, sales_date, gross_sales, net_sales, order_count |
| analytics_item_sales | branch_id, menu_item_id, sales_date, quantity, revenue |
| analytics_inventory_snapshots | branch_id, inventory_item_id, snapshot_date, quantity, valuation |
| analytics_customer_metrics | customer_id, period_start, period_end, total_orders, total_spend |
| analytics_branch_metrics | branch_id, metric_date, metric_key, metric_value |
| ai_forecasts | branch_id, forecast_type, target_date, predicted_value, model_version |
| ai_recommendations | branch_id, recommendation_type, recommendation_data, confidence_score, status |
| ai_model_runs | model_name, model_version, started_at, completed_at, status |
| ai_conversations | user_id, branch_id, title, created_at |
| ai_messages | conversation_id, role, content, created_at |
AI must access data through permission-aware analytics services or approved read models. Do not give an AI agent unrestricted SQL access to production transactional databases. Apply data minimization and record model/version information for generated forecasts.
# 7. Relationships and data integrity
## 7.1 Core relationship overview
Tenant 1 ── many Businesses
Business 1 ── many Branches
Business 1 ── many Menu Items
Branch 1 ── many Tables, POS Terminals, Inventory Locations and Orders
Menu Item 1 ── many Variants and Recipes
Recipe 1 ── many Ingredients
Order 1 ── many Order Items, Bills and Kitchen Tickets
Bill 1 ── many Payment Allocations
Payment 1 ── many Payment Allocations and Refunds
Inventory Item 1 ── many Stock Movements and Stock Balances
Customer 1 ── many Orders and Loyalty Memberships
Loyalty Membership 1 ── many Loyalty Transactions
Journal Entry 1 ── many Journal Entry Lines
## 7.2 Required integrity constraints
| Area | Rules |
| Uniqueness | Unique branch code per business; item code per business; table number per branch; order number per branch; payment number per business; membership per loyalty program/customer. |
| Tenant/business consistency | A branch, table, user, order, stock location and other linked records must belong to the same tenant and correct business scope. |
| Financial records | Debit and credit cannot both be positive on a line; posted journals balance; allocations and refunds cannot exceed eligible balances. |
| Stock | Normal movement quantities follow defined sign conventions; stock updates are atomic; batch/location combinations are valid. |
| Reservations | Prevent overlapping confirmed reservations for the same table or room. |
| Order history | Store item/variant/modifier/price/tax snapshots so master-data edits do not alter past transactions. |
| Deletion | Do not silently delete posted payment, refund, journal, stock movement or audit history. |
## 7.3 Indexing strategy
Index query patterns rather than every column. Review query plans using realistic data volumes. Useful starting indexes include:
CREATE INDEX idx_orders_branch_date
  ON orders (branch_id, placed_at DESC);

CREATE INDEX idx_orders_status
  ON orders (branch_id, status);

CREATE INDEX idx_order_items_order
  ON order_items (order_id);

CREATE INDEX idx_stock_movements_item_date
  ON stock_movements (inventory_item_id, created_at DESC);

CREATE INDEX idx_stock_balances_location
  ON stock_balances (location_id, inventory_item_id);

CREATE INDEX idx_customer_phone
  ON customers (business_id, phone);

CREATE INDEX idx_audit_logs_entity
  ON audit_logs (entity_type, entity_id, created_at DESC);

CREATE INDEX idx_kitchen_tickets_status
  ON kitchen_tickets (branch_id, status, received_at);
Consider time-based partitioning for high-volume audit, event, notification and analytics tables after measuring growth. Do not partition every table by default.
## 7.4 Transaction boundaries
Create an order and its order items atomically.
Confirm an order and reserve stock where the business workflow requires it.
Complete a sale and record corresponding stock movements atomically.
Process payment, create transaction record and allocate it to bills consistently.
Issue a refund against the original payment and enforce refundable limits.
Receive supplier goods and create stock movements atomically.
Post a balanced journal entry as one transaction.
Redeem loyalty points with a concurrency-safe ledger operation.
Transfer stock with linked issue and receipt movements.
# 8. Offline POS and synchronization
## 8.1 Client-side architecture
POS / PWA
  └── Local data layer
      ├── IndexedDB: permitted menu, settings, cached reference data
      ├── Local orders and order items
      ├── Local event queue
      └── Sync metadata
              |
          Sync engine
      UUIDs | idempotency | retries | conflict detection
              |
          Laravel Sync API
      authentication | validation | authorization | deduplication
              |
          Tenant PostgreSQL (authoritative records)
## 8.2 Synchronization workflow
POS downloads authorized branch data and a sync cursor.
The client stores permitted menu, prices, tax settings and other necessary reference data locally.
When offline, each new action receives a globally unique event UUID and is written to the local queue.
When connectivity returns, the client submits queued events in a defined order.
The server checks the idempotency key and request hash to prevent duplicate processing.
The server revalidates user permissions, menu availability, price rules and business constraints.
The server commits accepted operations and returns results, conflicts and the next synchronization cursor.
The client marks accepted events as synchronized and retains rejected/conflicted events for resolution.
## 8.3 Conflict and payment policy
| Scenario | Required handling |
| Duplicate order submission | Return the original result using the idempotency key. |
| Same order edited on multiple devices | Detect version conflict and require an explicit resolution policy. |
| Menu price changed while offline | Validate server-side and flag the difference; do not silently charge an unapproved amount. |
| Insufficient stock | Apply configured offline stock policy; flag or reject after reconciliation. |
| Device sends stale data | Use version checks and conflict handling. |
| User access revoked | Reject new protected server operations. |
| Network unavailable | Keep local queue and retry safely. |
| Cash payment offline | Record as an offline cash transaction with device and shift references. |
| Card/online payment offline | Do not mark paid until the provider confirms the payment. Show pending status where appropriate. |
Offline operation cannot guarantee globally accurate stock across multiple disconnected POS devices. Define an explicit offline stock allowance, per-terminal limits or manager override. Do not promise real-time stock accuracy without connectivity.
# 9. Module licensing and dependencies
The platform supports modules included in a subscription plan and modules purchased separately. Entitlement resolution combines plan entitlements, add-ons, subscription status, license validity, module dependencies and tenant/branch limits.
| Module layer | Examples |
| Foundation | Tenant, identity, business, branch, permissions, licensing |
| Core restaurant operations | Menu, tables, rooms, POS, orders, kitchen |
| Advanced operations | Inventory, recipes, purchasing, loyalty, delivery, finance |
| Enterprise | Hotel PMS integration, accounting integration, AI analytics, multi-branch intelligence |
Every protected backend endpoint must verify entitlement and user permission. Hiding a navigation item in the frontend is not authorization. Disabling a module must not delete its existing data. Keep schema migrations stable and restrict module actions at the service/API layer.
# 10. Deployment architecture
## 10.1 SaaS deployment
Internet
  |
Load balancer / Nginx
  |
Laravel application instances
  |---- Control Plane PostgreSQL
  |---- Tenant PostgreSQL cluster(s)
  |       |---- Tenant A database
  |       |---- Tenant B database
  |       |---- Tenant C database
  |---- Redis
  |---- Queue workers
  |---- Reverb / WebSocket service
  |---- Object storage
Use separate database credentials per tenant database. A shared PostgreSQL cluster is acceptable initially, provided database permissions, connection routing and backup/restore are isolated. Dedicated clusters can be offered to enterprise tenants.
## 10.2 Self-hosted deployment
Customer-managed server
  ├── Nginx
  ├── Laravel application
  ├── React frontend
  ├── PostgreSQL
  ├── Redis
  ├── Queue worker
  ├── Reverb / WebSocket service
  ├── Object storage or configured local storage
  └── Backup service
Provide a Docker Compose installation path first. Support signed license files, activation/renewal, update channels, database backup/restore, local network POS, and optional cloud verification with a grace period. Temporary license-service outages must not stop legitimate local transaction processing.
## 10.3 Environment separation
| Environment | Purpose |
| Local development | Individual developer environment and seeded test data |
| CI/test | Automated tests, migrations, static analysis and security checks |
| Staging | Production-like validation with test payment credentials |
| Production | Customer-facing SaaS or customer-managed installation |
# 11. API architecture
Use versioned REST APIs. Suggested base path: /api/v1/. Publish an OpenAPI specification and keep request/response contracts stable.
| Domain | Example endpoint group |
| Authentication | /auth/login, /auth/logout, /auth/refresh |
| Business and branches | /businesses, /branches |
| Employees and access | /employees, /roles, /permissions |
| Menu | /menu-items, /categories, /menus |
| Tables and rooms | /tables, /rooms, /floors |
| Reservations | /reservations, /waitlists |
| POS and orders | /pos/orders, /orders, /bills |
| Kitchen | /kitchen/tickets, /kitchen/stations |
| Inventory | /inventory/items, /inventory/movements, /stock-transfers |
| Purchasing | /suppliers, /purchase-orders, /goods-receipts |
| Customers and loyalty | /customers, /loyalty/memberships, /loyalty/redemptions |
| Payments | /payments, /refunds |
| Finance | /finance/journals, /finance/expenses, /finance/reports |
| Analytics | /reports, /analytics |
| Offline sync | /sync/push, /sync/pull |
| Integrations | /integrations, /webhooks |
## 11.1 Response conventions
{
  "success": true,
  "message": "Order created successfully",
  "data": {
    "id": "UUID",
    "order_number": "COL-2026-000125",
    "status": "placed"
  },
  "meta": {
    "request_id": "UUID"
  }
}
Errors should include a stable machine-readable error code, a clear message, field validation details where relevant and a request ID. Never expose stack traces, SQL details, secrets or database credentials.
## 11.2 API requirements
Consistent pagination, filtering and sorting.
Idempotency for payment, order creation, sync and webhook processing.
Rate limiting by tenant, user and endpoint risk.
Authentication and branch-scoped authorization.
Request validation and response resources.
OpenAPI documentation and contract tests.
Versioning and a documented deprecation policy.
# 12. Security and privacy
| Area | Required controls |
| Authentication | Secure sessions/tokens, password hashing, MFA option, session expiry and revocation. |
| Authorization | RBAC, branch access checks and module entitlements enforced server-side. |
| Tenant isolation | Separate database credentials, strict tenant resolution and cross-tenant tests. |
| Database | TLS, least-privilege roles, restricted network access and encrypted backups. |
| Secrets | Managed secret storage or encrypted values with key rotation. |
| Payments | Provider-hosted/tokenized payment data; never store CVV or raw card credentials. |
| API | Input validation, rate limiting, CSRF protection where applicable and secure error handling. |
| Files | Private storage, content validation, malware scanning where appropriate and short-lived signed URLs. |
| Audit | Record sensitive actions; use tamper-evident or immutable archival controls for critical events. |
| AI | Permission-filtered analytics, data minimization and controlled model access. |
| Privacy | Retention, export, correction and deletion workflows aligned with applicable law and contracts. |
Perform threat modelling and security testing before release. Review applicable privacy, tax, employment and payment requirements in every market where the product is sold.
# 13. Codebase structure and engineering standards
backend/
├── app/
│   ├── Core/
│   │   ├── Tenant/
│   │   ├── Database/
│   │   ├── Authentication/
│   │   ├── Authorization/
│   │   ├── Licensing/
│   │   ├── Modules/
│   │   ├── Events/
│   │   └── Exceptions/
│   ├── Modules/
│   │   ├── Business/ Branch/ Users/
│   │   ├── Menu/ Tables/ Rooms/ Reservations/
│   │   ├── POS/ Orders/ Kitchen/
│   │   ├── Inventory/ Recipes/ Suppliers/
│   │   ├── Customers/ Loyalty/ Marketing/
│   │   ├── Delivery/ HR/ Finance/
│   │   └── Analytics/ Integrations/
│   └── Infrastructure/
│       ├── Payments/ Accounting/ HotelPMS/
│       ├── Notifications/ Storage/
├── database/
│   ├── migrations/control/
│   ├── migrations/tenant/
│   ├── seeders/
│   └── factories/
├── routes/
│   ├── api.php
│   └── web.php
└── tests/
    ├── Unit/ Feature/ Integration/ Security/
Each module should have its own Models, DTOs, Actions, Services, Repositories where justified, Controllers, Requests, Resources, Policies, Events, Listeners, Jobs and Tests. Avoid unnecessary abstraction. Keep business rules out of controllers and frontend components.
## 13.1 Engineering standards
Use static analysis, formatting and automated tests in CI.
Use explicit domain naming and consistent state machines.
Use database transactions for multi-record business operations.
Use an outbox pattern for reliable event publication after database commits.
Keep audit history for sensitive actions.
Use feature flags for controlled releases, separate from module licensing.
Document all external integrations and failure modes.
# 14. Provisioning and migration management
## 14.1 Tenant provisioning lifecycle
Customer registration
  -> Create tenant record in control plane
  -> Allocate database and restricted database user
  -> Apply tenant migrations
  -> Seed baseline roles and permissions
  -> Activate subscription and entitlements
  -> Create first business and branch
  -> Create owner account
  -> Register/verify domain
  -> Record completion and notify customer
Provisioning must be idempotent and resumable. Use a background worker for database creation and migration. Record each step, retry safe failures and define cleanup for incomplete installations.
## 14.2 Migration strategy
Maintain one version-controlled tenant migration source.
Track applied migrations and schema version per tenant.
Track module schema versions where module-specific migrations exist.
Use backward-compatible expand-and-contract changes for rolling releases.
Test upgrades against production-like copies and large datasets.
Back up before destructive changes and maintain a tested rollback/recovery procedure.
Do not drop module data when a tenant disables a module.
Support tenant-by-tenant migration status, retry and alerting.
Optional module tables can be installed as part of the standard tenant schema initially, while functionality remains entitlement-controlled. This reduces schema divergence across tenants.
# 15. Monitoring, backups and disaster recovery
## 15.1 Backup baseline
| Data | Recommended protection |
| Control plane PostgreSQL | Automated backups, continuous WAL archiving/PITR and restore tests. |
| Tenant databases | Automated tenant-aware backups, PITR where supported and isolated restore procedures. |
| Object storage | Versioning, lifecycle policies and cross-location replication where required. |
| Redis | Treat cache as rebuildable; configure persistence for queues or state that must survive restarts. |
| Audit records | Retention policy and archival protection. |
| Self-hosted customer data | Documented backup schedule, encrypted destination and customer restore procedure. |
Set explicit recovery point objective (RPO) and recovery time objective (RTO) for each service tier. A backup is not proven until a restore has been tested.
## 15.2 Monitoring metrics
API latency and error rate by tenant and endpoint.
Database connection usage, slow queries, locks and storage growth.
Queue depth, failed jobs and processing delay.
Offline synchronization failures and unresolved conflicts.
Payment provider and accounting/PMS integration failures.
Tenant provisioning and migration failures.
Backup success, backup age and restore-test status.
Application exceptions, security events and suspicious access attempts.
# 16. Testing strategy
| Test level | Coverage |
| Unit | Price/tax calculations, stock rules, loyalty calculations, permission decisions and state transitions. |
| Feature | API workflows, POS, orders, reservations, purchasing and finance. |
| Integration | Payment gateways, accounting connectors, hotel PMS, messaging and webhooks. |
| Database | Migrations, constraints, transactions, locking and query plans. |
| Tenant isolation | Prove that tenant A cannot read or modify tenant B records or connections. |
| Offline | Duplicate events, retry, stale data, conflict handling, reconnection and partial failure. |
| Performance | Concurrent POS sales, KDS updates, dashboards and high-volume tenant workloads. |
| Security | Authentication, authorization, injection, file uploads, secrets and privilege escalation. |
| UI/E2E | Web, POS, mobile, kiosk and KDS user journeys. |
| Recovery | Backup restoration, tenant database recovery and application rollback. |
## 16.1 Mandatory critical scenarios
Two tenants attempt to access each other's orders.
Two cashiers sell the last available stock at the same time.
A payment request is submitted twice after a network timeout.
A POS device reconnects after several hours offline.
An inventory module is disabled while existing stock records remain.
A customer receives loyalty points only after the qualifying transaction succeeds.
A branch manager attempts to access another branch's financial report.
A hotel PMS integration becomes temporarily unavailable.
A tenant database migration fails halfway through.
A financial journal is posted with unequal debits and credits.
# 17. Implementation roadmap
| Phase | Scope | Exit criteria |
| 1. Platform foundation | Control plane, tenant resolver, database manager, provisioning, authentication, RBAC, business/branch, licensing. | Create, isolate, provision, suspend and migrate test tenants reliably. |
| 2. Restaurant core | Menu, tables, rooms, reservations, POS, orders, payments and KDS. | Complete end-to-end dine-in, takeaway and counter workflows. |
| 3. Stock and finance | Inventory, recipes, purchasing, suppliers, accounting and financial reports. | Reconcile sales, stock movements and balanced journals. |
| 4. Customer experience | CRM, loyalty, promotions, QR, online ordering and customer app. | Customer can order, pay, receive updates and use loyalty. |
| 5. Advanced operations | Offline POS, staff/manager apps, kiosk, delivery, hotel PMS and accounting connectors. | Demonstrate offline recovery and integration failure handling. |
| 6. Enterprise release | AI analytics, multi-branch intelligence, security hardening, self-hosted installer and commercial documentation. | Complete performance, security, recovery and deployment acceptance. |
## 17.1 Recommended first release
Build a dependable restaurant core before attempting every enterprise feature. A practical first commercial release should include tenant provisioning, business/branch management, roles, menu, tables, POS, orders, payment recording, KDS, basic inventory, customers, reports and reliable backups. Add offline POS early enough to test its data model and sync assumptions before the product becomes difficult to change.
# 18. Production readiness checklist
☐ Tenant database isolation verified by automated security tests.
☐ Tenant provisioning is idempotent and recoverable.
☐ Every tenant database has migration/version tracking.
☐ Authentication, RBAC and branch-level authorization are enforced server-side.
☐ Module entitlements are checked on protected backend operations.
☐ Order, payment, refund, stock and journal transactions are concurrency-safe.
☐ Financial journals balance and posted records cannot be silently edited.
☐ Stock movement history is append-only through application workflows.
☐ POS idempotency and offline synchronization are tested.
☐ Payment provider confirmation is required before marking online payments paid.
☐ Audit logs cover sensitive administrative and financial actions.
☐ Backups are encrypted and restore tests are documented.
☐ Monitoring and alerting cover tenants, queues, databases and integrations.
☐ API documentation and integration contracts are published.
☐ Load, security, recovery and end-to-end tests pass.
☐ Self-hosted installation, upgrade and restore procedures are tested.
☐ Privacy, tax, payroll and payment obligations are reviewed for each market.
# 19. Important design decisions and open items
The following details should be decided during detailed design rather than guessed in the first schema draft:
Whether a tenant can own multiple independent legal entities and how accounting is consolidated across them.
Whether customer profiles are shared across all businesses under one tenant or separated by business, including consent and privacy boundaries.
Which payment providers and settlement workflows are supported in each country.
Whether hotel room charges are posted to an external PMS folio, an internal guest account, or both.
How taxes, service charges, rounding and inclusive/exclusive tax calculations work in each jurisdiction.
Whether inventory is tracked by branch, storage location, batch, serial number or a combination.
Which offline actions are permitted, what stock allowance is available and who can override conflicts.
Whether payroll is in scope for the first commercial release or handled through an external HR/payroll integration.
Data retention, customer deletion, export and archival policies by market.
Subscription limits, module pricing, grace periods, self-hosted licensing and support service levels.
Whether the platform needs a separate analytics warehouse as tenant count and data volume grow.
# Appendix A — Recommended order states
| State group | Suggested values |
| Order | draft, placed, confirmed, preparing, ready, served, completed, cancelled |
| Kitchen item | queued, accepted, preparing, ready, served, cancelled |
| Payment | pending, authorized, paid, failed, partially_refunded, refunded, cancelled |
| Reservation | requested, confirmed, seated, completed, cancelled, no_show |
| Stock transfer | draft, requested, approved, dispatched, received, cancelled |
| Purchase order | draft, submitted, approved, partially_received, received, cancelled |
Final state names and allowed transitions must be defined as explicit state machines. Do not allow arbitrary status changes from generic CRUD endpoints.
# Appendix B — Glossary
| Term | Meaning |
| Tenant | Customer organization and primary database isolation boundary. |
| Business | A company, brand or legal/business unit within a tenant. |
| Branch | A physical operating location belonging to a business. |
| Control plane | Platform database and services managing tenants, plans and licenses. |
| Tenant database | Isolated operational database for one tenant. |
| Entitlement | Permission for a tenant to use a module or capability. |
| KDS | Kitchen Display System. |
| PMS | Property Management System, typically used by hotels. |
| Idempotency | Processing repeated requests safely without duplicating the operation. |
| Outbox pattern | Persisting an event with a business transaction before publishing it asynchronously. |
| RPO | Maximum acceptable data loss measured in time. |
| RTO | Target time to restore service after an outage. |
END OF SPECIFICATION