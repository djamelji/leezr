<script setup>
// ADR-893.1 (Lot 3.1) — Planning, work location create / edit drawer.
// State and actions come from the planning page through the shared planning context (one engine, one store).
import { usePlanningCtx } from './planningContext'

const { AppQrCode, drawerWidth, generateSiteQr, isLocationDrawerOpen, isLocationEditMode, locationFormData, locationFormLoading, locationTypeOptions, siteQr, siteQrLoading, submitLocation } = usePlanningCtx()
</script>

<template>
  <!-- Location Create/Edit Drawer -->
  <VNavigationDrawer
    v-model="isLocationDrawerOpen"
    class="wf-scroll-drawer"
    temporary
    location="end"
    :width="drawerWidth"
  >
    <div class="d-flex align-center pa-4">
      <h5 class="text-h5 flex-grow-1">
        {{ isLocationEditMode ? $t('planning.locations.editLocation') : $t('planning.locations.newLocation') }}
      </h5>
      <VBtn
        :aria-label="$t('common.close')"
        icon
        variant="text"
        size="small"
        @click="isLocationDrawerOpen = false"
      >
        <VIcon icon="tabler-x" />
      </VBtn>
    </div>

    <VDivider />

    <div class="pa-4">
      <VForm @submit.prevent="submitLocation">
        <VRow>
          <VCol cols="12">
            <AppTextField
              v-model="locationFormData.name"
              :label="$t('planning.locations.fields.name')"
              :rules="[v => !!v || $t('validation.required')]"
            />
          </VCol>
          <VCol cols="12">
            <AppSelect
              v-model="locationFormData.type"
              :items="locationTypeOptions"
              :label="$t('planning.locations.fields.type')"
              :rules="[v => !!v || $t('validation.required')]"
            />
          </VCol>
          <VCol
            v-if="locationFormData.type === 'client_site'"
            cols="12"
          >
            <AppTextField
              v-model="locationFormData.client_name"
              :label="$t('planning.locations.fields.clientName')"
            />
          </VCol>
          <VCol
            v-if="locationFormData.type === 'client_site'"
            cols="12"
          >
            <AppTextField
              v-model="locationFormData.client_reference"
              :label="$t('planning.locations.fields.clientReference')"
            />
          </VCol>
          <VCol cols="12">
            <AppTextField
              v-model="locationFormData.address"
              :label="$t('planning.locations.fields.address')"
              type="textarea"
              rows="2"
            />
          </VCol>
          <!-- ADR-870 — contrôle de zone (géolocalisation proportionnée) + QR du site -->
          <template v-if="isLocationEditMode">
            <VCol cols="6">
              <AppTextField
                v-model.number="locationFormData.latitude"
                type="number"
                step="0.0001"
                :label="$t('planning.locations.fields.latitude')"
              />
            </VCol>
            <VCol cols="6">
              <AppTextField
                v-model.number="locationFormData.longitude"
                type="number"
                step="0.0001"
                :label="$t('planning.locations.fields.longitude')"
              />
            </VCol>
            <VCol cols="12">
              <AppTextField
                v-model.number="locationFormData.geo_radius_m"
                type="number"
                :label="$t('planning.locations.fields.radius')"
                :hint="$t('planning.locations.fields.radiusHint')"
                persistent-hint
              />
            </VCol>
            <VCol cols="12">
              <VBtn
                variant="tonal"
                prepend-icon="tabler-qrcode"
                :loading="siteQrLoading"
                data-test="site-qr-generate"
                @click="generateSiteQr"
              >
                {{ siteQr ? $t('planning.locations.qrRegenerate') : $t('planning.locations.qrGenerate') }}
              </VBtn>
              <div
                v-if="siteQr"
                class="mt-3 d-flex flex-column align-center gap-2"
                data-test="site-qr"
              >
                <AppQrCode
                  :value="siteQr.url"
                  :size="180"
                />
                <span class="text-caption text-medium-emphasis text-center">{{ $t('planning.locations.qrHint') }}</span>
              </div>
            </VCol>
          </template>
          <VCol cols="12">
            <AppTextField
              v-model="locationFormData.timezone"
              :label="$t('planning.locations.fields.timezone')"
              :hint="$t('planning.locations.fields.timezoneHint')"
              persistent-hint
            />
          </VCol>
          <VCol cols="12">
            <div class="d-flex gap-3 justify-end">
              <VBtn
                variant="outlined"
                @click="isLocationDrawerOpen = false"
              >
                {{ $t('common.cancel') }}
              </VBtn>
              <VBtn
                type="submit"
                color="primary"
                :loading="locationFormLoading"
              >
                {{ isLocationEditMode ? $t('common.save') : $t('common.create') }}
              </VBtn>
            </div>
          </VCol>
        </VRow>
      </VForm>
    </div>
  </VNavigationDrawer>
</template>
