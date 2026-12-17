<script setup>
// R2.4 — the identity tile of a module : its icon on the inset surface, coloured by its functional domain (theme tokens).
defineProps({
  module: { type: Object, required: true },
  small: { type: Boolean, default: false },
})
</script>

<template>
  <span
    class="lz-id"
    :class="[`lz-id--${module.domain || 'none'}`, { 'lz-id--small': small }]"
    aria-hidden="true"
  >
    <VIcon
      :icon="module.icon_name || 'tabler-puzzle'"
      :size="small ? 18 : 22"
    />
  </span>
</template>

<style scoped>
.lz-id { flex: none; display: grid; place-items: center; inline-size: 3.5rem; block-size: 3.5rem; border-radius: 12px; background: rgb(var(--v-theme-inset)); color: rgb(var(--v-theme-primary)); }
.lz-id--small { inline-size: 2.5rem; block-size: 2.5rem; border-radius: 10px; }
.lz-id--hr { color: rgb(var(--v-theme-primary)); }
.lz-id--time { color: rgb(var(--v-theme-warning-darken-1)); }
.lz-id--compliance { color: rgb(var(--v-theme-info-darken-1)); }
.lz-id--logistics { color: rgb(var(--v-theme-secondary-darken-1)); }
.lz-id--recruitment { color: rgb(var(--v-theme-success-darken-1)); }
.lz-id--finance { color: rgb(var(--v-theme-success-darken-1)); }
@media (max-width: 599px) {
  .lz-id { inline-size: 2.5rem; block-size: 2.5rem; border-radius: 10px; }
}
</style>
