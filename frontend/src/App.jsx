import { useState } from 'react'
import { BrowserRouter, Route, Routes, useLocation } from 'react-router-dom'
import { AuthProvider, useAuth } from './auth/AuthContext'
import AppLayout from './components/AppLayout'
import ErrorBoundary from './components/ErrorBoundary'
import Tour from './components/Tour'
import AuditoriaPage from './pages/AuditoriaPage'
import ChatbotPage from './pages/ChatbotPage'
import Dashboard from './pages/Dashboard'
import LoginPage from './pages/LoginPage'
import ObservacionesPage from './pages/ObservacionesPage'
import OlvidePasswordPage from './pages/OlvidePasswordPage'
import PapeleraPage from './pages/PapeleraPage'
import PerfilPage from './pages/PerfilPage'
import ProductosPage from './pages/ProductosPage'
import PronosticoPage from './pages/PronosticoPage'
import TwoFactorPage from './pages/TwoFactorPage'
import UsuariosPage from './pages/UsuariosPage'
import { TemaProvider } from './tema/TemaContext'
import { TourProvider } from './tour/TourContext'

// Sin sesión: login + 2FA como flujo de 2 pasos simple, sin rutas propias.
// react-router solo entra una vez autenticado, cuando ya hay varias
// pantallas reales con necesidad de URL propia.
function FlujoDeAcceso() {
  const { completeLoginWithToken } = useAuth()
  const [step, setStep] = useState('login')
  const [challenge, setChallenge] = useState(null)
  const [mensaje, setMensaje] = useState('')

  if (step === 'login') {
    return (
      <LoginPage
        mensaje={mensaje}
        onForgotPassword={() => {
          setMensaje('')
          setStep('forgot-password')
        }}
        onSubmitted={({ challengeToken, devCode, token }) => {
          // Interruptor AUTH_TWO_FACTOR_ENABLED=false: el backend ya mandó
          // el token, sin challenge — nos saltamos la pantalla de 2FA.
          if (token) {
            completeLoginWithToken(token)
            return
          }
          setChallenge({ challengeToken, devCode })
          setStep('two-factor')
        }}
      />
    )
  }

  if (step === 'forgot-password') {
    return (
      <OlvidePasswordPage
        onBack={() => setStep('login')}
        onCompleted={() => {
          setMensaje('Contraseña actualizada. Ya puedes iniciar sesión con tu contraseña nueva.')
          setStep('login')
        }}
      />
    )
  }

  return (
    <TwoFactorPage
      challengeToken={challenge.challengeToken}
      devCode={challenge.devCode}
      onBack={() => setStep('login')}
      onVerified={() => {}}
    />
  )
}

// Una pantalla que truena no debe tumbar sidebar/navbar con ella — distinto
// "key" por ruta para que el error no se quede pegado al cambiar de pantalla.
function RutasConLimiteDeError() {
  const location = useLocation()

  return (
    <ErrorBoundary key={location.pathname}>
      <Routes>
        <Route path="/" element={<Dashboard />} />
        <Route path="/productos" element={<ProductosPage />} />
        <Route path="/productos/:id/datos" element={<ObservacionesPage />} />
        <Route path="/pronostico" element={<PronosticoPage />} />
        <Route path="/perfil" element={<PerfilPage />} />
        <Route path="/chatbot" element={<ChatbotPage />} />
        <Route path="/usuarios" element={<UsuariosPage />} />
        <Route path="/papelera" element={<PapeleraPage />} />
        <Route path="/auditoria" element={<AuditoriaPage />} />
      </Routes>
    </ErrorBoundary>
  )
}

function AppContent() {
  const { token } = useAuth()

  if (!token) {
    return <FlujoDeAcceso />
  }

  return (
    <BrowserRouter>
      <TourProvider>
        <AppLayout>
          <RutasConLimiteDeError />
        </AppLayout>
        <Tour />
      </TourProvider>
    </BrowserRouter>
  )
}

export default function App() {
  return (
    <TemaProvider>
      <AuthProvider>
        <AppContent />
      </AuthProvider>
    </TemaProvider>
  )
}
