/**
 * ADR-967.8 (LC-1.2) — registry of device display views, DISCOVERED, never hard-coded in the Device Manager.
 * A module that shows something on a paired device declares a `device-display.js` file next to its code :
 *   export default { application: '<DeviceApplication key>', path: '<url segment>', component: <async component> }
 * The generic shell (/display) routes a connected device to /display/<path> and renders the component ; an
 * application without a declared view keeps the generic « connected » card. Adding a device application never
 * touches the shell.
 */
const found = import.meta.glob('@/modules/**/device-display.js', { eager: true, import: 'default' })

const displays = Object.values(found).filter(d => d && d.application && d.path && d.component)

export const displayForApplication = key => displays.find(d => d.application === key) || null

export const displayForPath = path => displays.find(d => d.path === path) || null
