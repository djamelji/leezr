<script setup>
// ADR-934 — JobDomain › Contrats : the smart contract of each job function of the trade (one template per function, its
// contract types, published version and draft, legal status), functions without template flagged, the SAME editor as the
// « Contrat type » action. One documentary source of truth : the Platform contract templates.
import { $platformApi } from '@/utils/platformApi'
import JobdomainContractDialog from './_JobdomainContractDialog.vue'

const props = defineProps({ jobdomainId: { type: Number, required: true }, canManage: { type: Boolean, default: false }, canReview: { type: Boolean, default: false } })
const { t } = useI18n()
const data = ref(null)
const contractFor = ref(null)
const load = async () => { data.value = await $platformApi(`/jobdomains/${props.jobdomainId}/functions`) }
onMounted(load)
const TYPES = ['cdi', 'cdd', 'stage', 'alternance', 'interim']
const STATE_COLOR = { draft: 'warning', in_review: 'info', ready: 'info', published: 'success', published_unvalidated: 'error' }
const missing = computed(() => (data.value?.functions || []).filter(f => f.contract?.state !== 'published'))
</script>

<template>
  <VCard data-test="jd-contracts">
    <VCardItem>
      <VCardTitle>{{ t('jdContracts.title') }}</VCardTitle>
      <VCardSubtitle class="text-wrap">
        {{ t('jdContracts.hint') }}
      </VCardSubtitle>
    </VCardItem>
    <VCardText
      v-if="data"
      class="pt-0"
    >
      <VAlert
        v-if="missing.length"
        type="warning"
        variant="tonal"
        density="compact"
        class="mb-3"
        data-test="jd-contracts-missing"
      >
        {{ t('jdContracts.missing', { n: missing.length, list: missing.map(f => f.title).join(', ') }) }}
      </VAlert>
      <!-- MF-4 — one row per function (no wide grid beside the studio rail) : the template, its state, the contract
           types it covers, the action -->
      <div
        v-if="!data.functions.length"
        class="text-body-2 text-medium-emphasis py-4"
      >
        {{ t('jdContracts.noFunction') }}
      </div>
      <div
        v-else
        class="border rounded"
      >
        <div
          v-for="(f, i) in data.functions"
          :key="f.key"
          class="d-flex flex-wrap align-center gap-3 px-4 py-3"
          :class="{ 'border-t': i }"
          :data-test="`jd-contracts-row-${f.key}`"
        >
          <div
            class="flex-grow-1"
            style="min-inline-size: 220px;"
          >
            <div class="font-weight-medium">
              {{ f.title }}
            </div>
            <div
              v-if="f.contract"
              class="d-flex flex-wrap align-center gap-2 text-body-2 text-medium-emphasis mt-1"
            >
              <span>{{ f.contract.name }}</span>
              <VChip
                size="x-small"
                label
                variant="tonal"
                :color="STATE_COLOR[f.contract.state]"
                :data-test="`jd-contracts-state-${f.key}`"
              >
                {{ t(`jdContract.state.${f.contract.state}`) }} · v{{ f.contract.version }}
              </VChip>
            </div>
            <div
              v-else
              class="text-body-2 text-medium-emphasis mt-1"
            >
              {{ t('jdFunctions.noContract') }}
            </div>
          </div>
          <div
            class="d-flex flex-wrap gap-1"
            :aria-label="t('jdContracts.col.template')"
          >
            <VChip
              v-for="ty in TYPES.filter(x => x !== 'interim' && (f.contract?.contract_types || []).includes(x))"
              :key="ty"
              size="small"
              variant="outlined"
              :color="f.contract?.published_id ? 'success' : 'warning'"
            >
              {{ ty.toUpperCase() }}
            </VChip>
          </div>
          <VBtn
            size="small"
            :variant="f.contract ? 'tonal' : 'flat'"
            :color="f.contract ? undefined : 'primary'"
            :data-test="`jd-contracts-open-${f.key}`"
            @click="contractFor = f"
          >
            {{ !canManage ? (canReview && f.contract?.state === 'in_review' ? t('jdContract.reviewNow') : t('jdContracts.view')) : (f.contract ? t('jdFunctions.contractEdit') : t('jdFunctions.contractCreate')) }}
          </VBtn>
        </div>
      </div>
      <p class="text-caption text-medium-emphasis mt-3 mb-0">
        {{ t('jdContract.interim') }}
      </p>
    </VCardText>
  </VCard>
  <JobdomainContractDialog
    :model-value="!!contractFor"
    :jobdomain-id="jobdomainId"
    :fn="contractFor"
    :can-manage="canManage"
    :can-review="canReview"
    @update:model-value="v => { if (!v) { contractFor = null; load() } }"
  />
</template>
