<script setup>
/**
 * ADR-967.5 (DM-3) — pairing approval (RFC 8628 verification_uri). The operator types the code shown on the
 * device (physical confirmation : never pre-filled from a link), checks what the device declared, acknowledges its
 * authentication mode, names it, chooses the application and confirms with a FRESH second factor.
 * Composed from presets : form card (resources/ui/presets/pages/templates/forms/form-layouts) + App* wrappers.
 * One-time code field per Modern Web Guidance (forms / sms-otp-form) : a single text input, inputmode numeric,
 * autocomplete one-time-code, visible label and hint above.
 */
import CapabilityPicker from './_CapabilityPicker.vue'
import LiveCockpitNav from '@/modules/platform-admin/live-cockpit/LiveCockpitNav.vue'
import { $platformApi } from '@/utils/platformApi'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import { formatDateTime } from '@/utils/datetime'
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import { errorKey } from '@/modules/platform-admin/devices/presentation'

// clean URL (owner's requirement, LC-1.3) : the code of a QR is a path segment, /…/devices/pair/ABCD-EFGH
definePage({
  path: '/platform/live-cockpit/devices/pair/:code?',
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.devices',
    permission: 'manage_devices',
    navActiveLink: 'platform-live-cockpit-devices',
  },
})

const { t } = useI18n()
const router = useRouter()
const route = useRoute('platform-live-cockpit-devices-pair')
const auth = usePlatformAuthStore()

// RFC 8628 verification_uri_complete (QR code shown by the device) : the code arrives by link, so the operator is
// asked to check it against the screen in front of them (a link can be sent from afar : remote phishing)
const linked = typeof route.params.code === 'string' ? route.params.code : ''
const fromLink = ref(linked.length > 0 && linked.length <= 20)
const userCode = ref(fromLink.value ? linked : '')
const pairing = ref(null)
const lookupError = ref('')
const looking = ref(false)

const applications = ref([])
const repairable = ref([])
const form = ref({ name: '', application_key: null, capabilities: [], profile: null, device_id: null, acknowledged: false, codeMatches: false, code: '' })

// Mission 2 (owner) : the display profile is chosen HERE — the screen starts with it, no second journey afterwards
const profiles = ref([])
const submitError = ref('')
const submitting = ref(false)
const done = ref(null)

onMounted(async () => {
  const [apps, list] = await Promise.all([
    $platformApi('/devices/applications').catch(() => ({ applications: [] })),
    $platformApi('/devices?per_page=100').catch(() => ({ devices: [] })),
  ])

  applications.value = apps.applications
  profiles.value = (await $platformApi('/live-cockpit/profiles').catch(() => ({ profiles: [] }))).profiles || []
  repairable.value = list.devices.filter(d => d.status !== 'revoked')

  // one application : nothing to choose ; otherwise the Live Cockpit is what a paired screen is for (ADR-967.8)
  if (applications.value.length === 1)
    form.value.application_key = applications.value[0].key
  else if (applications.value.some(a => a.key === 'live_cockpit'))
    form.value.application_key = 'live_cockpit'
  if (fromLink.value)
    lookup()
})

// never a referrer to another site from a page whose URL may carry the code — also when reached inside the app (the
// server sets the header on a direct load, ADR-967.9). same-origin : Sanctum needs the Referer of our own API calls
let referrerMeta = null
onMounted(() => {
  referrerMeta = Object.assign(document.createElement('meta'), { name: 'referrer', content: 'same-origin' })
  document.head.append(referrerMeta)
})
onBeforeUnmount(() => referrerMeta?.remove())

const lookup = async () => {
  lookupError.value = ''
  pairing.value = null
  looking.value = true
  try {
    const data = await $platformApi('/devices/pairings/lookup', { method: 'POST', body: { user_code: userCode.value } })

    pairing.value = data.pairing
    form.value.name = [data.pairing.declared?.model, data.pairing.declared?.os].filter(Boolean).join(' · ').slice(0, 100)
  }
  catch (e) {
    lookupError.value = t(errorKey(e))
  }
  finally {
    looking.value = false
  }
}

const application = computed(() => applications.value.find(a => a.key === form.value.application_key))

// another application : its own closed list (never carry a selection over)
watch(() => form.value.application_key, () => {
  form.value.capabilities = []
  form.value.profile = null
  if (form.value.application_key === 'live_cockpit')
    chooseProfile(profiles.value.find(p => p.native === 'standard')?.id || null)
})

const isCockpit = computed(() => form.value.application_key === 'live_cockpit')

// what each screen will show, said in a few words (Leezr's profiles) ; « Personnalisé » : the indicators chosen freely
const profileItems = computed(() => [
  ...profiles.value.map(p => ({ title: p.name, value: p.id, subtitle: p.native ? t(`liveCockpit.profiles.native.${p.native}`) : '' })),
  { title: t('devices.pair.profileNone'), value: null, subtitle: t('devices.pair.profileNoneHint') },
])

const profile = computed(() => profiles.value.find(p => p.id === form.value.profile) || null)

const chooseProfile = id => { form.value.profile = id }

// the indicators a ready-made profile recommends are ticked only on the operator's request (only those they may
// grant), then shown in the list below with the rest to validate : a profile never grants anything by itself
const recommendedGrantable = computed(() => {
  const grantable = (application.value?.capabilities || []).filter(c => auth.hasPermission(c.permission)).map(c => c.key)

  return (profile.value?.recommended || []).filter(k => grantable.includes(k) && !form.value.capabilities.includes(k))
})

const tickRecommended = () => {
  form.value.capabilities = [...new Set([...form.value.capabilities, ...recommendedGrantable.value])]
}

watch(profiles, list => {
  if (isCockpit.value && form.value.profile === null && list.length)
    chooseProfile(list.find(p => p.native === 'standard')?.id || null)
})

const applicationItems = computed(() => applications.value.map(a => ({ title: t(a.label), value: a.key })))
const repairItems = computed(() => repairable.value.map(d => ({ title: `${d.name} (${t(`devices.status.${d.status}`)})`, value: d.id })))
const modeLabel = computed(() => pairing.value ? t(`devices.authMode.${pairing.value.auth_mode}`) : '')

// What still blocks the approval, said in words next to the button (a greyed button alone does not explain itself)
const missing = computed(() => {
  if (!pairing.value)
    return []
  const m = []
  if (!form.value.name.trim())
    m.push(t('devices.pair.missing.name'))
  if (!form.value.application_key)
    m.push(t('devices.pair.missing.application'))
  if (!form.value.codeMatches)
    m.push(t('devices.pair.missing.codeMatches'))
  if (!form.value.acknowledged)
    m.push(t('devices.pair.missing.acknowledged'))
  if (!/^(?:\d{6}|[\da-z]{4}-[\da-z]{4})$/i.test(form.value.code.trim()))
    m.push(t('devices.pair.missing.code'))

  return m
})

const canSubmit = computed(() => pairing.value && missing.value.length === 0 && !submitting.value)

const approve = async () => {
  submitError.value = ''
  submitting.value = true
  try {
    await $platformApi(`/devices/pairings/${pairing.value.id}/approve`, {
      method: 'POST',
      body: {
        user_code: userCode.value,
        code: form.value.code,
        name: form.value.name.trim(),
        application_key: form.value.application_key,
        capabilities: form.value.capabilities,
        profile: isCockpit.value ? form.value.profile || undefined : undefined,
        device_id: form.value.device_id || undefined,
        auth_mode: pairing.value.auth_mode, // explicit acknowledgement (ADR-967.2)
        code_confirmed: form.value.codeMatches, // required by the server (ADR-967.5)
      },
    })
    done.value = 'approved'
    forgetCodeInUrl()
  }
  catch (e) {
    submitError.value = t(errorKey(e))
    form.value.code = ''
  }
  finally {
    submitting.value = false
  }
}

const deny = async () => {
  submitError.value = ''
  submitting.value = true
  try {
    await $platformApi(`/devices/pairings/${pairing.value.id}/deny`, { method: 'POST', body: { user_code: userCode.value } })
    done.value = 'denied'
    forgetCodeInUrl()
  }
  catch (e) {
    submitError.value = t(errorKey(e))
  }
  finally {
    submitting.value = false
  }
}

// once used (approved, denied) or abandoned, the code leaves the address bar and the history entry : a spent code is
// never bookmarked, shared or replayed by « back » (it is single use, expires and locks after failed attempts anyway)
const forgetCodeInUrl = () => {
  if (route.params.code)
    router.replace({ path: '/platform/live-cockpit/devices/pair' }) // a path : a named route would inherit the current :code
}

const restart = () => {
  done.value = null
  pairing.value = null
  userCode.value = ''
  fromLink.value = false
  forgetCodeInUrl()
  form.value = { ...form.value, name: '', capabilities: [], device_id: null, acknowledged: false, codeMatches: false, code: '' }
}
</script>

<template>
  <section>
    <AppPageHeader
      :back="{ to: { name: 'platform-live-cockpit-devices' }, label: t('devices.pair.backToFleet') }"
      :title="t('devices.pair.title')"
      :description="t('devices.pair.subtitle')"
    />
    <LiveCockpitNav />
    <VRow justify="center">
      <VCol
        cols="12"
        md="8"
        lg="7"
      >
        <!-- Result -->
        <VCard v-if="done">
          <VCardText class="text-center pa-8">
            <VIcon
              :icon="done === 'approved' ? 'tabler-circle-check' : 'tabler-circle-x'"
              :color="done === 'approved' ? 'success' : 'secondary'"
              size="56"
              class="mb-4"
            />
            <h5
              class="text-h5 mb-2"
              role="status"
            >
              {{ t(`devices.pair.done.${done}`) }}
            </h5>
            <p class="text-body-1 mb-6">
              {{ t(`devices.pair.done.${done}Hint`) }}
            </p>
            <div class="d-flex justify-center gap-4 flex-wrap">
              <VBtn
                variant="tonal"
                @click="restart"
              >
                {{ t('devices.pair.another') }}
              </VBtn>
              <VBtn :to="{ name: 'platform-live-cockpit-devices' }">
                {{ t('devices.pair.backToFleet') }}
              </VBtn>
            </div>
          </VCardText>
        </VCard>

        <template v-else>
          <!-- Step 1 : code shown on the device -->
          <VCard class="mb-6">
            <VCardText>
              <VForm @submit.prevent="lookup">
                <div
                  id="pair-code-hint"
                  class="text-body-2 mb-2"
                >
                  {{ t('devices.pair.codeHint') }}
                </div>
                <VAlert
                  v-if="fromLink"
                  type="warning"
                  variant="tonal"
                  class="mb-4"
                  data-test="pair-from-link"
                >
                  {{ t('devices.pair.fromLink') }}
                </VAlert>
                <div class="d-flex gap-4 flex-wrap align-start">
                  <AppTextField
                    v-model="userCode"
                    :label="t('devices.pair.code')"
                    aria-describedby="pair-code-hint"
                    autocomplete="off"
                    autocapitalize="characters"
                    spellcheck="false"
                    maxlength="20"
                    style="inline-size: 14rem; letter-spacing: 2px;"
                    :disabled="!!pairing"
                    data-test="pair-user-code"
                  />
                  <VBtn
                    v-if="!pairing"
                    type="submit"
                    class="mt-6"
                    :loading="looking"
                    :disabled="!userCode.trim()"
                    data-test="pair-find"
                  >
                    {{ t('devices.pair.find') }}
                  </VBtn>
                  <VBtn
                    v-else
                    variant="text"
                    class="mt-6"
                    @click="restart"
                  >
                    {{ t('devices.pair.changeCode') }}
                  </VBtn>
                </div>
                <VAlert
                  v-if="lookupError"
                  type="error"
                  variant="tonal"
                  class="mt-4"
                  role="alert"
                >
                  {{ lookupError }}
                </VAlert>
              </VForm>
            </VCardText>
          </VCard>

          <!-- Step 2 : what the device declared + approval -->
          <VCard v-if="pairing">
            <VCardItem>
              <VCardTitle>{{ t('devices.pair.requestTitle') }}</VCardTitle>
              <VCardSubtitle>{{ t('devices.pair.expiresAt', { at: formatDateTime(pairing.expires_at) }) }}</VCardSubtitle>
            </VCardItem>
            <VCardText>
              <VList
                density="compact"
                class="card-list mb-4"
              >
                <VListItem
                  v-for="key in ['kind', 'model', 'os', 'app_version', 'screen']"
                  :key="key"
                >
                  <span class="font-weight-medium">{{ t(`devices.declared.${key}`) }} :</span>
                  {{ pairing.declared?.[key] || '—' }}
                </VListItem>
                <VListItem>
                  <span class="font-weight-medium">{{ t('devices.declared.authMode') }} :</span>
                  {{ modeLabel }}
                </VListItem>
              </VList>
              <VAlert
                type="warning"
                variant="tonal"
                class="mb-6"
              >
                {{ t('devices.pair.declaredWarning') }}
              </VAlert>

              <VForm @submit.prevent="approve">
                <VRow>
                  <VCol cols="12">
                    <AppTextField
                      v-model="form.name"
                      :label="t('devices.pair.name')"
                      maxlength="100"
                      data-test="pair-name"
                    />
                  </VCol>
                  <VCol cols="12">
                    <AppSelect
                      v-model="form.application_key"
                      :label="t('devices.pair.application')"
                      :items="applicationItems"
                      data-test="pair-application"
                    />
                  </VCol>
                  <VCol
                    v-if="isCockpit"
                    cols="12"
                  >
                    <AppSelect
                      :model-value="form.profile"
                      :label="t('devices.pair.profile')"
                      :items="profileItems"
                      :item-props="i => ({ subtitle: i.subtitle || undefined })"
                      :hint="t('devices.pair.profileHint')"
                      persistent-hint
                      data-test="pair-profile"
                      @update:model-value="chooseProfile"
                    />
                  </VCol>
                  <VCol
                    v-if="application?.capabilities?.length"
                    cols="12"
                  >
                    <div class="text-body-1 mb-2">
                      {{ t('devices.pair.capabilities') }}
                    </div>
                    <div
                      v-if="recommendedGrantable.length"
                      class="d-flex flex-wrap align-center gap-2 mb-2"
                    >
                      <span class="text-body-2 text-medium-emphasis">{{ t('devices.pair.recommended', { profile: profile.name }) }}</span>
                      <VBtn
                        type="button"
                        variant="tonal"
                        size="small"
                        data-test="pair-recommended"
                        @click="tickRecommended"
                      >
                        {{ t('devices.pair.tickRecommended', { n: recommendedGrantable.length }) }}
                      </VBtn>
                    </div>
                    <CapabilityPicker
                      v-model="form.capabilities"
                      :capabilities="application.capabilities"
                      :can-grant="p => auth.hasPermission(p)"
                    />
                  </VCol>
                  <VCol cols="12">
                    <AppSelect
                      v-model="form.device_id"
                      data-test="pair-repair"
                      :label="t('devices.pair.repair')"
                      :hint="t('devices.pair.repairHint')"
                      persistent-hint
                      :items="repairItems"
                      clearable
                      clear-icon="tabler-x"
                    />
                  </VCol>
                  <VCol cols="12">
                    <!-- ADR-967.5 : the operator compares and confirms (server-enforced) ; a QR code or a link can be forwarded -->
                    <div
                      v-if="fromLink"
                      class="text-h4 font-weight-bold mb-2 text-center"
                    >
                      {{ userCode }}
                    </div>
                    <VCheckbox
                      v-model="form.codeMatches"
                      :label="t('devices.pair.codeMatches')"
                      data-test="pair-code-matches"
                    />
                  </VCol>
                  <VCol cols="12">
                    <VCheckbox
                      v-model="form.acknowledged"
                      :label="t('devices.pair.acknowledge', { mode: modeLabel })"
                      data-test="pair-acknowledge"
                    />
                  </VCol>
                  <VCol
                    cols="12"
                    sm="6"
                  >
                    <div
                      id="pair-otp-hint"
                      class="text-body-2 mb-2"
                    >
                      {{ auth.twoFactorEnabled ? t('devices.secondFactor.hint') : t('devices.secondFactor.notEnabled') }}
                    </div>
                    <AppTextField
                      v-model="form.code"
                      :label="t('devices.secondFactor.label')"
                      type="text"
                      inputmode="numeric"
                      autocomplete="one-time-code"
                      maxlength="9"
                      aria-describedby="pair-otp-hint"
                      style="letter-spacing: 4px;"
                      data-test="pair-otp"
                    />
                  </VCol>
                </VRow>

                <VAlert
                  v-if="submitError"
                  type="error"
                  variant="tonal"
                  class="mt-4"
                  role="alert"
                >
                  {{ submitError }}
                </VAlert>

                <div class="d-flex gap-4 mt-6 flex-wrap">
                  <VBtn
                    type="submit"
                    :loading="submitting"
                    :disabled="!canSubmit"
                    data-test="pair-approve"
                  >
                    {{ t('devices.pair.approve') }}
                  </VBtn>
                  <VBtn
                    color="secondary"
                    variant="tonal"
                    :disabled="submitting"
                    data-test="pair-deny"
                    @click="deny"
                  >
                    {{ t('devices.pair.deny') }}
                  </VBtn>
                  <div
                    v-if="missing.length"
                    class="text-body-2 text-medium-emphasis align-self-center"
                    data-test="pair-missing"
                    aria-live="polite"
                  >
                    {{ t('devices.pair.missing.title', { items: missing.join(' · ') }) }}
                  </div>
                  <VSpacer />
                  <VBtn
                    variant="text"
                    @click="router.push({ name: 'platform-live-cockpit-devices' })"
                  >
                    {{ t('common.cancel') }}
                  </VBtn>
                </div>
              </VForm>
            </VCardText>
          </VCard>
        </template>
      </VCol>
    </VRow>
  </section>
</template>
