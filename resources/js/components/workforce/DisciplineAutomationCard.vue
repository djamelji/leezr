<script setup>
// ADR-962.84 (D6) — Discipline settings › automation : off by default ; rules (kinds of facts, threshold, window, date
// of effect — never in the past) versioned server-side ; an impact preview that opens nothing. Repeated facts open a
// PREPARATORY case and tell the managers : nothing is ever convoked, decided or notified automatically.
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { formatDate } from '@/utils/datetime'

const { t } = useI18n()
const { toast } = useAppToast()
const today = new Date().toISOString().slice(0, 10)
const data = ref(null)
const enabled = ref(false)
const draftWarning = ref(false)
const busy = ref(false)
const editing = ref(null) // null : no form ; 0 : new rule ; id : that rule
const form = ref({})
const errors = ref({})
const previewText = ref('')

async function load() {
  try {
    data.value = await $api('/workforce/discipline/automation')
    enabled.value = data.value.enabled
    draftWarning.value = data.value.draft_warning
  }
  catch { data.value = null }
}
onMounted(load)

const natureLabel = code => data.value?.natures.find(n => n.code === code)?.label || code
const day = d => formatDate(d, { timeZone: 'UTC' })

function edit(rule) {
  errors.value = {}
  previewText.value = ''
  editing.value = rule ? rule.id : 0
  form.value = rule
    ? { natures: [...rule.natures], threshold: rule.threshold, window_days: rule.window_days, effective_from: rule.effective_from, active: rule.active }
    : { natures: [], threshold: 3, window_days: 30, effective_from: today, active: true }
}

async function call(fn) {
  busy.value = true
  errors.value = {}
  try { await fn() }
  catch (e) {
    errors.value = e?.data?.errors || {}
    if (!e?.data?.errors) toast(e?.data?.message || t('common.error'), 'error')
  }
  finally { busy.value = false }
}

const saveSwitches = () => call(async () => {
  data.value = await $api('/workforce/discipline/automation', { method: 'PUT', body: { enabled: enabled.value, draft_warning: draftWarning.value } })
  toast(t('discipline.automation.saved'), 'success')
})

const saveRule = () => call(async () => {
  const body = { ...form.value, threshold: Number(form.value.threshold), window_days: Number(form.value.window_days) }

  data.value = await $api(editing.value ? `/workforce/discipline/automation/rules/${editing.value}` : '/workforce/discipline/automation/rules', { method: editing.value ? 'PUT' : 'POST', body })
  editing.value = null
  toast(t('discipline.automation.saved'), 'success')
})

const preview = () => call(async () => {
  const r = await $api('/workforce/discipline/automation/preview', { method: 'POST', body: { natures: form.value.natures, threshold: Number(form.value.threshold), window_days: Number(form.value.window_days), effective_from: form.value.effective_from } })

  previewText.value = t('discipline.automation.previewResult', { employees: r.employees })
})
</script>

<template>
  <VCard
    v-if="data"
    :title="t('discipline.automation.title')"
    data-test="discipline-automation"
  >
    <VCardText class="d-flex flex-column gap-4">
      <div class="text-body-2 text-medium-emphasis">
        {{ t('discipline.automation.subtitle') }}
      </div>
      <VAlert
        v-if="!data.scale_ready"
        type="warning"
        variant="tonal"
        density="compact"
        :text="t('discipline.automation.scaleNeeded')"
      />
      <VSwitch
        v-model="enabled"
        :label="t('discipline.automation.enabled')"
        hide-details
        data-test="da-enabled"
      />
      <VSwitch
        v-model="draftWarning"
        :label="t('discipline.automation.draftWarning')"
        :hint="data.warning_available ? t('discipline.automation.draftWarningHint') : t('discipline.automation.noWarning')"
        :disabled="!data.warning_available"
        persistent-hint
        data-test="da-draft-warning"
      />
      <div>
        <VBtn
          color="primary"
          variant="tonal"
          :loading="busy && editing === null"
          data-test="da-save-switches"
          @click="saveSwitches"
        >
          {{ t('discipline.automation.saveSwitches') }}
        </VBtn>
      </div>

      <div class="text-subtitle-1">
        {{ t('discipline.automation.rules') }}
      </div>
      <div
        v-if="!data.rules.length"
        class="text-body-2 text-medium-emphasis"
      >
        {{ t('discipline.automation.noRule') }}
      </div>
      <VTable
        v-else
        density="compact"
      >
        <tbody>
          <tr
            v-for="r in data.rules"
            :key="r.id"
            :data-test="`da-rule-${r.id}`"
          >
            <td>
              <div class="text-body-2">
                {{ r.natures.map(natureLabel).join(', ') }}
              </div>
              <div class="text-caption text-medium-emphasis">
                {{ t('discipline.automation.ruleLine', { threshold: r.threshold, window: r.window_days, date: day(r.effective_from) }) }}
                · {{ t('discipline.automation.version', { n: r.version }) }}
                <span v-if="!r.active"> · {{ t('discipline.automation.inactive') }}</span>
              </div>
            </td>
            <td class="text-end">
              <VBtn
                size="small"
                variant="text"
                :data-test="`da-edit-${r.id}`"
                @click="edit(r)"
              >
                {{ t('discipline.automation.editRule') }}
              </VBtn>
            </td>
          </tr>
        </tbody>
      </VTable>
      <div v-if="editing === null">
        <VBtn
          variant="tonal"
          prepend-icon="tabler-plus"
          data-test="da-add"
          @click="edit(null)"
        >
          {{ t('discipline.automation.addRule') }}
        </VBtn>
      </div>

      <VCard
        v-else
        variant="outlined"
        data-test="da-form"
      >
        <VCardText class="d-flex flex-column gap-4">
          <AppSelect
            v-model="form.natures"
            :items="data.natures.map(n => ({ value: n.code, title: n.label }))"
            :label="t('discipline.automation.natures')"
            :error-messages="errors.natures"
            multiple
            chips
            closable-chips
            data-test="da-natures"
          />
          <VRow>
            <VCol
              cols="12"
              sm="4"
            >
              <AppTextField
                v-model="form.threshold"
                type="number"
                min="2"
                :label="t('discipline.automation.threshold')"
                :error-messages="errors.threshold"
                data-test="da-threshold"
              />
            </VCol>
            <VCol
              cols="12"
              sm="4"
            >
              <AppTextField
                v-model="form.window_days"
                type="number"
                min="1"
                :label="t('discipline.automation.window')"
                :error-messages="errors.window_days"
                data-test="da-window"
              />
            </VCol>
            <VCol
              cols="12"
              sm="4"
            >
              <AppTextField
                v-model="form.effective_from"
                type="date"
                :label="t('discipline.automation.effectiveFrom')"
                :hint="t('discipline.automation.effectiveHint')"
                persistent-hint
                :error-messages="errors.effective_from"
                data-test="da-effective"
              />
            </VCol>
          </VRow>
          <VSwitch
            v-model="form.active"
            :label="t('discipline.automation.active')"
            hide-details
            data-test="da-active"
          />
          <VAlert
            v-if="previewText"
            type="info"
            variant="tonal"
            density="compact"
            :text="previewText"
            data-test="da-preview-result"
          />
        </VCardText>
        <VCardActions>
          <VBtn
            variant="text"
            :disabled="busy"
            @click="editing = null"
          >
            {{ t('discipline.automation.cancel') }}
          </VBtn>
          <VSpacer />
          <VBtn
            variant="tonal"
            :disabled="busy || !form.natures.length"
            data-test="da-preview"
            @click="preview"
          >
            {{ t('discipline.automation.preview') }}
          </VBtn>
          <VBtn
            color="primary"
            variant="flat"
            :loading="busy"
            :disabled="!form.natures.length"
            data-test="da-save"
            @click="saveRule"
          >
            {{ t('discipline.automation.save') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VCardText>
  </VCard>
</template>
