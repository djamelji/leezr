// ADR-967.8 (LC-1.2) — the Live Cockpit view shown on a device paired for the `live_cockpit` application
// (discovered by @/core/devices/deviceDisplays : the Device Manager does not know this module).
// LC-1.3 (ADR-967.9) — `preview` : the SAME view, fed by the Platform API with the OPERATOR's rights and the content
// granted to the device (never a retransmission of the remote screen). Shown only with `previewPermission` held
// and `previewModule` on ; metrics the operator may not see are absent and counted (`hidden`).
const PREFIX = 'cockpit.metric.'

export default {
  application: 'live_cockpit',
  path: 'live-cockpit',
  component: defineAsyncComponent(() => import('./LiveCockpitDisplay.vue')),
  previewPermission: 'view_live_cockpit',
  previewModule: 'platform.live_cockpit',
  preview: (device, platformApi, onInfo = () => {}) => async path => {
    if (path !== '/cockpit/metrics')
      return { status: 404, data: {} }
    const keys = (device.capabilities || []).filter(c => c.startsWith(PREFIX)).map(c => c.slice(PREFIX.length))
    if (!keys.length) {
      onInfo({ hidden: 0 })

      return { status: 200, data: { metrics: [] } }
    }
    try {
      const data = await platformApi(`/cockpit/metrics?${keys.map(k => `keys[]=${encodeURIComponent(k)}`).join('&')}`)

      onInfo({ hidden: keys.length - (data.metrics || []).length })

      return { status: 200, data: { metrics: data.metrics || [] } }
    }
    catch (e) {
      return { status: e?.response?.status || e?.status || 500, data: {} }
    }
  },
}
