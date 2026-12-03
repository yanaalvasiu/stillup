import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api, ApiError } from './api'
import { useWorkspace } from './monitors'
import { EmptyState, ErrorNote, PageHeader, btn, btnPrimary, inputClass } from './ui'

type ChannelType = 'email' | 'webhook' | 'discord' | 'telegram'
const TYPE_LABEL: Record<ChannelType, string> = { email: 'Email to members', webhook: 'Webhook', discord: 'Discord', telegram: 'Telegram' }
type Channel = { id: string; type: ChannelType; name: string; url: string | null; created_at: string }
type Created = Channel & { secret: string | null }

/** Owners and admins only. Secrets appear once, right after a webhook channel is created. */
export default function AlertChannelsPage() {
  const { ws } = useWorkspace()
  if (!ws) return null
  if (ws.role !== 'owner' && ws.role !== 'admin') {
    return (
      <>
        <PageHeader title="Alert channels" />
        <div className="mt-6"><EmptyState title="Owners and admins only">Ask an owner or admin to set up where incident alerts go.</EmptyState></div>
      </>
    )
  }
  return <Channels workspaceId={ws.id} />
}

function Channels({ workspaceId }: { workspaceId: string }) {
  const base = `/workspaces/${workspaceId}/alert-channels`
  const [channels, setChannels] = useState<Channel[] | null>(null)
  const [type, setType] = useState<ChannelType>('email')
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
    setError(e instanceof ApiError ? (e.errors.url?.[0] ?? e.errors.bot_token?.[0] ?? e.errors.chat_id?.[0] ?? e.errors.name?.[0] ?? e.message) : 'Could not reach the server.')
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
        url: type === 'webhook' || type === 'discord' ? f.get('url') : null,
        ...(type === 'telegram' && { bot_token: f.get('bot_token'), chat_id: f.get('chat_id') }),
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
      <PageHeader title="Alert channels" />
      <p className="mt-1 text-sm text-neutral-500">Where stillup sends an alert when a monitor goes down or recovers.</p>
      {error && <div className="mt-3"><ErrorNote>{error}</ErrorNote></div>}
      {status && <p role="status" className="mt-3 text-sm text-neutral-600">{status}</p>}
      {secret && (
        <div role="status" className="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-sm">
          <p className="font-medium">Signing secret for {secret.name}. It will not be shown again.</p>
          <code className="mt-1 block break-all font-mono text-xs">{secret.value}</code>
          <button onClick={() => setSecret(null)} className="mt-2 text-neutral-600 hover:text-neutral-900">I have saved it</button>
        </div>
      )}

      {channels?.length === 0 && (
        <div className="mt-6"><EmptyState title="No alert channels yet">Without a channel nobody is notified when a monitor goes down. Add one below; email goes to every member.</EmptyState></div>
      )}
      {channels && channels.length > 0 && (
        <ul className="mt-6 divide-y divide-line rounded-2xl border border-line bg-white shadow-card text-sm">
          {channels.map((c) => (
            <li key={c.id} className="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3">
              <span className="min-w-0 flex-1 basis-48">
                <span className="block font-medium">{c.name}</span>
                <span className="block truncate text-neutral-500">{c.type === 'email' || !c.url ? TYPE_LABEL[c.type] : c.url}</span>
              </span>
              <span className="flex gap-2">
                <button onClick={() => void test(c)} className={btn}>Send test</button>
                <button onClick={() => void remove(c)} className={`${btn} hover:text-red-700`}>Remove</button>
              </span>
            </li>
          ))}
        </ul>
      )}

      <form onSubmit={add} className="mt-8 grid max-w-xl gap-4 rounded-2xl border border-line bg-white shadow-card p-4">
        <h2 className="text-sm font-medium">Add a channel</h2>
        <div className="grid gap-4 sm:grid-cols-2">
          <label className="text-sm font-medium text-neutral-800">
            <span className="mb-1.5 block">Type</span>
            <select value={type} onChange={(e) => setType(e.target.value as ChannelType)} className={inputClass}>
              <option value="email">Email to members</option>
              <option value="webhook">Webhook</option>
              <option value="discord">Discord</option>
              <option value="telegram">Telegram</option>
            </select>
          </label>
          <label className="text-sm font-medium text-neutral-800">
            <span className="mb-1.5 block">Name</span>
            <input name="name" required maxLength={80} className={inputClass} />
          </label>
        </div>
        {(type === 'webhook' || type === 'discord') && (
          <label className="text-sm font-medium text-neutral-800">
            <span className="mb-1.5 block">{type === 'discord' ? 'Discord webhook URL' : 'Webhook URL'}</span>
            <input name="url" type="url" required placeholder={type === 'discord' ? 'https://discord.com/api/webhooks/…' : 'https://'} className={inputClass} />
          </label>
        )}
        {type === 'telegram' && (
          <div className="grid gap-4 sm:grid-cols-2">
            <label className="text-sm font-medium text-neutral-800">
              <span className="mb-1.5 block">Bot token</span>
              <input name="bot_token" required autoComplete="off" placeholder="123456:ABC…" className={inputClass} />
            </label>
            <label className="text-sm font-medium text-neutral-800">
              <span className="mb-1.5 block">Chat ID</span>
              <input name="chat_id" required placeholder="-1001234567890 or @channel" className={inputClass} />
            </label>
          </div>
        )}
        <div><button className={btnPrimary}>Add channel</button></div>
      </form>
    </>
  )
}
