/**
 * ADR-966.26 — after signing in, a person lands where they may work, never on a refusal page.
 *
 * The destination restored after login (a deep link remembered when the session ended — possibly by ANOTHER account of
 * the same browser tab) is attempted once. If any guard refuses it (permission, module, structure surface), the person
 * lands on the common home instead (`/home`, ADR-818 : every member has one — personal space, team, documents… as
 * their rights allow). A refusal met by ordinary navigation keeps its explicit page : only the restored landing is
 * redirected. The server stays the authority ; nothing is opened.
 */
const KEY = 'auth_redirect_restored'
export const HOME = '/home'

/** remember which path was restored by the login, for the guard of the first navigation */
export function markRestored(path, storage = globalThis.sessionStorage) {
  try { storage?.setItem(KEY, path) }
  catch { /* storage unavailable : the refusal page stays the fallback */ }
}

/** the restored path, consumed : it applies to the first guarded navigation only */
export function takeRestored(storage = globalThis.sessionStorage) {
  try {
    const path = storage?.getItem(KEY) ?? null

    storage?.removeItem(KEY)

    return path
  }
  catch {
    return null
  }
}

/** what a guard returns when it refuses `toFullPath` : the home for the restored landing, the refusal otherwise */
export function refusalFor(toFullPath, refusal, restored) {
  return restored !== null && restored !== undefined && restored === toFullPath && toFullPath !== HOME ? { path: HOME } : refusal
}
