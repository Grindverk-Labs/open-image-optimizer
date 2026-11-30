# Lean Refactoring Plan

## Decisions Locked In

1. **Lean refactor first**: keep process overhead low and focus on improving `open-optimizer`. Capture notable findings and pitfalls in a short lessons-learned note as we go in case this becomes an article or playbook later.
2. **Everything is on the table**: hooks (`docs/hooks.md`), REST routes/payloads, DB schema, option/meta keys, and UI structure may change if a meaningfully cleaner design justifies it. Any breaking or public-contract change will be explicitly flagged in Phase 3 for human approval.
3. **Include dependency upgrades**: evaluate and upgrade outdated PHP and JS packages (both security advisories and normal version bumps).
4. **Ad-hoc analysis tooling**: run extra analyzers via `npx` or temporary tools outside the repo (under the system temp directory) so `package.json` and `composer.json` stay clean unless we explicitly decide to keep a check.
5. **Local WP concurrency guard**: another agent is currently running E2E tests against the Local WP site. Do **not** run `playwright`, `phpunit`, `phpunit-ms`, or `npm run build` (which deletes `build/`) during initial analysis. Include Local WP test suites (single-site, multisite, `bin/compat`, and `OO_BROWSERS=all`) in the plan for later phases once the site is free.

## Core Design Principles (Why This Differs from `refactor.md`)

- **Tool-first, AI-second discovery**: deterministic tools measure dead code, duplication, complexity, dependency graphs, outdated/vulnerable packages, and coverage/mutation score. LLMs interpret flagged hotspots, check design cohesion, and review test quality.
- **Atomic, single-purpose edits**: 2026 empirical benchmarks (SWE-Refactor, CodeScene) show LLMs handle ~80%+ of atomic refactorings cleanly but drop to ~40% on compound multi-file rewrites, mostly due to dropped edge-case branches, inverted logic, and inconsistent cross-file edits. Keep every Phase 4 step narrow, single-purpose, and independently verified.
- **Stopping criteria**: do not churn readable, isolated code just to meet arbitrary line counts or introduce single-caller abstractions that add indirection without separating real responsibilities. Never mix bug fixes or behavior changes into structural refactoring commits.

## Codebase Snapshot

- Source: 49 PHP files (~10.9k lines in `includes/`), 68 JS/SCSS files (~12.7k lines in `src/`).
- Tests: 93 files (~18.7k lines across PHPUnit, Vitest, Playwright E2E, and build checks).
- Existing checks (`bin/check`): `phpunit`, `phpunit-ms`, `phpcs`, `phpstan` (level 6), `outbound`, `vitest`, `eslint`, `stylelint`, `build` (+ `script-handles`), `playwright`.
- Runtime verified locally: PHP 8.2.29 (with Xdebug 3.2.1), Composer 2.8.6, Node 24.22.2, npm 11.19.1.
- Largest production files (early inspection candidates, not automatically bad): `includes/Originals/OriginalStore.php` (1,025 lines), `src/admin/queue/queue-page.js` (861), `src/admin/setup/setup-screen.js` (857), `src/admin/media/optimization-panel.js` (846), `includes/Queue/JobService.php` (771), `includes/Queue/JobRepository.php` (744), `src/admin/logs/logs-page.js` (705).

---

## Phase 0: Tool Research and Safe Baseline

1. **Tool research (done in `00-tooling.md`)**: select ad-hoc PHP and JS analyzers compatible with PHP 8.2.29 / WordPress hooks / Webpack multi-entry / Vitest 5.
2. **Safe static baseline (no Local WP access)**:
   - Run read-only checks that do not touch Local WP or `build/`: `phpcs`, `phpstan`, `outbound`, `eslint`, `stylelint`, `vitest`, plus current `build/` file sizes and `npm`/`composer` outdated + audit checks.
   - Defer `phpunit`, `phpunit-ms`, `build`, and `playwright` until the Local WP site is free (recorded as pending baseline items).
3. **Deliverables**:
   - `notes/refactor/00-tooling.md`
   - `notes/refactor/00-baseline.md`

---

## Phase 1: Automated Discovery (Hard Facts First)

Run ad-hoc tools and lightweight scripts (read-only, no Local WP mutations):

1. **Inventory and complexity**: file/function/class counts, largest files/functions, cyclomatic/cognitive complexity hotspots across `includes/` and `src/`.
2. **Dead code**:
   - JS: `knip` configured for all 7 Webpack entrypoints (`6 admin + 1 worker`) and Vitest/Playwright tests to find unused files, exports, and npm dependencies.
   - PHP: `shipmonk/dead-code-detector` run via a temporary external Composer/PHPStan setup against `includes/` and `open-optimizer.php`, then filtered for WordPress hook/REST/filter callbacks.
3. **Duplication**: `jscpd` across `includes/`, `src/`, and `tests/` (with separate thresholds for JSX markup vs. logic).
4. **Dependency and architecture graphs**:
   - JS: `dependency-cruiser` (or `madge`) on `src/` for circular imports, orphan modules, and Mermaid/DOT graphs.
   - PHP: `deptrac` or lightweight namespace/use-graph script on `includes/` to map coupling and cycles between `Admin`, `Rest`, `Media`, `Queue`, `Bulk`, `Originals`, `Log`, `Front`, `Replace`, `Settings`, `Install`.
5. **Dependency and build audit**: `npm outdated`, `npm audit`, `composer outdated`, `composer audit`, plus reviewing `webpack.config.js`, `package.json`, `composer.json`, `eslint.config.mjs`, `phpcs.xml.dist`, `phpstan.neon.dist`, and `bin/`.
6. **Test suite metrics (non-WP pass first)**:
   - Vitest coverage (`@vitest/coverage-v8` ad-hoc) and targeted Stryker mutation testing (`@stryker-mutator/vitest-runner >= 10.1.0` for Vitest 5 support) on pure JS modules (`src/formats/`, `src/metadata/`, `src/runner/`).
   - Defer PHPUnit Xdebug coverage and Infection PHP mutation testing until the Local WP site is free.
7. **Deliverable**:
   - `notes/refactor/01-metrics-and-findings.md` (summary tables, triage list, dependency diagrams).

---

## Phase 2: Targeted Code and Test Review (AI + Human Judgment)

Inspect only flagged hotspots and architectural seams rather than every file:

1. **Production code review**:
   - God files and high-complexity hubs (`OriginalStore.php`, `JobService.php`, `JobRepository.php`, `queue-page.js`, `setup-screen.js`, `optimization-panel.js`, `logs-page.js`, plus anything flagged in Phase 1).
   - Common AI-authored code smells highlighted in 2026 research: copy-pasted blocks, error-masking constructs (overly broad `catch` blocks swallowing failures), low cross-file reuse, defensive branches for impossible states, and PHP-to-JS contract drift.
   - Opportunities to simplify public contracts, REST shapes, DB/option structures, or UI architecture (since everything is on the table).
2. **Test quality review**:
   - Inspect Vitest, PHPUnit, and Playwright test files for tautological assertions, assertions in unreachable branches, missing `await`s, over-mocking that tests mocks instead of behavior, uncalled helpers, and brittle implementation-coupled tests.
3. **Deliverable**:
   - `notes/refactor/02-review-findings.md` (prioritized findings with impact, risk, effort, and explicit "leave as-is" notes for clean modules).

---

## Phase 3: Refactoring Plan and Human Sign-Off

1. **Organize approved work into ordered waves**:
   - **Wave A (Safe cleanup and dependency upgrades)**: verified dead code removal, build-config cleanup, PHP/JS package upgrades (each upgrade verified cleanly).
   - **Wave B (Test hardening)**: fix weak/vacuous tests and add characterization tests where coverage is thin *before* refactoring the covered modules.
   - **Wave C (Targeted structural refactors)**: split overloaded modules, consolidate duplicated logic, untangle high-coupling seams, and apply any approved contract/API simplifications.
2. **Define atomic steps**: each step lists exact files, intended structural change, whether it alters any public contract, and the verification commands to run.
3. **Human review gate**: review and prune the backlog together before editing production code.
4. **Deliverable**:
   - `notes/refactor/03-refactor-plan.md`

---

## Phase 4: Incremental Execution and Verification

Once the Local WP site is free, first capture the full `bin/check` baseline on a dedicated refactor branch. Then, for each approved step in `03-refactor-plan.md`:

1. **Test-first guard**: if the step restructures weakly tested code, add characterization tests in their own commit first.
2. **Execute one atomic change**: keep diffs focused and small; do not bundle unrelated cleanups or behavior changes.
3. **Verify**: run `bin/check` (plus `OO_BROWSERS=all`, `OO_SAMPLE_IMAGES`, and `bin/compat` when touching runner, worker, admin UI, or WP compatibility paths).
4. **Fresh-context review**: have an independent reviewer agent check the git diff for dropped branches, subtle logic inversions, contract regressions, and unnecessary indirection, followed by human review.
5. **Track outcomes and lessons**: log deviations, surprises, and reusable takeaways in `notes/refactor/04-lessons.md`.
