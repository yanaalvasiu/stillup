import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api, ApiError } from './api'

type Channel = { id: string; type: 'email' | 'webhook'; name: string; url: string | null; created_at: string }
type Created = Channel & { secret: string | null }

/** Owners and admins only. Secrets appear once, right after a webhook channel is created. */
export default function AlertChannels({ workspaceId }: { workspaceId: string }) {
  const base = `/workspaces/${workspaceId}/alert-channels`
  const [channels, setChannels] = useState<Channel[]>([])
  const [type, setType] = useState<'email' | 'webhook'>('email')
  const [error, setError] = useState('')
  const [status, setStatus] = useState('')
  const [secret, setSecret] = useState<{ name: string; value: string } | null>(null)

  const load = useCallback(async () => {
    setChannels((await api<Channel[]>(base)) ?? [])
  }, [base])

  useEffect(() => {
    load().catch(() => setError('Could not load alert channels.'))
  }, [load])

  function fail(e: unknown) {
    setStatus('')
    setError(e instanceof ApiError ? (e.errors.url?.[0] ?? e.errors.name?.[0] ?? e.message) : 'Could not reach the server.')
  }

  async function add(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const form = e.currentTarget
    const f = new FormData(form)
    setError('')
    setStatus('')
    try {
      const created = await api<Created>(base, 'POST', {
        type,
        name: f.get('name'),
        url: type === 'webhook' ? f.get('url') : null,
      })
      if (created?.secret) setSecret({ name: created.name, value: created.secret })
      setStatus(`Added ${created?.name}.`)
      form.reset()
      setType('email')
      await load()
    } catch (err) {
      fail(err)
    }
  }

  async function test(c: Channel) {
    setError('')
    setStatus('')
    try {
      await api(`${base}/${c.id}/test`, 'POST')
      setStatus(`Test sent to ${c.name}.`)
    } catch (err) {
      fail(err)
    }
  }

  async function remove(c: Channel) {
    if (!confirm(`Remove ${c.name}? Pending alerts to it will not be sent.`)) return
    setError('')
    setStatus('')
    try {
      await api(`${base}/${c.id}`, 'DELETE')
      await load()
    } catch (err) {
      fail(err)
    }
  }

  return (
    <>
      <h2 className="mt-10 text-sm font-medium text-neutral-500">Alert channels</h2>
      {error && <p role="alert" className="mt-3 text-sm text-red-700">{error}</p>}
      {status && <p role="status" className="mt-3 text-sm text-neutral-600">{status}</p>}
      {secret && (
        <div role="status" className="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm">
          <p className="font-medium">Signing secret for {secret.name}. It will not be shown again.</p>
          <code className="mt-1 block break-all font-mono text-xs">{secret.value}</code>
          <button onClick={() => setSecret(null)} className="mt-2 text-neutral-600 hover:text-neutral-900">I have saved it</button>
        </div>
      )}

      <form onSubmit={add} className="mt-4 flex flex-wrap items-end gap-3">
        <select value={type} onChange={(e) => setType(e.target.value as 'email' | 'webhook')} aria-label="Channel type" className="border-0 border-b border-neutral-500 bg-transparent py-2 text-sm focus:outline-none">
          <option value="email">Email to members</option>
          <option value="webhook">Webhook</option>
        </select>
        <input name="name" required maxLength={80} placeholder="Name" aria-label="Channel name" className="min-w-40 flex-1 border-0 border-b border-neutral-500 bg-transparent py-2 text-sm placeholder:text-neutral-500 focus:border-neutral-900 focus:outline-none" />
        {type === 'webhook' && (
          <input name="url" type="url" required placeholder="https://" aria-label="Webhook URL" className="min-w-60 flex-1 border-0 border-b border-neutral-500 bg-transparent py-2 text-sm placeholder:text-neutral-500 focus:border-neutral-900 focus:outline-none" />
        )}
        <button className="rounded-lg bg-neutral-900 px-4 py-2 text-sm font-medium text-white hover:bg-neutral-700">Add channel</button>
      </form>

      <ul className="mt-4 divide-y divide-neutral-100 text-sm">
        {channels.map((c) => (
          <li key={c.id} className="flex items-center gap-3 py-2.5">
            <span className="font-medium">{c.name}</span>
            <span className="text-neutral-500">{c.type === 'email' ? 'Email to members' : c.url}</span>
            <span className="ml-auto flex gap-4">
              <button onClick={() => void test(c)} className="text-neutral-600 hover:text-neutral-900">Send test</button>
              <button onClick={() => void remove(c)} className="text-neutral-500 hover:text-red-700">Remove</button>
            </span>
          </li>
        ))}
        {channels.length === 0 && <li className="py-2.5 text-neutral-500">No alert channels yet.</li>}
      </ul>
    </>
  )
}
