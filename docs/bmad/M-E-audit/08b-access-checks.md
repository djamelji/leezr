# M-E.2: access checks (partial-rights profiles, ADR-418 « zero 403 on normal journeys »)

- Environment: recipe clone `leezr_recipe_md1`, code at `8d0c29e1`.
- Characterisation test: `tests/e2e/me2-access-characterization.spec.js`, which records what happens and asserts no
  target behaviour.

## A-01: historic member address and the person file (inventory signal 4)

**Fact, browser** (profile `manager@leezr.test`: `workforce.view` yes, `members.view` no; Playwright run on the clone):

| Visited | Landed on | Result |
|---|---|---|
| `/company/people` | `/company/people` | OK |
| `/company/people/m-3` (person file) | same | OK |
| `/company/members/3` (historic address of the same person) | `/company/403` | **403** |
| `/company/members/1` | `/company/403` | **403** |

**Cause.** The two guards differ:
- `company/members/[id].vue:2`: `surface: 'structure'` plus `permission: 'members.view'`;
- the person file `company/people/[personRef]/[[tab]].vue:5`: `anyPermission: ['members.view', 'workforce.view']`.

The historic address therefore refuses a profile that the file it redirects to would accept.

**Exposure (measured):**
- No backend code builds that address (grep of `app/**`: comments only).
- The clone's 1,355 notifications have 0 links to it (`notification_events.link`).
- The only in-app link (`company/people/_MemberHealth.vue:64`) is shown only with `members.view`
  (`_PeopleSpace.vue:155`), so to profiles that pass.
- The inventory's estimate of « ~17 backend links » is **not confirmed**.
- Remaining exposure: old bookmarks or shared URLs.

**Priority:** P3. **Recommendation:** align the historic address guard with the person file (`anyPermission`), or let
the server resolution decide, as the page comment already intends (ADR-962.26).

## A-02: Platform referentials redirect (inventory signal 5a)

**Fact, code.**
- `platform/workforce/referentials/index.vue:5-16` admits `view_workforce_referentials`, `view_markets`,
  `manage_markets`, `publish_market_rules` and `review_market_rules_legal`.
- It then `router.replace`s to `platform-catalog-tab` (`jobdomains`).
- `platform/catalog/[tab].vue:17` admits none of the first four.
- So a markets-only operator who follows the old referentials link lands on a 403.

**Exposure:** latent. No operator on the clone holds such a profile (all hold `view_jobdomains` or nothing relevant).

**Priority:** P3. **Recommendation:** the stub redirects by permission (markets operators → Markets), or the catalogue
admits the profiles the stub admits.

## A-03: catalogue presets tab and the organisation editor (inventory signal 5b)

**Fact, code.**
- The presets tab is open to `presets.view` (`platform/catalog/[tab].vue:32`).
- Its link « Organisation editor » goes to `/platform/organization-presets` (`_CatalogPresets.vue:177-182`).
- That page requires `manage_jobdomains` or `view_jobdomains` (`organization-presets/index.vue:9`).
- A `presets.view`-only operator sees a link that leads to a 403.

**Exposure:** latent (no such operator on the clone). **Priority:** P3. **Recommendation:** show the link only with
the target's permission, or admit `presets.view` read-only there.

## Summary

No P0 and no P1 in access checks so far. The three cases are guard mismatches between a page and the page it
leads to. They are reachable only by profiles that are rare today, and none of them exposes data: the API stays the
authority. The ADR-418 recommendation is one rule for M-F: a redirect or link never targets a page whose guard is
narrower than the source's.
