// ADR-962.8 (H3) — the « submit my timesheet » button asks the SAME right as the server route (it asked time_manage :
// the employee never saw it, a manager without the right saw a button answering 403).
import { test } from 'node:test'
import assert from 'node:assert/strict'
import fs from 'node:fs'

test('timesheet submit : list button and route share workforce.timesheet_submit', () => {
  const routes = fs.readFileSync('routes/company.php', 'utf8')
  assert.match(routes, /timesheets\/\{id\}\/submit'.*\$perm\('workforce\.timesheet_submit'\)/)
  const page = fs.readFileSync('resources/js/pages/company/workforce/time/[[tab]].vue', 'utf8')
  const block = page.slice(page.indexOf("v-if=\"item.status === 'draft'\""), page.indexOf('handleTsSubmit(item.id)'))
  assert.match(block, /v-can="'workforce\.timesheet_submit'"/)
})
