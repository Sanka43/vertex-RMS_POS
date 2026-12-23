import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import '../index.css'
import QrApp from '../features/qr-public/QrApp'

// M10b §10: public customer entry. Imports nothing from shared/ (no auth, admin or POS code).
createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <QrApp />
  </StrictMode>,
)
