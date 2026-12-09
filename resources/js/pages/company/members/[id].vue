<script setup>
definePage({ meta: { module: 'core.members', surface: 'structure', permission: 'members.view' } })

import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'

// ADR-768 → ADR-962.26 (C-024 P6-B) : the historic member page is retired (parity proven, ADR-962.24/25).
// This ADDRESS is kept for good : the id is a MEMBERSHIP id, resolved by the server (never read as a User or
// Employee id) to the canonical person file. Query kept (old `?tab=` understood by the file) ; `legacy` dropped —
// it no longer opens anything else. The file applies its own server capabilities : never more than the file.
const route = useRoute()
const router = useRouter()
const { t } = useI18n()
const { toast } = useAppToast()

onMounted(async () => {
  try {
    const { person_ref: personRef } = await $api('/company/people/resolve', { query: { membership_id: route.params.id } })
    const { legacy, ...query } = route.query

    await router.replace({ path: `/company/people/${personRef}`, query })
  }
  catch {
    toast(t('members.failedToLoadProfile'), 'error')
    router.replace({ name: 'company-people' })
  }
})
</script>

<template>
  <div class="d-flex justify-center pa-12">
    <VProgressCircular indeterminate />
  </div>
</template>
