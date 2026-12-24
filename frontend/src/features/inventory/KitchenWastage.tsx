import { Link } from 'react-router-dom'
import WastagePage from './WastagePage'

/** Wastage for kitchen logins, who land on /kds and never see the admin shell (m11-spec §a "kitchen-friendly"). */
export default function KitchenWastage() {
  return (
    <div className="min-h-screen bg-slate-50 p-4">
      <div className="mx-auto max-w-3xl">
        <Link to="/kds" className="mb-3 inline-block rounded-md border border-slate-300 bg-white px-4 py-2 text-sm font-medium hover:bg-slate-100">← Back to kitchen</Link>
        <WastagePage />
      </div>
    </div>
  )
}
