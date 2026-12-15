<script setup>
// MF-5 — a member's rights, simple first : the role they come from and the individual exceptions (granted, restricted,
// temporary). Adjusting one right, or reading every effective right, is on demand (search, grouped by feature).
// The server decides everything (delegation, protected rights, perimeter) and re-checks every action.
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { useCatalogText } from '@/composables/useCatalogText'
import { useRealtimeSubscription } from '@/core/realtime/useRealtimeSubscription'
import { displayLocale } from '@/utils/datetime'

const props = defineProps({
  membershipId: { type: Number, required: true },
  fallbackKeys: { type: Array, default: null }, // read-only list for those who may not adjust (roles.view)
})

const emit = defineEmits(['changed'])

const { t } = useI18n()
const { toast } = useAppToast()
const { catalogText, moduleName } = useCatalogText()

const sheet = ref(null)
const unavailable = ref(false)
const showAll = ref(false)
const search = ref('')
const adjusting = ref(null) // { key, effect, until, reason }
const busy = ref(false)

const load = async () => {
  try {
    sheet.value = await $api(`/company/members/${props.membershipId}/access`)
    unavailable.value = false
  }
  catch { unavailable.value = true }
}

onMounted(load)
watch(() => props.membershipId, load)
useRealtimeSubscription('rbac.changed', () => load()) // another session adjusted this member, or a temporary access ended

const label = p => catalogText('permissions', p.key, 'label', p.label || p.key)
const moduleLabel = m => (m ? moduleName(m, moduleName(m.replace(/^core\./, ''), m)) : t('people.rights.other'))
const fmt = iso => (iso ? new Date(iso).toLocaleDateString(displayLocale(), { day: 'numeric', month: 'long', year: 'numeric' }) : '')

const exceptions = computed(() => (sheet.value?.permissions || []).filter(p => p.adjustment))
const held = computed(() => (sheet.value?.permissions || []).filter(p => p.held))
const fromRole = computed(() => (sheet.value?.permissions || []).filter(p => p.from_role).length)

const groups = list => {
  const q = search.value.trim().toLowerCase()
  const out = {}
  for (const p of list) {
    if (q && !`${label(p)} ${moduleLabel(p.module)}`.toLowerCase().includes(q)) continue
    const k = p.module || 'other'

    out[k] ??= { key: k, label: moduleLabel(p.module), items: [] }
    out[k].items.push(p)
  }

  return Object.values(out).sort((a, b) => a.label.localeCompare(b.label))
}

// what can be adjusted : restrict what is held, grant what may be delegated
const choices = computed(() => {
  if (!sheet.value) return []
  const restrictable = held.value.filter(p => !p.adjustment).map(p => ({ ...p, effect: 'restrict' }))
  const grantable = sheet.value.grantable.map(p => ({ ...p, effect: 'grant' }))

  return [...grantable, ...restrictable].map(p => ({
    value: `${p.effect}:${p.key}`,
    title: label(p),
    props: { subtitle: `${moduleLabel(p.module)} · ${t(`people.rights.effect.${p.effect}`)}` },
    raw: p,
  }))
})

const chosen = computed(() => choices.value.find(c => c.value === adjusting.value?.choice)?.raw || null)

const apply = async () => {
  if (!chosen.value) return
  busy.value = true
  try {
    sheet.value = await $api(`/company/members/${props.membershipId}/access`, { method: 'POST', body: {
      permission: chosen.value.key, effect: chosen.value.effect,
      until: adjusting.value.until ? new Date(`${adjusting.value.until}T23:59:59`).toISOString() : null,
      reason: adjusting.value.reason || null,
      confirm_company_wide: !!adjusting.value.confirmWide,
    } })
    adjusting.value = null
    toast(t('people.rights.saved'), 'success')
    emit('changed')
  }
  catch (e) {
    toast(Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error'), 'error')
  }
  finally { busy.value = false }
}

const reset = async p => {
  busy.value = true
  try {
    sheet.value = await $api(`/company/members/${props.membershipId}/access/${p.adjustment.id}`, { method: 'DELETE' })
    toast(t('people.rights.reset'), 'success')
    emit('changed')
  }
  catch (e) { toast(Object.values(e?.data?.errors || {})[0]?.[0] || t('common.error'), 'error') }
  finally { busy.value = false }
}

const today = new Date().toISOString().slice(0, 10)
</script>

<template>
  <div data-test="person-rights">
    <!-- read-only (no right to adjust) : the effective list as before -->
    <template v-if="unavailable || !sheet">
      <div
        v-if="fallbackKeys?.length"
        class="d-flex flex-wrap gap-1"
        data-test="person-permissions"
      >
        <VChip
          v-for="k in fallbackKeys"
          :key="k"
          size="small"
          label
          variant="tonal"
        >
          {{ catalogText('permissions', k, 'label', k) }}
        </VChip>
      </div>
    </template>

    <template v-else>
      <div class="d-flex flex-wrap align-center gap-2 mb-3">
        <div class="flex-grow-1 text-body-1">
          <template v-if="sheet.is_owner">
            {{ t('people.rights.owner') }}
          </template>
          <template v-else-if="sheet.role">
            {{ t('people.rights.fromRole', { role: sheet.role.name, n: fromRole }) }}
            <span
              v-if="exceptions.length"
              class="text-primary"
            > · {{ t('people.rights.exceptions', { n: exceptions.length }) }}</span>
          </template>
        </div>
        <VBtn
          v-if="sheet.can_adjust"
          variant="tonal"
          prepend-icon="tabler-adjustments"
          data-test="person-rights-adjust"
          @click="adjusting = { choice: null, until: '', reason: '', confirmWide: false }"
        >
          {{ t('people.rights.adjust') }}
        </VBtn>
      </div>

      <!-- the exceptions : what differs from the role, and until when -->
      <div
        v-for="p in exceptions"
        :key="p.key"
        class="d-flex flex-wrap align-center gap-2 py-2 border-b"
        :data-test="`person-right-exception-${p.key}`"
      >
        <VIcon
          :icon="p.adjustment.effect === 'grant' ? 'tabler-circle-plus' : 'tabler-circle-minus'"
          :color="p.adjustment.effect === 'grant' ? 'success' : 'error'"
          size="20"
        />
        <div
          class="flex-grow-1"
          style="flex-basis: 0; min-inline-size: 200px;"
        >
          <div class="text-body-1">
            {{ label(p) }}
          </div>
          <div class="text-body-2 text-medium-emphasis">
            {{ t(`people.rights.effect.${p.adjustment.effect}`) }}
            <template v-if="p.adjustment.ends_at">
              · {{ t('people.rights.until', { date: fmt(p.adjustment.ends_at) }) }}
            </template>
            <template v-if="p.adjustment.reason">
              · {{ p.adjustment.reason }}
            </template>
            <span
              v-if="p.adjustment.effect === 'grant' && p.company_wide"
              class="text-warning"
            > · {{ t('people.rights.companyWide') }}</span>
          </div>
        </div>
        <VBtn
          v-if="sheet.can_adjust"
          size="small"
          variant="text"
          :loading="busy"
          :data-test="`person-right-reset-${p.key}`"
          @click="reset(p)"
        >
          {{ t('people.rights.backToRole') }}
        </VBtn>
      </div>

      <VBtn
        v-if="held.length"
        variant="text"
        class="px-0 mt-2"
        :append-icon="showAll ? 'tabler-chevron-up' : 'tabler-chevron-down'"
        data-test="person-rights-all"
        @click="showAll = !showAll"
      >
        {{ t('people.rights.showAll') }}
      </VBtn>
      <div
        v-if="showAll"
        class="mt-2"
        data-test="person-permissions"
      >
        <AppTextField
          v-model="search"
          :placeholder="t('people.rights.search')"
          prepend-inner-icon="tabler-search"
          density="compact"
          class="mb-3"
          style="max-inline-size: 360px;"
        />
        <div
          v-for="g in groups(held)"
          :key="g.key"
          class="mb-3"
        >
          <div class="text-body-2 font-weight-medium mb-1">
            {{ g.label }}
          </div>
          <div class="d-flex flex-wrap gap-1">
            <VChip
              v-for="p in g.items"
              :key="p.key"
              size="small"
              label
              variant="tonal"
              :color="p.adjustment?.effect === 'grant' ? 'success' : undefined"
              :title="p.key"
            >
              {{ label(p) }}
            </VChip>
          </div>
        </div>
      </div>
    </template>

    <AppDialog
      :model-value="!!adjusting"
      :title="t('people.rights.adjust')"
      @update:model-value="v => { if (!v) adjusting = null }"
    >
      <template v-if="adjusting">
        <AppAutocomplete
          v-model="adjusting.choice"
          :items="choices"
          :label="t('people.rights.which')"
          autofocus
          class="mb-4"
          data-test="person-rights-choice"
        />
        <VAlert
          v-if="chosen?.effect === 'grant' && (chosen.sensitive || chosen.company_wide)"
          type="warning"
          variant="tonal"
          density="compact"
          class="mb-4"
        >
          {{ chosen.company_wide ? t('people.rights.companyWideWarn') : t('people.rights.sensitiveWarn') }}
        </VAlert>
        <VCheckbox
          v-if="chosen?.effect === 'grant' && chosen.company_wide"
          v-model="adjusting.confirmWide"
          :label="t('people.rights.confirmWide')"
          density="compact"
          class="mb-2"
          data-test="person-rights-confirm-wide"
        />
        <AppDateTimePicker
          v-model="adjusting.until"
          :label="t('people.rights.untilLabel')"
          :config="{ minDate: today }"
          clearable
          class="mb-4"
          data-test="person-rights-until"
        />
        <AppTextField
          v-model="adjusting.reason"
          :label="t('people.rights.reason')"
          data-test="person-rights-reason"
        />
      </template>
      <template #actions>
        <VBtn
          variant="tonal"
          color="secondary"
          @click="adjusting = null"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :disabled="!chosen || (chosen.effect === 'grant' && chosen.company_wide && !adjusting.confirmWide)"
          :loading="busy"
          data-test="person-rights-apply"
          @click="apply"
        >
          {{ chosen?.effect === 'restrict' ? t('people.rights.doRestrict') : t('people.rights.doGrant') }}
        </VBtn>
      </template>
    </AppDialog>
  </div>
</template>
