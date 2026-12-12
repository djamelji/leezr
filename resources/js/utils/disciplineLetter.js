import { formatDate } from '@/utils/datetime'

/**
 * ADR-970.2 — the communication state of a disciplinary letter, as the API states it (`communication` on a generated
 * document ; null when the document is not a disciplinary letter). `communicated_on` is a CALENDAR date (YYYY-MM-DD) :
 * formatted as that day, never shifted by a time zone.
 *
 * @returns {null|{ color: string, label: string, title: string }}
 */
export function letterCommunication(communication, t) {
  if (!communication) return null
  const k = 'workforceDocuments.letterCommunication'
  const purpose = communication.purpose ? t(`${k}.purpose.${communication.purpose}`) : null

  if (communication.state === 'internal_draft')
    return { color: 'warning', label: t(`${k}.internalDraft`), title: t(`${k}.hint`) }

  const label = communication.communicated_on
    ? t(`${k}.communicated`, { date: formatDate(`${communication.communicated_on}T12:00:00Z`, { timeZone: 'UTC' }) })
    : t(`${k}.communicatedUndated`)

  return { color: 'info', label, title: purpose ? `${purpose} — ${label}` : label }
}
