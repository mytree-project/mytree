# MyTree

MyTree is the primary web application for the MyTree genealogical research system.

This repository is intentionally at a very early `0.0.x` stage. Database schema, application contracts and deployment details may change without backward compatibility.

## Current scope

The current implemented baseline contains:

- Laravel 13,
- Filament 5,
- PHP 8.4 FPM,
- Nginx,
- PostgreSQL,
- Redis,
- a Laravel queue worker,
- a Laravel scheduler,
- Docker Compose development/runtime infrastructure,
- Docker-first developer operations scripts under `ops/`,
- Filament administrator authentication and a baseline system dashboard,
- containerized Pest 4/PHPUnit, Playwright browser, Laravel Pint and Larastan/PHPStan quality gates,
- GitHub Actions CI for pull requests and pushes to `main`,
- explicit repository-local application dependency and persistence boundaries,
- a versioned application Settings foundation with Application contracts/use cases, Eloquent persistence and a Filament Settings page,
- framework-independent Source Acquisition Domain and Application foundations for Source, assets/text, Mention, controlled Predicate and typed Claim values, Claim and SourceLocator workflows,
- immutable Source/Mention/Claim revision history using `SourceRevision`, `MentionRevision` and `ClaimRevision`,
- immutable `EvidenceState` capture and reconstruction that identifies an exact composition of retained Source/Mention/Claim revisions,
- an initial #234 accepted Derived Claim lineage foundation: shared Claim/ClaimRevision persistence, immutable direct-input/rule provenance, idempotent logical rule-output updates, and eligibility checks before including derived revisions in EvidenceState,
- transactional `SourceDraft` load/validate/save application workflows with optimistic base-state conflict detection and semantic no-op handling,
- an application-owned supported acquisition field catalog with typed Mention/Claim editing, repeatable fields and reified event contexts,
- versioned Source Type Templates used only as presentation configuration for Basic Source Acquisition,
- an integrated Filament Basic Source Acquisition workspace for create/edit, template selection, metadata/text/assets, supported structured fields and a downloadable read-only YAML evidence graph,
- Eloquent persistence adapters and migrations for the implemented Acquisition contracts,
- the initial M5 Search foundation: rebuildable current-EvidenceState SearchDocuments, queued rebuilds, stale signalling, direct structured Source search with match provenance and a Filament Search page,
- index-time normalization, transliteration and comparison folding of searchable Claim/Source-representation values through a version-pinned `mytree/name-processing` Infrastructure adapter.

Source Acquisition is therefore implemented through the M4 Basic Source Acquisition baseline. The editing UI composes one Source-scoped draft and saves through Application use cases; templates and supported-field metadata do not become a second domain model or overwrite Source/Mention/Claim truth. Existing unsupported data is not silently discarded, and persisted Claim provenance, qualifiers and SourceLocators remain part of the authoritative acquisition state.

External provider integration and MyTree Engine integration are not implemented by this baseline. M5 local Search now includes query-time technical/maintained-dictionary variants,
bounded fuzzy matching, structured Source filters/sorting and the category-aware
`SearchResult` envelope. Only local Source result data is populated by M5;
integration with external Index Providers and Engine Interpretations remains
a separate future capability.

## Derived Claim lineage foundation (#234)

Accepted Source-local Derived Claims use ordinary `Claim` and `ClaimRevision` identities with `origin=derived`, a typed canonical `mytree.claim-derivation.v1` lineage payload, and revision snapshots `mytree.claim-revision.v3`. The derivation stores the rule ID/version, implementation signature, stable logical output key, exact Direct ClaimRevision roots, optional MentionRevision roots, and assumptions. All root IDs must belong to the same Source; derived-to-derived dependencies are rejected. New accepted versions of the same logical output use the same Claim identity and append a new immutable revision whenever provenance changes.

`EvidenceStateSnapshot.claimRevisionIds` continues to contain both Direct and **current eligible accepted** Derived Claim revisions without changing the `mytree.evidence-state.v2` snapshot shape. An outdated materialized Derived Claim whose direct input or referenced Mention revision is no longer current is excluded from newly captured EvidenceState; historical snapshots retain the old revision.

The **#235 age-at-event rule** is now available during `CaptureEvidenceStateForSource`: it automatically accepts a conditional birth-date interval only when an accepted source-local `person.age` in completed years is unambiguously associated with a dated event via an accepted event-participant/role Claim. Day, month, year and explicit date ranges are supported without inventing an event day; month/year date precision broadens the conditional possible birth instants. The result is **soft evidence**, never an Engine chronology hard-exclusion signal. Approximate/uncertain age or event dates (without a defined numeric error model), ambiguous participants/events, and unsupported leap-day anniversaries do **not** manufacture precise birth intervals; their Direct Claims remain intact.

Comparable Direct `person.birth_date` Claims suppress compatible derived outputs even when interval overlap is only partial or the derived range is more precise. **Demonstrably disjoint** Direct/Derived dates coexist with immutable discrepancy root IDs in derivation assumptions; the UI will display that diagnostic under #240. Reconciliation is idempotent for one Source, updates derived provenance when direct revisions change, and retires suppressed results without rewriting historical ClaimRevisions/EvidenceStates. Full background rule upgrades/affected-source incremental invalidation belong to #238.

The **#239 review lifecycle** adds a separate persistent `DerivedClaimProposal` and append-only decision history for review-required rules. A proposal stores the full subject/Predicate/value/qualifiers and complete versioned derivation fingerprint (rule version/signature, output key, exact Direct ClaimRevision and MentionRevision roots). `ProposeDerivedClaim` creates or reuses a pending proposal; identical rejected fingerprints remain rejected, and changed inputs/rule identity produce fresh review requests. `RejectDerivedClaimProposal` records a durable rejection without creating a Claim. `ApproveDerivedClaimProposal` requires an attributed reviewer, revalidates current Direct roots, materializes an accepted ordinary Derived Claim and captures a new EvidenceState atomically. Pending/rejected/invalidated proposals **never** enter EvidenceState or Engine.

`ReconcileReviewedDerivedClaims` invalidates pending and accepted reviewed results whose exact Direct/Mention roots are stale **before the next Source EvidenceState capture**; previously accepted Claims leave current materialization, but old ClaimRevisions, EvidenceStates and review decisions remain queryable. An accepted result superseded by a new rule/input fingerprint requires a **new human approval even when its value text is unchanged**. Repeated approvals cannot create no-op revisions. Proposal statuses are `pending`, `accepted`, `rejected`, `invalidated`; an invalidated accepted proposal plus a new pending fingerprint represents reapproval-required status. These are rule-specific review records, not a replacement for the general staged SourceText/Mention/Claim acceptance architecture in #155.

**Administrator-configurable rule policy (#239).** In Settings → Acquisition → Derived Claim rules, each registered rule has separate **Enabled** and **Automatically approve** settings, stored with attributed setting revisions via `SettingsStore`. Initial defaults: `person.birth_date.from_age_at_event` enabled+auto (the computed birth interval remains explicitly **soft evidence**); `person.surname.from_parent_in_birth_record` enabled+manual (#237). `GenerateDerivedClaim` honors both switches, accepts valid results using system/policy-revision provenance or stages pending proposals, and never overrides a rejected identical fingerprint. Changed lineage requires fresh manual review or validated automatic reacceptance, as configured. Disable/reenable retires and regenerates current results on Source capture while leaving all historical EvidenceStates and review decisions intact.

The review workflow exposes application services, a localized administrator Settings section and repository/query contracts; editor-specific review actions, badges/counts and Source list filters belong to #240–#243. It does **not** introduce a parent Derived rule (withdrawn in #236), or generic all-Source policy/rule-upgrade background scheduling (#238): global propagation to unopened Sources still depends on #238. General SourceText/Mention/Direct staging remains #155. The generic SourceDraft editor still cannot directly edit accepted Derived Claims. The canonical design is [#173](https://github.com/mytree-project/mytree-project/blob/main/docs/acquisition/DERIVED_CLAIMS.md).

**Child surname rule (#237).** For a `civil.birth` v1 Source, record a Direct `event.type = birth`, `event.child` and the explicitly stated `event.father` / `event.mother` edges on the same event Mention. The rule selects an unambiguous original paternal surname, or an unambiguous maternal surname only when no father or unresolved generic parent is listed. It never interprets free-text roles, names or sex Claims as parenthood; `event.parent` remains valid but does not disambiguate roles. Existing event graphs are not migrated automatically. Direct child surnames suppress the candidate, including differing spellings for which the current Text value contract cannot prove a contradiction. Qualified or ambiguous parent surnames are not eligible. The rule re-evaluates the complete candidate at Source capture and approval; pending/rejected results stay outside EvidenceState. Manual approval is default; administrator-enabled automatic approval uses the same policy and lineage. Source editor review actions remain #240; global background propagation remains #238.

## Search development status

The Search projection and direct matching use current accepted `EvidenceState` snapshots; each result points back to a Source and relevant Mention/Claim provenance. Derived `index_forms` use the versioned `mytree/name-processing` normalize/transliterate/fold adapter and do not rewrite source values or Claim history. The exact dependency reference and configured profile versions contribute to the index-processing signature, so affected projections can be rebuilt when index-time behavior changes.

Query-time technical comparisons against derived `index_forms` are implemented. The Search variant
dictionary is an editable application-owned copy of the package's native
`mytree.name-variants.v1` dataset, seeded from the package until an application
copy is imported/saved. In Settings, editors can modify the native JSON, import a
validated dataset or export the working copy for upstream contribution. Mappings
are resolved through `mytree/name-processing` on the next Search query, without
changing Claims or rebuilding SearchDocuments. Match reasons distinguish dictionary
matches and retain dataset id, version, signature and variant group. The generated
variant selection is bounded by `search.query_expansion_limit`; query-time
dictionary mappings do not contribute to the index-processing signature.
Optional fuzzy matching for structured name/place Claims and Source-supplied
representations is available via `SEARCH_FUZZY_ENABLED` (default off),
`SEARCH_FUZZY_THRESHOLD` (default `0.78`) and
`SEARCH_FUZZY_CANDIDATE_LIMIT` (default `200`). A deterministic
first-letter preselection bounds fuzzy candidate Sources and uses Unicode
Levenshtein similarity (four to 64 characters); this initial fallback can miss
typos in the first letter, and a truncated fuzzy candidate window is explicitly
signalled. The application assigns a lower match weight than dictionary
mappings and explains the similarity and underlying Claim provenance.
C2 adds combinable Source-type, place and historical-date range filters plus
relevance, Source date and Source-added sorting. Filters may be applied without
entering a text query. Place filtering uses the same technical forms and
application-owned query-time dictionary as `place.name` searching. Date filtering
uses inclusive interval overlap against projected `DateClaimValue` (including
year/month precision and date ranges) and explicitly recognized Source metadata
(`date` or paired `date_from` / `date_to`, formatted as YYYY[-MM[-DD]]).
Uncertain/approximate Claim dates use their recorded anchor, not a fabricated
uncertainty interval. Source date sort (newest first, null last) uses the
earliest Source-metadata date, falling back to the earliest accepted date
Claim; Source-added sort uses `sources.created_at`. Candidate windows remain
bounded and indicate truncation.

**After deploying C2, run `php artisan migrate` and
`php artisan search:rebuild-all`** (with a queue worker) to populate
historical date intervals for existing projections. The Search index profile
signature is bumped so old projections can be identified as outdated.
Stage D introduces a typed category-aware `SearchResult` envelope on every
`SearchPage.results` entry. Its `details` implement the
`SearchResultDetails` contract; M5 populates `SearchSourceResult` details
with Source/Mention/Claim provenance. The envelope includes a category-qualified
`resultKey`, display title, and an optional score bearing a named
`scale` (`source_retrieval_v1` for local Sources). Scores from
different future categories must not be compared or interpreted as confidence.
`SearchRequest.categories` allows callers to explicitly request Sources-only
(the default); unsupported reserved categories currently yield no corresponding
results. This is not a provider or Engine integration. Stage D's final M5
regression hardening is tracked in #184.

Useful existing administrative commands (with a running queue worker) are `php artisan search:rebuild <source-uuid>`, `php artisan search:rebuild-stale`, and `php artisan search:rebuild-all`. They queue Source SearchDocument refreshes.

## Application architecture

The application follows a pragmatic modular-monolith dependency direction:

```text
Filament / Console / Laravel composition roots
                  ↓
        Infrastructure / Adapters
                  ↓
        Application / Contracts
                  ↓
                 Domain
```

Only layers and capability directories required by real code should exist. Framework-independent Domain/Application code must not depend on Laravel, Filament or Eloquent; Eloquent persistence lives explicitly under `app/Infrastructure/Persistence/Eloquent`.

See [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) for the repository-local namespace, dependency, adapter and current-capability conventions. Canonical project-wide Source/Mention/Claim, `SourceDraft`, template and immutable-history semantics remain in `mytree-project/mytree-project`.

## Host requirements

Normal local development requires only:

- Git,
- Docker Engine,
- Docker Compose v2,
- Bash.

Host PHP, Composer and Node.js are not required. The application image contains the Node/Playwright runtime needed by the optional local browser-test suite.

The current user must be able to access the Docker daemon. The repository does not invoke `sudo`.

You can verify Docker access with:

```bash
docker info
docker compose version
```

If `docker info` works only with `sudo`, configure Docker access for your normal user before running the MyTree operations scripts.

## First local bootstrap

From a fresh clone, run:

```bash
./ops/setup.sh
```

The setup script:

1. validates Docker and Docker Compose v2,
2. verifies that the current user can access Docker without `sudo`,
3. creates `.env` from `.env.example` only when `.env` is missing,
4. builds the application image using the current host UID/GID,
5. installs Composer dependencies inside a container,
6. generates `APP_KEY` only when it is not already configured,
7. starts PostgreSQL and Redis,
8. runs Laravel migrations,
9. starts the complete application stack.

Re-running `./ops/setup.sh` keeps an existing `.env`, application key and persistent Docker volumes intact.

Create the first administrator after setup:

```bash
docker compose exec app php artisan mytree:admin create
```

The command interactively asks for the administrator email, display name and password. Password entry is hidden, requires confirmation and must contain at least 12 characters. There is no default administrator password in the repository.

To reset the password of an existing administrator:

```bash
docker compose exec app php artisan mytree:admin reset admin@example.test
```

The reset command also prompts for the new password without echoing it. It refuses to reset a regular non-administrator account.

Open:

```text
http://localhost:8080/admin
```

Unauthenticated requests are redirected to `/admin/login`. The HTTP port can be changed with `HTTP_PORT` in `.env`; keep `APP_URL` aligned with the URL used to reach MyTree.

After login, the baseline dashboard reports non-sensitive operational information only: application environment and URL, PHP/Laravel/Filament versions, database and Redis connectivity, and configured session/queue backends. It does not display environment dumps, credentials, tokens or connection passwords.

## Developer operations

Start the stack:

```bash
./ops/start.sh
```

Stop the stack while preserving PostgreSQL/Redis data:

```bash
./ops/stop.sh
```

Show Compose state, container health, Laravel HTTP reachability and basic Laravel/Filament information:

```bash
./ops/status.sh
```

Show application, Nginx, worker and scheduler logs:

```bash
./ops/logs.sh
```

Follow all application logs:

```bash
./ops/logs.sh --follow
```

Inspect selected logical targets without knowing their Compose service names:

```bash
./ops/logs.sh app web
./ops/logs.sh --tail 250 worker scheduler
```

Run `./ops/logs.sh --help` for the complete logging command syntax.

## Quality gates

Run the standard local quality suite with one Docker-first command:

```bash
./ops/test.sh
```

The default `all` command:

1. builds the application image, including the Chromium runtime available for optional Pest browser tests,
2. installs exactly the Composer dependencies recorded in `composer.lock` and Node dependencies recorded in `package-lock.json`,
3. verifies formatting with Laravel Pint in non-mutating `--test` mode,
4. runs Larastan/PHPStan at level 8 without a generated baseline or blanket ignores,
5. runs the existing non-browser PHPUnit-compatible suite through Pest.

Browser tests are intentionally opt-in in the default local `./ops/test.sh` / `./ops/test.sh all` suite. GitHub Actions CI **does** run the dedicated `browser-debug` stage after the PHP quality gates. To run the regular browser suite locally:

```bash
./ops/test.sh browser
```

No host PHP, Composer or Node.js installation is required.

The non-browser test process overrides application infrastructure with an isolated deterministic test environment: SQLite `:memory:`, array-backed cache/session/mail, synchronous queues and a fixed non-production application key. Browser tests use the same isolated in-memory database and application boundary while exercising a real Chromium page through Playwright. Normal automated tests must not depend on live genealogy portals or other third-party services.

For debugging an individual stage, use:

```bash
./ops/test.sh install
./ops/test.sh style
./ops/test.sh static
./ops/test.sh tests
./ops/test.sh browser
```

On a fresh checkout run `./ops/test.sh install` before the manual browser stage so the locked Composer/Node dependencies and browser-enabled image are present.

GitHub Actions runs `install`, `style`, `static`, `tests` and `browser-debug` for pull requests and pushes to `main`. The browser-debug stage includes diagnostic checkpoints and uploads browser artifacts when it fails. Locally, the normal `all` suite still excludes browser tests; invoke `./ops/test.sh browser` or `./ops/test.sh browser-debug` explicitly.

## Direct Compose commands

The `ops/` scripts are the normal developer entry points. Direct Compose commands remain useful for debugging:

```bash
docker compose ps
docker compose exec app php artisan about
docker compose exec app php artisan migrate:status
```

Remove containers and the Compose network while preserving named volumes:

```bash
docker compose down
```

Delete local persistent Docker volumes only when a destructive reset is intended:

```bash
docker compose down -v
```

## Persistence

PostgreSQL uses the named `postgres-data` volume.

Redis uses the named `redis-data` volume, but Redis is infrastructure for cache, queue, sessions and ephemeral coordination. It must never become the only copy of authoritative MyTree data.

## Docker health checks

Health checks intentionally verify live services:

- PostgreSQL uses `pg_isready`.
- Redis uses `redis-cli ping`.
- PHP-FPM is checked through a real FastCGI request to Laravel's `/up` endpoint.
- Nginx exposes an internal `/nginx-health` probe.

`./ops/status.sh` reports those real container health states and separately probes Laravel's `/up` endpoint through Nginx. A syntax-only configuration check is not treated as application health.

The Nginx FastCGI configuration uses Docker's embedded DNS resolver so recreation of the PHP application container does not leave Nginx pinned to a stale container IP.

## Repository rules

Canonical project architecture and documentation live in [`mytree-project/mytree-project`](https://github.com/mytree-project/mytree-project).

Changes to this repository follow the MyTree branch + pull-request workflow. The `main` branch is not a direct-write target for AI-assisted changes.
