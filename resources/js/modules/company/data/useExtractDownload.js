import { $api } from '@/utils/api'

// ADR-982 (P2-a) — the one way a Company page retrieves an archive (ADR-974.8) : a recent strong authentication (second
// factor when enabled, password otherwise), a one-time ticket bound to this session, then the browser's own native form
// POST — the archive never passes through JavaScript memory and the ticket never travels in a URL. A hidden frame only
// absorbs a late refusal page, whose reason is then stated. Shared by « Company data » ; the same calls as the closure tab.
export function useExtractDownload({ onMessage, onSettled }) {
  const { t } = useI18n()

  const stepUpOpen = ref(false)
  const stepUpFactor = ref('password')
  const stepUpSecret = ref('')
  const stepUpError = ref('')
  const steppingUp = ref(false)
  const downloading = ref(null)
  let pending = null // the action to resume once the identity is confirmed

  const REFUSALS = {
    'regeneration_required': 'regenerationRequired',
    'exposure_withdrawn': 'exposureWithdrawn',
    'owner_only': 'notYours',
    'archive_damaged': 'archiveDamaged',
    'volume_unavailable': 'archiveDamaged',
    'integrity_mismatch': 'archiveDamaged',
    'too_many_downloads': 'tooManyDownloads',
    'ticket_invalid': 'ticketInvalid',
    'storage_unavailable': 'storageUnavailable',
    'volume_missing': 'volumeMissing',
    'volume_unreadable': 'volumeUnreadable',
  }

  const refusal = (status, reason) => {
    const key = status === 410 || reason === 'expired' ? 'expired' : REFUSALS[reason]

    onMessage({ type: 'error', text: key ? t(`companyData.refusals.${key}`) : t('companyData.genericError') })
  }

  const submitTicket = ticket => {
    const frameName = 'leezr-extract-download'
    let frame = document.querySelector(`iframe[name="${frameName}"]`)
    if (!frame) {
      frame = document.createElement('iframe')
      frame.name = frameName
      frame.hidden = true
      frame.title = t('companyData.download')
      document.body.appendChild(frame)
    }

    // a file sent as an attachment loads no document in the frame ; a refusal does (same origin, JSON)
    frame.onload = () => {
      const doc = frame.contentDocument
      if (!doc || doc.location.href === 'about:blank')
        return
      let body = null
      try { body = JSON.parse(doc.body?.innerText || 'null') }
      catch { body = null }
      refusal(null, body?.reason ?? null)
      onSettled?.()
    }

    const form = document.createElement('form')

    form.method = 'POST'
    form.action = ticket.action
    form.target = frameName
    form.hidden = true
    for (const [name, value] of [['ticket', ticket.ticket], ['_token', ticket.csrf]]) {
      const input = document.createElement('input')

      input.type = 'hidden'
      input.name = name
      input.value = value
      form.appendChild(input)
    }
    document.body.appendChild(form)
    form.submit()
    form.remove()
  }

  /** asks the person to confirm their identity, then runs `resume` */
  const requireStepUp = async resume => {
    const status = await $api('/company/data-exports/step-up').catch(() => null)

    pending = resume
    stepUpFactor.value = status?.factor === 'totp' ? 'totp' : 'password'
    stepUpSecret.value = ''
    stepUpError.value = ''
    stepUpOpen.value = true
  }

  const download = async (extract, volume = null) => {
    downloading.value = `${extract.id}-${volume ?? ''}`
    try {
      const ticket = await $api(`/company/data-exports/${extract.id}/download-ticket`, {
        method: 'POST',
        body: volume === null ? {} : { volume: String(volume) },
        _silent403: true, // the page states the refusal's reason itself
      })

      submitTicket(ticket)
      onMessage({ type: 'success', text: t('companyData.downloadStarted') })
      setTimeout(() => onSettled?.(), 4000) // the count follows once the whole verified file is sent
    }
    catch (e) {
      const status = e?.status ?? e?.response?.status
      const reason = e?.data?.reason

      if (reason === 'step_up_required') {
        await requireStepUp(() => download(extract, volume))

        return
      }
      refusal(status, reason)
      onSettled?.()
    }
    finally { downloading.value = null }
  }

  const confirmStepUp = async () => {
    if (!stepUpSecret.value || steppingUp.value) // Enter on an empty field, or a second Enter while confirming
      return
    steppingUp.value = true
    stepUpError.value = ''
    try {
      await $api('/company/data-exports/step-up', {
        method: 'POST',
        body: stepUpFactor.value === 'totp' ? { code: stepUpSecret.value } : { password: stepUpSecret.value },
      })
      stepUpOpen.value = false
      stepUpSecret.value = ''

      const resume = pending

      pending = null
      if (resume)
        await resume()
    }
    catch (e) {
      const status = e?.status ?? e?.response?.status

      stepUpError.value = status === 429 ? t('companyData.stepUp.locked') : (Object.values(e?.data?.errors || {}).flat()[0] || e?.data?.message || t('companyData.genericError'))
    }
    finally { steppingUp.value = false }
  }

  return { stepUpOpen, stepUpFactor, stepUpSecret, stepUpError, steppingUp, downloading, download, requireStepUp, confirmStepUp }
}
