import { getI18n } from '@/plugins/i18n'

// ADR-962.37 — the list footer is translated (was a hard-coded English sentence on every paginated list)
export const paginationMeta = (options, total) => {
  const start = total === 0 ? 0 : (options.page - 1) * options.itemsPerPage + 1
  const end = Math.min(options.page * options.itemsPerPage, total)
  try {
    return getI18n().global.t('common.paginationMeta', { start, end, total })
  }
  catch {
    return `${start}–${end} / ${total}`
  }
}
