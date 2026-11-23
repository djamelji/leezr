<script setup>
// ADR-893.1 (Lot 3.1) — Planning, delete / cancel confirmations and the concurrent-change resolver.
// State and actions come from the planning page through the shared planning context (one engine, one store).
import { usePlanningCtx } from './planningContext'

const { ConflictResolver, cancelReason, cancelShiftDialog, confirmCancelShift, confirmDeleteLocation, confirmDeleteShift, confirmDeleteTemplate, conflict, conflictOpen, deleteLocationDialog, deleteLocationTarget, deleteShiftDialog, deleteTemplateDialog, deleteTemplateTarget, onConflictResolved } = usePlanningCtx()
</script>

<template>
  <!-- Delete Shift Dialog -->
  <VDialog
    v-model="deleteShiftDialog"
    max-width="440"
  >
    <VCard>
      <VCardTitle class="text-h5 pa-4">
        {{ $t('planning.deleteShift.title') }}
      </VCardTitle>
      <VCardText>
        {{ $t('planning.deleteShift.text') }}
      </VCardText>
      <VCardActions class="pa-4">
        <VSpacer />
        <VBtn
          variant="outlined"
          @click="deleteShiftDialog = false"
        >
          {{ $t('common.cancel') }}
        </VBtn>
        <VBtn
          color="error"
          @click="confirmDeleteShift"
        >
          {{ $t('common.delete') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- Cancel Shift Dialog -->
  <VDialog
    v-model="cancelShiftDialog"
    max-width="440"
  >
    <VCard>
      <VCardTitle class="text-h5 pa-4">
        {{ $t('planning.cancelShift.title') }}
      </VCardTitle>
      <VCardText>
        <p class="mb-4">
          {{ $t('planning.cancelShift.text') }}
        </p>
        <AppTextField
          v-model="cancelReason"
          :label="$t('planning.cancelShift.reason')"
          type="textarea"
          rows="2"
        />
      </VCardText>
      <VCardActions class="pa-4">
        <VSpacer />
        <VBtn
          variant="outlined"
          @click="cancelShiftDialog = false"
        >
          {{ $t('common.cancel') }}
        </VBtn>
        <VBtn
          color="error"
          @click="confirmCancelShift"
        >
          {{ $t('common.confirm') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- Delete Template Dialog -->
  <VDialog
    v-model="deleteTemplateDialog"
    max-width="440"
  >
    <VCard>
      <VCardTitle class="text-h5 pa-4">
        {{ $t('planning.templates.deleteTitle') }}
      </VCardTitle>
      <VCardText>
        {{ $t('planning.templates.deleteText', { name: deleteTemplateTarget?.name }) }}
      </VCardText>
      <VCardActions class="pa-4">
        <VSpacer />
        <VBtn
          variant="outlined"
          @click="deleteTemplateDialog = false"
        >
          {{ $t('common.cancel') }}
        </VBtn>
        <VBtn
          color="error"
          @click="confirmDeleteTemplate"
        >
          {{ $t('common.delete') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- Delete Location Dialog -->
  <VDialog
    v-model="deleteLocationDialog"
    max-width="440"
  >
    <VCard>
      <VCardTitle class="text-h5 pa-4">
        {{ $t('planning.locations.deleteTitle') }}
      </VCardTitle>
      <VCardText>
        {{ $t('planning.locations.deleteText', { name: deleteLocationTarget?.name }) }}
      </VCardText>
      <VCardActions class="pa-4">
        <VSpacer />
        <VBtn
          variant="outlined"
          @click="deleteLocationDialog = false"
        >
          {{ $t('common.cancel') }}
        </VBtn>
        <VBtn
          color="error"
          @click="confirmDeleteLocation"
        >
          {{ $t('common.delete') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- ADR-869 — modification concurrente : « la sienne / la mienne », jamais d'écrasement silencieux -->
  <ConflictResolver
    v-model="conflictOpen"
    :rows="conflict?.rows || []"
    :at="conflict?.updatedAt || ''"
    data-test="planning-conflict"
    @resolve="onConflictResolved"
  />
</template>
