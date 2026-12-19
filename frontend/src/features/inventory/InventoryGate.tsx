import type { ReactNode } from 'react'
import { useInventoryModule } from './inventoryShared'

/** Shows inventory pages only when the tenant's licence includes the inventory module. */
export default function InventoryGate({ children }: { children: ReactNode }) {
  return useInventoryModule() ? children : <p className="text-slate-500">Inventory is not part of your plan.</p>
}
