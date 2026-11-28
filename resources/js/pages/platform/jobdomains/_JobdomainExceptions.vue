<script setup>
// ADR-921 — Exceptions : the only places a person is needed. Ambiguous convention, unavailable source, rules awaiting
// the legal review, incompatible company customisations, unresolved presets — each with what to do.
const props = defineProps({ data: { type: Object, required: true }, jobdomainId: { type: Number, required: true } })
const emit = defineEmits(['go'])
const { t } = useI18n()
const TONE = { error: 'error', warning: 'warning', info: 'info' }

const ICON = { ambiguous_convention: 'tabler-arrows-split', no_convention: 'tabler-scale-off', source_unavailable: 'tabler-cloud-off', pending_review: 'tabler-gavel',
  incompatible_customisation: 'tabler-alert-octagon', unresolved_preset: 'tabler-stack-pop' }

const TARGET = { ambiguous_convention: 'overview', no_convention: 'conventions', pending_review: 'overview', unresolved_preset: 'presets', source_unavailable: 'overview', incompatible_customisation: 'automatic' }

const detail = e => {
  if (e.kind === 'ambiguous_convention') return (e.conventions || []).join(' · ')
  if (e.kind === 'source_unavailable') return t(`jobdomainAuto.reason.${e.reason || 'none'}`, e.reason || '') + (e.step ? ` (${t(`jobdomainAuto.step.${e.step}`)})` : '')
  if (e.kind === 'pending_review') return t('jobdomainAuto.exc.pendingDetail', { n: e.count, list: (e.conventions || []).join(', ') })
  if (e.kind === 'incompatible_customisation') return t('jobdomainAuto.exc.incompatibleDetail', { n: e.count, list: (e.companies || []).join(', ') })
  if (e.kind === 'unresolved_preset') return `${t(`jobdomainExperience.family.${e.preset_kind}`)} · ${e.family}`

  return ''
}
</script>

<template>
  <VCard data-test="jd-exceptions">
    <VCardText v-if="!props.data.exceptions.length">
      <VAlert
        type="success"
        variant="tonal"
      >
        {{ t('jobdomainAuto.exc.none') }}
      </VAlert>
    </VCardText>
    <VList
      v-else
      lines="three"
    >
      <VListItem
        v-for="(e, n) in props.data.exceptions"
        :key="n"
        :data-test="`jd-exception-${e.kind}`"
      >
        <template #prepend>
          <VAvatar
            :color="TONE[e.severity]"
            variant="tonal"
            rounded
          >
            <VIcon :icon="ICON[e.kind] || 'tabler-alert-circle'" />
          </VAvatar>
        </template>
        <VListItemTitle class="font-weight-medium text-wrap">
          {{ t(`jobdomainAuto.exc.${e.kind}`) }}
        </VListItemTitle>
        <VListItemSubtitle class="text-wrap">
          {{ detail(e) }}
        </VListItemSubtitle>
        <VListItemSubtitle class="text-wrap mt-1">
          {{ t(`jobdomainAuto.exc.${e.kind}What`) }}
        </VListItemSubtitle>
        <template #append>
          <VBtn
            size="small"
            variant="tonal"
            :data-test="`jd-exception-go-${e.kind}`"
            @click="emit('go', TARGET[e.kind])"
          >
            {{ t('jobdomainAuto.exc.open') }}
          </VBtn>
        </template>
      </VListItem>
    </VList>
  </VCard>
</template>
