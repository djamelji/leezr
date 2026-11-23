<script setup>
// ADR-868 — explains a concurrent change in plain words and lets the user choose; nothing was overwritten.
// rows: [{ key, label, theirs, mine }] ; emits 'resolve' with 'theirs' | 'mine' | 'cancel'.
const props = defineProps({
  modelValue: { type: Boolean, default: false },
  who: { type: String, default: '' },
  at: { type: String, default: '' },
  rows: { type: Array, default: () => [] },
  allowMine: { type: Boolean, default: true },
})

const emit = defineEmits(['update:modelValue', 'resolve'])
const { t } = useI18n()
const choice = ref('theirs')

watch(() => props.modelValue, v => { if (v) choice.value = 'theirs' })

const confirm = () => {
  emit('resolve', choice.value)
  emit('update:modelValue', false)
}
</script>

<template>
  <VDialog
    :model-value="modelValue"
    max-width="620"
    @update:model-value="v => emit('update:modelValue', v)"
  >
    <VCard data-test="conflict-resolver">
      <VCardItem>
        <template #prepend>
          <VAvatar
            color="warning"
            variant="tonal"
            rounded="lg"
          >
            <VIcon icon="tabler-git-merge" />
          </VAvatar>
        </template>
        <VCardTitle>{{ t('live.conflict.title') }}</VCardTitle>
        <VCardSubtitle>{{ who ? t('live.conflict.by', { who, at }) : t('live.conflict.someone') }} · {{ t('live.conflict.nothingLost') }}</VCardSubtitle>
      </VCardItem>
      <VCardText>
        <VTable
          v-if="rows.length"
          density="compact"
        >
          <thead>
            <tr>
              <th />
              <th>{{ t('live.conflict.theirs') }}</th>
              <th>{{ t('live.conflict.mine') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="r in rows"
              :key="r.key"
            >
              <td>{{ r.label }}</td>
              <td><strong>{{ r.theirs ?? '—' }}</strong></td>
              <td><strong>{{ r.mine ?? '—' }}</strong></td>
            </tr>
          </tbody>
        </VTable>
        <VRadioGroup
          v-model="choice"
          class="mt-3"
        >
          <VRadio
            value="theirs"
            :label="t('live.conflict.keepTheirs')"
          />
          <VRadio
            v-if="allowMine"
            value="mine"
            :label="t('live.conflict.keepMine')"
          />
          <VRadio
            value="cancel"
            :label="t('live.conflict.cancelMine')"
          />
        </VRadioGroup>
      </VCardText>
      <VCardActions>
        <VSpacer />
        <VBtn
          color="primary"
          data-test="conflict-confirm"
          @click="confirm"
        >
          {{ t('common.confirm') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
