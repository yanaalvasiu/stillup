import { useId, type InputHTMLAttributes, type ReactNode } from 'react'
import { useAuth } from './auth'

export function AuthLayout({ title, subtitle, children }: { title: string; subtitle?: string; children: ReactNode }) {
  return (
    <main className="mx-auto flex min-h-screen max-w-xs flex-col justify-center px-4 py-10">
      <img src="/logo.png" alt="stillup" className="mx-auto size-10" />
      <h1 className="mt-5 text-center text-lg font-semibold tracking-tight">{title}</h1>
      {subtitle && <p className="mt-1 text-center text-sm text-neutral-500">{subtitle}</p>}
      <div className="mt-6">{children}</div>
    </main>
  )
}

/** Shared control styles; the same look as the monitor form. */
export const inputClass =
  'block w-full rounded-xl border border-neutral-300 bg-white px-3 py-2 text-sm text-neutral-900 shadow-sm placeholder:text-neutral-400 focus:border-neutral-900 focus:outline-none focus:ring-2 focus:ring-neutral-900/10 disabled:bg-neutral-50 aria-invalid:border-red-600 aria-invalid:ring-red-600/10'
export const btn =
  'inline-flex items-center justify-center gap-1.5 rounded-xl border border-neutral-300 bg-white px-3 py-1.5 text-sm font-medium shadow-sm hover:bg-neutral-50 focus-visible:outline-2 focus-visible:outline-offset-2 disabled:opacity-50'
export const btnPrimary =
  'inline-flex items-center justify-center gap-1.5 rounded-xl bg-neutral-900 px-4 py-2 text-sm font-medium text-white shadow-sm hover:bg-neutral-700 focus-visible:outline-2 focus-visible:outline-offset-2 disabled:opacity-50'

/** Labelled input with an inline error. */
export function Field({ label, error, ...props }: { label: string; error?: string } & InputHTMLAttributes<HTMLInputElement>) {
  const id = useId()
  return (
    <div>
      <label htmlFor={id} className="mb-1.5 block text-sm font-medium text-neutral-800">{label}</label>
      <input {...props} id={id} aria-invalid={!!error} aria-describedby={error ? `${id}-err` : undefined} className={inputClass} />
      {error && <span id={`${id}-err`} role="alert" className="mt-1.5 block text-xs text-red-700">{error}</span>}
    </div>
  )
}

export function PageHeader({ title, children }: { title: string; children?: ReactNode }) {
  return (
    <div className="flex flex-wrap items-center gap-3">
      <h1 className="text-xl font-semibold tracking-tight">{title}</h1>
      {children && <div className="ml-auto flex flex-wrap gap-2">{children}</div>}
    </div>
  )
}

export function SectionTitle({ children, aside }: { children: ReactNode; aside?: ReactNode }) {
  return (
    <div className="flex items-center gap-3">
      <h2 className="text-sm font-medium text-neutral-500">{children}</h2>
      {aside && <div className="ml-auto text-sm">{aside}</div>}
    </div>
  )
}

export function EmptyState({ title, children, action }: { title: string; children?: ReactNode; action?: ReactNode }) {
  return (
    <div className="rounded-2xl border border-dashed border-neutral-300 bg-white px-6 py-12 text-center">
      <h2 className="font-medium">{title}</h2>
      {children && <p className="mx-auto mt-1 max-w-sm text-sm text-neutral-500">{children}</p>}
      {action && <div className="mt-5">{action}</div>}
    </div>
  )
}

/** Tinted pill used for statuses and roles, as on the status page. */
export const pill = 'inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-medium'

export function Loading() {
  return (
    <div role="status" aria-label="Loading" className="space-y-3">
      {[0, 1, 2].map((n) => <div key={n} className="h-14 animate-pulse rounded-2xl bg-neutral-100" />)}
    </div>
  )
}

export function ErrorNote({ children, onRetry }: { children: ReactNode; onRetry?: () => void }) {
  return (
    <p role="alert" className="text-sm text-red-700">
      {children}
      {onRetry && <button type="button" onClick={onRetry} className="ml-2 underline underline-offset-2">Retry</button>}
    </p>
  )
}

export const linkClass = 'text-neutral-500 underline-offset-2 hover:text-neutral-900 hover:underline'

export const buttonClass = `${btnPrimary} w-full`

/** Loading or error screen while the session state is unknown; null once it is known. */
export function Splash() {
  const auth = useAuth()
  if (auth.loading) return <p className="p-8 text-center text-sm text-neutral-500" role="status">Loading…</p>
  if (!auth.error) return null
  return (
    <div className="mx-auto max-w-sm p-8 text-center" role="alert">
      <p className="font-medium">Can’t reach the server</p>
      <p className="mt-1 text-sm text-neutral-500">Check that the API is running and its database is migrated.</p>
      <button onClick={() => void auth.refresh()} className={`${btn} mt-4`}>Retry</button>
    </div>
  )
}
