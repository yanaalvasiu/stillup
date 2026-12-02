import type { InputHTMLAttributes, ReactNode } from 'react'
import { useAuth } from './auth'

export function AuthLayout({ title, subtitle, children }: { title: string; subtitle?: string; children: ReactNode }) {
  return (
    <main className="mx-auto flex min-h-screen max-w-sm flex-col justify-center px-4 py-10">
      <img src="/logo.png" alt="stillup" className="mx-auto size-12" />
      <h1 className="mt-4 text-center text-xl font-semibold tracking-tight">{title}</h1>
      {subtitle && <p className="mt-1 text-center text-sm text-neutral-500">{subtitle}</p>}
      <div className="mt-6 rounded-xl border border-neutral-200 p-5 shadow-sm">{children}</div>
    </main>
  )
}

export function Field({ label, error, ...props }: { label: string; error?: string } & InputHTMLAttributes<HTMLInputElement>) {
  return (
    <label className="block text-sm">
      <span className="font-medium">{label}</span>
      <input
        {...props}
        aria-invalid={!!error}
        className="mt-1 block w-full rounded-lg border border-neutral-300 px-3 py-2 text-sm focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-neutral-900 aria-invalid:border-bad"
      />
      {error && <span role="alert" className="mt-1 block text-xs text-red-700">{error}</span>}
    </label>
  )
}

export const buttonClass =
  'w-full rounded-lg bg-neutral-900 px-4 py-2 text-sm font-medium text-white hover:bg-neutral-700 disabled:opacity-50 focus-visible:outline-2 focus-visible:outline-offset-2'

/** Loading or error screen while the session state is unknown; null once it is known. */
export function Splash() {
  const auth = useAuth()
  if (auth.loading) return <p className="p-8 text-center text-sm text-neutral-500" role="status">Loading…</p>
  if (!auth.error) return null
  return (
    <div className="mx-auto max-w-sm p-8 text-center" role="alert">
      <p className="font-medium">Can’t reach the server</p>
      <p className="mt-1 text-sm text-neutral-500">Check that the API is running and its database is migrated.</p>
      <button onClick={() => void auth.refresh()} className="mt-4 rounded-lg border border-neutral-300 px-4 py-2 text-sm font-medium hover:bg-neutral-50">Retry</button>
    </div>
  )
}
