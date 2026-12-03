import { useState, type FormEvent } from 'react'
import { Navigate, useNavigate } from 'react-router-dom'
import { api, ApiError } from './api'
import { useAuth } from './auth'
import { AuthLayout, Field, Splash, buttonClass } from './ui'

const ACCOUNT_FIELDS = ['name', 'email', 'password']

export default function Setup() {
  const auth = useAuth()
  const navigate = useNavigate()
  const [step, setStep] = useState(1)
  const [values, setValues] = useState({ name: '', email: '', password: '', password_confirmation: '', workspace_name: '', timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC' })
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [busy, setBusy] = useState(false)

  if (auth.loading || auth.error) return <Splash />
  if (auth.installed) return <Navigate to="/" replace />

  const bind = (k: keyof typeof values) => ({
    name: k,
    value: values[k],
    error: errors[k],
    onChange: (e: React.ChangeEvent<HTMLInputElement>) => setValues({ ...values, [k]: e.target.value }),
  })

  function next(e: FormEvent) {
    e.preventDefault()
    const errs: Record<string, string> = {}
    if (values.password.length < 12) errs.password = 'Use at least 12 characters.'
    if (values.password !== values.password_confirmation) errs.password_confirmation = 'Passwords do not match.'
    setErrors(errs)
    if (!Object.keys(errs).length) setStep(2)
  }

  async function submit(e: FormEvent) {
    e.preventDefault()
    setBusy(true)
    setErrors({})
    try {
      await api('/setup', 'POST', values)
      await auth.refresh()
      navigate('/', { replace: true })
    } catch (err) {
      if (!(err instanceof ApiError)) return setErrors({ form: 'Could not reach the server.' })
      if (err.status === 409) return void (await auth.refresh())
      const fields = Object.fromEntries(Object.entries(err.errors).map(([k, v]) => [k, v[0]]))
      setErrors(Object.keys(fields).length ? fields : { form: err.message })
      if (Object.keys(fields).some((k) => ACCOUNT_FIELDS.includes(k))) setStep(1)
    } finally {
      setBusy(false)
    }
  }

  return (
    <AuthLayout title="Set up stillup" subtitle={`Step ${step} of 2: ${step === 1 ? 'create the owner account' : 'name your workspace'}`}>
      {step === 1 ? (
        <form onSubmit={next} className="space-y-3">
          <Field label="Your name" autoComplete="name" required autoFocus {...bind('name')} />
          <Field label="Email" type="email" autoComplete="username" required {...bind('email')} />
          <Field label="Password" type="password" autoComplete="new-password" required {...bind('password')} />
          <Field label="Confirm password" type="password" autoComplete="new-password" required {...bind('password_confirmation')} />
          <div className="pt-3"><button className={buttonClass}>Continue</button></div>
        </form>
      ) : (
        <form onSubmit={submit} className="space-y-3">
          <Field label="Workspace name" required autoFocus {...bind('workspace_name')} />
          <label className="block text-xs text-neutral-500">Timezone
            <select name="timezone" value={values.timezone} onChange={(e) => setValues({ ...values, timezone: e.target.value })} className="mt-1 block w-full border-0 border-b border-neutral-500 bg-transparent px-0 py-2.5 text-sm text-neutral-900">
              {[...new Set([values.timezone, ...Intl.supportedValuesOf('timeZone'), 'UTC'])].map((z) => <option key={z}>{z}</option>)}
            </select>
            {errors.timezone && <span role="alert" className="mt-1 block text-xs text-red-700">{errors.timezone}</span>}
          </label>
          {errors.form && <p role="alert" className="text-xs text-red-700">{errors.form}</p>}
          <button className={buttonClass} disabled={busy}>Create workspace</button>
          <button type="button" onClick={() => setStep(1)} className="w-full text-sm text-neutral-500 hover:text-neutral-900">Back</button>
        </form>
      )}
    </AuthLayout>
  )
}
