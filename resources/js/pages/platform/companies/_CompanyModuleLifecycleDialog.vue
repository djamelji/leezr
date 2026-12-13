<script setup>
import ModuleWhen from '@/components/modules/ModuleWhen.vue'
import { $platformApi } from '@/utils/platformApi'

// P3-c — Platform reuses the Company's lifecycle choices for one company's module : what deactivating takes with it and
// keeps (nothing deleted), the dependents confirmed together, now or on a chosen date (a module not billed on its own ;
// a paid option stays until the end of its paid period) ; an activation now or on a date. The server decides and audits.
const props = defineProps({
  companyId: { type: [Number, String], required: true },
  module: { type: Object, default: null }, // the row ; null = closed
  action: { type: String, default: 'deactivate' }, // activate | deactivate
  busy: { type: Boolean, default: false },
})

const emit = defineEmits(['close', 'confirm'])

const { t, locale } = useI18n()
const { moduleName } = useCatalogText()

const open = computed(() => !!props.module)
const impact = ref(null)
const loading = ref(false)
const cascade = ref(false)
const when = ref('now')
const date = ref('')

const fmt = d => (d ? new Date(d).toLocaleDateString(locale.value, { year: 'numeric', month: 'long', day: 'numeric' }) : '')

watch(() => props.module, async mod => {
  impact.value = null
  cascade.value = false
  when.value = 'now'
  date.value = ''
  if (!mod || props.action !== 'deactivate') return
  loading.value = true
  try { impact.value = await $platformApi(`/companies/${props.companyId}/modules/${mod.key}/deactivation-impact`) }
  catch { impact.value = null }
  finally { loading.value = false }
}, { immediate: true })

const dependents = computed(() => impact.value?.dependents || [])
const canChooseDate = computed(() => props.action === 'activate' || (impact.value && !impact.value.billed))

const canConfirm = computed(() => {
  if (props.action === 'deactivate' && (loading.value || !impact.value)) return false
  if (dependents.value.length && !cascade.value) return false

  return when.value !== 'date' || !!date.value
})

const confirm = () => emit('confirm', {
  cascade: cascade.value,
  effectiveAt: when.value === 'date' && canChooseDate.value ? date.value : null,
})
</script>

<template>
  <VDialog
    :model-value="open"
    max-width="560"
    @update:model-value="v => { if (!v) emit('close') }"
  >
    <VCard
      v-if="module"
      :data-test="`platform-module-${action}-dialog`"
    >
      <VCardTitle class="text-wrap pt-5 px-6">
        {{ t(`platformCompanyModules.lifecycle.title_${action}`, { module: moduleName(module.key, module.name) }) }}
      </VCardTitle>
      <VCardText class="px-6">
        <template v-if="action === 'deactivate'">
          <div
            v-if="loading"
            class="text-center py-4"
          >
            <VProgressCircular indeterminate />
          </div>
          <template v-else-if="impact">
            <VAlert
              v-if="impact.billed && impact.active_until"
              type="info"
              variant="tonal"
              density="compact"
              class="mb-3"
              data-test="platform-module-billed-until"
            >
              {{ t('platformCompanyModules.lifecycle.billedUntil', { date: fmt(impact.active_until) }) }}
            </VAlert>
            <VAlert
              v-if="dependents.length"
              type="warning"
              variant="tonal"
              density="compact"
              class="mb-3"
            >
              {{ t('platformCompanyModules.lifecycle.goesWith', { list: dependents.map(k => moduleName(k)).join(', ') }) }}
              <VCheckbox
                v-model="cascade"
                density="compact"
                hide-details
                class="mt-1"
                :label="t('platformCompanyModules.lifecycle.cascade')"
                data-test="platform-module-cascade"
              />
            </VAlert>
            <VAlert
              type="info"
              variant="tonal"
              density="compact"
              data-test="platform-module-impact"
            >
              <div
                v-for="it in impact.items"
                :key="`${it.module}-${it.key}`"
                class="text-body-2 mb-1"
              >
                <strong>{{ moduleName(it.module, it.module_name) }}</strong> — {{ t(`companyModules.impact.${it.key}`, { n: it.count }) }}
              </div>
              <div class="text-body-2">
                {{ t('companyModules.impact.nothingDeleted') }}
              </div>
            </VAlert>
          </template>
        </template>
        <ModuleWhen
          v-if="canChooseDate"
          v-model:mode="when"
          v-model:date="date"
          :action="action"
        />
      </VCardText>
      <VCardActions class="px-6 pb-5">
        <VSpacer />
        <VBtn
          color="secondary"
          variant="tonal"
          @click="emit('close')"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          :color="action === 'deactivate' ? 'error' : 'primary'"
          variant="elevated"
          :loading="busy"
          :disabled="!canConfirm"
          :data-test="`platform-module-${action}-confirm`"
          @click="confirm"
        >
          {{ t(`platformCompanyModules.lifecycle.confirm_${action}`) }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
