import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { api, ApiError } from './api'
import { useAuth } from './auth'
import { PageHeader, btn, btnPrimary, inputClass } from './ui'

type Member = { id: string; role: string; user: { id: string; name: string; email: string } }
type Invite = { id: string; email: string; role: string; expires_at: string }
const ROLES = ['owner', 'admin', 'editor', 'viewer']

export default function Team() {
  const auth = useAuth()
  const ws = !auth.loading && !auth.error ? auth.user?.workspaces[0] : undefined
  const me = !auth.loading && !auth.error ? auth.user?.id : undefined
  const canManage = ws?.role === 'owner' || ws?.role === 'admin'
  const [members, setMembers] = useState<Member[]>([])
  const [invites, setInvites] = useState<Invite[]>([])
  const [error, setError] = useState('')
  const [sent, setSent] = useState('')

  const load = useCallback(async () => {
    if (!ws) return
    setMembers((await api<Member[]>(`/workspaces/${ws.id}/members`)) ?? [])
    if (canManage) setInvites((await api<Invite[]>(`/workspaces/${ws.id}/invitations`)) ?? [])
  }, [ws, canManage])

  useEffect(() => {
    load().catch(() => setError('Could not load the team.'))
  }, [load])

  async function run(action: () => Promise<unknown>) {
    setError('')
    setSent('')
    try {
      await action()
      await load()
    } catch (e) {
      setError(e instanceof ApiError ? (e.errors.email?.[0] ?? e.message) : 'Could not reach the server.')
    }
  }

  function invite(e: FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const form = e.currentTarget
    const f = new FormData(form)
    void run(async () => {
      await api(`/workspaces/${ws!.id}/invitations`, 'POST', { email: f.get('email'), role: f.get('role') })
      setSent(`Invitation sent to ${f.get('email')}.`)
      form.reset()
    })
  }

  if (!ws) return null
  return (
    <>
      <PageHeader title="Team" />
      {error && <p role="alert" className="mt-3 text-sm text-red-700">{error}</p>}
      {sent && <p role="status" className="mt-3 text-sm text-neutral-600">{sent}</p>}

      <p className="mt-1 text-sm text-neutral-500">Owners and admins manage people and alerts, editors manage monitors, viewers read.</p>
      {canManage && (
        <form onSubmit={invite} className="mt-6 flex flex-wrap items-end gap-3 rounded-2xl border border-line bg-white shadow-card p-4">
          <label className="min-w-60 flex-1 text-sm font-medium text-neutral-800">
            <span className="mb-1.5 block">Invite by email</span>
            <input name="email" type="email" required className={inputClass} />
          </label>
          <label className="text-sm font-medium text-neutral-800">
            <span className="mb-1.5 block">Role</span>
            <select name="role" defaultValue="viewer" className={inputClass}>
              {ROLES.filter((r) => r !== 'owner' || ws.role === 'owner').map((r) => <option key={r}>{r}</option>)}
            </select>
          </label>
          <button className={btnPrimary}>Invite</button>
        </form>
      )}

      <h2 className="mt-8 text-sm font-medium text-neutral-500">Members <span className="tabular-nums">· {members.length}</span></h2>
      <ul className="mt-2 divide-y divide-line rounded-2xl border border-line bg-white shadow-card text-sm">
        {members.map((m) => (
          <li key={m.id} className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3">
            <span aria-hidden="true" className="grid size-9 shrink-0 place-items-center rounded-full bg-neutral-100 text-sm font-medium uppercase text-neutral-600">{m.user.name.charAt(0)}</span>
            <span className="min-w-0 flex-1 basis-48">
              <span className="block truncate font-medium">{m.user.name}{m.user.id === me && <span className="ml-2 text-xs font-normal text-neutral-500">you</span>}</span>
              <span className="block truncate text-neutral-500">{m.user.email}</span>
            </span>
            <span>
              {canManage ? (
                <select value={m.role} aria-label={`Role for ${m.user.email}`} onChange={(e) => {
                    if (m.user.id === me && !confirm('Change your own role? You may lose access to manage the team.')) return
                    void run(() => api(`/workspaces/${ws.id}/members/${m.id}`, 'PATCH', { role: e.target.value }))
                  }} className="rounded-md border border-neutral-300 bg-white px-2 py-1 text-sm">
                  {ROLES.map((r) => <option key={r}>{r}</option>)}
                </select>
              ) : m.role}
            </span>
            {canManage && <button onClick={() => confirm(`Remove ${m.user.email} from ${ws.name}?`) && void run(() => api(`/workspaces/${ws.id}/members/${m.id}`, 'DELETE'))} className={`${btn} hover:text-red-700`}>Remove</button>}
          </li>
        ))}
      </ul>

      {canManage && invites.length > 0 && (
        <>
          <h2 className="mt-8 text-sm font-medium text-neutral-500">Pending invitations</h2>
          <ul className="mt-2 divide-y divide-line rounded-2xl border border-line bg-white shadow-card text-sm">
            {invites.map((i) => (
              <li key={i.id} className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-3">
                <span className="min-w-0 flex-1 basis-48 truncate font-medium">{i.email}</span>
                <span className="rounded-full border border-line px-2 py-0.5 text-xs text-neutral-600">{i.role}</span>
                <span className="text-neutral-500">expires {new Date(i.expires_at).toLocaleDateString()}</span>
                <button onClick={() => void run(() => api(`/workspaces/${ws.id}/invitations/${i.id}`, 'DELETE'))} className={`${btn} hover:text-red-700`}>Revoke</button>
              </li>
            ))}
          </ul>
        </>
      )}

    </>
  )
}
