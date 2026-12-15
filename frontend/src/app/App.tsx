import { Link, Navigate, Route, Routes } from 'react-router-dom'
import AdminLayout, { AdminHome, Guard } from '../features/admin/AdminLayout'
import AuditLogPage from '../features/admin/AuditLogPage'
import BranchesPage from '../features/admin/BranchesPage'
import TaxPage from '../features/admin/TaxPage'
import UsersPage from '../features/admin/UsersPage'
import BranchMenuPage from '../features/menu/BranchMenuPage'
import ItemPage from '../features/menu/ItemPage'
import MenuPage from '../features/menu/MenuPage'
import ModifiersPage from '../features/menu/ModifiersPage'
import TablesPage from '../features/tables/TablesPage'
import PosLayout from '../features/pos/PosLayout'
import PosHome from '../features/pos/PosHome'
import OrderScreen from '../features/pos/OrderScreen'
import OrdersPage from '../features/pos/OrdersPage'
import OrderDetailPage from '../features/pos/OrderDetailPage'
import ReceiptPage from '../features/pos/ReceiptPage'
import StationPicker from '../features/kds/StationPicker'
import TicketBoard from '../features/kds/TicketBoard'
import StationsPage from '../features/kds/StationsPage'
import RoutingPage from '../features/kds/RoutingPage'
import LoginPage from '../features/auth/LoginPage'
import { AuthProvider, RequireAuth } from '../shared/auth'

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
        <Routes>
          <Route path="/" element={<Navigate to="/admin" replace />} />
          <Route path="/login" element={<LoginPage />} />
          <Route path="/admin" element={<RequireAuth><AdminLayout /></RequireAuth>}>
            <Route index element={<AdminHome />} />
            <Route path="branches" element={<Guard permission="branches.view"><BranchesPage /></Guard>} />
            <Route path="tax" element={<Guard permission="branches.view"><TaxPage /></Guard>} />
            <Route path="menu" element={<Guard permission="menu.view"><MenuPage /></Guard>} />
            <Route path="menu/items/:itemId" element={<Guard permission="menu.view"><ItemPage /></Guard>} />
            <Route path="menu/modifiers" element={<Guard permission="menu.view"><ModifiersPage /></Guard>} />
            <Route path="branch-menu" element={<Guard permission="menu.view"><BranchMenuPage /></Guard>} />
            <Route path="tables" element={<Guard permission="tables.view"><TablesPage /></Guard>} />
            <Route path="users" element={<Guard permission="users.view"><UsersPage /></Guard>} />
            <Route path="orders" element={<Guard permission="orders.view"><OrdersPage /></Guard>} />
            <Route path="orders/:orderId" element={<Guard permission="orders.view"><OrderDetailPage /></Guard>} />
            <Route path="kitchen/stations" element={<Guard permission="kds.stations.manage"><StationsPage /></Guard>} />
            <Route path="kitchen/routing" element={<Guard permission="kds.stations.manage"><RoutingPage /></Guard>} />
            <Route path="audit" element={<Guard permission="audit.view"><AuditLogPage /></Guard>} />
          </Route>
          <Route path="/pos/receipt/:billId" element={<RequireAuth><Guard permission="orders.view"><ReceiptPage /></Guard></RequireAuth>} />
          <Route path="/pos" element={<RequireAuth><Guard permission="orders.view"><PosLayout /></Guard></RequireAuth>}>
            <Route index element={<PosHome />} />
            <Route path="orders" element={<OrdersPage />} />
            <Route path="orders/:orderId" element={<OrderScreen />} />
            <Route path="history/:orderId" element={<OrderDetailPage />} />
          </Route>
          <Route path="/kds" element={<RequireAuth><Guard permission="kds.view"><StationPicker /></Guard></RequireAuth>} />
          <Route path="/kds/:stationId" element={<RequireAuth><Guard permission="kds.view"><TicketBoard /></Guard></RequireAuth>} />
          <Route path="/platform/*" element={<NotBuilt name="Platform" />} />
          <Route path="*" element={<NotBuilt name="Page not found" />} />
        </Routes>
      </div>
    </AuthProvider>
  )
}
