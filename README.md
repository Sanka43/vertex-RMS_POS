# Universal RMS

Multi-tenant restaurant management / POS system. First release: Sri Lanka, LKR, English UI.

- Spec: [docs/spec.md](docs/spec.md) (first release = §17.1)
- Setup: [docs/setup.md](docs/setup.md)
- Decisions: [docs/decisions.md](docs/decisions.md)
- Status / handoff: [HANDOFF.md](HANDOFF.md)

## Stack

- **Backend:** PHP 8.4, Laravel 13, Sanctum, Reverb, PostgreSQL 17 (database per tenant), Pest
- **Frontend:** React 19, TypeScript, Vite, Tailwind 4, React Router 7, Laravel Echo (PWA for offline POS)

## Quick start (Windows, PowerShell)

```powershell
cd backend; php artisan serve                                       # API :8000
cd frontend; npm run dev                                            # UI :5173
cd backend; php artisan reverb:start --host=127.0.0.1 --port=8080   # realtime (kitchen display)
```

Checks: `php artisan test`, `vendor\bin\pint --test` (backend); `npm run lint`, `npm run build` (frontend).

## Progress (first release)

- [x] M0 Skeleton
- [x] M1 Control plane and tenant provisioning
- [x] M2 Identity, access, business and branches
- [x] M3 Menu and tables ([spec](docs/m3-spec.md))
- [x] M4 POS: orders, bills, split payments, refunds, receipts ([spec](docs/m4-spec.md))
- [x] M5 Kitchen display, stations, realtime ([spec](docs/m5-spec.md))
- [x] M6 Offline POS: PWA, sync, conflicts ([spec](docs/m6-spec.md))
- [x] M7 Inventory: stock, deduction on pay, refund restock, low stock ([spec](docs/m7-spec.md))
- [x] M8 Customers, reports, dashboard, platform admin ([spec](docs/m8-spec.md))
- [x] M9 Backup/restore, Docker/Nginx, platform 2FA, load test, security review ([spec](docs/m9-spec.md), [review](docs/m9-security-review.md))
