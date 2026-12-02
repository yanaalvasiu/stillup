import { createContext, useCallback, useContext, useEffect, useState, type ReactNode } from 'react'
import { api, ApiError, type User } from './api'

type State =
  | { loading: true; error: false }
  | { loading: false; error: true }
  | { loading: false; error: false; installed: boolean; user: User | null }
type Ctx = State & { refresh: () => Promise<void> }

const AuthContext = createContext<Ctx | null>(null)

export function AuthProvider({ children }: { children: ReactNode }) {
  const [state, setState] = useState<State>({ loading: true, error: false })

  const refresh = useCallback(async () => {
    setState({ loading: true, error: false })
    const setup = await api<{ installed: boolean }>('/setup')
    let user: User | null = null
    if (setup?.installed) {
      try {
        user = await api<User>('/user')
      } catch (e) {
        if (!(e instanceof ApiError && e.status === 401)) throw e
      }
    }
    setState({ loading: false, error: false, installed: !!setup?.installed, user })
  }, [])

  useEffect(() => {
    refresh().catch(() => setState({ loading: false, error: true }))
  }, [refresh])

  return <AuthContext value={{ ...state, refresh }}>{children}</AuthContext>
}

export function useAuth() {
  const ctx = useContext(AuthContext)
  if (!ctx) throw new Error('useAuth outside AuthProvider')
  return ctx
}
