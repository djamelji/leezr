<script setup>
// ADR-962.16 (C-024 P2) — « À traiter » : the decisions waiting for THIS person, decided in place.
// The same rows as « À décider » (DecisionList : the module's own endpoint, same rule, same audit, same perimeter) —
// only filtered on the person ; no second engine, no status computed here. Nothing waits → no card.
import DecisionList from '@/components/workforce/DecisionList.vue'
import { useDecisionsStore } from '@/core/stores/decisions'
import { useAuthStore } from '@/core/stores/auth'
import { usePersonStore } from '@/modules/company/people/person.store'

const store = usePersonStore()
const decisions = useDecisionsStore()
const { t } = useI18n()

onMounted(() => decisions.ensure(useAuthStore().currentCompanyId))

const items = computed(() => store.employeeId
  ? decisions.items.filter(i => Number(i.employee?.id) === Number(store.employeeId))
  : [])
</script>

<template>
  <VCard
    v-if="items.length"
    variant="outlined"
    class="mb-4"
    data-test="person-to-treat"
  >
    <VCardItem>
      <VCardTitle class="d-flex align-center gap-2">
        {{ t('personToTreat.title') }}
        <VChip
          size="small"
          color="warning"
          variant="tonal"
        >
          {{ items.length }}
        </VChip>
      </VCardTitle>
    </VCardItem>
    <DecisionList
      :items="items"
      test-id="person-to-treat-list"
    />
  </VCard>
</template>
