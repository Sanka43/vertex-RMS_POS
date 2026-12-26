import { lazy, Suspense } from 'react'
import { Link, Navigate, Route, Routes } from 'react-router-dom'
import AdminLayout, { AdminDashboard, AdminHome, Guard } from '../features/admin/AdminLayout'
const AuditLogPage = lazy(() => import('../features/admin/AuditLogPage'))
const BranchesPage = lazy(() => import('../features/admin/BranchesPage'))
const TaxPage = lazy(() => import('../features/admin/TaxPage'))
const PromotionsPage = lazy(() => import('../features/admin/PromotionsPage'))
const UsersPage = lazy(() => import('../features/admin/UsersPage'))
const BranchMenuPage = lazy(() => import('../features/menu/BranchMenuPage'))
const ItemPage = lazy(() => import('../features/menu/ItemPage'))
const MenuPage = lazy(() => import('../features/menu/MenuPage'))
const ModifiersPage = lazy(() => import('../features/menu/ModifiersPage'))
const TablesPage = lazy(() => import('../features/tables/TablesPage'))
const PosLayout = lazy(() => import('../features/pos/PosLayout'))
const PosHome = lazy(() => import('../features/pos/PosHome'))
const OrderScreen = lazy(() => import('../features/pos/OrderScreen'))
const OrdersPage = lazy(() => import('../features/pos/OrdersPage'))
const OrderDetailPage = lazy(() => import('../features/pos/OrderDetailPage'))
const ReceiptPage = lazy(() => import('../features/pos/ReceiptPage'))
const StationPicker = lazy(() => import('../features/kds/StationPicker'))
const TicketBoard = lazy(() => import('../features/kds/TicketBoard'))
const StationsPage = lazy(() => import('../features/kds/StationsPage'))
const RoutingPage = lazy(() => import('../features/kds/RoutingPage'))
const LoginPage = lazy(() => import('../features/auth/LoginPage'))
import { AuthProvider, RequireAuth } from '../shared/auth'
const StockPage = lazy(() => import('../features/inventory/StockPage'))
const AdjustPage = lazy(() => import('../features/inventory/AdjustPage'))
const InventoryGate = lazy(() => import('../features/inventory/InventoryGate'))
const StoresPage = lazy(() => import('../features/inventory/StoresPage'))
const WastagePage = lazy(() => import('../features/inventory/WastagePage'))
const CountsPage = lazy(() => import('../features/inventory/CountsPage'))
const CountPage = lazy(() => import('../features/inventory/CountPage'))
const ReorderPage = lazy(() => import('../features/inventory/ReorderPage'))
const PrepRecipesPage = lazy(() => import('../features/inventory/PrepRecipesPage'))
const FoodCostPage = lazy(() => import('../features/inventory/FoodCostPage'))
const SuppliersPage = lazy(() => import('../features/inventory/SuppliersPage'))
const PurchaseOrdersPage = lazy(() => import('../features/inventory/PurchaseOrdersPage'))
const PurchaseOrderPage = lazy(() => import('../features/inventory/PurchaseOrderPage'))
const GoodsReceiptsPage = lazy(() => import('../features/inventory/GoodsReceiptsPage'))
const SupplierInvoicesPage = lazy(() => import('../features/inventory/SupplierInvoicesPage'))
const SupplierReturnsPage = lazy(() => import('../features/inventory/SupplierReturnsPage'))
const TransfersPage = lazy(() => import('../features/inventory/TransfersPage'))
const ProductionPage = lazy(() => import('../features/inventory/ProductionPage'))
const StockReportsPage = lazy(() => import('../features/inventory/StockReportsPage'))
const KitchenWastage = lazy(() => import('../features/inventory/KitchenWastage'))
const ConflictsPage = lazy(() => import('../features/admin/ConflictsPage'))
const CloseShiftPage = lazy(() => import('../features/pos/shift/CloseShiftPage'))
const CashUpReport = lazy(() => import('../features/pos/shift/CashUpReport'))
const CashDrawersPage = lazy(() => import('../features/admin/CashDrawersPage'))
const OfflineSale = lazy(() => import('../features/pos/offline/OfflineSale'))
const CustomersPage = lazy(() => import('../features/customers/CustomersPage'))
const CustomerDetailPage = lazy(() => import('../features/customers/CustomerDetailPage'))
const LoyaltySettingsPage = lazy(() => import('../features/customers/LoyaltySettingsPage'))
const FeedbackPage = lazy(() => import('../features/customers/FeedbackPage'))
const SegmentsPage = lazy(() => import('../features/customers/SegmentsPage'))
const EmployeesPage = lazy(() => import('../features/staff/EmployeesPage'))
const RotaPage = lazy(() => import('../features/staff/RotaPage'))
const ClockPage = lazy(() => import('../features/staff/ClockPage'))
const TimesheetPage = lazy(() => import('../features/staff/TimesheetPage'))
const ReconciliationPage = lazy(() => import('../features/finance/ReconciliationPage'))
const ExpensesPage = lazy(() => import('../features/finance/ExpensesPage'))
const TaxSummaryPage = lazy(() => import('../features/finance/TaxSummaryPage'))
const JournalPage = lazy(() => import('../features/finance/JournalPage'))
const ClosePage = lazy(() => import('../features/finance/ClosePage'))
const ReservationsPage = lazy(() => import('../features/reservations/ReservationsPage'))
const WaitlistPage = lazy(() => import('../features/reservations/WaitlistPage'))
const OnlineSettingsPage = lazy(() => import('../features/online/OnlineSettingsPage'))
const OnlineQueuePage = lazy(() => import('../features/online/OnlineQueuePage'))
const KiosksPage = lazy(() => import('../features/kiosk/KiosksPage'))
const ReportsPage = lazy(() => import('../features/reports/ReportsPage'))
const NotificationsPage = lazy(() => import('../features/integrations/NotificationsPage'))
const WebhooksPage = lazy(() => import('../features/integrations/WebhooksPage'))
const ApiKeysPage = lazy(() => import('../features/integrations/ApiKeysPage'))
const IntegrationHealthPage = lazy(() => import('../features/integrations/IntegrationHealthPage'))
const TableCodesPage = lazy(() => import('../features/admin/TableCodesPage'))
const PlatformApp = lazy(() => import('../features/platform/PlatformApp'))

function NotBuilt({ name }: { name: string }) {
  return (
    <main className="mx-auto max-w-3xl p-8">
      <h1 className="text-2xl font-semibold">{name}</h1>
      <p className="mt-2 text-slate-500">This area is not built yet.</p>
      <Link to="/admin" className="mt-4 inline-block underline">Back</Link>
    </main>
  )
}

export default function App() {
  return (
    <AuthProvider>
      <div className="min-h-screen bg-slate-50 text-slate-900">
        <Suspense fallback={<p className="p-8 text-sm text-slate-500" role="status">Loading…</p>}>
        <Routes>
          <Route path="/" element={<Navigate to="/admin" replace />} />
          <Route path="/login" element={<LoginPage />} />
          <Route path="/admin" element={<RequireAuth><AdminLayout /></RequireAuth>}>
            <Route index element={<AdminHome />} />
            <Route path="dashboard" element={<Guard permission="dashboard.view" module="reports"><AdminDashboard /></Guard>} />
            <Route path="branches" element={<Guard permission="branches.view"><BranchesPage /></Guard>} />
            <Route path="tax" element={<Guard permission="branches.view"><TaxPage /></Guard>} />
            <Route path="menu" element={<Guard permission="menu.view"><MenuPage /></Guard>} />
            <Route path="menu/items/:itemId" element={<Guard permission="menu.view"><ItemPage /></Guard>} />
            <Route path="menu/modifiers" element={<Guard permission="menu.view"><ModifiersPage /></Guard>} />
            <Route path="promotions" element={<Guard permission="menu.view"><PromotionsPage /></Guard>} />
            <Route path="branch-menu" element={<Guard permission="menu.view"><BranchMenuPage /></Guard>} />
            <Route path="tables" element={<Guard permission="tables.view"><TablesPage /></Guard>} />
            <Route path="users" element={<Guard permission="users.view"><UsersPage /></Guard>} />
            <Route path="orders" element={<Guard permission="orders.view"><OrdersPage /></Guard>} />
            <Route path="orders/:orderId" element={<Guard permission="orders.view"><OrderDetailPage /></Guard>} />
            <Route path="kitchen/stations" element={<Guard permission="kds.stations.manage"><StationsPage /></Guard>} />
            <Route path="kitchen/routing" element={<Guard permission="kds.stations.manage"><RoutingPage /></Guard>} />
            <Route path="inventory" element={<Guard permission="inventory.view"><InventoryGate><StockPage /></InventoryGate></Guard>} />
            <Route path="inventory/low" element={<Guard permission="inventory.view"><InventoryGate><StockPage key="low" lowOnly /></InventoryGate></Guard>} />
            <Route path="inventory/adjust" element={<Guard permission="inventory.adjust"><InventoryGate><AdjustPage /></InventoryGate></Guard>} />
            <Route path="inventory/stores" element={<Guard permission="inventory.view"><InventoryGate><StoresPage /></InventoryGate></Guard>} />
            <Route path="inventory/wastage" element={<Guard permission="inventory.wastage"><InventoryGate><WastagePage /></InventoryGate></Guard>} />
            <Route path="inventory/counts" element={<Guard permission="inventory.adjust"><InventoryGate><CountsPage /></InventoryGate></Guard>} />
            <Route path="inventory/counts/:countId" element={<Guard permission="inventory.adjust"><InventoryGate><CountPage /></InventoryGate></Guard>} />
            <Route path="inventory/recipes" element={<Guard permission="inventory.view"><InventoryGate><PrepRecipesPage /></InventoryGate></Guard>} />
            <Route path="inventory/food-cost" element={<Guard permission="inventory.view"><InventoryGate><FoodCostPage /></InventoryGate></Guard>} />
            <Route path="purchasing/suppliers" element={<Guard permission="purchasing.view"><InventoryGate><SuppliersPage /></InventoryGate></Guard>} />
            <Route path="purchasing/orders" element={<Guard permission="purchasing.view"><InventoryGate><PurchaseOrdersPage /></InventoryGate></Guard>} />
            <Route path="purchasing/orders/:orderId" element={<Guard permission="purchasing.view"><InventoryGate><PurchaseOrderPage /></InventoryGate></Guard>} />
            <Route path="purchasing/receipts" element={<Guard permission="purchasing.view"><InventoryGate><GoodsReceiptsPage /></InventoryGate></Guard>} />
            <Route path="purchasing/invoices" element={<Guard permission="purchasing.view"><InventoryGate><SupplierInvoicesPage /></InventoryGate></Guard>} />
            <Route path="purchasing/returns" element={<Guard permission="purchasing.view"><InventoryGate><SupplierReturnsPage /></InventoryGate></Guard>} />
            <Route path="inventory/transfers" element={<Guard permission="inventory.view"><InventoryGate><TransfersPage /></InventoryGate></Guard>} />
            <Route path="inventory/production" element={<Guard permission="inventory.view"><InventoryGate><ProductionPage /></InventoryGate></Guard>} />
            <Route path="inventory/reports" element={<Guard permission="inventory.view"><InventoryGate><StockReportsPage /></InventoryGate></Guard>} />
            <Route path="inventory/reorder" element={<Guard permission="inventory.view"><InventoryGate><ReorderPage /></InventoryGate></Guard>} />
            <Route path="sync-conflicts" element={<Guard permission="sync.conflicts.manage"><ConflictsPage /></Guard>} />
            <Route path="cash-drawers" element={<Guard permission="branches.manage"><CashDrawersPage /></Guard>} />
            <Route path="qr" element={<Guard permission="qr.manage" module="qr"><TableCodesPage /></Guard>} />
            <Route path="audit" element={<Guard permission="audit.view"><AuditLogPage /></Guard>} />
            <Route path="customers" element={<Guard permission="customers.view" module="customers"><CustomersPage /></Guard>} />
            <Route path="customers/:customerId" element={<Guard permission="customers.view" module="customers"><CustomerDetailPage /></Guard>} />
            <Route path="loyalty" element={<Guard permission="customers.view" module="customers"><LoyaltySettingsPage /></Guard>} />
            <Route path="feedback" element={<Guard permission="customers.feedback" module="customers"><FeedbackPage /></Guard>} />
            <Route path="segments" element={<Guard permission="customers.view" module="customers"><SegmentsPage /></Guard>} />
            <Route path="employees" element={<Guard permission="staff.manage"><EmployeesPage /></Guard>} />
            <Route path="rota" element={<Guard permission="rota.manage"><RotaPage /></Guard>} />
            <Route path="clock" element={<Guard permission="attendance.clock"><ClockPage /></Guard>} />
            <Route path="timesheets" element={<Guard permission="attendance.manage"><TimesheetPage /></Guard>} />
            <Route path="finance/reconciliation" element={<Guard permission="finance.view"><ReconciliationPage /></Guard>} />
            <Route path="finance/expenses" element={<Guard permission="finance.view"><ExpensesPage /></Guard>} />
            <Route path="finance/tax" element={<Guard permission="finance.view"><TaxSummaryPage /></Guard>} />
            <Route path="finance/journal" element={<Guard permission="finance.export"><JournalPage /></Guard>} />
            <Route path="finance/close" element={<Guard permission="finance.view"><ClosePage /></Guard>} />
            <Route path="reservations" element={<Guard permission="reservations.view" module="reservations"><ReservationsPage /></Guard>} />
            <Route path="waitlist" element={<Guard permission="reservations.view" module="reservations"><WaitlistPage /></Guard>} />
            <Route path="online" element={<Guard permission="online.view" module="online_ordering"><OnlineSettingsPage /></Guard>} />
            <Route path="online/orders" element={<Guard permission="online.orders" module="online_ordering"><OnlineQueuePage /></Guard>} />
            <Route path="kiosks" element={<Guard permission="kiosk.manage" module="kiosk"><KiosksPage /></Guard>} />
            <Route path="notifications" element={<NotificationsPage />} />
            <Route path="webhooks" element={<Guard permission="integrations.manage"><WebhooksPage /></Guard>} />
            <Route path="api-keys" element={<Guard permission="apikeys.manage"><ApiKeysPage /></Guard>} />
            <Route path="integrations" element={<Guard permission="integrations.view"><IntegrationHealthPage /></Guard>} />
            <Route path="reports" element={<Guard permission="reports.view" module="reports"><ReportsPage /></Guard>} />
            <Route path="reports/:report" element={<Guard permission="reports.view" module="reports"><ReportsPage /></Guard>} />
          </Route>
          <Route path="/pos/receipt/:billId" element={<RequireAuth><Guard permission="orders.view"><ReceiptPage /></Guard></RequireAuth>} />
          <Route path="/pos" element={<RequireAuth><Guard permission="orders.view"><PosLayout /></Guard></RequireAuth>}>
            <Route index element={<PosHome />} />
            <Route path="orders" element={<OrdersPage />} />
            <Route path="orders/:orderId" element={<OrderScreen />} />
            <Route path="offline" element={<OfflineSale />} />
            <Route path="clock" element={<Guard permission="attendance.clock"><ClockPage /></Guard>} />
            <Route path="history/:orderId" element={<OrderDetailPage />} />
            <Route path="shift/close" element={<Guard permission="pos.shift"><CloseShiftPage /></Guard>} />
            <Route path="shift/:shiftId/report" element={<Guard permission="pos.shift"><CashUpReport /></Guard>} />
          </Route>
          <Route path="/kds/wastage" element={<RequireAuth><Guard permission="inventory.wastage"><InventoryGate><KitchenWastage /></InventoryGate></Guard></RequireAuth>} />
          <Route path="/kds" element={<RequireAuth><Guard permission="kds.view"><StationPicker /></Guard></RequireAuth>} />
          <Route path="/kds/:stationId" element={<RequireAuth><Guard permission="kds.view"><TicketBoard /></Guard></RequireAuth>} />
          <Route path="/platform/*" element={<PlatformApp />} />
          <Route path="*" element={<NotBuilt name="Page not found" />} />
        </Routes>
        </Suspense>
      </div>
    </AuthProvider>
  )
}
