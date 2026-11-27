// ADR-914.2 — identity of the front build a recipe runs on.
// The ADR-914 audit served a public/build older than the reference commit : the server code was current (PHP reads
// the working tree) but the interface was not. A recipe now refuses to start unless :
//   1. the local build is FRESH : public/build/manifest.json is newer than the last commit touching the front sources
//      AND newer than every uncommitted change of those sources ;
//   2. (Playwright global setup) the build SERVED by the recipe server is that same build (manifest SHA-256 equal).
// CLI : node scripts/recipe/build-identity.mjs            → prints the identity, exit 1 if the build is stale
//       node scripts/recipe/build-identity.mjs <base URL> → also compares the served manifest, exit 1 on mismatch
import { createHash } from 'node:crypto'
import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'

const REPO = path.resolve(new URL('../..', import.meta.url).pathname)
const MANIFEST = path.join(REPO, 'public/build/manifest.json')

// sources compiled into public/build (generated declaration files at the root are not part of the bundle)
export const FRONT_PATHS = ['resources/js', 'resources/styles', 'resources/ui', 'resources/images', 'vite.config.js', 'package.json', 'pnpm-lock.yaml', 'themeConfig.js']

const git = (...args) => execFileSync('git', args, { cwd: REPO, encoding: 'utf8' }).trim()
const sha = buf => createHash('sha256').update(buf).digest('hex')

export function localBuildIdentity() {
  if (!fs.existsSync(MANIFEST))
    return { ok: false, reason: 'no front build (public/build/manifest.json missing) — run pnpm build' }
  const builtAt = Math.floor(fs.statSync(MANIFEST).mtimeMs / 1000)
  const existing = FRONT_PATHS.filter(p => fs.existsSync(path.join(REPO, p)))
  const lastCommit = Number(git('log', '-1', '--format=%ct', '--', ...existing) || 0)

  const dirty = git('status', '--porcelain', '--', ...existing).split('\n').filter(Boolean)
    .map(l => l.slice(3).replace(/^"|"$/g, '').split(' -> ').pop())
    .filter(f => fs.existsSync(path.join(REPO, f)))
    .map(f => ({ file: f, mtime: Math.floor(fs.statSync(path.join(REPO, f)).mtimeMs / 1000) }))

  const newestDirty = dirty.reduce((a, d) => (d.mtime > a.mtime ? d : a), { file: null, mtime: 0 })

  const identity = {
    manifestSha256: sha(fs.readFileSync(MANIFEST)),
    builtAt: new Date(builtAt * 1000).toISOString(),
    head: git('rev-parse', '--short', 'HEAD'),
    lastFrontCommitAt: lastCommit ? new Date(lastCommit * 1000).toISOString() : null,
    uncommittedFrontFiles: dirty.length,
  }

  if (lastCommit > builtAt)
    return { ok: false, identity, reason: `stale front build : built ${identity.builtAt}, front last committed ${identity.lastFrontCommitAt} — run pnpm build` }
  if (newestDirty.mtime > builtAt)
    return { ok: false, identity, reason: `stale front build : ${newestDirty.file} changed after the build — run pnpm build` }

  return { ok: true, identity }
}

export async function servedManifestSha(baseURL) {
  const res = await fetch(new URL('/build/manifest.json', baseURL))
  if (!res.ok)
    throw new Error(`served manifest not readable (${res.status})`)

  return sha(Buffer.from(await res.arrayBuffer()))
}

if (import.meta.url === `file://${process.argv[1]}`) {
  const local = localBuildIdentity()

  console.log(`build identity : ${JSON.stringify(local.identity ?? {})}`)
  if (!local.ok) { console.error(`REFUSED : ${local.reason}`); process.exit(1) }
  if (process.argv[2]) {
    const served = await servedManifestSha(process.argv[2]).catch(e => { console.error(`REFUSED : ${e.message}`); process.exit(1) })
    if (served !== local.identity.manifestSha256) { console.error(`REFUSED : ${process.argv[2]} serves another build (${served.slice(0, 12)} ≠ ${local.identity.manifestSha256.slice(0, 12)})`); process.exit(1) }
    console.log(`served build = local build (${served.slice(0, 12)})`)
  }
}
