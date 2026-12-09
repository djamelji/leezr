// 👉 Redirects
export const redirects = [
  { path: '/platform/users', redirect: '/platform/access/users' },
  { path: '/platform/roles', redirect: '/platform/access/roles' },
  { path: '/platform/supervision/companies', redirect: '/platform/companies' },
  { path: '/platform/supervision/members', redirect: '/platform/companies' },
  { path: '/platform/company/users', redirect: '/platform/companies' },
  { path: '/platform/audit', redirect: '/platform/access/logs' },
  // ADR-962.2 — tabbed hubs reached without a tab (invoice back button, payment notification) land on their default tab, never a 404
  { path: '/platform/billing', redirect: '/platform/billing/overview' },
  { path: '/platform/settings', redirect: '/platform/settings/general' },

  // ADR-770 (M7 LOT 4) — chemins « nus » des espaces à onglets : sans onglet, ils tombaient sur la
  // page 404. Ils mènent à l'onglet par défaut (la page décide ensuite selon les capacités).
  // ADR-947 : the default section is « Aujourd'hui » ; the page falls back to the first section the person has.
  { path: '/company/my-space', redirect: '/company/my-space/today' },

  // ADR-947 — « Mon activité » merged into « Mon espace » : the old address (notifications, site QR code `?site=`,
  // global search `?action=request-leave`, bookmarks) lands on the EXACT section, query and hash kept.
  {
    path: '/company/workforce/me',
    name: 'company-workforce-me',
    redirect: to => {
      const hash = to.hash || ''

      const tab = (to.query.section === 'absences' || to.query.action === 'request-leave' || hash === '#me-leave') ? 'absences'
        : hash === '#me-documents' ? 'received'
          : hash === '#me-contract' ? 'overview'
            : 'today'

      return { path: `/company/my-space/${tab}`, query: to.query, hash }
    },
  },
  { path: '/company/documents', redirect: '/company/documents/todo' },
  { path: '/account-settings', redirect: '/account-settings/account' },
  { path: '/profile', redirect: '/account-settings/account' },
]

// 👉 Routes
export const routes = []
