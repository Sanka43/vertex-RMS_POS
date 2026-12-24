import { Field, Select } from '../../shared/ui'
import type { Location } from './inventoryShared'

/** Store picker; hidden when the branch has only its default store. '' = default store. */
export function LocationSelect({ locations, value, onChange }: { locations: Location[]; value: string; onChange: (id: string) => void }) {
  if (locations.length < 2) return null
  return (
    <div className="w-48">
      <Field label="Store">
        <Select value={value} onChange={(e) => onChange(e.target.value)}>
          <option value="">{locations.find((l) => l.is_default)?.name ?? 'Default'} (default)</option>
          {locations.filter((l) => !l.is_default).map((l) => <option key={l.id} value={l.id}>{l.name}</option>)}
        </Select>
      </Field>
    </div>
  )
}
