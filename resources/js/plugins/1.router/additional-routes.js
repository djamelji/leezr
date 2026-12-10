// ADR-864 — the former HR list filters understood by Personnes (q, status, dept, role, manager, contract)
const PEOPLE_FILTERS = ['q', 'status', 'dept', 'role', 'manager', 'contract']

const keepPeopleFilters = query => Object.fromEntries(
  PEOPLE_FILTERS.filter(k => query[k] != null && query[k] !== '').map(k => [k, query[k]]),
)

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
  { path: '/platform/settings/billing', redirect: '/platform/billing/settings' }, // ADR-962.46 : billing settings moved to Facturation › Configuration
  { path: '/platform/markets', redirect: '/platform/settings/markets' }, // ADR-962.63 : Markets back in Paramètres (the ADR-962.62 address kept)
  { path: '/platform/messaging/notifications', redirect: '/platform/account/inbox' }, // ADR-962.61 : « Mes notifications » in Mon compte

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
  { path: '/company/catalogs', redirect: '/company/catalogs/fields' }, // ADR-962.66 (S4) : the hub opens the fields tab

  // ADR-962 (H1) — legacy addresses whose page only redirected (C-005, C-019, C-025, C-028, C-040, C-041, C-043,
  // C-047, C-050, C-062, C-065 / E-007) : the stub files are gone, the address stays valid (links, bookmarks,
  // emails already sent) and lands in ONE hop on the canonical page, which applies its own module / permission guard.
  {
    path: '/company/billing',
    redirect: to => {
      const { tab, ...query } = to.query

      return { name: 'company-billing-tab', params: { tab: typeof tab === 'string' && tab ? tab : 'overview' }, query, hash: to.hash }
    },
  },
  { path: '/company/plan', redirect: to => ({ name: 'company-billing-tab', params: { tab: 'plan' }, query: to.query }) },
  { path: '/company/members', redirect: '/company/people' },
  { path: '/company/people/hr', redirect: to => ({ name: 'company-people', query: keepPeopleFilters(to.query) }) },
  { path: '/company/workforce/employees', redirect: to => ({ name: 'company-people', query: keepPeopleFilters(to.query) }) },
  { path: '/company/workforce/configuration', redirect: '/company/workforce/settings/worktime' },
  { path: '/company/workforce/contract/templates', redirect: '/company/documents/templates' },
  {
    // name kept : declared by the workforce_documents module manifest (absorbed into the Documents space)
    path: '/company/workforce/documents',
    name: 'company-workforce-documents',
    redirect: to => ({ path: `/company/documents/${['templates', 'signatures'].includes(to.query.tab) ? to.query.tab : 'people'}` }),
  },
  {
    path: '/company/workforce/signature',
    redirect: to => ({ path: '/company/documents/signatures', query: to.query.status ? { status: to.query.status } : {} }),
  },
  { path: '/company/workforce', redirect: '/home' },
  { path: '/dashboard', redirect: '/home' },
  { path: '/account-settings', redirect: '/account-settings/account' },
  { path: '/profile', redirect: '/account-settings/account' },
]

// 👉 Routes
export const routes = []
