import { useAuth } from './auth'

export default function Dashboard() {
  const auth = useAuth()
  const name = !auth.loading && !auth.error && auth.user ? auth.user.name : ''

  return (
    <>
      <h1 className="text-xl font-semibold tracking-tight">Welcome, {name}</h1>
      <div className="mt-6 rounded-xl border border-dashed border-neutral-300 px-6 py-14 text-center">
        <h2 className="font-medium">No monitors yet</h2>
        <p className="mx-auto mt-1 max-w-sm text-sm text-neutral-500">
          Monitoring is not built yet. Your account and workspace are ready for when it is.
        </p>
      </div>
    </>
  )
}
