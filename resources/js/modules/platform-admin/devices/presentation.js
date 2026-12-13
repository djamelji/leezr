// ADR-967.5 (DM-3) — colours shared by the Devices screens (presence is computed by the server).
export const presenceColor = presence => ({ online: 'success', unstable: 'warning', offline: 'error' }[presence] || 'secondary')
export const statusColor = status => ({ active: 'success', suspended: 'warning', revoked: 'error', pending: 'info' }[status] || 'secondary')

// server refusal codes → translation keys (devices.errors.*) ; anything else is a generic failure
const KNOWN = ['second_factor_required', 'too_many_attempts', 'code_mismatch', 'unknown_or_expired_code', 'refused', 'fresh_factor_required']
export const errorKey = e => {
  const code = e?.data?.error

  return `devices.errors.${KNOWN.includes(code) ? code : 'generic'}`
}

// LC-1.3 (ADR-967.9) — desired configuration (config_version, what the device must show) vs. the last one the device
// CONFIRMED (applied_config_version, reported by its heartbeat). 'pending' : changed, not yet picked up (offline device).
// Owner / ChatGPT (GO A) : a Live Cockpit screen with NO indicator is connected and configured, yet shows nothing —
// it must never look fully operational : « Contenu : à configurer », with a direct action
export const contentEmpty = device => !!device && device.application === 'live_cockpit' && device.status !== 'revoked'
  && !(device.capabilities || []).some(c => c.startsWith('cockpit.metric.'))

export const configState = device => {
  if (!device || device.config_version == null)
    return 'unknown'

  return (device.applied_config_version ?? 0) >= device.config_version ? 'applied' : 'pending'
}

// what the device shows, without the intrinsic capabilities every device holds
const INTRINSIC = ['device.heartbeat', 'device.config.read']
export const grantedContent = device => (device?.capabilities || []).filter(c => !INTRINSIC.includes(c))

// Mission 2 (owner) : a shortcut from the device list lands on its section (#device-preview, #device-presentation…).
// The sections load their own data : wait until the target exists and the page stops growing, then scroll (≤ 4 s).
export const scrollToHash = hash => {
  if (!hash || typeof document === 'undefined' || !/^#[\w-]+$/.test(hash))
    return
  const started = performance.now()
  let lastHeight = -1
  let stable = 0

  const step = () => {
    const el = document.querySelector(hash)
    const height = document.documentElement.scrollHeight

    stable = el && height === lastHeight ? stable + 1 : 0
    lastHeight = height
    if (el && (stable >= 3 || performance.now() - started > 4000))
      return el.scrollIntoView({ block: 'start' })
    if (performance.now() - started <= 4000)
      setTimeout(step, 100)
  }

  step()
}
