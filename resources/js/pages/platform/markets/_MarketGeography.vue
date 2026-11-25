<script setup>
// C1 (ADR-907, D52 / D53) — géographie d'un Market : fuseaux admis (un Market peut en couvrir plusieurs) et subdivisions
// (régions, territoires) qui portent leurs propres versions de règles et jours fériés. Données gouvernées par Platform
// (manage_markets), rien n'est prérempli. Lecture avec n'importe quel droit Market.
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import AppDrawer from '@/components/app/AppDrawer.vue'
import { useAppToast } from '@/composables/useAppToast'
import { $platformApi } from '@/utils/platformApi'

const props = defineProps({ marketKey: { type: String, required: true } })
const { t } = useI18n()
const { toast } = useAppToast()
const auth = usePlatformAuthStore()
const canManage = computed(() => auth.hasPermission('manage_markets'))
const geo = ref(null)
const load = async () => { try { geo.value = await $platformApi(`/markets/${props.marketKey}/geography`) } catch { geo.value = null } }
onMounted(load)

const allZones = typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('timeZone') : []
const errText = e => Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error')

const zonesDrawer = ref(false)
const zones = ref([])
const openZones = () => { zones.value = (geo.value?.admitted_timezones || []).filter(z => z !== geo.value.default_timezone); zonesDrawer.value = true }
async function saveZones() {
  try { geo.value = await $platformApi(`/markets/${props.marketKey}/zones`, { method: 'PUT', body: { admitted_timezones: zones.value } }); zonesDrawer.value = false; toast(t('marketGeo.saved'), 'success') }
  catch (e) { toast(errText(e), 'error') }
}

const subDrawer = ref(false)
const editing = ref(null)
const sub = ref({ key: '', name: '', timezone: null })
const openSub = s => { editing.value = s?.key || null; sub.value = s ? { ...s } : { key: '', name: '', timezone: null }; subDrawer.value = true }
async function saveSub() {
  try {
    geo.value = editing.value
      ? await $platformApi(`/markets/${props.marketKey}/subdivisions/${editing.value}`, { method: 'PUT', body: { name: sub.value.name, timezone: sub.value.timezone } })
      : await $platformApi(`/markets/${props.marketKey}/subdivisions`, { method: 'POST', body: sub.value })
    subDrawer.value = false
    toast(t('marketGeo.saved'), 'success')
  }
  catch (e) { toast(errText(e), 'error') }
}
async function removeSub(s) {
  try { geo.value = await $platformApi(`/markets/${props.marketKey}/subdivisions/${s.key}`, { method: 'DELETE' }); toast(t('marketGeo.removed'), 'success') }
  catch (e) { toast(errText(e), 'error') }
}
</script>

<template>
  <VCard
    class="mb-4"
    data-test="market-geography"
  >
    <VCardItem>
      <VCardTitle>{{ t('marketGeo.title') }}</VCardTitle>
      <VCardSubtitle>{{ t('marketGeo.hint') }}</VCardSubtitle>
    </VCardItem>
    <VCardText v-if="geo">
      <div class="d-flex align-center flex-wrap gap-2 mb-4">
        <span class="text-body-2 text-medium-emphasis">{{ t('marketGeo.zones') }} :</span>
        <VChip
          v-for="z in geo.admitted_timezones"
          :key="z"
          size="small"
          :color="z === geo.default_timezone ? 'primary' : undefined"
          :data-test="`market-zone-${z}`"
        >
          {{ z }}<span v-if="z === geo.default_timezone">&nbsp;· {{ t('marketGeo.default') }}</span>
        </VChip>
        <VBtn
          v-if="canManage"
          size="small"
          variant="text"
          prepend-icon="tabler-pencil"
          data-test="market-zones-edit"
          @click="openZones"
        >
          {{ t('marketGeo.editZones') }}
        </VBtn>
      </div>
      <div class="d-flex align-center justify-space-between mb-2">
        <span class="text-subtitle-2">{{ t('marketGeo.subdivisions') }}</span>
        <VBtn
          v-if="canManage"
          size="small"
          variant="tonal"
          prepend-icon="tabler-plus"
          data-test="market-subdivision-add"
          @click="openSub(null)"
        >
          {{ t('marketGeo.addSubdivision') }}
        </VBtn>
      </div>
      <div
        v-if="!geo.subdivisions.length"
        class="text-body-2 text-medium-emphasis"
        data-test="market-subdivisions-empty"
      >
        {{ t('marketGeo.noSubdivision') }}
      </div>
      <VList
        v-else
        density="compact"
      >
        <VListItem
          v-for="s in geo.subdivisions"
          :key="s.key"
          :title="s.name"
          :subtitle="`${s.key}${s.timezone ? ' · ' + s.timezone : ''}`"
          :data-test="`market-subdivision-${s.key}`"
        >
          <template
            v-if="canManage"
            #append
          >
            <IconBtn
              :aria-label="t('common.edit')"
              @click="openSub(s)"
            >
              <VIcon icon="tabler-pencil" />
            </IconBtn>
            <IconBtn
              :aria-label="t('common.delete')"
              @click="removeSub(s)"
            >
              <VIcon icon="tabler-trash" />
            </IconBtn>
          </template>
        </VListItem>
      </VList>
    </VCardText>

    <AppDrawer
      v-model="zonesDrawer"
      :title="t('marketGeo.editZones')"
    >
      <div class="d-flex flex-column gap-4">
        <VAlert
          type="info"
          variant="tonal"
          density="compact"
        >
          {{ t('marketGeo.zonesHint', { zone: geo?.default_timezone }) }}
        </VAlert>
        <AppAutocomplete
          v-model="zones"
          :items="allZones"
          multiple
          chips
          closable-chips
          :label="t('marketGeo.zones')"
          data-test="market-zones-input"
        />
        <VBtn
          color="primary"
          data-test="market-zones-save"
          @click="saveZones"
        >
          {{ t('common.save') }}
        </VBtn>
      </div>
    </AppDrawer>

    <AppDrawer
      v-model="subDrawer"
      :title="editing ? t('marketGeo.editSubdivision') : t('marketGeo.addSubdivision')"
    >
      <div class="d-flex flex-column gap-4">
        <AppTextField
          v-model="sub.key"
          :label="t('marketGeo.key')"
          :disabled="!!editing"
          :hint="t('marketGeo.keyHint')"
          persistent-hint
          data-test="market-subdivision-key"
        />
        <AppTextField
          v-model="sub.name"
          :label="t('marketGeo.name')"
          data-test="market-subdivision-name"
        />
        <AppSelect
          v-model="sub.timezone"
          :items="geo?.admitted_timezones || []"
          clearable
          :label="t('marketGeo.zone')"
          :hint="t('marketGeo.zoneHint')"
          persistent-hint
          data-test="market-subdivision-zone"
        />
        <VBtn
          color="primary"
          :disabled="!sub.key || !sub.name"
          data-test="market-subdivision-save"
          @click="saveSub"
        >
          {{ t('common.save') }}
        </VBtn>
      </div>
    </AppDrawer>
  </VCard>
</template>
