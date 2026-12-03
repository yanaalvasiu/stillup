import { useEffect, useId, useRef, useState, type FormEvent } from 'react'
import { Link, Navigate, useNavigate, useParams } from 'react-router-dom'
import { api, ApiError } from './api'
import { useWorkspace, type Monitor } from './monitors'
import { Loading, PageHeader, btn, btnPrimary, inputClass } from './ui'

const input = inputClass

function Row({ name, label, hint, error, children }: { name: string; label: string; hint?: string; error?: string; children: (p: object) => React.ReactNode }) {
  const id = useId()
  const describedBy = [hint && `${id}-hint`, error && `${id}-err`].filter(Boolean).join(' ') || undefined
  return (
    <div>
      <label htmlFor={id} className="mb-1.5 block text-sm font-medium text-neutral-800">{label}</label>
      {children({ id, name, 'aria-invalid': !!error, 'aria-describedby': describedBy })}
      {hint && <p id={`${id}-hint`} className="mt-1.5 text-xs text-neutral-500">{hint}</p>}
      {error && <span id={`${id}-err`} role="alert" className="mt-1.5 block text-xs text-red-700">{error}</span>}
    </div>
  )
}

const toggle = 'flex cursor-pointer items-start gap-3 rounded-xl border border-neutral-300 p-3 has-[:checked]:border-neutral-900 has-[:checked]:bg-neutral-50'

export default function MonitorForm() {
  const { id } = useParams()
  const { ws, canEdit } = useWorkspace()
  const navigate = useNavigate()
  const form = useRef<HTMLFormElement>(null)
  const [m, setM] = useState<Monitor | null>(null)
  const [errors, setErrors] = useState<Record<string, string[]>>({})
  const [message, setMessage] = useState('')
  const [busy, setBusy] = useState(false)
  const editing = !!id

  useEffect(() => {
    if (!ws || !id) return
    api<Monitor>(`/workspaces/${ws.id}/monitors/${id}`).then(setM).catch(() => setMessage('Could not load the monitor.'))
  }, [ws, id])

  // Move focus to the first field the server rejected.
  useEffect(() => {
    form.current?.querySelector<HTMLElement>('[aria-invalid="true"]')?.focus()
  }, [errors])

  if (!ws) return null
  if (!canEdit) return <Navigate to="/" replace />

  async function submit(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const f = new FormData(e.currentTarget)
    const body = {
      name: f.get('name'),
      url: f.get('url'),
      method: f.get('method'),
      interval_seconds: Number(f.get('interval_seconds')),
      timeout_ms: Math.round(Number(f.get('timeout_s')) * 1000),
      status_min: Number(f.get('status_min')),
      status_max: Number(f.get('status_max')),
      published: f.get('published') === 'on',
      show_latency: f.get('show_latency') === 'on',
    }
    setBusy(true)
    setErrors({})
    setMessage('')
    try {
      const saved = await api<Monitor>(`/workspaces/${ws!.id}/monitors${editing ? `/${id}` : ''}`, editing ? 'PATCH' : 'POST', body)
      navigate(`/monitors/${saved!.id}`)
    } catch (err) {
      if (err instanceof ApiError && err.status === 422) {
        // The form shows seconds; map the API's ms field back onto it.
        setErrors({ ...err.errors, timeout_s: err.errors.timeout_ms ?? [] })
      } else {
        setMessage(err instanceof ApiError ? err.message : 'Could not reach the server.')
      }
    } finally {
      setBusy(false)
    }
  }

  if (editing && !m) return message ? <p role="alert" className="text-sm text-red-700">{message}</p> : <Loading />
  const e = (k: string) => errors[k]?.[0]

  return (
    <>
      <PageHeader title={editing ? 'Edit monitor' : 'Add monitor'} />
      <form ref={form} onSubmit={submit} noValidate className="mt-6 grid max-w-2xl gap-6" key={m?.id ?? 'new'}>
        <fieldset className="grid gap-4 rounded-2xl border border-line bg-white shadow-card p-4 sm:p-5"><legend className="px-1 text-sm font-semibold">Target</legend><p className="-mt-1 text-xs text-neutral-500">What to check.</p>
        <Row name="name" label="Name" error={e('name')}>
          {(p) => <input {...p} required maxLength={120} defaultValue={m?.name} className={input} />}
        </Row>
        <Row name="url" label="URL" hint="Private and internal addresses are blocked and reported as “blocked”, not as downtime." error={e('url')}>
          {(p) => <input {...p} type="url" required inputMode="url" autoCapitalize="none" spellCheck={false} placeholder="https://example.com/health" defaultValue={m?.url} className={input} />}
        </Row>
        </fieldset>
        <fieldset className="grid gap-4 rounded-2xl border border-line bg-white shadow-card p-4 sm:p-5"><legend className="px-1 text-sm font-semibold">Schedule</legend><p className="-mt-1 text-xs text-neutral-500">How often, and what counts as up.</p>
        <div className="grid gap-4 sm:grid-cols-2">
          <Row name="method" label="Method" error={e('method')}>
            {(p) => <select {...p} defaultValue={m?.method ?? 'GET'} className={input}><option>GET</option><option>HEAD</option></select>}
          </Row>
          <Row name="interval_seconds" label="Check every" error={e('interval_seconds')}>
            {(p) => (
              <select {...p} defaultValue={m?.interval_seconds ?? 60} className={input}>
                <option value={30}>30 seconds</option>
                <option value={60}>1 minute</option>
                <option value={300}>5 minutes</option>
              </select>
            )}
          </Row>
        </div>
        <div className="grid grid-cols-1 gap-4 sm:grid-cols-3">
          <Row name="timeout_s" label="Timeout (s)" hint="1 to 30, under the interval" error={e('timeout_s')}>
            {(p) => <input {...p} type="number" inputMode="numeric" min={1} max={30} step={1} required defaultValue={(m?.timeout_ms ?? 10000) / 1000} className={input} />}
          </Row>
          <Row name="status_min" label="OK status from" error={e('status_min')}>
            {(p) => <input {...p} type="number" inputMode="numeric" min={100} max={599} required defaultValue={m?.status_min ?? 200} className={input} />}
          </Row>
          <Row name="status_max" label="OK status to" error={e('status_max')}>
            {(p) => <input {...p} type="number" inputMode="numeric" min={100} max={599} required defaultValue={m?.status_max ?? 299} className={input} />}
          </Row>
        </div>
        </fieldset>
        <fieldset className="grid gap-4 rounded-2xl border border-line bg-white shadow-card p-4 sm:p-5"><legend className="px-1 text-sm font-semibold">Status page</legend><p className="-mt-1 text-xs text-neutral-500">Choose what visitors of your public page see.</p>
        <div className="grid gap-3">
          <label className={toggle}>
            <input type="checkbox" name="published" defaultChecked={m?.published ?? false} className="mt-0.5 size-4 accent-neutral-900" />
            <span className="text-sm">
              <span className="block font-medium text-neutral-800">Show on the public status page</span>
              <span className="block text-xs text-neutral-500">Anyone with the page link sees this monitor's name and its status, but not its URL.</span>
            </span>
          </label>
          <label className={toggle}>
            <input type="checkbox" name="show_latency" defaultChecked={m?.show_latency ?? false} className="mt-0.5 size-4 accent-neutral-900" />
            <span className="text-sm">
              <span className="block font-medium text-neutral-800">Show response time on the public status page</span>
              <span className="block text-xs text-neutral-500">Only applies when shown on the page. Visitors see the average response time per bar, nothing more detailed.</span>
            </span>
          </label>
        </div>
        </fieldset>
        {editing && <p className="text-xs text-neutral-500">Changing the URL, method, timeout or status range starts fresh: earlier failures no longer count.</p>}
        {message && <p role="alert" className="text-sm text-red-700">{message}</p>}
        <div className="flex gap-3 border-t border-line pt-5">
          <button type="submit" disabled={busy} className={btnPrimary}>
            {editing ? 'Save changes' : 'Add monitor'}
          </button>
          <Link to={editing ? `/monitors/${id}` : '/'} className={`${btn} px-4 py-2`}>Cancel</Link>
        </div>
      </form>
    </>
  )
}
