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
      <VTable density="comfortable">
        <thead>
          <tr>
            <th>{{ t('jdFunctions.col.function') }}</th>
            <th>{{ t('jdContracts.col.template') }}</th>
            <th
              v-for="ty in TYPES"
              :key="ty"
              class="text-center"
            >
              {{ ty.toUpperCase() }}
            </th>
            <th />
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="f in data.functions"
            :key="f.key"
            :data-test="`jd-contracts-row-${f.key}`"
          >
            <td class="font-weight-medium">
              {{ f.title }}
            </td>
            <td>
              <template v-if="f.contract">
                <div>{{ f.contract.name }}</div>
                <VChip
                  size="x-small"
                  label
                  variant="tonal"
                  :color="STATE_COLOR[f.contract.state]"
                  :data-test="`jd-contracts-state-${f.key}`"
                >
                  {{ t(`jdContract.state.${f.contract.state}`) }} · v{{ f.contract.version }}
                </VChip>
              </template>
              <span
                v-else
                class="text-medium-emphasis"
              >{{ t('jdFunctions.noContract') }}</span>
            </td>
            <td
              v-for="ty in TYPES"
              :key="ty"
              class="text-center"
            >
              <VIcon
                v-if="ty === 'interim'"
                icon="tabler-ban"
                size="18"
                color="secondary"
                :title="t('jdContract.interim')"
              />
              <VIcon
                v-else-if="(f.contract?.contract_types || []).includes(ty)"
                icon="tabler-check"
                size="18"
                :color="f.contract?.published_id ? 'success' : 'warning'"
              />
              <span
                v-else
                class="text-disabled"
              >—</span>
            </td>
            <td>
              <VBtn
                size="small"
                :variant="f.contract ? 'tonal' : 'flat'"
                :color="f.contract ? undefined : 'primary'"
                :data-test="`jd-contracts-open-${f.key}`"
                @click="contractFor = f"
              >
                {{ !canManage ? (canReview && f.contract?.state === 'in_review' ? t('jdContract.reviewNow') : t('jdContracts.view')) : (f.contract ? t('jdFunctions.contractEdit') : t('jdFunctions.contractCreate')) }}
              </VBtn>
            </td>
          </tr>
          <tr v-if="!data.functions.length">
            <td
              :colspan="TYPES.length + 3"
              class="text-medium-emphasis"
            >
              {{ t('jdContracts.noFunction') }}
            </td>
          </tr>
        </tbody>
      </VTable>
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
