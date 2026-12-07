import { useEffect, useState } from 'react'
import { Link, Route, Routes } from 'react-router-dom'
import { api } from '../shared/api'

const areas = [
  { path: '/admin', name: 'Management', note: 'Business, menu, tables, stock, reports' },
  { path: '/pos', name: 'Point of Sale', note: 'Orders, bills and payments' },
  { path: '/kds', name: 'Kitchen Display', note: 'Tickets by station' },
  { path: '/platform', name: 'Platform', note: 'Restaurant accounts and plans' },
]

function Home() {
  const [server, setServer] = useState('Checking server…')

  useEffect(() => {
    api<{ status: string }>('/health')
      .then(() => setServer('Server is up'))
      .catch((error: Error) => setServer(error.message))
  }, [])

  return (
    <main className="mx-auto max-w-3xl p-8">
      <h1 className="text-2xl font-semibold">Universal RMS</h1>
      <p className="mt-1 text-sm text-slate-500" role="status">{server}</p>
      <ul className="mt-6 grid gap-4 sm:grid-cols-2">
        {areas.map((area) => (
          <li key={area.path}>
            <Link to={area.path} className="block rounded-lg border border-slate-200 bg-white p-5 hover:border-slate-400">
              <span className="font-medium">{area.name}</span>
              <span className="mt-1 block text-sm text-slate-500">{area.note}</span>
            </Link>
          </li>
        ))}
      </ul>
    </main>
  )
}

function NotBuilt({ name }: { name: string }) {
  return (
    <main className="mx-auto max-w-3xl p-8">
      <h1 className="text-2xl font-semibold">{name}</h1>
      <p className="mt-2 text-slate-500">This area is not built yet.</p>
      <Link to="/" className="mt-4 inline-block underline">Back</Link>
    </main>
  )
}

export default function App() {
  return (
    <div className="min-h-screen bg-slate-50 text-slate-900">
      <Routes>
        <Route path="/" element={<Home />} />
        {areas.map((area) => (
          <Route key={area.path} path={`${area.path}/*`} element={<NotBuilt name={area.name} />} />
        ))}
        <Route path="*" element={<NotBuilt name="Page not found" />} />
      </Routes>
    </div>
  )
}
