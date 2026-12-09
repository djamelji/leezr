<script setup>
// ADR-912 (U1) — the « À décider » block of the home (and of the team's day) : the first decisions, decided in place,
// and « Tout voir (N) ». N is the single read-model's total — the same number as the menu badge and the inbox page.
import AppEmptyState from '@/components/app/AppEmptyState.vue'
import DecisionList from '@/components/workforce/DecisionList.vue'
import { useDecisionsStore } from '@/core/stores/decisions'
import { useAuthStore } from '@/core/stores/auth'
import { useCatalogText } from '@/composables/useCatalogText'
import { useCan } from '@/composables/useCan'

const props = defineProps({ limit: { type: Number, default: 4 } })

const { t } = useI18n()
const decisions = useDecisionsStore()
const { moduleName } = useCatalogText()

onMounted(() => decisions.ensure(useAuthStore().currentCompanyId))

const { canModule } = useCan()
const canOpenAll = computed(() => canModule('workforce')) // the inbox page lives in the Workforce space
const first = computed(() => decisions.items.slice(0, props.limit))
const partialModules = computed(() => decisions.unavailable.map(k => moduleName(k, k)).join(', '))
</script>

<template>
  <VCard
    class="h-100"
    data-test="home-decisions"
  >
    <VCardItem class="pb-2">
      <VCardTitle class="text-h6">
        {{ t('requests.homeTitle') }}
        <VChip
          v-if="decisions.state === 'ready' && decisions.total"
          size="small"
          color="primary"
          class="ms-2"
          data-test="home-decisions-total"
        >
          {{ decisions.total }}
        </VChip>
      </VCardTitle>
    </VCardItem>

    <VCardText
      v-if="decisions.state === 'loading' || decisions.state === 'idle'"
      class="pt-0"
    >
      <VSkeletonLoader type="list-item-avatar@3" />
    </VCardText>
    <VCardText
      v-else-if="decisions.state === 'error'"
      class="pt-0"
    >
      <VAlert
        type="warning"
        variant="tonal"
        density="compact"
      >
        <div class="d-flex align-center flex-wrap gap-2">
          <span>{{ decisions.error || t('home.todoError') }}</span>
          <VSpacer />
          <VBtn
            size="small"
            variant="text"
            @click="decisions.load()"
          >
            {{ t('common.retry') }}
          </VBtn>
        </div>
      </VAlert>
    </VCardText>
    <template v-else>
      <VCardText
        v-if="decisions.partial"
        class="pt-0 pb-2"
      >
        <VAlert
          type="info"
          variant="tonal"
          density="compact"
        >
          {{ t('requests.partial', { modules: partialModules }) }}
        </VAlert>
      </VCardText>
      <AppEmptyState
        v-if="!decisions.items.length"
        icon="tabler-circle-check"
        :title="t('requests.emptyHome')"
        data-test="home-decisions-empty"
      />
      <template v-else>
        <DecisionList
          :items="first"
          test-id="home-decisions-list"
        />
        <VCardActions
          v-if="canOpenAll && (decisions.items.length > first.length || decisions.total > first.length)"
          class="pt-0"
        >
          <VBtn
            variant="text"
            :to="{ name: 'company-workforce-requests' }"
            data-test="home-decisions-all"
          >
            {{ t('requests.seeAll', { n: decisions.total }) }}
          </VBtn>
        </VCardActions>
      </template>
    </template>
  </VCard>
</template>
