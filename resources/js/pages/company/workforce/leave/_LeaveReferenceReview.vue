<script setup>
// ADR-962.73 — what a new VALIDATED Market reference changes for the company's absence types, decided one by one :
// adopt (create / update / archive) or keep the current configuration. Nothing is applied without a decision ; the
// reading writes nothing. Shown only when there is something to decide.
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'

const emit = defineEmits(['decided'])
const { t, te } = useI18n()
const { toast } = useAppToast()
const rows = ref([])
const busy = ref(null)
const load = async () => { rows.value = (await $api('/workforce/leaves/reference-review').catch(() => ({ rows: [] }))).rows || [] }

onMounted(load)

const label = f => (te(`leaveReference.fields.${f}`) ? t(`leaveReference.fields.${f}`) : f)
const val = v => (v === null || v === undefined || v === '' ? '—' : String(v))

const decide = async (row, decision) => {
  busy.value = `${row.code}-${decision}`
  try {
    const res = await $api(`/workforce/leaves/reference-review/${row.code}`, { method: 'POST', body: { version_id: row.version_id, decision } })

    rows.value = res.rows || []
    toast(t(decision === 'adopt' ? 'leaveReference.adopted' : 'leaveReference.kept'), 'success')
    emit('decided')
  }
  catch (e) {
    toast(e?.data?.message || t('leaveReference.error'), 'error')
    await load()
  }
  finally { busy.value = null }
}
</script>

<template>
  <VCard
    v-if="rows.length"
    class="mb-4"
    data-test="leave-reference-review"
  >
    <VCardItem>
      <VCardTitle>{{ t('leaveReference.title') }}</VCardTitle>
      <VCardSubtitle class="text-wrap">
        {{ t('leaveReference.subtitle') }}
      </VCardSubtitle>
    </VCardItem>
    <VCardText>
      <VTable density="comfortable">
        <tbody>
          <tr
            v-for="r in rows"
            :key="r.code"
            :data-test="`leave-reference-row-${r.code}`"
          >
            <td class="py-3">
              <div class="d-flex align-center gap-2 flex-wrap">
                <span class="font-weight-medium text-high-emphasis">{{ r.name }}</span>
                <VChip
                  size="x-small"
                  label
                  variant="tonal"
                  :color="r.kind === 'removed' ? 'warning' : 'primary'"
                >
                  {{ t(`leaveReference.kind.${r.kind}`) }}
                </VChip>
              </div>
              <ul
                v-if="r.changes.length"
                class="text-body-2 mt-1 ps-4"
              >
                <li
                  v-for="c in r.changes"
                  :key="c.field"
                >
                  {{ label(c.field) }} : {{ val(c.current) }} → <strong>{{ val(c.proposed) }}</strong>
                  <span
                    v-if="c.consequence"
                    class="text-warning"
                  > · {{ t('leaveReference.consequence') }}</span>
                </li>
              </ul>
              <div
                v-if="r.kind === 'removed' && !r.can_adopt"
                class="text-body-2 text-medium-emphasis mt-1"
              >
                {{ t('leaveReference.removedKept') }}
              </div>
            </td>
            <td class="text-end text-no-wrap">
              <VBtn
                v-if="r.can_adopt"
                size="small"
                color="primary"
                class="me-2"
                :loading="busy === `${r.code}-adopt`"
                :data-test="`leave-reference-adopt-${r.code}`"
                @click="decide(r, 'adopt')"
              >
                {{ t(`leaveReference.adopt.${r.kind}`) }}
              </VBtn>
              <VBtn
                size="small"
                variant="tonal"
                :loading="busy === `${r.code}-keep`"
                :data-test="`leave-reference-keep-${r.code}`"
                @click="decide(r, 'keep')"
              >
                {{ t('leaveReference.keep') }}
              </VBtn>
            </td>
          </tr>
        </tbody>
      </VTable>
    </VCardText>
  </VCard>
</template>
