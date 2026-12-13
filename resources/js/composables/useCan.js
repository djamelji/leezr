// ADR-433: RBAC frontend composable — wraps auth store permissions
import { useAuthStore } from '@/core/stores/auth'
import { useModuleStore } from '@/core/stores/module'
import { useRoute, useRouter } from 'vue-router'
import { isHistoryReadOnly } from '@/composables/useModuleHistory'

/**
 * Composable for permission checking in company context.
 *
 * @example
 * const { can, canAny, canAll, isOwner, isAdmin } = useCan()
 * if (can('roles.manage')) { ... }
 * if (canAny(['roles.view', 'settings.view'])) { ... }
 */
export function useCan() {
  const auth = useAuthStore()
  const moduleStore = useModuleStore()

  /** Check a single permission */
  const can = permission => auth.hasPermission(permission)

  /** P3-b — a write : the permission, and not on an archived module's read-only history */
  const route = useRoute()
  const canWrite = permission => can(permission) && !isHistoryReadOnly(route)

  /** Check ALL permissions are granted */
  const canAll = permissions => permissions.every(p => auth.hasPermission(p))

  /** Check ANY permission is granted */
  const canAny = permissions => permissions.some(p => auth.hasPermission(p))

  /** Check if a module is active for the current company */
  const canModule = key => moduleStore.isActive(key)

  /** Current user is owner of current company */
  const isOwner = computed(() => auth.isOwner)

  /** Current user has administrative role (owner or admin archetype) */
  const isAdmin = computed(() => auth.isAdministrative)

  // ADR-919 — a link is shown only if its target would open : the SAME rules as the router guard (guards.js : module,
  // permission, anyPermission, structure surface). No new rule, no page shown then refused (no unexpected 403).
  const router = useRouter()

  const canOpen = to => {
    let meta
    try { meta = router.resolve(to).meta || {} }
    catch { return false }
    if (meta.module && !auth.isCompanySuspended && !moduleStore.isActive(meta.module)
      && !(meta.moduleHistory && moduleStore.isHistoryReadable(meta.module))) return false // P3-b : same exception as the router
    if (meta.permission && !auth.hasPermission(meta.permission)) return false
    if (Array.isArray(meta.anyPermission) && !meta.anyPermission.some(p => auth.hasPermission(p))) return false

    return !(meta.surface === 'structure' && auth.roleLevel === 'operational')
  }

  return { can, canWrite, canAll, canAny, canModule, canOpen, isOwner, isAdmin }
}
