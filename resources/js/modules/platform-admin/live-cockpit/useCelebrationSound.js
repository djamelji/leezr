// ADR-967.12 (Mission 2, LC-4) — the celebration sound of a screen. Off by default ; a short chime synthesised with
// the Web Audio API (no audio file, nothing hidden, nothing looping). Browsers forbid sound before a user gesture
// (autoplay policy) : the state says the truth — 'off' | 'locked' (a tap is needed) | 'ready' — and the screen offers
// ONE discreet button while locked. Never played for a fact recovered by a resynchronisation (the caller only plays
// for a fact the live layer marked `celebrate`).
export function useCelebrationSound(wanted) {
  const Ctx = typeof window !== 'undefined' ? (window.AudioContext || window.webkitAudioContext) : null
  const state = ref('off')
  let ctx = null

  const sync = () => {
    if (!wanted.value || !Ctx) {
      state.value = 'off'

      return
    }
    if (!ctx)
      ctx = new Ctx()
    state.value = ctx.state === 'running' ? 'ready' : 'locked'
  }

  /** From a user gesture : the browser lets the audio start. */
  const unlock = async () => {
    if (!Ctx || !wanted.value)
      return
    if (!ctx)
      ctx = new Ctx()
    try {
      await ctx.resume()
    }
    catch { /* still locked */ }
    sync()
  }

  const play = (volume = 60) => {
    if (state.value !== 'ready' || !ctx)
      return false
    const gain = ctx.createGain()
    const level = Math.max(0, Math.min(1, volume / 100)) * 0.25

    gain.connect(ctx.destination)
    gain.gain.setValueAtTime(0.0001, ctx.currentTime)
    gain.gain.exponentialRampToValueAtTime(level || 0.0001, ctx.currentTime + 0.02)
    gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + 1.2)
    ;[659.25, 987.77].forEach((f, i) => { // E5 then B5 : two soft notes
      const o = ctx.createOscillator()

      o.type = 'sine'
      o.frequency.setValueAtTime(f, ctx.currentTime + i * 0.12)
      o.connect(gain)
      o.start(ctx.currentTime + i * 0.12)
      o.stop(ctx.currentTime + 1.2)
    })

    return true
  }

  watch(wanted, sync, { immediate: true })
  onBeforeUnmount(() => { ctx?.close?.().catch(() => {}) })

  return { state, unlock, play }
}
