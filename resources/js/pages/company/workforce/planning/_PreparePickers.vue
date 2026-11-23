<script setup>
// ADR-893.1 (Lot 3.1) — Planning, « Préparer ma semaine », the quick template picker of an empty cell, the import of business templates.
// State and actions come from the planning page through the shared planning context (one engine, one store).
import { usePlanningCtx } from './planningContext'

const { can, conflict, density, importItems, importLoading, importOpen, importPreviewData, importResult, importSelected, openPrepareWeek, prepareChoose, prepareLoading, prepareOpen, prepareOptions, prepareRecommended, quickPickAdvanced, quickPickApply, quickPickFavorites, quickPickModels, quickPickOpen, quickPickSearch, quickPickTarget, runImport, templateHex, toggleImportSel } = usePlanningCtx()
</script>

<template>
  <!-- M6.C (ADR-731) — « Préparer ma semaine » : point d'entrée unique vers les parcours existants -->
  <VDialog
    v-model="prepareOpen"
    max-width="620"
    scrollable
  >
    <VCard>
      <VCardTitle class="d-flex align-center">
        <VIcon
          icon="tabler-wand"
          class="me-2"
        />
        {{ $t('planning.prepare.title') }}
        <VSpacer />
        <VBtn
          :aria-label="$t('common.close')"
          icon
          variant="text"
          size="small"
          @click="prepareOpen = false"
        >
          <VIcon icon="tabler-x" />
        </VBtn>
      </VCardTitle>
      <VCardText>
        <p class="text-body-2 text-medium-emphasis mb-4">
          {{ $t('planning.prepare.intro') }}
        </p>
        <VProgressLinear
          v-if="prepareLoading"
          indeterminate
          color="primary"
          class="mb-3"
        />
        <div class="d-flex flex-column gap-2">
          <button
            v-for="opt in prepareOptions"
            :key="opt.key"
            type="button"
            class="plan-prepare-card d-flex align-center gap-3 pa-3"
            :data-test="`prepare-${opt.key}`"
            @click="prepareChoose(opt.key)"
          >
            <VAvatar
              :color="opt.color"
              variant="tonal"
              size="40"
            >
              <VIcon :icon="opt.icon" />
            </VAvatar>
            <div
              class="flex-grow-1 text-start"
              style="min-inline-size: 0;"
            >
              <div class="d-flex align-center gap-2">
                <span class="font-weight-medium">{{ $t(opt.title) }}</span>
                <VChip
                  v-if="prepareRecommended === opt.key"
                  size="x-small"
                  color="primary"
                  label
                >
                  {{ $t('planning.prepare.recommended') }}
                </VChip>
              </div>
              <div class="text-caption text-medium-emphasis">
                {{ $t(opt.desc) }}
              </div>
            </div>
            <VIcon
              icon="tabler-chevron-right"
              class="text-disabled"
            />
          </button>
        </div>
      </VCardText>
    </VCard>
  </VDialog>

  <!-- M6.C — Picker rapide de modèle depuis une cellule vide (favoris → modèles → recherche → avancé) -->
  <VMenu
    v-model="quickPickOpen"
    :target="quickPickTarget"
    :close-on-content-click="false"
    location="bottom start"
  >
    <VCard
      min-width="270"
      max-width="320"
      class="plan-quickpick"
      data-test="quickpick"
    >
      <AppTextField
        v-model="quickPickSearch"
        :placeholder="$t('planning.quickPick.search')"
        density="compact"
        hide-details
        prepend-inner-icon="tabler-search"
        class="ma-2"
        data-test="quickpick-search"
      />
      <VList
        density="compact"
        class="py-0"
        max-height="320"
      >
        <template v-if="quickPickFavorites.length && !quickPickSearch">
          <VListSubheader>{{ $t('planning.quickPick.favorites') }}</VListSubheader>
          <VListItem
            v-for="tpl in quickPickFavorites"
            :key="`f-${tpl.id}`"
            :data-test="`quickpick-template-${tpl.id}`"
            @click="quickPickApply(tpl)"
          >
            <template #prepend>
              <span
                class="plan-quickpick__dot"
                :style="{ background: templateHex(tpl) }"
              />
            </template>
            <VListItemTitle>{{ tpl.name }}</VListItemTitle>
            <VListItemSubtitle>{{ (tpl.start_time || '').slice(0, 5) }}–{{ (tpl.end_time || '').slice(0, 5) }}</VListItemSubtitle>
            <template #append>
              <VIcon
                icon="tabler-star-filled"
                color="warning"
                size="14"
              />
            </template>
          </VListItem>
          <VDivider />
        </template>
        <VListSubheader v-if="quickPickModels.length">
          {{ $t('planning.quickPick.models') }}
        </VListSubheader>
        <VListItem
          v-for="tpl in quickPickModels"
          :key="`m-${tpl.id}`"
          :data-test="`quickpick-template-${tpl.id}`"
          @click="quickPickApply(tpl)"
        >
          <template #prepend>
            <span
              class="plan-quickpick__dot"
              :style="{ background: templateHex(tpl) }"
            />
          </template>
          <VListItemTitle>{{ tpl.name }}</VListItemTitle>
          <VListItemSubtitle>{{ (tpl.start_time || '').slice(0, 5) }}–{{ (tpl.end_time || '').slice(0, 5) }}</VListItemSubtitle>
        </VListItem>
        <VListItem v-if="!quickPickFavorites.length && !quickPickModels.length">
          <VListItemTitle class="text-caption text-disabled">
            {{ $t('planning.quickPick.empty') }}
          </VListItemTitle>
        </VListItem>
        <VDivider />
        <VListItem
          v-can="'workforce.planning_manage'"
          prepend-icon="tabler-wand"
          :title="$t('planning.quickPick.prepareWeek')"
          data-test="quickpick-prepare"
          @click="openPrepareWeek"
        />
        <VListItem
          v-can="'workforce.planning_manage'"
          prepend-icon="tabler-edit"
          :title="$t('planning.quickPick.advanced')"
          data-test="quickpick-advanced"
          @click="quickPickAdvanced"
        />
      </VList>
    </VCard>
  </VMenu>

  <!-- M5 (ADR-728) — Import des modèles métier (presets JobDomain) -->
  <VDialog
    v-model="importOpen"
    max-width="720"
    scrollable
  >
    <VCard>
      <VCardTitle class="d-flex align-center">
        {{ $t('planning.import.title') }}
        <VSpacer />
        <VBtn
          :aria-label="$t('common.close')"
          icon
          variant="text"
          size="small"
          @click="importOpen = false"
        >
          <VIcon icon="tabler-x" />
        </VBtn>
      </VCardTitle>
      <VCardText>
        <div
          v-if="importLoading && !importPreviewData"
          class="text-center py-6"
        >
          <VProgressCircular
            indeterminate
            color="primary"
          />
        </div>
        <template v-else-if="importPreviewData && importPreviewData.has_presets">
          <p class="text-body-2 mb-2">
            {{ $t('planning.import.intro') }}
          </p>
          <div class="d-flex gap-2 flex-wrap mb-3">
            <VChip
              size="small"
              color="success"
              variant="tonal"
            >
              {{ importPreviewData.summary.new }} {{ $t('planning.import.new') }}
            </VChip>
            <VChip
              v-if="importPreviewData.summary.existing"
              size="small"
              variant="tonal"
            >
              {{ importPreviewData.summary.existing }} {{ $t('planning.import.existing') }}
            </VChip>
            <VChip
              v-if="importPreviewData.summary.conflicts"
              size="small"
              color="warning"
              variant="tonal"
            >
              {{ importPreviewData.summary.conflicts }} {{ $t('planning.import.conflicts') }}
            </VChip>
          </div>
          <p class="text-caption text-disabled mb-1">
            {{ $t('planning.import.selectHint') }}
          </p>
          <div
            v-for="it in importItems"
            :key="it.type + ':' + it.code"
            class="d-flex align-center gap-2 py-1 border-b"
            data-test="preset-import-row"
          >
            <VCheckbox
              :model-value="importSelected.includes(it.type + ':' + it.code)"
              :disabled="it.status === 'existing'"
              density="compact"
              hide-details
              @update:model-value="toggleImportSel(it.type + ':' + it.code)"
            />
            <div class="flex-grow-1">
              <span class="text-body-2">{{ it.name }}</span>
              <span class="text-caption text-disabled"> · {{ $t(it.group) }}</span>
            </div>
            <VChip
              size="x-small"
              :color="it.status === 'new' ? 'success' : it.status === 'conflict' ? 'warning' : undefined"
              variant="tonal"
            >
              {{ $t('planning.import.status.' + it.status) }}
            </VChip>
          </div>
          <VAlert
            v-if="importResult"
            type="success"
            variant="tonal"
            class="mt-4"
            data-test="preset-import-result"
          >
            {{ $t('planning.import.result', { created: (importResult.created || []).length, conflicts: (importResult.conflicts || []).length }) }}
          </VAlert>
        </template>
        <p
          v-else
          class="text-disabled py-4"
        >
          {{ $t('planning.import.none') }}
        </p>
      </VCardText>
      <VCardActions
        v-if="importPreviewData && importPreviewData.has_presets"
        class="px-6 pb-4"
      >
        <span class="text-caption text-disabled">{{ importSelected.length ? $t('planning.import.selected', { n: importSelected.length }) : $t('planning.import.allItems') }}</span>
        <VSpacer />
        <VBtn
          v-can="'workforce.planning_manage'"
          color="primary"
          :loading="importLoading"
          data-test="preset-import-apply"
          @click="runImport"
        >
          {{ $t('planning.import.import') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
