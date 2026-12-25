import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import '../index.css'
import OnlineApp from '../features/online-public/OnlineApp'

// M13b: public online store entry. Like the QR entry, it imports nothing from shared/ (no auth, admin or POS code).
createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <OnlineApp />
  </StrictMode>,
)
