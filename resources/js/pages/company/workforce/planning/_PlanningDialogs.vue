<script setup>
import PlanningComplianceReport from './_PlanningComplianceReport.vue'
// ADR-893.1 (Lot 3.1) — Planning, copy of a week, bulk template apply, over-staffing confirmation, guided replacement, publication, inline coverage edit.
// State and actions come from the planning page through the shared planning context (one engine, one store).
import { usePlanningCtx } from './planningContext'

const { doUndo, undoBusy, copyWeekBlockedByReason, copyWeekNeedsReason, copyWeekReason, copyWeekResult, bulkApplicableCount, bulkBlockedLabel, bulkDialog, bulkEmpName, bulkLoading, bulkNeedsReason, bulkPreview, bulkReason, confirmBulkApply, confirmCopyWeek, confirmOverstaffing, confirmPublish, confirmReplacement, copyWeekBusy, copyWeekForm, copyWeekOpen, copyWeekPreviewData, covEdit, density, employeeItems, locale, overstaffingBusy, overstaffingDialog, overstaffingInfo, overstaffingReason, prevWeek, publishDialog, publishLoading, publishPreview, publishReport, publishReportLoading, publishReason, publishSummary, publishBlocked, publishNeedsReason, publishPlan, publishPartial, publishNeedsAck, publishCanConfirm, publishAck, replacementCompliance, replacementAck, replacementAckReason, boardOpen, boardReport, boardSummary, replacementAvailColor, replacementData, replacementFetching, replacementLoading, replacementOpen, replacementTarget, replacementWindow, runCopyWeekPreview, saveCovEdit, timeOfDay, viewportWidth } = usePlanningCtx()

// C2.2.1 — a planned day, short and in the user's language (the server gives the times in the shift's own zone)
const formatPlanDate = d => new Date(`${d}T12:00:00`).toLocaleDateString(unref(locale) || undefined, { weekday: 'short', day: 'numeric', month: 'short' })
</script>

<template>
  <!-- Copie de semaine (Lot 4B.3-A, ADR-721) : source → semaine courante, salariés, preview, confirmation -->
  <VNavigationDrawer
    v-model="copyWeekOpen"
    class="wf-scroll-drawer"
    temporary
    location="end"
    :width="460"
  >
    <div class="pa-5">
      <div class="d-flex align-center justify-space-between mb-4">
        <h5 class="text-h5">
          {{ $t('planning.copy.copyWeek') }}
        </h5>
        <VBtn
          :aria-label="$t('common.close')"
          icon
          variant="text"
          size="small"
          data-test="copy-week-close"
          @click="copyWeekOpen = false"
        >
          <VIcon icon="tabler-x" />
        </VBtn>
      </div>

      <AppSelect
        v-model="copyWeekForm.fromOffset"
        :items="[{ title: $t('planning.copy.prevWeek'), value: -1 }, { title: $t('planning.copy.weekBefore2'), value: -2 }]"
        :label="$t('planning.copy.sourceWeek')"
        class="mb-3"
      />
      <AppSelect
        v-model="copyWeekForm.employeeIds"
        :items="employeeItems"
        :label="$t('planning.copy.employeesOptional')"
        multiple
        chips
        closable-chips
        clearable
        class="mb-3"
      />
      <VBtn
        color="secondary"
        variant="tonal"
        block
        class="mb-4"
        :loading="copyWeekBusy"
        data-test="copy-week-preview"
        @click="runCopyWeekPreview"
      >
        {{ $t('planning.copy.previewBtn') }}
      </VBtn>

      <template v-if="copyWeekPreviewData">
        <!-- P1-6 — total or partial copy, said before anything is written -->
        <VAlert
          :type="copyWeekPreviewData.blocked_count ? 'warning' : 'info'"
          variant="tonal"
          density="compact"
          class="mb-3"
          data-test="copy-week-scope"
        >
          {{ copyWeekPreviewData.blocked_count
            ? $t('planning.copy.partial', { n: copyWeekPreviewData.applicable_count, total: copyWeekPreviewData.applicable_count + copyWeekPreviewData.blocked_count, m: copyWeekPreviewData.blocked_count })
            : $t('planning.copy.total', { n: copyWeekPreviewData.applicable_count }) }}
        </VAlert>
        <div class="d-flex gap-3 mb-3">
          <VChip
            color="success"
            variant="tonal"
            size="small"
          >
            {{ $t('planning.bulk.applicable', { n: copyWeekPreviewData.applicable_count }) }}
          </VChip>
          <VChip
            v-if="copyWeekPreviewData.blocked_count"
            color="error"
            variant="tonal"
            size="small"
          >
            {{ $t('planning.bulk.blocked', { n: copyWeekPreviewData.blocked_count }) }}
          </VChip>
        </div>
        <!-- why some shifts are not copied (never overwritten) -->
        <VList
          v-if="copyWeekBlockedByReason.length"
          density="compact"
          class="mb-3 py-0"
          data-test="copy-week-blocked-reasons"
        >
          <VListItem
            v-for="r in copyWeekBlockedByReason"
            :key="r.reason"
            prepend-icon="tabler-ban"
            :title="$t(`planning.bulk.reasons.${r.reason}`, $t('planning.bulk.reasons.unknown'))"
          >
            <template #append>
              <span class="text-body-2 font-weight-medium">{{ r.n }}</span>
            </template>
          </VListItem>
        </VList>
        <VAlert
          v-if="copyWeekPreviewData.overstaffing?.overstaffed"
          type="warning"
          variant="tonal"
          density="compact"
          class="mb-3"
          data-test="copy-week-overstaffing"
        >
          <div class="font-weight-medium mb-1">
            {{ $t('planning.overstaffing.title') }}
          </div>
          <div
            v-for="(im, k) in copyWeekPreviewData.overstaffing.impacts"
            :key="k"
            class="text-body-2"
          >
            {{ im.label || im.category_name || $t('planning.copy.coverageNeed') }} · {{ im.date }} {{ im.window?.start }}–{{ im.window?.end }} · {{ $t('planning.copy.overstaffImpact', { a: im.projected, n: im.required }) }}
          </div>
        </VAlert>
        <AppTextarea
          v-if="copyWeekNeedsReason"
          v-model="copyWeekReason"
          :label="$t('planning.overstaffing.reason')"
          rows="2"
          class="mb-3"
          data-test="copy-week-reason"
        />
        <VBtn
          color="primary"
          block
          :loading="copyWeekBusy"
          :disabled="!copyWeekPreviewData.applicable_count || (copyWeekNeedsReason && !copyWeekReason.trim())"
          data-test="copy-week-confirm"
          @click="confirmCopyWeek"
        >
          {{ copyWeekPreviewData.overstaffing?.overstaffed
            ? $t('planning.copy.confirmWeekOverstaffed', { n: copyWeekPreviewData.applicable_count })
            : $t('planning.copy.confirmWeek', { n: copyWeekPreviewData.applicable_count }) }}
        </VBtn>
      </template>
      <!-- P1-6 — the result stays on screen : drafts created (not published), shifts not copied -->
      <VAlert
        v-if="copyWeekResult"
        type="success"
        variant="tonal"
        class="mt-3"
        data-test="copy-week-result"
      >
        {{ $t('planning.copy.result', { n: copyWeekResult.created, m: copyWeekResult.blocked }) }}
        <!-- the result keeps its way back : undo this copy here (same server-validated undo), or close -->
        <div class="d-flex gap-2 mt-3">
          <VBtn
            v-if="copyWeekResult.created"
            size="small"
            variant="tonal"
            color="secondary"
            prepend-icon="tabler-arrow-back-up"
            :loading="undoBusy"
            data-test="copy-week-undo"
            @click="async () => { await doUndo(); copyWeekOpen = false }"
          >
            {{ $t('planning.copy.undoCopy') }}
          </VBtn>
          <VBtn
            size="small"
            variant="text"
            data-test="copy-week-done"
            @click="copyWeekOpen = false"
          >
            {{ $t('common.close') }}
          </VBtn>
        </div>
      </VAlert>
    </div>
  </VNavigationDrawer>

  <!-- Application groupée de modèle (Lot 4B.2, ADR-720) : écran UNIQUE de prévisualisation + confirmation -->
  <VDialog
    v-model="bulkDialog"
    max-width="720"
    scrollable
  >
    <VCard v-if="bulkPreview">
      <VCardTitle class="d-flex align-center gap-2 pa-4">
        <VIcon
          icon="tabler-layers-subtract"
          color="primary"
        />
        {{ $t('planning.bulk.previewTitle', { name: bulkPreview.template_name }) }}
      </VCardTitle>
      <VCardText style="max-block-size: 60vh;">
        <div class="d-flex gap-4 mb-3">
          <VChip
            color="success"
            variant="tonal"
            size="small"
          >
            {{ $t('planning.bulk.applicable', { n: bulkPreview.applicable_count }) }}
          </VChip>
          <VChip
            v-if="bulkPreview.blocked_count"
            color="error"
            variant="tonal"
            size="small"
          >
            {{ $t('planning.bulk.blocked', { n: bulkPreview.blocked_count }) }}
          </VChip>
        </div>

        <!-- Sureffectif cumulatif projeté sur l'ensemble du lot -->
        <VAlert
          v-if="bulkPreview.overstaffing?.overstaffed"
          type="warning"
          variant="tonal"
          density="compact"
          class="mb-3"
          data-test="bulk-overstaffing"
        >
          <div class="font-weight-medium mb-1">
            {{ $t('planning.overstaffing.title') }}
          </div>
          <div
            v-for="imp in bulkPreview.overstaffing.impacts"
            :key="imp.requirement_id + imp.window.start"
            class="text-body-2"
          >
            {{ imp.category_name || imp.label }} · {{ imp.window.start }}–{{ imp.window.end }} :
            {{ $t('planning.overstaffing.counts', { projected: imp.projected, required: imp.required }) }}
          </div>
          <AppTextField
            v-if="bulkNeedsReason"
            v-model="bulkReason"
            :label="$t('planning.overstaffing.reason')"
            type="textarea"
            rows="2"
            class="mt-2"
          />
        </VAlert>

        <VTable
          density="compact"
          class="plan-bulk-table"
        >
          <thead>
            <tr>
              <th>{{ $t('planning.columns.employee') }}</th>
              <th>{{ $t('leaves.columns.dates') }}</th>
              <th>{{ $t('planning.filters.status') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="(c, i) in bulkPreview.cells"
              :key="i"
            >
              <td>{{ bulkEmpName(c.employee_id) }}</td>
              <td>{{ new Date(c.date + 'T00:00:00').toLocaleDateString(locale) }}</td>
              <td>
                <VChip
                  :color="c.status === 'applicable' ? 'success' : 'error'"
                  size="x-small"
                  label
                >
                  {{ c.status === 'applicable' ? $t('planning.bulk.willCreate') : bulkBlockedLabel(c.reason) }}
                </VChip>
              </td>
            </tr>
          </tbody>
        </VTable>
      </VCardText>
      <VCardActions class="pa-4">
        <VSpacer />
        <VBtn
          variant="outlined"
          @click="bulkDialog = false"
        >
          {{ $t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :loading="bulkLoading"
          :disabled="!bulkApplicableCount || (bulkNeedsReason && !bulkReason.trim())"
          data-test="bulk-confirm"
          @click="confirmBulkApply"
        >
          {{ $t('planning.bulk.confirm', { n: bulkApplicableCount }) }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- Contrôle de sureffectif (Lot 4B.1, ADR-719) : warn + confirmation serveur -->
  <VDialog
    v-model="overstaffingDialog"
    max-width="520"
  >
    <VCard v-if="overstaffingInfo">
      <VCardTitle class="d-flex align-center gap-2 pa-4">
        <VIcon
          icon="tabler-alert-triangle"
          color="warning"
        />
        {{ $t('planning.overstaffing.title') }}
      </VCardTitle>
      <VCardText>
        <p class="mb-3">
          {{ $t('planning.overstaffing.intro') }}
        </p>
        <VAlert
          v-for="imp in overstaffingInfo.impacts"
          :key="imp.requirement_id"
          type="warning"
          variant="tonal"
          density="compact"
          class="mb-2"
        >
          <div class="font-weight-medium">
            {{ imp.category_name || imp.label || $t('planning.coverage.anyPresence') }}
            · {{ imp.window.start }}–{{ imp.window.end }}
          </div>
          <div class="text-body-2">
            {{ $t('planning.overstaffing.counts', { projected: imp.projected, required: imp.required }) }}
          </div>
        </VAlert>
        <AppTextField
          v-if="overstaffingInfo.requires_reason"
          v-model="overstaffingReason"
          :label="$t('planning.overstaffing.reason')"
          type="textarea"
          rows="2"
          class="mt-2"
          data-test="overstaffing-reason"
        />
      </VCardText>
      <VCardActions class="pa-4">
        <VSpacer />
        <VBtn
          variant="outlined"
          @click="overstaffingDialog = false"
        >
          {{ $t('common.cancel') }}
        </VBtn>
        <VBtn
          color="warning"
          :loading="overstaffingBusy"
          :disabled="overstaffingInfo.requires_reason && !overstaffingReason.trim()"
          data-test="overstaffing-confirm"
          @click="confirmOverstaffing"
        >
          {{ $t('planning.overstaffing.confirm') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- Remplacement guidé (Lot 3 §2, ADR-717) : fenêtre non assurée + candidats scopés -->
  <VNavigationDrawer
    v-model="replacementOpen"
    class="wf-scroll-drawer"
    temporary
    location="end"
    :width="Math.min(420, viewportWidth || 420)"
  >
    <div class="pa-5">
      <div class="d-flex align-center justify-space-between mb-4">
        <h5 class="text-h5">
          {{ $t('planning.replacement.title') }}
        </h5>
        <VBtn
          :aria-label="$t('common.close')"
          icon
          variant="text"
          size="small"
          @click="replacementOpen = false"
        >
          <VIcon icon="tabler-x" />
        </VBtn>
      </div>

      <VAlert
        type="warning"
        variant="tonal"
        density="compact"
        class="mb-4"
      >
        {{ $t('planning.replacement.gapHint') }}
        <span
          v-if="replacementWindow.start"
          class="font-weight-medium d-block mt-1"
        >
          {{ timeOfDay(replacementWindow.start) }}–{{ timeOfDay(replacementWindow.end) }}
        </span>
      </VAlert>

      <div
        v-if="replacementFetching"
        class="text-center py-6"
      >
        <VProgressCircular
          indeterminate
          color="primary"
        />
      </div>

      <template v-else>
        <p class="text-body-2 text-medium-emphasis mb-2">
          {{ $t('planning.replacement.pickHint') }}
        </p>
        <VList
          v-if="replacementData.candidates.length"
          density="compact"
          class="mb-4"
          max-height="340"
          style="overflow-y:auto;"
        >
          <VListItem
            v-for="c in replacementData.candidates"
            :key="c.employee_id"
            :active="replacementTarget === c.employee_id"
            :disabled="c.availability === 'unavailable' || c.availability === 'busy'"
            data-test="replacement-candidate"
            @click="replacementTarget = c.employee_id"
          >
            <template #prepend>
              <VIcon
                :icon="replacementTarget === c.employee_id ? 'tabler-circle-check-filled' : 'tabler-circle'"
                :color="replacementTarget === c.employee_id ? 'primary' : 'disabled'"
                class="me-2"
              />
            </template>
            <VListItemTitle>{{ c.employee_name }}</VListItemTitle>
            <VListItemSubtitle v-if="c.job_role">
              {{ c.job_role }}
            </VListItemSubtitle>
            <template #append>
              <VChip
                :color="replacementAvailColor(c.availability)"
                size="x-small"
                label
              >
                {{ $t('planning.availability.' + c.availability) }}
              </VChip>
            </template>
          </VListItem>
        </VList>
        <VAlert
          v-else
          type="info"
          variant="tonal"
          density="compact"
          class="mb-4"
        >
          {{ $t('planning.replacement.noCandidate') }}
        </VAlert>

        <!-- C2.2.1 — the publication engine's answer for the replacement : who, what, which rule ; explicit acknowledgement -->
        <div
          v-if="replacementCompliance"
          class="mb-4"
          data-test="replacement-compliance"
        >
          <VAlert
            v-if="replacementCompliance.message"
            type="error"
            variant="tonal"
            density="compact"
            class="mb-2"
            data-test="replacement-refused"
          >
            {{ replacementCompliance.message }}
          </VAlert>
          <PlanningComplianceReport
            v-if="replacementCompliance.compliance"
            :report="replacementCompliance.compliance"
          />
          <template v-if="replacementCompliance.code === 'planning_compliance_ack_required'">
            <VCheckbox
              v-model="replacementAck"
              density="compact"
              hide-details
              :label="$t('planning.compliance.ackLabel')"
              data-test="replacement-ack-check"
            />
            <AppTextarea
              v-model="replacementAckReason"
              :label="$t('planning.compliance.ackReasonLabel')"
              rows="2"
              auto-grow
              class="mt-2"
              data-test="replacement-ack-reason"
            />
          </template>
        </div>
        <div class="d-flex gap-2">
          <VBtn
            variant="outlined"
            @click="replacementOpen = false"
          >
            {{ $t('common.cancel') }}
          </VBtn>
          <VSpacer />
          <VBtn
            color="primary"
            :loading="replacementLoading"
            :disabled="!replacementTarget || (replacementCompliance?.code === 'planning_compliance_ack_required' && (!replacementAck || replacementAckReason.trim().length < 5))"
            data-test="confirm-replacement"
            @click="confirmReplacement"
          >
            {{ $t('planning.replacement.confirm') }}
          </VBtn>
        </div>
      </template>
    </div>
  </VNavigationDrawer>

  <!-- Confirmation de publication (§3) : aperçu + publication atomique ; C2.2 : conformité prévisionnelle (le serveur décide) -->
  <VDialog
    v-model="publishDialog"
    :max-width="publishSummary.people.length ? 720 : 460"
    scrollable
  >
    <VCard data-test="publish-dialog">
      <VCardItem>
        <VCardTitle>{{ $t('planning.publishConfirmTitle') }}</VCardTitle>
      </VCardItem>
      <VCardText>
        <p class="mb-3">
          {{ $t('planning.publishConfirmText', { shifts: publishPreview.shifts, employees: publishPreview.employees }) }}
        </p>
        <VProgressLinear
          v-if="publishReportLoading"
          indeterminate
          class="mb-3"
        />
        <template v-else-if="publishReport">
          <VAlert
            :type="publishBlocked ? 'error' : publishNeedsAck || publishNeedsReason || publishSummary.warning ? 'warning' : publishSummary.status === 'compliant' ? 'success' : 'info'"
            variant="tonal"
            density="compact"
            class="mb-3"
            data-test="publish-compliance-status"
          >
            <template v-if="publishSummary.referential">
              {{ $t('planning.compliance.referential', { market: publishSummary.market || '—' }) }}
            </template>
            <template v-else-if="publishBlocked">
              {{ $t('planning.compliance.blocked', { n: publishSummary.blocking, people: publishSummary.concerned }) }}
              <template v-if="publishPartial">
                {{ $t('planning.compliance.partial', { publish: publishPlan.publish.length, keep: publishPlan.keep_draft.length }) }}
              </template>
            </template>
            <template v-else-if="publishNeedsAck">
              {{ $t('planning.compliance.needsAck') }}
            </template>
            <template v-else-if="publishNeedsReason">
              {{ $t('planning.compliance.needsReason') }}
            </template>
            <template v-else-if="publishSummary.warning">
              {{ $t('planning.compliance.warnings', { n: publishSummary.warning }) }}
            </template>
            <template v-else-if="publishSummary.status === 'compliant'">
              {{ $t('planning.compliance.compliant') }}
            </template>
            <template v-else>
              {{ $t('planning.compliance.unverified') }}
            </template>
          </VAlert>
          <!-- C2.2.1 — selective publication : what will be published, what stays a draft and why -->
          <VRow
            v-if="publishPartial"
            class="mb-2"
            data-test="publish-plan"
          >
            <VCol
              cols="12"
              md="6"
            >
              <div class="text-body-2 font-weight-medium mb-1">
                {{ $t('planning.compliance.willPublish', { n: publishPlan.publish.length }) }}
              </div>
              <VChip
                v-for="p in publishPlan.publish_items"
                :key="p.shift_id"
                size="small"
                label
                color="success"
                class="me-1 mb-1"
                :data-test="`plan-publish-${p.shift_id}`"
              >
                {{ p.name }} · {{ formatPlanDate(p.date) }} {{ p.start_at }}–{{ p.end_at }}
              </VChip>
            </VCol>
            <VCol
              cols="12"
              md="6"
            >
              <div class="text-body-2 font-weight-medium mb-1">
                {{ $t('planning.compliance.staysDraft', { n: publishPlan.keep_draft.length }) }}
              </div>
              <div
                v-for="k in publishPlan.keep_draft"
                :key="k.shift_id"
                class="text-caption mb-2"
                :data-test="`plan-keep-${k.shift_id}`"
              >
                <span class="font-weight-medium">{{ k.name }} · {{ formatPlanDate(k.date) }} {{ k.start_at }}–{{ k.end_at }}</span>
                <div
                  v-for="(r, i) in k.reasons"
                  :key="i"
                  class="text-medium-emphasis"
                >
                  {{ r.message }}
                </div>
              </div>
            </VCol>
          </VRow>
          <PlanningComplianceReport :report="publishReport" />
          <!-- C2.2.1 — essential checks not verifiable : explicit, recorded acknowledgement (never a derogation) -->
          <VAlert
            v-if="publishNeedsAck"
            type="warning"
            variant="tonal"
            density="compact"
            class="mt-2"
            data-test="publish-ack"
          >
            <div class="font-weight-medium mb-1">
              {{ $t('planning.compliance.ackTitle') }}
            </div>
            <ul class="text-caption ps-4 mb-1">
              <li
                v-for="u in publishSummary.critical"
                :key="`${u.employee_id}-${u.key}`"
              >
                {{ u.name }} — {{ u.message }}
              </li>
            </ul>
            <VCheckbox
              v-model="publishAck"
              density="compact"
              hide-details
              :label="$t('planning.compliance.ackLabel')"
              data-test="publish-ack-check"
            />
          </VAlert>
          <AppTextarea
            v-if="publishNeedsReason || publishNeedsAck"
            v-model="publishReason"
            :label="publishNeedsReason ? $t('planning.compliance.reasonLabel') : $t('planning.compliance.ackReasonLabel')"
            :rules="[v => (v || '').trim().length >= 5 || $t('planning.compliance.reasonRequired')]"
            rows="2"
            auto-grow
            class="mt-2"
            data-test="publish-compliance-reason"
          />
        </template>
        <VAlert
          type="info"
          variant="tonal"
          density="compact"
          class="text-caption mt-3"
        >
          {{ publishPartial ? $t('planning.compliance.selectiveHint') : $t('planning.publishAtomicHint') }}
        </VAlert>
      </VCardText>
      <VCardText class="d-flex justify-end gap-2 pt-0">
        <VBtn
          variant="outlined"
          :disabled="publishLoading"
          @click="publishDialog = false"
        >
          {{ publishBlocked ? $t('common.close') : $t('common.cancel') }}
        </VBtn>
        <VBtn
          v-if="!publishBlocked"
          color="success"
          :loading="publishLoading"
          :disabled="!publishCanConfirm"
          data-test="publish-confirm"
          @click="confirmPublish"
        >
          {{ $t('planning.publish') }}
        </VBtn>
        <VBtn
          v-else-if="publishPartial"
          color="success"
          :loading="publishLoading"
          :disabled="!publishCanConfirm"
          data-test="publish-eligible"
          @click="confirmPublish"
        >
          {{ $t('planning.compliance.publishEligible', { n: publishPlan.publish.length }) }}
        </VBtn>
      </VCardText>
    </VCard>
  </VDialog>

  <!-- C2.2 — alertes de conformité de la semaine affichée (brouillons compris) -->
  <VDialog
    v-model="boardOpen"
    max-width="720"
    scrollable
  >
    <VCard data-test="compliance-board-dialog">
      <VCardItem>
        <VCardTitle>{{ $t('planning.compliance.boardTitle') }}</VCardTitle>
        <VCardSubtitle>{{ $t('planning.compliance.boardHint') }}</VCardSubtitle>
      </VCardItem>
      <VCardText>
        <PlanningComplianceReport :report="boardReport" />
        <p
          v-if="!boardSummary.people.length"
          class="text-body-2 text-medium-emphasis"
        >
          {{ $t('planning.compliance.nothing') }}
        </p>
      </VCardText>
      <VCardText class="d-flex justify-end pt-0">
        <VBtn
          variant="outlined"
          @click="boardOpen = false"
        >
          {{ $t('common.close') }}
        </VBtn>
      </VCardText>
    </VCard>
  </VDialog>

  <!-- Édition inline d'un besoin de couverture (Lot A) -->
  <VDialog
    v-model="covEdit.open"
    max-width="340"
  >
    <VCard>
      <VCardText>
        <div class="text-body-2 font-weight-medium mb-3">
          {{ covEdit.line?.label }} <span
            v-if="covEdit.line?.window"
            class="text-disabled"
          >· {{ covEdit.line.window }}</span>
        </div>
        <AppTextField
          v-model.number="covEdit.headcount"
          :label="$t('planning.coverage.fields.headcount')"
          type="number"
          min="1"
          autofocus
          @keyup.enter="saveCovEdit"
        />
        <div class="d-flex justify-end gap-2 mt-3">
          <VBtn
            variant="outlined"
            size="small"
            @click="covEdit.open = false"
          >
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            size="small"
            data-test="cov-save"
            @click="saveCovEdit"
          >
            {{ $t('common.save') }}
          </VBtn>
        </div>
      </VCardText>
    </VCard>
  </VDialog>
</template>
