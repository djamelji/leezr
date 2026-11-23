<script setup>
// ADR-893 (Lot 3) — Planning, template palette (drag or « arm » a template) and the multi-selection action bar.
// State and actions come from the planning page through the shared planning context (one engine, one store).
import { usePlanningCtx } from './planningContext'

const { armedTemplateId, armedTemplateItems, beginTemplateDrag, bulkLoading, bulkTemplateId, can, clearSelection, density, isFavorite, locationName, openBulkApply, paletteOpen, paletteSearch, paletteTemplates, publishSelected, publishSelectedCells, selectedCells, selectedDraftShiftIds, store, templateDuration, templateHex, toggleFavorite } = usePlanningCtx()
</script>

<template>
  <!-- LOT 4A — Palette de modèles (glisser vers une cellule OU clic pour « armer ») -->
  <div
    v-if="store.allTemplates.length"
    class="plan-palette px-4 py-3"
    data-test="template-palette"
  >
    <div class="d-flex align-center gap-2 mb-2">
      <VBtn
        :aria-label="paletteOpen ? $t('l7.a11y.hideTemplates') : $t('l7.a11y.showTemplates')"
        icon
        variant="text"
        size="x-small"
        :aria-expanded="paletteOpen"
        data-test="template-palette-toggle"
        @click="paletteOpen = !paletteOpen"
      >
        <VIcon
          :icon="paletteOpen ? 'tabler-chevron-down' : 'tabler-chevron-right'"
          size="18"
        />
      </VBtn>
      <VIcon
        icon="tabler-layout-grid-add"
        size="18"
        class="text-medium-emphasis"
      />
      <span class="font-weight-medium">{{ $t('planning.palette.title') }}</span>
      <VChip
        v-if="armedTemplateId"
        size="x-small"
        color="primary"
        label
        class="ms-1"
      >
        {{ $t('planning.palette.armed') }}
      </VChip>
      <VSpacer />
      <AppTextField
        v-if="paletteOpen"
        v-model="paletteSearch"
        :placeholder="$t('planning.palette.search')"
        density="compact"
        hide-details
        prepend-inner-icon="tabler-search"
        clearable
        style="max-inline-size: 220px;"
      />
    </div>
    <div
      v-if="paletteOpen"
      class="plan-palette__strip"
    >
      <div
        v-for="tpl in paletteTemplates"
        :key="tpl.id"
        class="plan-palette__card"
        :class="{ 'plan-palette__card--armed': armedTemplateId === tpl.id }"
        :style="{ '--tc': templateHex(tpl) }"
        data-test="palette-template"
        :data-template-id="tpl.id"
        :title="$t('planning.palette.dragHint')"
        @mousedown.prevent="beginTemplateDrag(tpl, $event)"
        @click="armedTemplateId = armedTemplateId === tpl.id ? null : tpl.id"
      >
        <div class="d-flex align-center justify-space-between">
          <span class="plan-palette__name">{{ tpl.name }}</span>
          <VIcon
            :icon="isFavorite(tpl.id) ? 'tabler-star-filled' : 'tabler-star'"
            :color="isFavorite(tpl.id) ? 'warning' : undefined"
            size="15"
            class="plan-palette__fav"
            @click.stop="toggleFavorite(tpl.id)"
          />
        </div>
        <div class="plan-palette__meta">
          <span>{{ (tpl.start_time || '').slice(0, 5) }}–{{ (tpl.end_time || '').slice(0, 5) }}</span>
          <span
            v-if="templateDuration(tpl)"
            class="text-medium-emphasis"
          > · {{ templateDuration(tpl) }}</span>
        </div>
        <div
          v-if="tpl.work_location_id"
          class="plan-palette__loc text-caption text-medium-emphasis"
        >
          <VIcon
            icon="tabler-map-pin"
            size="11"
          /> {{ locationName(tpl.work_location_id) }}
        </div>
      </div>
      <div
        v-if="!paletteTemplates.length"
        class="text-caption text-medium-emphasis py-2"
      >
        {{ $t('planning.palette.empty') }}
      </div>
    </div>
  </div>

  <VDivider v-if="store.allTemplates.length" />

  <!-- LOT 4B.2 — Barre d'actions contextuelle de multi-sélection -->
  <div
    v-if="selectedCells.size"
    class="plan-selbar px-4 py-2 d-flex align-center flex-wrap gap-3"
    data-test="selection-bar"
  >
    <VIcon
      icon="tabler-checkbox"
      size="18"
      color="primary"
    />
    <span
      class="font-weight-medium"
      data-test="selection-count"
    >
      {{ $t('planning.bulk.selected', { n: selectedCells.size }) }}
    </span>
    <VDivider
      vertical
      class="mx-1"
    />
    <AppSelect
      v-model="bulkTemplateId"
      :items="armedTemplateItems"
      :placeholder="$t('planning.bulk.pickTemplate')"
      density="compact"
      hide-details
      clearable
      style="min-inline-size: 200px;"
    />
    <VBtn
      v-can="'workforce.planning_manage'"
      color="primary"
      size="small"
      prepend-icon="tabler-layers-subtract"
      :disabled="!bulkTemplateId"
      :loading="bulkLoading"
      data-test="bulk-apply"
      @click="openBulkApply"
    >
      {{ $t('planning.bulk.apply') }}
    </VBtn>
    <VBtn
      v-if="selectedDraftShiftIds.length"
      v-can="'workforce.planning_publish'"
      color="success"
      variant="tonal"
      size="small"
      prepend-icon="tabler-send"
      data-test="bulk-publish"
      @click="publishSelectedCells"
    >
      {{ $t('planning.bulk.publishSelected', { n: selectedDraftShiftIds.length }) }}
    </VBtn>
    <VSpacer />
    <VBtn
      variant="text"
      size="small"
      prepend-icon="tabler-x"
      data-test="bulk-deselect"
      @click="clearSelection"
    >
      {{ $t('planning.bulk.deselect') }}
    </VBtn>
  </div>
</template>

<style lang="scss" scoped src="./_planning.scss"></style>
