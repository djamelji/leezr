/**
 * ADR-967.8 (LC-1.2) — keep a device screen on while an application is shown, with the native Screen Wake Lock API
 * only (no hidden video, no silent audio, no workaround of the system's choices).
 *
 * - Held only while `active` is true (the device shell passes : leader tab + application shown + visible).
 * - The browser releases the lock whenever the page is hidden : it is taken again when the page comes back.
 * - The system may release it or refuse it (battery saver, policy) : the state says so ; a calm retry follows
 *   (every 60 s while it is wanted), and `request()` can be called from a user gesture (a tap) — some browsers only
 *   grant the lock after one.
 * - `state` : 'unsupported' | 'idle' | 'active' | 'released' | 'denied' — what is really true, shown discreetly.
 */
export function useScreenWakeLock(active) {
  const supported = typeof navigator !== 'undefined' && 'wakeLock' in navigator
  const state = ref(supported ? 'idle' : 'unsupported')
  let sentinel = null
  let retry = null

  const wanted = () => !!active.value && document.visibilityState === 'visible'

  const scheduleRetry = () => {
    clearTimeout(retry)
    if (wanted())
      retry = setTimeout(request, 60000)
  }

  const request = async () => {
    if (!supported || sentinel || !wanted())
      return
    try {
      sentinel = await navigator.wakeLock.request('screen')
      state.value = 'active'
      sentinel.addEventListener('release', () => {
        sentinel = null
        // released by us (not wanted any more) → idle ; by the system while still wanted → say it, retry calmly
        state.value = wanted() ? 'released' : 'idle'
        if (wanted())
          scheduleRetry()
      })
    }
    catch {
      sentinel = null
      state.value = 'denied' // NotAllowedError : battery saver, policy, or a gesture is needed first
      scheduleRetry()
    }
  }

  const release = async () => {
    clearTimeout(retry)

    const s = sentinel

    sentinel = null
    if (supported && state.value !== 'unsupported')
      state.value = 'idle'
    await s?.release().catch(() => {})
  }

  const onVisibility = () => {
    if (document.visibilityState === 'visible' && active.value)
      request()
  }

  watch(() => !!active.value, on => (on ? request() : release()), { immediate: true })

  onMounted(() => document.addEventListener('visibilitychange', onVisibility))
  onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', onVisibility)
    release()
  })

  return { state, request, release, supported }
}
