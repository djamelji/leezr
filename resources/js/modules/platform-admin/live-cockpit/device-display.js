// ADR-967.8 (LC-1.2) — the Live Cockpit view shown on a device paired for the `live_cockpit` application
// (discovered by @/core/devices/deviceDisplays : the Device Manager does not know this module).
// LC-1.3 (ADR-967.9) — `preview` : the SAME view, fed by the Platform API with the OPERATOR's rights and the content
// granted to the device (never a retransmission of the remote screen). Shown only with `previewPermission` held
// and `previewModule` on ; metrics the operator may not see are absent and counted (`hidden`).
// Owner (DEV TV) : the preview composes like the screen — its arrangement, its presentation, its celebrations.
import { arrange, celebratedTypes } from './device-arrange'

const PREFIX = 'cockpit.metric.'

export default {
  application: 'live_cockpit',
  path: 'live-cockpit',
  component: defineAsyncComponent(() => import('./LiveCockpitDisplay.vue')),
  immersive: true, // ADR-967.10 (LC-3) : the Command Center owns the whole screen
  previewPermission: 'view_live_cockpit',
  previewModule: 'platform.live_cockpit',
  preview: (device, platformApi, onInfo = () => {}) => {
    const keys = (device.capabilities || []).filter(c => c.startsWith(PREFIX)).map(c => c.slice(PREFIX.length))
    const celebrations = celebratedTypes(device.capabilities || [])

    // the presentation the screen APPLIES (its profile, its overrides) — read once ; unreadable : the defaults
    let effective = null

    const presentation = async () => {
      if (effective === null) {
        try {
          effective = (await platformApi(`/devices/${device.id}/presentation`))?.effective || {}
        }
        catch {
          effective = {}
        }
        onInfo({ config: effective })
      }

      return effective
    }

    return async path => {
      // LC-2 : the facts the OPERATOR may read, restricted to those the device would receive (its metrics, its
      // celebrations) ; the preview polls (no channel : it is a preview, not the screen)
      if (path.startsWith('/cockpit/events')) {
        try {
          const data = await platformApi(path)
          const wanted = new Set(keys)
          const mine = e => (e.metrics || []).some(k => wanted.has(k)) || (e.priority === 'celebration' && celebrations.includes(e.type))

          return { status: 200, data: { ...data, events: (data.events || []).filter(mine), transport: 'polling', realtime: null } }
        }
        catch (e) {
          return { status: e?.response?.status || e?.status || 500, data: {} }
        }
      }
      if (path !== '/cockpit/metrics')
        return { status: 404, data: {} }
      if (!keys.length) {
        onInfo({ hidden: 0 })

        return { status: 200, data: { metrics: [], celebrations } }
      }
      try {
        const query = keys.map(k => `keys[]=${encodeURIComponent(k)}`).join('&')
        const [data, config] = await Promise.all([platformApi(`/cockpit/metrics?${query}`), presentation()])

        onInfo({ hidden: keys.length - (data.metrics || []).length })

        return { status: 200, data: { ...arrange(data.metrics || [], config.display), celebrations } }
      }
      catch (e) {
        return { status: e?.response?.status || e?.status || 500, data: {} }
      }
    }
  },
}
