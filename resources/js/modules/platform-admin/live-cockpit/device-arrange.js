// Owner (DEV TV) — the device preview composes like the screen : the screen's OWN arrangement
// (DeviceCockpitController / LiveCockpitDisplayLayout::displayed) — its layout order first, then the rest in registry
// order, its hidden indicators removed — and the celebrations its capabilities let it receive.

export const CELEBRATION_PREFIX = 'cockpit.celebration.'

// the celebrated event types of each receiving capability (as LiveCockpitDeviceApplication::CELEBRATED_EVENTS)
/* eslint-disable camelcase -- the capability names, as the server declares them */
export const CELEBRATED = {
  company_created: ['company.created'],
  payment_succeeded: ['payment.succeeded'],
  subscription_activated: ['subscription.activated', 'trial.converted'],
}
/* eslint-enable camelcase */

export function celebratedTypes(capabilities = []) {
  return capabilities.filter(c => c.startsWith(CELEBRATION_PREFIX)).flatMap(c => CELEBRATED[c.slice(CELEBRATION_PREFIX.length)] || [])
}

export function arrange(metrics, display) {
  const present = new Set(metrics.map(m => m.key))
  const order = (display?.order || []).filter(k => present.has(k))
  const hidden = new Set(display?.hidden || [])
  const byKey = Object.fromEntries(metrics.map(m => [m.key, m]))
  const keys = [...order, ...metrics.map(m => m.key).filter(k => !order.includes(k))].filter(k => !hidden.has(k))

  return { metrics: keys.map(k => byKey[k]), ordered: (display?.order || []).length > 0 }
}
