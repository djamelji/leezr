<script setup>
// ADR-779 (Company Experience 2.0 / UX4) — en-tête UNIQUE de l'espace « Planning & temps ».
// Un titre, les vues de l'espace et l'action de la page. Les vues sont des ROUTES existantes
// (planning, temps & pointages, absences, mon temps) : aucune page fusionnée, aucune donnée déplacée.
// Chaque vue n'apparaît que si sa permission RÉELLE (celle de la route) ou la capacité PERSONNELLE
// renvoyée par le serveur (`/profile/space`) l'autorise : une personne ne voit jamais une vue vide
// de supervision, et aucune permission n'est élargie.
import { useDisplay } from 'vuetify'
import { useCompanyPermissionContext } from '@/composables/useCompanyPermissionContext'
import { useSettingsEntry } from '@/composables/useSettingsEntry'
import TimeExportDialog from '@/components/workforce/TimeExportDialog.vue'
import AppPageHeader from '@/components/app/AppPageHeader.vue'

const props = defineProps({
  active: { type: String, required: true }, // planning | time | leave | me
  subtitle: { type: String, default: '' },
  bare: { type: Boolean, default: false }, // monté dans une autre page : actions seules
})

const { t } = useI18n()
const slots = useSlots()
const { smAndDown } = useDisplay()

// ADR-862 (L7 closure) — a view that brings its own secondary actions (#more) gets ONE « ⋯ » menu holding them,
// the export and the preferences : Planning went from five header controls (description squeezed at 1440 px) to three.
// ADR-905.2 — read at EVERY render, never cached : `slots` is not reactive, so a computed() kept its first value — a page
// opened on a view without #more (Planning › Modèles) never got its « ⋯ » back on the week view (secondary actions lost
// until a reload).
const folded = () => !!slots.more
const { can } = useCompanyPermissionContext()

// ADR-781 (UX5) — les préférences de l'espace, à un clic, seulement si l'utilisateur peut les ouvrir.
const { to: preferencesTo } = useSettingsEntry('workforce-settings')

// ADR-844 (M7, FUN-06) — export of the space's data, from the space itself (no new menu entry), with the
// same right as the employees export ; the dialog starts on the data of the current view.
const exportOpen = ref(false)
const canExport = computed(() => props.active !== 'me' && can('workforce.export'))
const exportPreset = computed(() => ({ planning: ['planning'], time: ['daily', 'entries'], leave: ['leaves'] }[props.active] || ['daily']))

// ADR-914 A (FA-13) — no view bar any more : it repeated the menu (Planning · Temps · Absences · Mon activité). Each view
// is reached from the menu, under its own permission ; the header keeps the title, the export and the preferences.

// ADR-861 (L7.8) — the four views no longer share one bare title : « Planning & temps » becomes the family line,
// each view gets its own title, sentence and browser-tab title (same pattern as Billing / Settings / Documents).
const pageTitle = computed(() => (props.active === 'me' ? t('timeSpace.meTitle') : t(`timeSpace.views.${props.active}`)))

watchEffect(() => { if (!props.bare) document.title = `${pageTitle.value} · ${t('timeSpace.title')} · Leezr` })
</script>

<template>
  <div class="time-space-header mb-5">
    <AppPageHeader
      v-if="!bare"
      :eyebrow="t('timeSpace.title')"
      :title="pageTitle"
      :description="smAndDown ? '' : subtitle"
      class="time-space-header__head"
      data-test="time-space-header"
    >
      <template #actions>
        <template v-if="!folded()">
          <VBtn
            v-if="preferencesTo && !smAndDown"
            :to="preferencesTo"
            variant="text"
            color="secondary"
            prepend-icon="tabler-adjustments"
            data-test="space-preferences"
          >
            {{ t('timeSpace.preferences') }}
          </VBtn>
          <VBtn
            v-if="canExport"
            variant="tonal"
            color="primary"
            prepend-icon="tabler-file-export"
            data-test="time-export-open"
            @click="exportOpen = true"
          >
            {{ t('timeExport.button') }}
          </VBtn>
        </template>
        <slot name="actions" />
        <VBtn
          v-if="folded()"
          variant="tonal"
          color="secondary"
          icon
          :aria-label="t('timeSpace.more')"
          :data-test="`${active}-actions-more`"
        >
          <VIcon icon="tabler-dots-vertical" />
          <VMenu
            activator="parent"
            location="bottom end"
          >
            <VList min-width="240">
              <slot name="more" />
              <VDivider
                v-if="canExport || preferencesTo"
                class="my-1"
              />
              <VListItem
                v-if="canExport"
                prepend-icon="tabler-file-export"
                :title="t('timeExport.button')"
                data-test="time-export-open"
                @click="exportOpen = true"
              />
              <VListItem
                v-if="preferencesTo"
                :to="preferencesTo"
                prepend-icon="tabler-adjustments"
                :title="t('timeSpace.preferences')"
                data-test="space-preferences"
              />
            </VList>
          </VMenu>
        </VBtn>
      </template>
    </AppPageHeader>
    <div
      v-else
      class="d-flex align-center justify-end flex-wrap gap-2 mb-3"
    >
      <slot name="actions" />
    </div>
    <TimeExportDialog
      v-if="canExport"
      v-model="exportOpen"
      :preset="exportPreset"
    />
  </div>
</template>

<style scoped>
.time-space-header__head { margin-block-end: 16px; }
</style>
