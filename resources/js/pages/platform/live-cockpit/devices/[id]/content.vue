<script setup>
/**
 * LC-1.3 (ADR-967.9) — Platform › Live Cockpit › Appareils › fiche › Contenu : what a screen shows, on its own clean
 * URL (/platform/live-cockpit/devices/:id/content — owner's requirement : no query string, no dialog-only state).
 * Changes the APPLICATION and the granted content without re-pairing : the operator grants only what he holds, a
 * fresh second factor is asked (one-time-code field per Modern Web Guidance forms guide), the change is audited and
 * the device reads it at its next heartbeat. Composed from presets : AppPageHeader, VCard (form card of
 * apps/user/view), AppSelect, the approval's CapabilityPicker.
 */
import { $platformApi } from '@/utils/platformApi'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import { errorKey } from '@/modules/platform-admin/devices/presentation'
import CapabilityPicker from '../_CapabilityPicker.vue'
import LiveCockpitNav from '@/modules/platform-admin/live-cockpit/LiveCockpitNav.vue'

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.devices',
    permission: 'manage_devices',
    navActiveLink: 'platform-live-cockpit-devices',
  },
})

const { t } = useI18n()
const route = useRoute('platform-live-cockpit-devices-id-content')
const router = useRouter()
const auth = usePlatformAuthStore()

const INTRINSIC = ['device.heartbeat', 'device.config.read']

const device = ref(null)
const applications = ref([])
const targetApplication = ref(null)
const selection = ref([])
const code = ref('')
const acting = ref(false)
const error = ref('')
const notFound = ref(false)
const loading = ref(true)

const sheet = computed(() => ({ name: 'platform-live-cockpit-devices-id', params: { id: route.params.id } }))

onMounted(async () => {
  try {
    const [d, a] = await Promise.all([
      $platformApi(`/devices/${route.params.id}`),
      $platformApi('/devices/applications').catch(() => ({ applications: [] })),
    ])

    device.value = d.device
    applications.value = a.applications
    targetApplication.value = d.device.application
    selection.value = (d.device.capabilities || []).filter(c => !INTRINSIC.includes(c))
  }
  catch (e) {
    if (e?.response?.status === 404)
      notFound.value = true
  }
  finally {
    loading.value = false
  }
})

// another application : its own closed list (never carry a selection over)
watch(targetApplication, (to, from) => { if (from && to !== from) selection.value = [] })

const applicationItems = computed(() => applications.value.map(a => ({ title: t(a.label), value: a.key })))
const applicationChanges = computed(() => !!targetApplication.value && targetApplication.value !== device.value?.application)
const declared = computed(() => applications.value.find(a => a.key === targetApplication.value)?.capabilities || [])
const editable = computed(() => device.value && device.value.status !== 'revoked')
const canSave = computed(() => !acting.value && editable.value && /^(?:\d{6}|[\da-z]{4}-[\da-z]{4})$/i.test(code.value))

const save = async () => {
  acting.value = true
  error.value = ''
  try {
    await $platformApi(`/devices/${device.value.id}/capabilities`, {
      method: 'PUT',
      body: { capabilities: selection.value, code: code.value, ...(applicationChanges.value ? { application_key: targetApplication.value } : {}) },
    })

    // back to the sheet ; the confirmation travels in the history state, never in the URL
    await router.push({ ...sheet.value, state: { done: 'capabilities' } })
  }
  catch (e) {
    error.value = t(errorKey(e))
    code.value = ''
  }
  finally {
    acting.value = false
  }
}
</script>

<template>
  <section>
    <AppPageHeader
      :back="{ to: sheet, label: device?.name || t('devices.title') }"
      :title="t('devices.actions.capabilitiesTitle')"
      :description="device ? t('devices.actions.capabilitiesHint', { name: device.name }) : ''"
    />
    <LiveCockpitNav class="mb-6" />

    <VProgressLinear
      v-if="loading"
      indeterminate
    />
    <VAlert
      v-else-if="notFound || !device"
      type="warning"
      variant="tonal"
    >
      {{ t('devices.notFound') }}
    </VAlert>
    <VCard
      v-else
      data-test="device-content-form"
    >
      <VCardText>
        <VForm @submit.prevent="save">
          <VRow>
            <VCol
              cols="12"
              md="6"
            >
              <AppSelect
                v-model="targetApplication"
                :label="t('devices.pair.application')"
                :items="applicationItems"
                :disabled="!editable"
                data-test="capabilities-application"
              />
            </VCol>
            <VCol
              v-if="applicationChanges"
              cols="12"
            >
              <VAlert
                type="warning"
                variant="tonal"
                density="compact"
                data-test="capabilities-application-change"
              >
                {{ t('liveCockpit.space.applicationChange') }}
              </VAlert>
            </VCol>
            <VCol cols="12">
              <CapabilityPicker
                v-model="selection"
                :capabilities="declared"
                :can-grant="p => auth.hasPermission(p)"
              />
            </VCol>
            <VCol
              cols="12"
              sm="6"
              md="4"
            >
              <div
                id="content-otp-hint"
                class="text-body-2 mb-2"
              >
                {{ auth.twoFactorEnabled ? t('devices.secondFactor.hint') : t('devices.secondFactor.notEnabled') }}
              </div>
              <AppTextField
                v-model="code"
                :label="t('devices.secondFactor.label')"
                type="text"
                inputmode="numeric"
                autocomplete="one-time-code"
                maxlength="9"
                aria-describedby="content-otp-hint"
                style="letter-spacing: 4px;"
                data-test="action-otp"
              />
            </VCol>
          </VRow>
          <VAlert
            v-if="error"
            type="error"
            variant="tonal"
            class="mt-4"
            role="alert"
          >
            {{ error }}
          </VAlert>
          <div class="d-flex flex-wrap gap-4 mt-6">
            <VBtn
              type="submit"
              :loading="acting"
              :disabled="!canSave"
              data-test="action-confirm"
            >
              {{ t('devices.actions.capabilities') }}
            </VBtn>
            <VBtn
              color="secondary"
              variant="tonal"
              :to="sheet"
            >
              {{ t('common.cancel') }}
            </VBtn>
          </div>
        </VForm>
      </VCardText>
    </VCard>
  </section>
</template>
