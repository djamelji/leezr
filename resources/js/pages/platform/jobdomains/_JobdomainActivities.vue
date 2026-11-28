<script setup>
// ADR-929 (lot 6) — the trade's activities (NAF codes) and, for the selected one, the conventions its companies DECLARE
// (observed : share, sample, date, source). An observation is never the legal scope : said on screen. Ambiguous codes and
// codes dominated by another convention are flagged ; codes declared by the trade's companies are proposed.
// Stock components only (VList, VChip, VProgressLinear, AppTextField, VBtn).
const props = defineProps({
  data: { type: Object, default: null },
  selected: { type: String, default: null },
  convention: { type: Number, default: null },
  canManage: { type: Boolean, default: false },
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['select', 'convention', 'add', 'remove', 'refresh'])
const { t, locale } = useI18n()
const newCode = ref('')
const showMinor = ref(false)
const showOut = ref(false)
const codes = computed(() => props.data?.codes || [])
const current = computed(() => codes.value.find(c => c.code === props.selected) || null)
const pct = s => `${Math.round((s || 0) * 100)} %`
const day = d => (d ? new Date(`${d}T12:00:00`).toLocaleDateString(locale.value, { day: 'numeric', month: 'short', year: 'numeric' }) : '')
const validCode = computed(() => /^\d{2}\.\d{2}[A-Z]$/.test(newCode.value.trim().toUpperCase()))
const add = () => { emit('add', newCode.value.trim().toUpperCase()); newCode.value = '' }
</script>

<template>
  <div data-test="jd-activities">
    <div class="text-overline mb-1">
      {{ t('jdActivities.title') }}
    </div>
    <VList
      density="compact"
      class="pa-0 border rounded mb-3"
      nav
    >
      <VListItem
        v-for="c in codes"
        :key="c.code"
        :active="c.code === selected"
        :data-test="`jd-activity-${c.code}`"
        @click="emit('select', c.code)"
      >
        <VListItemTitle class="d-flex flex-wrap align-center gap-1">
          <span class="font-weight-medium">{{ c.code }}</span>
          <span
            v-if="c.label"
            class="text-body-2 text-wrap"
          >{{ c.label }}</span>
          <VChip
            v-if="c.dominant"
            size="x-small"
            variant="tonal"
            color="primary"
          >
            IDCC {{ c.dominant.idcc }} · {{ pct(c.dominant.share) }}
          </VChip>
          <VChip
            v-if="c.ambiguous"
            size="x-small"
            color="warning"
            variant="tonal"
            :data-test="`jd-activity-ambiguous-${c.code}`"
          >
            {{ t('jdActivities.ambiguous') }}
          </VChip>
          <VChip
            v-if="c.other_convention_dominant"
            size="x-small"
            color="error"
            variant="tonal"
          >
            {{ t('jdActivities.otherDominant') }}
          </VChip>
          <VChip
            v-if="!c.in_trade && c.companies"
            size="x-small"
            color="info"
            variant="tonal"
          >
            {{ t('jdActivities.suggested', { n: c.companies }) }}
          </VChip>
          <VChip
            v-if="!c.in_trade && c.proposed_by?.length"
            size="x-small"
            color="info"
            variant="tonal"
            :data-test="`jd-activity-proposed-${c.code}`"
          >
            {{ t(`jdActivities.proposedWhy.${c.proposal?.why || 'same_group'}`, { idcc: c.proposed_by.join(', ') }) }}
          </VChip>
          <VChip
            v-if="c.status === 'not_observed' && c.in_trade"
            size="x-small"
            variant="tonal"
          >
            {{ t('jdActivities.notObserved') }}
          </VChip>
        </VListItemTitle>
      </VListItem>
    </VList>

    <div
      v-if="canManage"
      class="d-flex gap-2 align-center mb-3"
    >
      <AppTextField
        v-model="newCode"
        density="compact"
        :placeholder="t('jdActivities.addPlaceholder')"
        :aria-label="t('jdActivities.add')"
        data-test="jd-activity-new"
        @keyup.enter="validCode && add()"
      />
      <VBtn
        size="small"
        :disabled="!validCode || busy"
        data-test="jd-activity-add"
        @click="add"
      >
        {{ t('jdActivities.add') }}
      </VBtn>
    </div>

    <template v-if="current">
      <div class="text-overline mb-1">
        {{ t('jdActivities.candidates', { code: current.code }) }}
      </div>
      <p class="text-caption text-medium-emphasis mb-2">
        {{ t('jdActivities.provenanceHint') }}
        <template v-if="current.sample">
          · {{ t('jdActivities.sample', { n: current.sample, date: day(current.as_of) }) }}
        </template>
      </p>
      <VList
        density="compact"
        class="pa-0 border rounded mb-2"
      >
        <VListItem
          v-for="cc in current.candidates"
          :key="cc.id"
          :active="cc.id === convention"
          :data-test="`jd-candidate-${cc.idcc}`"
          @click="emit('convention', cc.id)"
        >
          <VListItemTitle class="text-wrap">
            IDCC {{ cc.idcc }} — {{ cc.name }}
          </VListItemTitle>
          <template v-if="cc.share !== null && cc.share !== undefined">
            <VProgressLinear
              :model-value="cc.share * 100"
              height="6"
              rounded
              color="primary"
              class="my-1"
            />
            <VListItemSubtitle class="text-wrap">
              {{ t('jdActivities.declared', { share: pct(cc.share), n: cc.declared, sample: cc.sample }) }}
            </VListItemSubtitle>
          </template>
          <VListItemSubtitle
            v-if="cc.official"
            class="text-wrap"
            :data-test="`jd-candidate-official-${cc.idcc}`"
          >
            {{ t('jdActivities.official', { a: cc.official.article || '—', text: cc.official.text }) }}<template v-if="cc.official.via">
              · {{ t('jdActivities.via', { old: cc.official.via }) }}<template v-if="cc.official.partial">
                {{ t('jdActivities.partial') }}
              </template>
            </template><template v-if="cc.official.conditional">
              · <strong>{{ t('jdActivities.conditional') }}</strong>
            </template>
            <a
              v-if="cc.official.url"
              :href="cc.official.url"
              target="_blank"
              rel="noopener"
              @click.stop
            >Légifrance</a>
          </VListItemSubtitle>
          <VListItemSubtitle
            v-if="cc.catalogue"
            class="text-wrap"
          >
            {{ t('jdActivities.catalogue') }}
          </VListItemSubtitle>
          <VListItemSubtitle class="text-wrap">
            {{ t('jdActivities.legal', { v: cc.validated, n: cc.provisions }) }}
          </VListItemSubtitle>
        </VListItem>
        <VListItem v-if="!current.candidates.length">
          <VListItemSubtitle class="text-wrap">
            {{ t('jdActivities.none') }}
          </VListItemSubtitle>
        </VListItem>
      </VList>
      <div
        v-if="current.proposal?.excerpt"
        class="text-caption text-medium-emphasis mb-2"
        :data-test="`jd-activity-why-${current.code}`"
      >
        {{ t('jdActivities.whyExcerpt', { idcc: current.proposal.idcc, a: current.proposal.article || '—' }) }} « {{ current.proposal.excerpt }} »
      </div>
      <div
        v-if="current.excluded_by?.length"
        class="text-caption text-medium-emphasis mb-2"
      >
        {{ t('jdActivities.excluded', { list: current.excluded_by.map(e => `IDCC ${e.idcc}`).join(', ') }) }}
      </div>
      <div
        v-if="current.status === 'not_observed'"
        class="text-caption text-medium-emphasis mb-2"
      >
        {{ t('jdActivities.notObservedHint') }}
      </div>
      <VBtn
        v-if="current.minor.length"
        variant="text"
        size="small"
        class="px-0"
        data-test="jd-activity-minor"
        @click="showMinor = !showMinor"
      >
        {{ t('jdActivities.minor', { n: current.minor.length }) }}
      </VBtn>
      <div
        v-if="showMinor"
        class="text-caption"
      >
        <div
          v-for="m in current.minor"
          :key="m.idcc"
        >
          IDCC {{ m.idcc }}{{ m.name ? ` — ${m.name}` : '' }} · {{ pct(m.share) }}
        </div>
      </div>
      <div
        v-if="canManage"
        class="d-flex gap-2 mt-2"
      >
        <VBtn
          v-if="!current.in_trade"
          size="small"
          variant="tonal"
          data-test="jd-activity-include"
          @click="emit('add', current.code)"
        >
          {{ t('jdActivities.include') }}
        </VBtn>
        <VBtn
          v-else
          size="small"
          variant="text"
          color="error"
          data-test="jd-activity-remove"
          @click="emit('remove', current.code)"
        >
          {{ t('jdActivities.remove') }}
        </VBtn>
        <VBtn
          size="small"
          variant="text"
          :disabled="!data?.registry_enabled || busy"
          data-test="jd-activity-refresh"
          @click="emit('refresh')"
        >
          {{ data?.registry_enabled ? t('jdActivities.refresh') : t('jdActivities.registryOff') }}
        </VBtn>
      </div>
    </template>

    <!-- ADR-933 : codes the trade's convention cites outside the trade's perimeter — listed with their reason, never proposed -->
    <div
      v-if="data?.out_of_scope?.length"
      class="mt-4"
      data-test="jd-activities-out-of-scope"
    >
      <VBtn
        variant="text"
        size="small"
        class="px-0"
        @click="showOut = !showOut"
      >
        {{ t('jdActivities.outOfScope', { n: data.out_of_scope.length }) }}
      </VBtn>
      <div
        v-if="showOut"
        class="text-caption"
      >
        <p class="text-medium-emphasis mb-1">
          {{ t('jdActivities.outOfScopeHint') }}
        </p>
        <div
          v-for="o in data.out_of_scope"
          :key="o.code"
          class="d-flex align-center gap-2 mb-1"
          :data-test="`jd-out-${o.code}`"
        >
          <span class="flex-grow-1">
            <strong>{{ o.code }}</strong> {{ o.label }} — {{ t('jdActivities.outReason', { idcc: o.cited_by.idcc, a: o.cited_by.article || '—', g: o.group }) }}
          </span>
          <VBtn
            v-if="canManage"
            size="x-small"
            variant="text"
            @click="emit('add', o.code)"
          >
            {{ t('jdActivities.includeAnyway') }}
          </VBtn>
        </div>
      </div>
    </div>
  </div>
</template>
