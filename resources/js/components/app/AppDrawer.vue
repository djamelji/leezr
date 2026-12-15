<script setup>
// ADR-782 (UX6.1) — tiroir Leezr : en-tête Vuexy (AppDrawerHeaderSection : titre + fermer), corps qui
// défile, largeur bornée à l'écran. Les boutons du formulaire portent la classe `app-drawer-actions`
// (pied fixe « Annuler · action principale ») et restent DANS le formulaire (soumission inchangée).
import { useDisplay } from 'vuetify'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  title: { type: String, required: true },
  subtitle: { type: String, default: '' },
  width: { type: Number, default: 420 },
  dataTest: { type: String, default: undefined }, // ADR-894.1 : e2e hook on the drawer element itself (active state)
})
const emit = defineEmits(['update:modelValue'])
const layer = ref(null)
watch(() => props.modelValue, (open, was) => {
  if (open) {
    layer.value = openDrawers > 0 ? highestOpenLayer() + 2 : null
    openDrawers++
  }
  else if (was) {
    openDrawers = Math.max(0, openDrawers - 1)
    layer.value = null
  }
}, { immediate: true })
onBeforeUnmount(() => { if (props.modelValue) openDrawers = Math.max(0, openDrawers - 1) })

// MF-5 — Escape closes the TOP drawer only (stacked drawers close one by one), never when a dialog or menu sits above it
const me = Symbol('drawer')
watch(() => props.modelValue, open => {
  const i = escapeStack.indexOf(me)
  if (open && i < 0) escapeStack.push(me)
  if (!open && i >= 0) escapeStack.splice(i, 1)
}, { immediate: true })
const onKey = e => {
  if (e.key !== 'Escape' || !props.modelValue || escapeStack.at(-1) !== me) return
  if (document.querySelector('.v-overlay--active.v-dialog, .v-overlay--active.v-menu')) return
  emit('update:modelValue', false)
}
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKey)
  const i = escapeStack.indexOf(me)
  if (i >= 0) escapeStack.splice(i, 1)
})
const { width: viewport } = useDisplay()
const drawerWidth = computed(() => Math.min(props.width, viewport.value || props.width))
</script>

<script>
// ADR-894 — drawers can STACK (an amendment drawer opened from the contract sheet). A drawer opened ALONE keeps Vuetify's
// own layering (untouched) ; a drawer opened while another Leezr drawer is open goes just above the highest open one.
// Vuetify overlays (menus, dialogs : 2000+) stay above both.
let openDrawers = 0
const escapeStack = []
const highestOpenLayer = () => Math.max(0, ...[...document.querySelectorAll('.app-drawer.v-navigation-drawer--active')]
  .map(el => Number.parseInt(getComputedStyle(el).zIndex, 10) || 0))
</script>

<template>
  <!-- ADR-890 — rendered at the application root : a temporary drawer opened from inside a card or a tab window had
       its scrim positioned against that container (only part of the page greyed). `.v-application` keeps the theme. -->
  <Teleport to=".v-application">
    <VNavigationDrawer
    temporary
    location="end"
    :width="drawerWidth"
    class="app-drawer"
    :data-test="dataTest"
    :style="layer ? { zIndex: layer } : undefined"
    :model-value="modelValue"
    @update:model-value="v => emit('update:modelValue', v)"
  >
    <AppDrawerTitle
      :title="title"
      @cancel="emit('update:modelValue', false)"
    />
    <p
      v-if="subtitle"
      class="app-drawer__subtitle"
    >
      {{ subtitle }}
    </p>
    <VDivider />
    <div class="app-drawer__body">
      <slot />
    </div>
    </VNavigationDrawer>
  </Teleport>
</template>

<style scoped>
.app-drawer__subtitle { margin: -8px 24px 12px; font-size: 0.8125rem; color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)); }
.app-drawer__body { block-size: calc(100% - 64px); overflow-y: auto; padding: 20px 24px 0; }
.app-drawer__body :deep(.app-drawer-actions) {
  position: sticky; inset-block-end: 0; z-index: 1;
  display: flex; justify-content: flex-end; gap: 12px;
  margin-inline: -24px; margin-block-start: 8px; padding: 14px 24px;
  background: rgb(var(--v-theme-surface));
  border-block-start: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
}
@media (max-width: 599px) {
  .app-drawer__body { padding: 16px 16px 0; }
  .app-drawer__body :deep(.app-drawer-actions) { margin-inline: -16px; padding: 12px 16px; }
}
</style>
