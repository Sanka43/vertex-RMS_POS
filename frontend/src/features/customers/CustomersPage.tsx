import { useCallback, useEffect, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { apiPage } from '../../shared/api'
import { formatRs } from '../../shared/format'
import { useLoad } from '../../shared/hooks'
import { Badge, Button, Input, PageHeader, Pagination, Select, Status } from '../../shared/ui'
import { useAuth } from '../../shared/use-auth'
import CustomerForm from './CustomerForm'
import { customerName, STATUS_TONE, type Customer } from './customersShared'

/** /admin/customers (m8-spec Frontend 1): search, list, add. */
export default function CustomersPage() {
  const { can } = useAuth()
  const navigate = useNavigate()
  const [text, setText] = useState('')
  const [q, setQ] = useState('')
  const [status, setStatus] = useState('')
  const [page, setPage] = useState(1)
  const [adding, setAdding] = useState(false)

  useEffect(() => {
    const t = setTimeout(() => { setQ(text.trim()); setPage(1) }, 300)
    return () => clearTimeout(t)
  }, [text])

  const list = useLoad(useCallback(() => apiPage<Customer>('/customers', { query: { q, status, page } }), [q, status, page]))
  const items = list.data?.items ?? []

  return (
    <div>
      <PageHeader title="Customers">
        {can('customers.manage') && <Button onClick={() => setAdding(true)}>Add customer</Button>}
      </PageHeader>
      <div className="mb-4 flex flex-wrap gap-2">
        <div className="min-w-56 flex-1"><Input type="search" aria-label="Search customers" placeholder="Search name, phone, email or code" value={text} onChange={(e) => setText(e.target.value)} /></div>
        <div className="w-40">
          <Select aria-label="Status" value={status} onChange={(e) => { setStatus(e.target.value); setPage(1) }}>
            <option value="">All statuses</option><option value="active">Active</option><option value="inactive">Inactive</option><option value="anonymised">Anonymised</option>
          </Select>
        </div>
      </div>
      <Status loading={list.loading && !list.data} error={list.error} empty={!list.loading && !items.length} onRetry={list.reload} />
      {items.length > 0 && (
        <div className={`overflow-x-auto rounded-lg border border-slate-200 bg-white ${list.loading ? 'opacity-60' : ''}`}>
          <table className="w-full text-sm">
            <thead className="bg-slate-50 text-left text-xs text-slate-500">
              <tr><th className="px-3 py-2">Code</th><th className="px-3 py-2">Name</th><th className="px-3 py-2">Phone</th><th className="px-3 py-2 text-right">Visits</th><th className="px-3 py-2 text-right">Spend</th><th className="px-3 py-2">Last visit</th><th className="px-3 py-2">Status</th></tr>
            </thead>
            <tbody>
              {items.map((c) => (
                <tr key={c.id} className="border-t border-slate-100 hover:bg-slate-50">
                  <td className="px-3 py-2 font-mono text-xs">{c.customer_code}</td>
                  <td className="px-3 py-2"><Link className="underline" to={`/admin/customers/${c.id}`}>{customerName(c)}</Link></td>
                  <td className="px-3 py-2">{c.phone ?? '—'}</td>
                  <td className="px-3 py-2 text-right tabular-nums">{c.visit_count}</td>
                  <td className="px-3 py-2 text-right tabular-nums">{formatRs(c.total_spend)}</td>
                  <td className="px-3 py-2">{c.last_visit_on ?? '—'}</td>
                  <td className="px-3 py-2"><Badge tone={STATUS_TONE[c.status]}>{c.status}</Badge></td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
      {list.data && <Pagination page={page} total={list.data.meta.total} perPage={list.data.meta.per_page} onPage={setPage} />}
      {adding && <CustomerForm onClose={() => setAdding(false)} onSaved={(c) => navigate(`/admin/customers/${c.id}`)} onUseExisting={(id) => navigate(`/admin/customers/${id}`)} />}
    </div>
  )
}
