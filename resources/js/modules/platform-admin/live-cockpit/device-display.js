// ADR-967.8 (LC-1.2) — the Live Cockpit view shown on a device paired for the `live_cockpit` application
// (discovered by @/core/devices/deviceDisplays : the Device Manager does not know this module).
export default {
  application: 'live_cockpit',
  path: 'live-cockpit',
  component: defineAsyncComponent(() => import('./LiveCockpitDisplay.vue')),
}
