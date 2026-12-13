<script setup>
/**
 * ADR-967.12 (Mission 2, LC-4) — Platform › Live Cockpit › Profils d'affichage : the shared presentations of the
 * screens. AppPageHeader + LiveCockpitNav + one VCard with a VTable (as the device inventory) ; AppEmptyState when none.
 * A whole row opens the profile. Presentation only : no profile opens an access.
 */
import { $platformApi } from '@/utils/platformApi'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import { formatDateTime } from '@/utils/datetime'
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import AppEmptyState from '@/components/app/AppEmptyState.vue'
import AppStatusText from '@/components/app/AppStatusText.vue'
import LiveCockpitNav from '@/modules/platform-admin/live-cockpit/LiveCockpitNav.vue'

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.live_cockpit',
    anyPermission: ['view_devices', 'manage_devices'],
  },
})

const { t } = useI18n()
const router = useRouter()
const auth = usePlatformAuthStore()
const canManage = computed(() => auth.hasPermission('manage_devices'))

const profiles = ref([])
const loading = ref(true)
const loadError = ref(false)

onMounted(async () => {
  try {
    profiles.value = (await $platformApi('/live-cockpit/profiles')).profiles
  }
  catch {
    loadError.value = true
  }
  finally {
    loading.value = false
  }
})

const open = p => router.push({ name: 'platform-live-cockpit-profiles-id', params: { id: p.id } })
const rotation = s => s.rotation.enabled ? t('liveCockpit.profiles.rotationEvery', { seconds: s.rotation.seconds }) : t('liveCockpit.profiles.off')
const night = s => s.night.enabled ? t('liveCockpit.profiles.nightRange', { start: s.night.start, end: s.night.end }) : t('liveCockpit.profiles.off')
</script>

<template>
  <section>
    <AppPageHeader
      :eyebrow="t('liveCockpit.title')"
      :title="t('liveCockpit.profiles.title')"
      :description="t('liveCockpit.profiles.description')"
    >
      <template #actions>
        <VBtn
          v-if="canManage"
          prepend-icon="tabler-plus"
          data-test="profiles-new"
          :to="{ name: 'platform-live-cockpit-profiles-new' }"
        >
          {{ t('liveCockpit.profiles.new') }}
        </VBtn>
      </template>
    </AppPageHeader>
    <LiveCockpitNav />

    <VProgressLinear
      v-if="loading"
      indeterminate
    />
    <VAlert
      v-else-if="loadError"
      type="error"
      variant="tonal"
    >
      {{ t('liveCockpit.loadError') }}
    </VAlert>
    <VCard
      v-else-if="!profiles.length"
      data-test="profiles-empty"
    >
      <VCardText>
        <AppEmptyState
          icon="tabler-layout-board"
          :title="t('liveCockpit.profiles.empty')"
          :text="t('liveCockpit.profiles.emptyText')"
          :action="canManage ? t('liveCockpit.profiles.new') : ''"
          :to="canManage ? { name: 'platform-live-cockpit-profiles-new' } : null"
        />
      </VCardText>
    </VCard>
    <VCard
      v-else
      data-test="profiles-list"
    >
      <VTable class="text-no-wrap">
        <thead>
          <tr>
            <th scope="col">
              {{ t('liveCockpit.profiles.colName') }}
            </th>
            <th scope="col">
              {{ t('liveCockpit.profiles.colScreens') }}
            </th>
            <th scope="col">
              {{ t('liveCockpit.profiles.colRotation') }}
            </th>
            <th scope="col">
              {{ t('liveCockpit.profiles.colSounds') }}
            </th>
            <th scope="col">
              {{ t('liveCockpit.profiles.colNight') }}
            </th>
            <th scope="col">
              {{ t('liveCockpit.profiles.colUpdated') }}
            </th>
            <th scope="col">
              <span class="d-sr-only">{{ t('liveCockpit.profiles.editTitle') }}</span>
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="p in profiles"
            :key="p.id"
            class="cursor-pointer"
            :data-test="`profile-row-${p.name}`"
            @click="open(p)"
          >
            <td>
              <RouterLink
                :to="{ name: 'platform-live-cockpit-profiles-id', params: { id: p.id } }"
                class="font-weight-medium text-high-emphasis"
                @click.stop
              >
                {{ p.name }}
              </RouterLink>
            </td>
            <td>{{ p.screens ?? 0 }}</td>
            <td>{{ rotation(p.settings) }}</td>
            <td>
              <AppStatusText
                :tone="p.settings.sounds.enabled ? 'success' : 'info'"
                :text="p.settings.sounds.enabled ? t('liveCockpit.profiles.on') : t('liveCockpit.profiles.off')"
              />
            </td>
            <td>{{ night(p.settings) }}</td>
            <td>{{ p.updated_at ? formatDateTime(p.updated_at) : '—' }}</td>
            <td class="text-end">
              <VIcon
                icon="tabler-chevron-right"
                aria-hidden="true"
              />
            </td>
          </tr>
        </tbody>
      </VTable>
    </VCard>
  </section>
</template>
