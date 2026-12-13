// ADR-946 — DEV recipe invitations (recipe company 5 only), through the NORMAL invitation e-mail (employees/{id}/access).
// Usage : node dev946-invite.mjs <scratchpad> prepare                       → read-only plan
//         node dev946-invite.mjs <scratchpad> send <employeeEmail> <managerEmail> → creates the manager role (no pay right),
//         hires « Marc R946 » and sends both invitations. Both addresses MUST already be in DEV MAIL_RECIPIENT_ALLOWLIST.
// No token is ever read : the recipient accepts from the e-mail and chooses the password himself.
import fs from 'node:fs'
import { pathToFileURL } from 'node:url'
const { default: pw } = await import(pathToFileURL((process.env.LEEZR_ROOT || process.cwd()) + '/node_modules/@playwright/test/index.js').href)
const [SP, MODE = 'prepare', EMP_MAIL, MGR_MAIL] = process.argv.slice(2)
const sec = Object.fromEntries(fs.readFileSync(`${SP}/recette934-dev.secret`, 'utf8').trim().split('\n').map(l => [l.slice(0, l.indexOf('=')), l.slice(l.indexOf('=') + 1)]))
const dom = e => (e ? '@' + e.split('@')[1] : '—')
const b = await pw.chromium.launch({ channel: 'chrome' }); const page = await (await b.newContext()).newPage()
await page.goto('https://dev.leezr.com/login', { waitUntil: 'networkidle' })
await page.fill('input[type="email"]', sec.email); await page.fill('input[type="password"]', sec.password); await page.keyboard.press('Enter')
await page.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 })
const cid = await page.evaluate(() => document.querySelector('#app').__vue_app__.config.globalProperties.$pinia._s.get('auth').currentCompanyId)
if (Number(cid) !== 5) { console.log('REFUSED : not the recipe company', cid); process.exit(1) }
const call = (m, p, body) => page.evaluate(async ([m, p, b]) => { const xs = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || ''); const x = await fetch(p, { method: m, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Company-Id': '5', 'X-XSRF-TOKEN': xs, 'Accept-Language': 'fr' }, credentials: 'include', body: b ? JSON.stringify(b) : undefined }); let j = null; try { j = await x.json() } catch {} return { s: x.status, j } }, [m, p, body])
const KEYS = ['workforce.view', 'workforce.view_all', 'workforce.manage', 'members.view']
const perms = (await call('GET', '/api/company/permissions')).j.permissions
const ids = perms.filter(p => KEYS.includes(p.key)).map(p => p.id)
const payRights = perms.filter(p => /payroll|pay_|salary|settlement/.test(p.key)).map(p => p.key)
const roles = (await call('GET', '/api/company/roles')).j.roles
let role = roles.find(r => r.name === 'Manager sans paie (recette 946)')
const rita = await call('GET', '/api/workforce/employees/13/access')
console.log('plan :', JSON.stringify({ company: 5, managerRole: role ? `exists #${role.id}` : `to create with ${KEYS.join(', ')} (ids ${ids.join(',')})`, excludedPayRights: payRights,
  rita: { employee: 13, access: rita.s, state: rita.j?.status || rita.j?.state || rita.j }, manager: 'hire « Marc R946 » then invite' }))
if (MODE !== 'send') { await b.close(); process.exit(0) }
if (!EMP_MAIL || !MGR_MAIL || EMP_MAIL === MGR_MAIL) { console.log('two distinct addresses required'); process.exit(1) }
if (!role) {
  const r = await call('POST', '/api/company/roles', { name: 'Manager sans paie (recette 946)', is_administrative: false, permissions: ids })
  console.log('role', r.s); role = r.j?.role || r.j
}
const m = await call('POST', '/api/workforce/employees', { first_name: 'Marc', last_name: 'R946', hire_date: new Date().toISOString().slice(0, 10), email: MGR_MAIL })
console.log('manager employee', m.s, m.j?.id)
const i1 = await call('POST', '/api/workforce/employees/13/access', { email: EMP_MAIL })
console.log('invitation employee 13', i1.s, dom(EMP_MAIL), i1.s >= 300 ? JSON.stringify(i1.j).slice(0, 200) : '')
const i2 = await call('POST', `/api/workforce/employees/${m.j?.id}/access`, { email: MGR_MAIL, company_role_id: role?.id })
console.log('invitation manager', i2.s, dom(MGR_MAIL), i2.s >= 300 ? JSON.stringify(i2.j).slice(0, 200) : '')
await b.close()
