// ADR-929 — the trade's activities (NAF) : read, add / remove a code (the existing activity-codes write), observe again
// (the existing refresh, only where the official directory is enabled). Shared by the activities panel and the configurator.
import { $platformApi } from '@/utils/platformApi'
import { useAppToast } from '@/composables/useAppToast'

export function useJobdomainActivities(jobdomainId, market = 'FR') {
  const { t } = useI18n()
  const { toast } = useAppToast()
  const data = ref(null)
  const selected = ref(null)
  const busy = ref(false)

  const load = async () => {
    data.value = await $platformApi(`/jobdomains/${unref(jobdomainId)}/activities`, { query: { market_key: market } }).catch(() => null)
    if (!selected.value || !data.value?.codes?.some(c => c.code === selected.value))
      selected.value = data.value?.codes?.find(c => c.in_trade)?.code ?? data.value?.codes?.[0]?.code ?? null
  }

  const write = async codes => {
    busy.value = true
    try {
      await $platformApi(`/jobdomains/${unref(jobdomainId)}/conventions/activity-codes`, { method: 'PUT', body: { activity_codes: { [market]: codes } } })
      toast(t('jdActivities.saved'), 'success')
      await load()
    }
    catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
    finally { busy.value = false }
  }

  const tradeCodes = () => (data.value?.codes || []).filter(c => c.in_trade).map(c => c.code)
  const add = code => { selected.value = code; return write([...new Set([...tradeCodes(), code])]) }
  const remove = code => write(tradeCodes().filter(c => c !== code))
  const refresh = async () => {
    busy.value = true
    try {
      await $platformApi(`/jobdomains/${unref(jobdomainId)}/conventions/refresh`, { method: 'POST', body: { market_key: market } })
      toast(t('jdActivities.refreshed'), 'success')
      await load()
    }
    catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
    finally { busy.value = false }
  }

  return { data, selected, busy, load, add, remove, refresh }
}
