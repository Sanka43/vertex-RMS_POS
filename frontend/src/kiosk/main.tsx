import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import '../index.css'
import KioskApp from '../features/kiosk-public/KioskApp'

// M13b: public kiosk entry. Like the QR entry, it imports nothing from shared/ (no auth, admin or POS code).
createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <KioskApp />
  </StrictMode>,
)
