import { Link, Navigate, Route, Routes } from 'react-router-dom'
import AdminLayout, { AdminHome, Guard } from '../features/admin/AdminLayout'
import AuditLogPage from '../features/admin/AuditLogPage'
import BranchesPage from '../features/admin/BranchesPage'
import TaxPage from '../features/admin/TaxPage'
import UsersPage from '../features/admin/UsersPage'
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
            <Route path="users" element={<Guard permission="users.view"><UsersPage /></Guard>} />
            <Route path="audit" element={<Guard permission="audit.view"><AuditLogPage /></Guard>} />
          </Route>
          <Route path="/pos/*" element={<RequireAuth><NotBuilt name="Point of Sale" /></RequireAuth>} />
          <Route path="/kds/*" element={<RequireAuth><NotBuilt name="Kitchen Display" /></RequireAuth>} />
          <Route path="/platform/*" element={<NotBuilt name="Platform" />} />
          <Route path="*" element={<NotBuilt name="Page not found" />} />
        </Routes>
      </div>
    </AuthProvider>
  )
}
