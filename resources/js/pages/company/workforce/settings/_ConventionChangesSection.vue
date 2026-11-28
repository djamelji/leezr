<script setup>
// ADR-916 — Paramètres RH › Convention : the changes of the company's collective agreement, in plain words. What applies by
// itself on its date, what waits for the legal check (the former value keeps applying), what needs the company's decision
// (accept / keep its own setting, create the proposed functions), and what is preserved (signed contracts, history).
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'
import { formatDate } from '@/utils/datetime'

const props = defineProps({ canManage: { type: Boolean, default: false } })
const { t } = useI18n()
const { toast } = useAppToast()
const items = ref(null)
const busy = ref(null)

const TONE = { company_confirmation: 'warning', legal_review: 'info', automatic: 'success', preserved: 'secondary', incompatible: 'error' }
const ICON = { company_confirmation: 'tabler-hand-click', legal_review: 'tabler-scale', automatic: 'tabler-calendar-check', preserved: 'tabler-lock', incompatible: 'tabler-alert-octagon' }

// ADR-918 — the company's convention situation : sub-sector, other establishments' conventions, alignment proposals
const setup = ref(null)
const scope = ref(null)
const savingScope = ref(false)

const load = async () => {
  ;[items.value, setup.value] = await Promise.all([
    $api('/workforce/convention-changes').then(r => r.items || []).catch(() => []),
    $api('/workforce/convention-setup').catch(() => null),
  ])
  scope.value = setup.value?.scope ?? null
}

const saveScope = async () => {
  savingScope.value = true
  try {
    const r = await $api('/workforce/convention-setup', { method: 'PUT', body: { convention_scope: scope.value } })

    toast(t(r?.suggested ? 'conventionChanges.setup.suggested' : 'conventionChanges.setup.saved', { n: r?.suggested || 0 }), 'success')
    await load()
  } catch (e) { toast(e?.data?.message || t('common.error'), 'error') } finally { savingScope.value = false }
}

const align = async () => {
  savingScope.value = true
  try {
    const r = await $api('/workforce/convention-setup/align', { method: 'POST' })

    toast(t(r?.suggested ? 'conventionChanges.setup.suggested' : 'conventionChanges.setup.nothing', { n: r?.suggested || 0 }), 'success')
    await load()
  } catch (e) { toast(e?.data?.message || t('common.error'), 'error') } finally { savingScope.value = false }
}

onMounted(load)

const toDecide = computed(() => (items.value || []).filter(i => i.decidable))
const others = computed(() => (items.value || []).filter(i => !i.decidable))

// ADR-921 — a readable follow-up : what applies / applied / is preserved first ; provisions still under legal review are
// summarised in one line (they change nothing yet), the full list on demand
const showAll = ref(false)
const reviewing = computed(() => others.value.filter(i => i.treatment === 'legal_review' && i.status === 'proposed'))
const followUp = computed(() => (showAll.value ? others.value : others.value.filter(i => !(i.treatment === 'legal_review' && i.status === 'proposed')).slice(0, 8)))

const when = d => t(d <= new Date().toISOString().slice(0, 10) ? 'conventionChanges.since' : 'conventionChanges.from', { date: formatDate(d) })
const show = v => v == null ? '—' : (typeof v === 'object' ? (v.amount ?? JSON.stringify(v)) : v)

const decide = async (item, decision) => {
  busy.value = item.id
  try {
    await $api(`/workforce/convention-changes/${item.id}/decision`, { method: 'POST', body: { decision } })
    toast(t(decision === 'accept' ? 'conventionChanges.accepted' : 'conventionChanges.declined'), 'success')
    await load()
  } catch (e) {
    toast(e?.data?.message || t('common.error'), 'error')
  } finally { busy.value = null }
}
</script>

<template>
  <div data-test="convention-changes">
    <p class="text-body-1 mb-4">
      {{ t('conventionChanges.intro') }}
    </p>
    <VAlert
      v-if="setup?.convention && setup.automatic === false"
      type="warning"
      variant="tonal"
      density="compact"
      class="mb-4"
      data-test="convention-automation-off"
    >
      {{ t('conventionChanges.automationOff') }}
    </VAlert>

    <VCard
      v-if="setup?.convention"
      variant="outlined"
      class="mb-6"
      data-test="convention-setup"
    >
      <VCardText>
        <div class="d-flex flex-wrap align-center gap-3 mb-2">
          <VIcon
            icon="tabler-scale"
            color="primary"
          />
          <span class="text-h6">{{ t('conventionChanges.setup.heading') }}</span>
          <VChip
            v-if="setup.to_verify"
            size="small"
            color="warning"
            variant="tonal"
          >
            {{ t('conventionChanges.setup.toVerify', { n: setup.to_verify }) }}
          </VChip>
          <VSpacer />
          <VBtn
            v-if="props.canManage"
            size="small"
            variant="tonal"
            :loading="savingScope"
            data-test="convention-align"
            @click="align"
          >
            {{ t('conventionChanges.setup.align') }}
          </VBtn>
        </div>
        <div
          v-if="setup.scope_options.length"
          class="d-flex flex-wrap gap-3 align-center mt-3"
        >
          <AppSelect
            v-model="scope"
            :items="[{ value: null, title: t('conventionChanges.setup.scopeUnknown') }, ...setup.scope_options.map(o => ({ value: o.slug, title: o.label.charAt(0).toUpperCase() + o.label.slice(1) }))]"
            :label="t('conventionChanges.setup.scope')"
            :disabled="!props.canManage"
            style="min-inline-size: 280px;"
            data-test="convention-scope"
          />
          <VBtn
            v-if="props.canManage && scope !== setup.scope"
            :loading="savingScope"
            data-test="convention-scope-save"
            @click="saveScope"
          >
            {{ t('common.save') }}
          </VBtn>
        </div>
        <VAlert
          v-for="e in setup.establishment_conventions.filter(x => !x.assigned)"
          :key="e.id"
          type="info"
          variant="tonal"
          density="compact"
          class="mt-3"
        >
          {{ t('conventionChanges.setup.establishment', { name: e.name }) }}
          <RouterLink to="/company/workforce/organization/establishments">
            {{ t('conventionChanges.setup.establishmentLink') }}
          </RouterLink>
        </VAlert>
      </VCardText>
    </VCard>

    <VProgressLinear
      v-if="items === null"
      indeterminate
    />

    <VAlert
      v-else-if="!items.length"
      type="info"
      variant="tonal"
      data-test="convention-changes-empty"
    >
      {{ t('conventionChanges.empty') }}
    </VAlert>

    <template v-else>
      <h6
        v-if="toDecide.length"
        class="text-h6 mb-2"
      >
        {{ t('conventionChanges.toDecide', { n: toDecide.length }) }}
      </h6>
      <VList
        v-if="toDecide.length"
        class="mb-6 border rounded"
        lines="three"
      >
        <VListItem
          v-for="i in toDecide"
          :key="i.id"
          :data-test="`convention-change-${i.id}`"
        >
          <template #prepend>
            <VAvatar
              :color="TONE[i.treatment]"
              variant="tonal"
              rounded
            >
              <VIcon :icon="ICON[i.treatment]" />
            </VAvatar>
          </template>
          <VListItemTitle class="font-weight-medium text-wrap">
            {{ i.title }}
            <span
              v-if="i.effective_from"
              class="text-medium-emphasis"
            >· {{ when(i.effective_from) }}</span>
          </VListItemTitle>
          <VListItemSubtitle v-if="i.kind === 'functions'">
            {{ t('conventionChanges.functions', { list: (i.functions || []).map(f => f.title).join(', ') }) }}
          </VListItemSubtitle>
          <VListItemSubtitle v-else-if="i.kind === 'preset_families'">
            {{ t('conventionChanges.presetFamilies', { n: (i.preset_families || []).length }) }}
          </VListItemSubtitle>
          <VListItemSubtitle v-else-if="i.kind === 'leave_types'">
            {{ t('conventionChanges.leaveTypes', { list: (i.leave_types || []).map(l => l.label).join(', ') }) }}
          </VListItemSubtitle>
          <VListItemSubtitle
            v-else-if="i.treatment === 'incompatible'"
            class="text-error"
            :data-test="`convention-change-incompatible-${i.id}`"
          >
            {{ t('conventionChanges.treatment.incompatible') }}
          </VListItemSubtitle>
          <VListItemSubtitle v-else-if="i.customised">
            {{ t('conventionChanges.customised', { value: show(i.proposed) }) }}
          </VListItemSubtitle>
          <template
            v-if="props.canManage"
            #append
          >
            <div class="d-flex gap-2">
              <VBtn
                size="small"
                color="primary"
                :loading="busy === i.id"
                :data-test="`convention-change-accept-${i.id}`"
                @click="decide(i, 'accept')"
              >
                {{ i.treatment === 'incompatible' ? t('ruleSources.revert') : t(i.kind === 'functions' ? 'conventionChanges.createFunctions' : (i.kind === 'leave_types' ? 'conventionChanges.createLeaveTypes' : (i.kind === 'preset_families' ? 'conventionChanges.applyPresets' : 'conventionChanges.adopt'))) }}
              </VBtn>
              <VBtn
                v-if="i.treatment !== 'incompatible'"
                size="small"
                variant="tonal"
                color="secondary"
                :disabled="busy === i.id"
                :data-test="`convention-change-decline-${i.id}`"
                @click="decide(i, 'decline')"
              >
                {{ t(['functions', 'leave_types', 'preset_families'].includes(i.kind) ? 'conventionChanges.notNow' : 'conventionChanges.keepMine') }}
              </VBtn>
            </div>
          </template>
        </VListItem>
      </VList>

      <h6 class="text-h6 mb-2">
        {{ t('conventionChanges.history') }}
      </h6>
      <VAlert
        v-if="!showAll && reviewing.length"
        type="info"
        variant="tonal"
        density="compact"
        class="mb-3"
        data-test="convention-changes-reviewing"
      >
        {{ t('conventionChanges.reviewingSummary', { n: reviewing.length }) }}
      </VAlert>
      <VList
        class="border rounded"
        lines="two"
      >
        <VListItem
          v-for="i in followUp"
          :key="i.id"
        >
          <template #prepend>
            <VIcon
              :icon="ICON[i.treatment]"
              :color="TONE[i.treatment]"
            />
          </template>
          <VListItemTitle class="text-wrap">
            {{ i.title }}
            <span
              v-if="i.effective_from"
              class="text-medium-emphasis"
            >· {{ when(i.effective_from) }}</span>
          </VListItemTitle>
          <VListItemSubtitle>
            {{ i.status === 'applied' ? t('conventionChanges.status.applied') + (i.applied_on ? ` · ${formatDate(i.applied_on)}` : '') : i.status !== 'proposed' ? t('conventionChanges.status.' + i.status) : (i.treatment === 'legal_review' && i.previous_value_kept ? t('conventionChanges.treatment.legal_review_kept') : t('conventionChanges.treatment.' + i.treatment)) }}
          </VListItemSubtitle>
        </VListItem>
      </VList>
      <VBtn
        v-if="others.length > followUp.length || showAll"
        variant="text"
        size="small"
        class="mt-2"
        data-test="convention-changes-all"
        @click="showAll = !showAll"
      >
        {{ showAll ? t('conventionChanges.showLess') : t('conventionChanges.showAll', { n: others.length }) }}
      </VBtn>
    </template>
  </div>
</template>
