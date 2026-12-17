<script setup>
/**
 * ADR-967.12 (Mission 2, LC-4) — create / edit a shared display profile : its settings (CockpitSettingsForm), a REAL
 * preview (the Command Center itself, fed by the Platform API with the operator's rights — never fictitious data) and
 * the screens using it. Saving propagates to every screen by itself (server side) ; assigning a screen is presentation :
 * no second factor. Composition : AppPageHeader, LiveCockpitNav, VRow / VCol / VCard (h-100), VDialog for deletion.
 */
import { $platformApi } from '@/utils/platformApi'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import { errorKey } from '@/modules/platform-admin/devices/presentation'
import LiveCockpitNav from './LiveCockpitNav.vue'
import LiveCockpitDisplay from './LiveCockpitDisplay.vue'
import CockpitSettingsForm from './CockpitSettingsForm.vue'
import { CELEBRATION_TYPES, DEFAULT_SETTINGS, withDefaults } from './cockpitSettings'

const props = defineProps({
  id: { type: String, default: null }, // null : a new profile
})

const { t } = useI18n()
const previewScreen = ref(null)
const router = useRouter()
const route = useRoute()
const auth = usePlatformAuthStore()
const canManage = computed(() => auth.hasPermission('manage_devices'))
const canPreview = computed(() => auth.hasPermission('view_live_cockpit'))

const name = ref('')
const settings = ref(withDefaults(structuredClone(DEFAULT_SETTINGS)))
const catalog = ref([])
const screens = ref([]) // live cockpit screens : { id, name, status }
const assigned = ref(new Set()) // screen ids using this profile (as saved)
const selected = ref([]) // screen ids ticked
const overrides = ref({}) // screen id → overridden groups
const loading = ref(true)
const notFound = ref(false)
const saving = ref(false)
const saved = ref(route.query.saved === '1') // a new profile : its page opens with the confirmation
const error = ref('')
const confirmDelete = ref(false)

// Mission 2 : a Leezr profile (native) keeps its name, is never deleted, and can go back to its settings of origin
const native = ref(null)
const modified = ref(false)
const confirmRestore = ref(false)

const sheet = { name: 'platform-live-cockpit-profiles' }

onMounted(async () => {
  try {
    const [profile, cat, devices] = await Promise.all([
      props.id ? $platformApi(`/live-cockpit/profiles/${props.id}`) : Promise.resolve(null),
      canPreview.value ? $platformApi('/cockpit/metrics/catalog').catch(() => ({ metrics: [] })) : Promise.resolve({ metrics: [] }),
      $platformApi('/devices?per_page=100').catch(() => ({ devices: [] })),
    ])

    catalog.value = cat.metrics || []
    screens.value = (devices.devices || []).filter(d => d.application === 'live_cockpit' && d.status !== 'revoked')
    if (profile) {
      name.value = profile.profile.name
      native.value = profile.profile.native || null
      modified.value = !!profile.profile.modified
      settings.value = withDefaults(profile.profile.settings)
      assigned.value = new Set(profile.devices.map(d => d.id))
      selected.value = profile.devices.map(d => d.id)
      overrides.value = Object.fromEntries(profile.devices.map(d => [d.id, d.overrides]))
    }
  }
  catch (e) {
    if (e?.response?.status === 404)
      notFound.value = true
  }
  finally {
    loading.value = false
  }
})

// ── real preview : the operator's values, in this profile's presentation ──
const now = ref(Date.now())
let clock = null

onMounted(() => { clock = setInterval(() => { now.value = Date.now() }, 1000) })
onBeforeUnmount(() => clearInterval(clock))

const previewKeys = computed(() => {
  const all = catalog.value.map(m => m.key)
  const { order, hidden } = settings.value.display

  return [...order.filter(k => all.includes(k)), ...all.filter(k => !order.includes(k))].filter(k => !hidden.includes(k))
})

const previewRequest = async path => {
  try {
    if (path.startsWith('/cockpit/events'))
      return { status: 200, data: { ...(await $platformApi(path)), transport: 'polling', realtime: null } }
    if (path !== '/cockpit/metrics')
      return { status: 404, data: {} }
    const keys = previewKeys.value.slice(0, 50)
    if (!keys.length)
      return { status: 200, data: { metrics: [] } }
    const data = await $platformApi(`/cockpit/metrics?${keys.map(k => `keys[]=${encodeURIComponent(k)}`).join('&')}`)
    const byKey = Object.fromEntries((data.metrics || []).map(m => [m.key, m]))

    return { status: 200, data: { metrics: keys.map(k => byKey[k]).filter(Boolean), ordered: settings.value.display.order.length > 0 } }
  }
  catch (e) {
    return { status: e?.response?.status || 500, data: {} }
  }
}

// the preview at the real size of a screen format, scaled to the column. The Command Center sizes itself on its own
// container (container queries), so a phone format shows the REAL phone layout, not a shrunken TV.
const FORMATS = [
  { key: 'tv', icon: 'tabler-device-tv', w: 1280, h: 720 },
  { key: 'tabletLandscape', icon: 'tabler-device-ipad-horizontal', w: 1024, h: 768 },
  { key: 'tabletPortrait', icon: 'tabler-device-ipad', w: 768, h: 1024 },
  { key: 'phonePortrait', icon: 'tabler-device-mobile', w: 390, h: 844 },
  { key: 'phoneLandscape', icon: 'tabler-device-mobile-rotated', w: 844, h: 390 },
]

const formatKey = ref('tv')
const format = computed(() => FORMATS.find(f => f.key === formatKey.value) || FORMATS[0])
const stage = ref(null)
const stageScale = ref(0.35)
let stageObserver = null

watch(stage, el => {
  stageObserver?.disconnect()
  if (!el)
    return
  stageObserver = new ResizeObserver(([entry]) => { stageScale.value = entry.contentRect.width / format.value.w })
  stageObserver.observe(el)
})
watch(format, f => {
  if (stage.value)
    stageScale.value = stage.value.getBoundingClientRect().width / f.w
})
onBeforeUnmount(() => stageObserver?.disconnect())

// the preview re-reads when the indicators' order or visibility changes
const previewVersion = computed(() => previewKeys.value.join('|').length + settings.value.display.order.length * 1000 + settings.value.display.hidden.length)

// ── save, assign, delete ─────────────────────────────────────────────────
const nameValid = computed(() => name.value.trim().length > 0 && name.value.trim().length <= 80)

const save = async () => {
  saving.value = true
  saved.value = false
  error.value = ''
  try {
    const body = { name: name.value.trim(), settings: settings.value }

    const r = props.id
      ? await $platformApi(`/live-cockpit/profiles/${props.id}`, { method: 'PUT', body })
      : await $platformApi('/live-cockpit/profiles', { method: 'POST', body })

    const id = r.profile.id
    const wanted = new Set(selected.value)

    // assignment : presentation, no code — each screen applies it by itself
    for (const s of screens.value) {
      if (wanted.has(s.id) && !assigned.value.has(s.id))
        await $platformApi(`/devices/${s.id}/presentation`, { method: 'PUT', body: { profile: id } })
      else if (!wanted.has(s.id) && assigned.value.has(s.id))
        await $platformApi(`/devices/${s.id}/presentation`, { method: 'PUT', body: { profile: null } })
    }
    assigned.value = wanted
    saved.value = true
    if (!props.id)
      await router.replace({ name: 'platform-live-cockpit-profiles-id', params: { id }, query: { saved: '1' } })
  }
  catch (e) {
    error.value = e?.response?._data?.errors?.name ? t('liveCockpit.profiles.name') + ' : ' + e.response._data.errors.name[0] : t(errorKey(e))
  }
  finally {
    saving.value = false
  }
}

const restore = async () => {
  saving.value = true
  saved.value = false
  error.value = ''
  try {
    const r = await $platformApi(`/live-cockpit/profiles/${props.id}/restore`, { method: 'POST' })

    settings.value = withDefaults(r.profile.settings)
    modified.value = !!r.profile.modified
    saved.value = true
  }
  catch (e) {
    error.value = t(errorKey(e))
  }
  finally {
    saving.value = false
    confirmRestore.value = false
  }
}

const remove = async () => {
  saving.value = true
  try {
    await $platformApi(`/live-cockpit/profiles/${props.id}`, { method: 'DELETE' })
    await router.push(sheet)
  }
  catch (e) {
    error.value = t(errorKey(e))
  }
  finally {
    saving.value = false
    confirmDelete.value = false
  }
}
</script>

<template>
  <section>
    <AppPageHeader
      :back="{ to: sheet, label: t('liveCockpit.profiles.title') }"
      :title="id ? (name || t('liveCockpit.profiles.editTitle')) : t('liveCockpit.profiles.newTitle')"
      :description="t('liveCockpit.profiles.description')"
    >
      <template
        v-if="id && canManage"
        #actions
      >
        <VBtn
          v-if="native"
          color="secondary"
          variant="tonal"
          prepend-icon="tabler-restore"
          :disabled="!modified"
          data-test="profile-restore"
          @click="confirmRestore = true"
        >
          {{ t('liveCockpit.profiles.restore') }}
        </VBtn>
        <VBtn
          v-else
          color="error"
          variant="tonal"
          prepend-icon="tabler-trash"
          data-test="profile-delete"
          @click="confirmDelete = true"
        >
          {{ t('liveCockpit.profiles.delete') }}
        </VBtn>
      </template>
    </AppPageHeader>
    <LiveCockpitNav />

    <VProgressLinear
      v-if="loading"
      indeterminate
    />
    <VAlert
      v-else-if="notFound"
      type="warning"
      variant="tonal"
    >
      {{ t('liveCockpit.loadError') }}
    </VAlert>
    <VForm
      v-else
      data-test="profile-editor"
      @submit.prevent="save"
    >
      <VRow>
        <VCol
          cols="12"
          lg="7"
        >
          <VCard class="mb-6">
            <VCardText>
              <AppTextField
                v-model="name"
                :label="t('liveCockpit.profiles.name')"
                :disabled="!canManage || !!native"
                :hint="native ? t('liveCockpit.profiles.nativeHint') : undefined"
                :persistent-hint="!!native"
                maxlength="80"
                data-test="profile-name"
              />
            </VCardText>
          </VCard>
          <VCard class="mb-6">
            <VCardText>
              <CockpitSettingsForm
                v-model="settings"
                :metrics="catalog"
                :groups="['views', 'display', 'behaviour', 'celebrations', 'sounds', 'night']"
                :disabled="!canManage"
              />
            </VCardText>
          </VCard>
        </VCol>

        <VCol
          cols="12"
          lg="5"
        >
          <div class="profile-side">
            <VCard
              v-if="canPreview"
              class="mb-6"
              :title="t('liveCockpit.profiles.preview')"
              data-test="profile-preview"
            >
              <VCardText>
                <p class="text-body-2 text-medium-emphasis">
                  {{ t('liveCockpit.profiles.previewHint') }}
                </p>
                <VBtnToggle
                  v-model="formatKey"
                  mandatory
                  density="comfortable"
                  variant="outlined"
                  divided
                  class="mb-4 profile-formats"
                  data-test="profile-preview-formats"
                  :aria-label="t('liveCockpit.profiles.formats.label')"
                >
                  <VBtn
                    v-for="f in FORMATS"
                    :key="f.key"
                    icon
                    :value="f.key"
                    :aria-label="t(`liveCockpit.profiles.formats.${f.key}`)"
                    :title="t(`liveCockpit.profiles.formats.${f.key}`)"
                    :data-test="`profile-format-${f.key}`"
                  >
                    <VIcon :icon="f.icon" />
                  </VBtn>
                </VBtnToggle>
                <div
                  class="d-flex flex-wrap gap-2 mb-4"
                  data-test="profile-preview-celebrations"
                >
                  <VBtn
                    v-for="c in CELEBRATION_TYPES"
                    :key="c"
                    size="small"
                    variant="tonal"
                    prepend-icon="tabler-confetti"
                    :data-test="`profile-preview-celebration-${c}`"
                    @click="previewScreen?.demoCelebration(c)"
                  >
                    {{ t(`liveCockpit.profiles.celebrations.preview.${c}`) }}
                  </VBtn>
                </div>
                <!-- the screen at the chosen format's real size, scaled to the column -->
                <div
                  ref="stage"
                  class="profile-stage"
                  :data-format="formatKey"
                  :style="{ '--stage-scale': stageScale, '--stage-w': `${format.w}px`, '--stage-h': `${format.h}px`, aspectRatio: `${format.w} / ${format.h}`, maxInlineSize: `calc(30rem * ${format.w} / ${format.h})` }"
                >
                  <div class="profile-stage__screen">
                    <LiveCockpitDisplay
                      ref="previewScreen"
                      :request="previewRequest"
                      connection="connected"
                      :config-version="previewVersion"
                      :config="settings"
                      :now="now"
                      preview
                    />
                  </div>
                </div>
              </VCardText>
            </VCard>

            <VCard
              :title="t('liveCockpit.profiles.screens')"
              data-test="profile-screens"
            >
              <VCardText>
                <p class="text-body-2 text-medium-emphasis">
                  {{ t('liveCockpit.profiles.screensHint') }}
                </p>
                <p
                  v-if="!screens.length"
                  class="text-disabled mb-0"
                >
                  {{ t('liveCockpit.profiles.noScreens') }}
                </p>
                <VCheckbox
                  v-for="s in screens"
                  :key="s.id"
                  v-model="selected"
                  :value="s.id"
                  :disabled="!canManage"
                  hide-details
                  density="compact"
                  :data-test="`profile-screen-${s.name}`"
                >
                  <template #label>
                    <span>{{ s.name }}</span>
                    <span
                      v-if="overrides[s.id]?.length"
                      class="text-body-2 text-medium-emphasis ms-2"
                    >{{ t('liveCockpit.profiles.overridesCount', { count: overrides[s.id].length }) }}</span>
                  </template>
                </VCheckbox>
              </VCardText>
            </VCard>
          </div>
        </VCol>
      </VRow>

      <VAlert
        v-if="error || saved"
        :type="error ? 'error' : 'success'"
        variant="tonal"
        class="mb-4"
        role="status"
        data-test="profile-saved"
      >
        {{ error || t('liveCockpit.profiles.saved') }}
      </VAlert>
      <div
        v-if="canManage"
        class="d-flex flex-wrap gap-4"
      >
        <VBtn
          type="submit"
          :loading="saving"
          :disabled="!nameValid || saving"
          data-test="profile-save"
        >
          {{ t('liveCockpit.profiles.save') }}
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

    <VDialog
      v-model="confirmRestore"
      :width="$vuetify.display.smAndDown ? 'auto' : 520"
    >
      <DialogCloseBtn @click="confirmRestore = false" />
      <VCard :title="t('liveCockpit.profiles.restoreTitle', { name })">
        <VCardText>{{ t('liveCockpit.profiles.restoreText') }}</VCardText>
        <VCardText class="d-flex gap-4 justify-end">
          <VBtn
            color="secondary"
            variant="tonal"
            @click="confirmRestore = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :loading="saving"
            data-test="profile-restore-confirm"
            @click="restore"
          >
            {{ t('liveCockpit.profiles.restore') }}
          </VBtn>
        </VCardText>
      </VCard>
    </VDialog>

    <VDialog
      v-model="confirmDelete"
      :width="$vuetify.display.smAndDown ? 'auto' : 520"
    >
      <DialogCloseBtn @click="confirmDelete = false" />
      <VCard :title="t('liveCockpit.profiles.deleteTitle', { name })">
        <VCardText>{{ t('liveCockpit.profiles.deleteText') }}</VCardText>
        <VCardText class="d-flex gap-4 justify-end">
          <VBtn
            color="secondary"
            variant="tonal"
            @click="confirmDelete = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="error"
            :loading="saving"
            data-test="profile-delete-confirm"
            @click="remove"
          >
            {{ t('liveCockpit.profiles.delete') }}
          </VBtn>
        </VCardText>
      </VCard>
    </VDialog>
  </section>
</template>

<style scoped>
.profile-stage {
  position: relative;
  overflow: hidden;
  border-radius: 0.5rem;
  inline-size: 100%;
  margin-inline: auto;
}

.profile-formats {
  max-inline-size: 100%;
}

.profile-stage__screen {
  position: absolute;
  block-size: var(--stage-h);
  inline-size: var(--stage-w);
  inset-block-start: 0;
  inset-inline-start: 0;
  transform: scale(var(--stage-scale));
  transform-origin: 0 0;
}

.profile-stage__screen :deep(.command-center) {
  overflow: hidden;
  block-size: var(--stage-h);
  min-block-size: 0;
}

@media (width >= 1280px) {
  .profile-side {
    position: sticky;
    inset-block-start: 5rem;
  }
}
</style>
