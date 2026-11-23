<script setup>
// ADR-893.1 (Lot 3.1) — Planning, drag ghost and the touch alternatives (move to…, paste on a chosen person).
// State and actions come from the planning page through the shared planning context (one engine, one store).
import { usePlanningCtx } from './planningContext'

const { confirmMobilePaste, confirmMoveTo, drag, dragBusy, dragGhost, dragReason, dragValid, mobileDayItems, mobileEmployeeOptions, mobilePasteEmp, mobilePasteOpen, moveToOpen, moveToShift, moveToTarget } = usePlanningCtx()
</script>

<template>
  <!-- LOT 4A — Ghost de drag (suit le curseur) + indicateur de validité/raison -->
  <Teleport to="body">
    <div
      v-if="drag"
      class="plan-drag-ghost"
      :class="dragValid ? 'plan-drag-ghost--ok' : 'plan-drag-ghost--no'"
      :style="{ top: dragGhost.y + 'px', left: dragGhost.x + 'px', '--gc': drag.color }"
      data-test="drag-ghost"
    >
      <VIcon
        v-if="dragBusy"
        icon="tabler-loader-2"
        size="14"
        class="plan-drag-ghost__spin"
      />
      <VIcon
        v-else
        :icon="dragValid ? 'tabler-check' : 'tabler-ban'"
        size="14"
      />
      <span class="plan-drag-ghost__label">{{ drag.label }}</span>
      <span
        v-if="dragReason"
        class="plan-drag-ghost__reason"
      >{{ dragReason }}</span>
    </div>
  </Teleport>

  <!-- LOT 4C.1 — « Déplacer vers » (alternative tactile au drag, toujours disponible sur mobile) -->
  <VDialog
    v-model="moveToOpen"
    max-width="420"
  >
    <VCard v-if="moveToShift">
      <VCardTitle class="pa-4">
        {{ $t('planning.mobile.moveTo') }}
      </VCardTitle>
      <VCardText>
        <AppSelect
          v-model="moveToTarget.date"
          :items="mobileDayItems"
          :label="$t('planning.mobile.targetDay')"
          class="mb-3"
        />
        <AppSelect
          v-model="moveToTarget.employeeId"
          :items="mobileEmployeeOptions"
          :label="$t('planning.mobile.targetEmployee')"
        />
      </VCardText>
      <VCardActions class="pa-4">
        <VSpacer />
        <VBtn
          variant="outlined"
          @click="moveToOpen = false"
        >
          {{ $t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          data-test="mobile-move-confirm"
          @click="confirmMoveTo"
        >
          {{ $t('planning.mobile.move') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- LOT 4C.1 — collage mobile : choix du salarié cible sur le jour affiché -->
  <VDialog
    v-model="mobilePasteOpen"
    max-width="420"
  >
    <VCard>
      <VCardTitle class="pa-4">
        {{ $t('planning.copy.pasteHere') }}
      </VCardTitle>
      <VCardText>
        <AppSelect
          v-model="mobilePasteEmp"
          :items="mobileEmployeeOptions"
          :label="$t('planning.mobile.targetEmployee')"
        />
      </VCardText>
      <VCardActions class="pa-4">
        <VSpacer />
        <VBtn
          variant="outlined"
          @click="mobilePasteOpen = false"
        >
          {{ $t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :disabled="!mobilePasteEmp"
          data-test="mobile-paste-confirm"
          @click="confirmMobilePaste"
        >
          {{ $t('planning.copy.pasteHere') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
