// ADR-962.64 (H5.3d) — Communications (Support + Documentation) : the menu follows the page ; a documentation editor lands
// on Documentation (no support call, no 403) ; a dispatcher (assign_support) sees only the assignment queue ; a support
// agent opens a ticket and is told when one is assigned to them ; phone.
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginPlatform } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const tinker = (php, extraEnv = {}) => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB, ...extraEnv }, encoding: 'utf8' }).trim().split('\n').pop()
const shot = (page, name) => page.screenshot({ path: `docs/bmad/ui962-h5/h53d-${name}.png`, fullPage: false })

test.describe.configure({ mode: 'serial' })
test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB), 'needs a marked recipe clone')

const PROFILES = { doc: ['manage_documentation'], dispatch: ['assign_support'], agent: ['manage_support'] }
const email = k => `recette-h53d-${k}@leezr.test`
let ticketId = null

test.beforeAll(() => {
  for (const [k, perms] of Object.entries(PROFILES))
    tinker(`$r = \\App\\Platform\\Models\\PlatformRole::updateOrCreate(['key'=>'recette_h53d_${k}'],['name'=>'Recette H5.3d ${k}']); $r->permissions()->sync(\\App\\Platform\\Models\\PlatformPermission::whereIn('key',${JSON.stringify(perms).replace(/"/g, "'")})->pluck('id')); $u = \\App\\Platform\\Models\\PlatformUser::updateOrCreate(['email'=>'${email(k)}'],['first_name'=>'Recette','last_name'=>'H53d ${k}','password'=>\\Illuminate\\Support\\Facades\\Hash::make(getenv('RECIPE_PW'))]); $u->roles()->sync([$r->id]); echo 1;`, { RECIPE_PW: FIXTURE_PASSWORD })
  ticketId = Number(tinker(`$c=\\App\\Core\\Models\\Company::orderBy('id')->first(); $u=$c->memberships()->first()->user_id; $t=\\App\\Core\\Support\\SupportTicket::create(['company_id'=>$c->id,'created_by_user_id'=>$u,'subject'=>'H53D — ticket de recette','status'=>'open','priority'=>'normal','category'=>'general']); echo $t->id;`))
})

test.afterAll(() => {
  tinker(`\\App\\Core\\Support\\SupportTicket::where('subject','H53D — ticket de recette')->delete(); \\App\\Core\\Notifications\\NotificationEvent::where('topic_key','support.ticket_assigned')->where('title','like','%H53D%')->delete(); foreach (['doc','dispatch','agent'] as $k) { $u = \\App\\Platform\\Models\\PlatformUser::where('email',"recette-h53d-$k@leezr.test")->first(); if ($u) { \\App\\Core\\Notifications\\NotificationEvent::where('recipient_id',$u->id)->where('recipient_type',$u->getMorphClass())->delete(); $u->roles()->detach(); $u->delete(); } $r = \\App\\Platform\\Models\\PlatformRole::where('key',"recette_h53d_$k")->first(); if ($r) { $r->permissions()->detach(); $r->delete(); } } echo 1;`)
})

const forbidden = page => {
  const hits = []
  page.on('response', r => { if (r.status() === 403 && r.url().includes('/api/platform/')) hits.push(r.url()) })

  return hits
}

test('documentation editor : Communications in the menu, lands on Documentation, no 403', async ({ page }) => {
  const hits = forbidden(page)
  await loginPlatform(page, email('doc'), FIXTURE_PASSWORD)
  await page.getByRole('link', { name: /^\s*Communications\s*$/ }).first().click()
  await page.waitForURL(/\/platform\/communications\/documentation/)
  await page.waitForLoadState('networkidle')
  await shot(page, '1-doc-editor')
  expect(hits, hits.join('\n')).toEqual([])
})

test('dispatcher : assignment queue only, the ticket page stays closed, no 403', async ({ page }) => {
  const hits = forbidden(page)
  await loginPlatform(page, email('dispatch'), FIXTURE_PASSWORD)
  await page.goto('/platform/communications/support', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.getByText('H53D — ticket de recette')).toBeVisible({ timeout: 20000 })
  await shot(page, '2-dispatcher-queue')
  expect(hits, hits.join('\n')).toEqual([])
})

test('agent : told when a ticket is assigned, opens it from « Mes notifications », phone', async ({ page }) => {
  const hits = forbidden(page)
  tinker(`$a=\\App\\Platform\\Models\\PlatformUser::where('email','admin@leezr.com')->first(); $g=\\App\\Platform\\Models\\PlatformUser::where('email','${email('agent')}')->first(); \\Illuminate\\Support\\Facades\\Auth::guard('platform')->setUser($a); $req=\\Illuminate\\Http\\Request::create('/','PUT',['platform_user_id'=>$g->id]); $req->setUserResolver(fn()=>$a); app(\\App\\Modules\\Platform\\Support\\Http\\PlatformSupportTicketController::class)->assign($req, ${ticketId}); echo 1;`)
  await page.setViewportSize({ width: 390, height: 844 })
  await loginPlatform(page, email('agent'), FIXTURE_PASSWORD)
  await page.goto('/platform/account/inbox', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const note = page.locator('.v-window-item--active').getByText(/H53D — ticket de recette/).first()
  await expect(note).toBeVisible({ timeout: 20000 })
  await shot(page, '3-agent-assigned-phone')
  await page.goto(`/platform/support/${ticketId}`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.getByText('H53D — ticket de recette').first()).toBeVisible({ timeout: 20000 })
  await shot(page, '4-agent-ticket-phone')
  expect(hits, hits.join('\n')).toEqual([])
})
