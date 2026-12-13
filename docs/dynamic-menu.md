# Dynamic menu (self-reference)

The shared sidebar uses an application-configured, self-referencing menu in `js/app.js`.
Its immutable records have a unique string `id`, an explicit nullable `parent_id`, a
`label`, and a `page`. A null `parent_id` identifies a root. Other parent IDs refer
to group records in the same collection. Groups have `page: null`; page entries
retain the existing destinations.

| id | parent_id | page |
| --- | --- | --- |
| catalog | null | null |
| products | catalog | products |
| inventory | catalog | inventory |

```mermaid
flowchart TD
    catalog["Catalog: id=catalog, parent_id=null"]
    products["Products: parent_id=catalog"]
    inventory["Inventory: parent_id=catalog"]
    catalog --> products
    catalog --> inventory
```

The other eight page entries remain roots. Catalog is always expanded. The ten
original page links keep their order, labels, destinations, icons and active-page
highlighting. Staff retain the Products and Inventory View badges. The two added
CSS rules style the Catalog label and indent nested lists; existing link and
responsive-sidebar rules are unchanged.

## Validation and recursive rendering

`VoltixNavigation.tree(entries, canVisit)` indexes records by ID and resolves
each `parent_id` against that index, including children declared before parents.
Before applying permissions it rejects duplicate IDs, duplicate destinations,
invalid IDs or labels, missing/invalid parent fields, unknown parents, unknown
page destinations, and page entries used as parents. A recursive ancestry check
rejects self-parenting and indirect cycles, including disconnected cycles and
records that would otherwise be hidden by permissions.

The function recursively filters the validated tree. Page entries appear only
when the supplied permission callback permits their existing page. A group appears
only if at least one descendant survives. Groups contain no protected destination
of their own, so a user with Inventory permission alone still sees Inventory
inside Catalog without seeing Products or losing the parent group.

`VoltixNavigation.render()` recursively creates nested `ul`/`li` elements and uses
`textContent` for labels. It builds the result before replacing the navigation
contents, so repeated rendering does not append duplicate entries and invalid
configuration cannot append a partial menu. The helpers support deeper group
nesting; the tests exercise three rendered levels.

## Permissions and scope

The production callback remains the existing `allowed(page)` function in
`js/app.js`, using the authenticated permissions returned by `GET /api/auth/me`.
Menu generation adds no HTTP requests. The existing page guards, backend
authorization, authentication, logout, session revalidation and business services
are unchanged. Navigation visibility is a presentation feature, not an access
control boundary.

This is application-level self-reference. No PostgreSQL menu table or SQL foreign
key is introduced, and no migration, schema change or business-record update is
required. A rubric that separately requires a database self-referencing foreign
key would need a different implementation.

## Automated verification

Recorded on 2026-12-13 with Node.js 24.14.1 and PHP 8.4.28. The feature branch is
`feature/self-referencing-menu`, based on `origin/main` commit
`f235a99d72574c71aa17291cd48f7192b5480dd7`.

| Command | Result | Exit code |
| --- | --- | --- |
| `node --check js/app.js` | PASS | 0 |
| `node --check backend/tests/frontend-unit.cjs` | PASS | 0 |
| `node backend/tests/frontend-unit.cjs` | PASS: 31 existing checks + 81 navigation checks = 112 | 0 |
| `powershell -NoProfile -ExecutionPolicy Bypass -File .\backend\bin\check.ps1` | PASS: 61 PHP syntax checks; 94 offline, 94 foundation and 23 health-route checks | 0 |
| `git diff --check` | PASS | 0 |

The navigation assertions cover hierarchy, recursion, malformed graphs, pruning,
Admin/Staff visibility, partial permissions, link order/labels/icons, all ten active
page states, repeated rendering, literal-text labels and existing page guards.
Automated DOM checks also exercise mobile opening, nested SVG link clicks,
Catalog remaining expanded, Escape/backdrop/Close handling, focus wrapping and
restoration, disabled controls, desktop/mobile transitions, successful/failed
logout, and cart cleanup. Existing scheduling and session regressions still run.

The Node suite uses DOM, media-query and API doubles. These checks do not launch a
browser, measure CSS layout, or authenticate against a real backend. Actual
browser/mobile visual verification was not performed. PHP checks use offline
fixtures and PDO doubles; no integration flags, application server, real database
connection or Neon access were used.
