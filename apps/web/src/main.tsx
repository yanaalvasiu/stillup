import { StrictMode } from 'react'
import { createRoot } from 'react-dom/client'
import { BrowserRouter, Route, Routes } from 'react-router-dom'
import { AuthProvider } from './auth'
import Dashboard from './Dashboard'
import IncidentDetail from './IncidentDetail'
import Incidents from './Incidents'
import MonitorDetail from './MonitorDetail'
import MonitorForm from './MonitorForm'
import './index.css'
import AlertChannels from './AlertChannels'
import AcceptInvite from './AcceptInvite'
import CreateAccount from './CreateAccount'
import ForgotPassword from './ForgotPassword'
import Login from './Login'
import ResetPassword from './ResetPassword'
import Setup from './Setup'
import Shell from './Shell'
import Team from './Team'
import StatusSubscription from './StatusSubscription'
import StatusPage from './StatusPage'

createRoot(document.getElementById('root')!).render(
  <StrictMode>
    <BrowserRouter>
      <AuthProvider>
        <Routes>
          <Route path="/status/:workspace" element={<StatusPage />} />
          <Route path="/status-subscription" element={<StatusSubscription />} />
          <Route path="/setup" element={<Setup />} />
          <Route path="/login" element={<Login />} />
          <Route path="/create-account" element={<CreateAccount />} />
          <Route path="/accept-invite" element={<AcceptInvite />} />
          <Route path="/forgot-password" element={<ForgotPassword />} />
          <Route path="/reset-password" element={<ResetPassword />} />
          <Route element={<Shell />}>
            <Route index element={<Dashboard />} />
            <Route path="monitors/new" element={<MonitorForm />} />
            <Route path="monitors/:id" element={<MonitorDetail />} />
            <Route path="monitors/:id/edit" element={<MonitorForm />} />
            <Route path="incidents" element={<Incidents />} />
            <Route path="incidents/:id" element={<IncidentDetail />} />
            <Route path="alerts" element={<AlertChannels />} />
            <Route path="team" element={<Team />} />
          </Route>
        </Routes>
      </AuthProvider>
    </BrowserRouter>
  </StrictMode>,
)
