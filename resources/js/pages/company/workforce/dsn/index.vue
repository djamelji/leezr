<script setup>
// ADR-962.35 (C-045 → C-055) — the DSN has ONE address : Paie › Déclarations. This former address resolves there (query
// kept). Rights unchanged : every DSN data endpoint requires `workforce.payroll_export` (ANO-014) ; a preparer without
// export only ever saw the gateway banner here — the periods page carries the same one-line payroll warning.
import { useCan } from '@/composables/useCan'

definePage({ meta: { module: 'workforce_payroll', moduleHistory: true, permission: 'workforce.payroll_prepare' } })

const route = useRoute()
const router = useRouter()
const { can } = useCan()

router.replace({ name: 'company-workforce-payroll', params: { tab: can('workforce.payroll_export') ? 'declarations' : undefined }, query: route.query })
</script>

<template>
  <div />
</template>
