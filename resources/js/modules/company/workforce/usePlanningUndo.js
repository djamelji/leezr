// ADR-722 / ADR-891 (Lot 1) — undo / redo of the Planning, extracted from the page (behaviour unchanged).
// The UI stack is only an order ; the reversible state is authoritative on the SERVER (operation status).
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'

const UNDO_LIMIT = 50

/**
 * @param {object} o
 * @param {object} o.store                  planning store (undoOperation / redoOperation)
 * @param {Function} o.t                    i18n
 * @param {Function} o.toast                toast(message, tone)
 * @param {Function} o.refresh              reloads the week after an undo / redo
 * @param {Function} o.askOverstaffing      (serverPayload, retry(ack, reason)) — the page's overstaffing dialog
 * @param {import('vue').Ref} o.weekStart   the stack does not survive a week change
 */
export function usePlanningUndo({ store, t, toast, refresh, askOverstaffing, weekStart }) {
  const undoStack = ref([]) // [{ id, label }]
  const redoStack = ref([])
  const undoBusy = ref(false)
  const canUndo = computed(() => undoStack.value.length > 0)
  const canRedo = computed(() => redoStack.value.length > 0)
  const lastUndoLabel = computed(() => undoStack.value.at(-1)?.label || '')

  // Pushes a reversible operation returned by the server (operation_id). A new action empties the redo stack.
  const pushUndo = (res, label) => {
    const id = res?.operation_id
    if (!id) return
    undoStack.value.push({ id, label })
    if (undoStack.value.length > UNDO_LIMIT) undoStack.value.shift()
    redoStack.value = []
  }

  const runUndoRedo = async (mode, entry, ack = null, reason = null) => {
    undoBusy.value = true
    try {
      const res = mode === 'undo'
        ? await store.undoOperation(entry.id, { ack, reason })
        : await store.redoOperation(entry.id, { ack, reason })

      if (mode === 'undo') { undoStack.value.pop(); redoStack.value.push(entry) }
      else { redoStack.value.pop(); undoStack.value.push(entry) }
      toast(t(mode === 'undo' ? 'planning.undo.done' : 'planning.undo.redone'), 'success')
      await refresh()

      return res
    }
    catch (e) {
      const code = e?.data?.code || e?.response?._data?.code
      if (code === 'overstaffing_requires_confirmation') {
        askOverstaffing(e?.data || e?.response?._data, async (a, r) => { await runUndoRedo(mode, entry, a, r) })
      }
      else if (code === 'concurrent_change') {
        // Concurrent change by another user → refused, nothing overwritten ; resynchronise.
        toast(t('planning.undo.concurrent'), 'error')
        if (mode === 'undo') undoStack.value.pop() // no longer reliably undoable
        await refresh()
      }
      else {
        toast((e?.data?.message || e?.response?._data?.message) || t('planning.undo.failed'), 'error')
        if (mode === 'undo') undoStack.value.pop()
        await refresh()
      }
    }
    finally {
      undoBusy.value = false
    }
  }

  const doUndo = () => { if (canUndo.value && !undoBusy.value) runUndoRedo('undo', undoStack.value.at(-1)) }
  const doRedo = () => { if (canRedo.value && !undoBusy.value) runUndoRedo('redo', redoStack.value.at(-1)) }

  // Ctrl/Cmd+Z, Ctrl/Cmd+Shift+Z (outside input fields).
  const onUndoKeydown = e => {
    const tag = (e.target?.tagName || '').toLowerCase()
    if (['input', 'textarea', 'select'].includes(tag) || e.target?.isContentEditable) return
    if (!(e.ctrlKey || e.metaKey) || e.key.toLowerCase() !== 'z') return
    e.preventDefault()
    e.shiftKey ? doRedo() : doUndo()
  }

  onMounted(() => window.addEventListener('keydown', onUndoKeydown))
  onBeforeUnmount(() => window.removeEventListener('keydown', onUndoKeydown))

  // The stack does not survive a week change (operations target precise shifts ; data already persisted).
  watch(weekStart, () => { undoStack.value = []; redoStack.value = [] })

  return { undoStack, redoStack, undoBusy, canUndo, canRedo, lastUndoLabel, pushUndo, doUndo, doRedo }
}
