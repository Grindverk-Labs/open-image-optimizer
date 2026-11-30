# Phase 0: Tooling and Literature Research

Date: 2026-11-28
Environment verified locally: PHP 8.2.29 (with Xdebug 3.2.1), Composer 2.8.6, Node 24.22.2, npm 11.19.1.
Note: `composer.json` pins `config.platform.php` to `8.0.30` for plugin compatibility, so ad-hoc PHP tools that require PHP 8.1+ or 8.2+ should be installed in a temporary directory outside the repo and run with Local's PHP 8.2.29 binary.

---

## 1. What Recent Literature Says About AI Refactoring

Your reading of the literature is well-founded, and 2026 empirical work pinpoints *why* AI refactoring fails and what makes it viable:

- **The ~40% ceiling on compound refactors**: Two independent studies, CodeScene (2024, JS/TS) and Concordia University's SWE-Refactor (Feb 2026, Java/multi-file), converge on the same pattern. Frontier models with repository access succeed on ~82.6% of **atomic** single-step refactorings, but drop to **~39.4%** on compound multi-file refactorings.
- **Primary AI failure modes during refactoring**:
  - Dropped edge-case `if` branches (including validation checks).
  - Inverted boolean logic that slips past weak unit tests.
  - Incomplete cross-file updates (renames, signature changes, `this` binding in JS).
  - Unintended behavioral changes (~30% of failures) and variable scoping/management errors (~53% of failures) in multi-file studies (ACM TOSEM 2026).
- **Specific smells common in AI-authored ("vibe-coded") repos**: GitClear's 2026 Maintainability Gap study reports an 81% rise in duplicated code blocks, a 47% rise in error-masking constructs (broad catch/fallback blocks that hide failures), and a 35% drop in cross-file function reuse.
- **Implication for our plan**: The plan *is* viable if and only if we (1) offload cross-file discovery to deterministic static analysis tools, (2) keep every refactoring step strictly atomic, (3) verify test strength before relying on tests as a safety net, and (4) run independent diff review plus the full check suite after each step.

---

## 2. Recommended Ad-Hoc Toolset

All tools below can be run ad-hoc (via `npx` or a temporary Composer directory under `/private/var/folders/.../T/opencode`) without modifying `package.json` or `composer.json`.

### A. Dead Code and Unused Dependencies

| Area | Recommended Tool | Why / Notes |
|---|---|---|
| JS files, exports, npm deps | **Knip** (`npx knip`) | Standard in 2026 for JS/TS dead-code and unused-dependency detection. Supports Webpack and Vitest. Because `webpack.config.js` exports a `[admin, worker]` array with 7 entrypoints and `src/codecs/manifest.json` maps WASM files via `CopyPlugin`, pass explicit entrypoints/config so Knip does not falsely flag codec packages (`@jsquash/*`, `libimagequant-wasm`) or worker files. |
| PHP classes, methods, constants, properties | **shipmonk/dead-code-detector** (v1.4.x, PHPStan extension) | Best-in-class PHP dead-code analyzer (detects dead cycles, transitively dead code, never-read/never-written properties). Requires PHP 8.1+ (works with Local's PHP 8.2.29 in a temp Composer project pointing at `phpstan.neon.dist` + `includes/` + `open-optimizer.php`). **Caveat**: it does not natively know WordPress `add_action`/`add_filter`/`register_rest_route` string or array callbacks, so we will filter hook targets explicitly during triage. |
| Composer deps | Manual + `composer outdated` / `composer audit` | `composer.json` has zero runtime PHP dependencies (only `"php": ">=8.0"`) and only 8 `require-dev` packages, all directly referenced by `bin/check` / `phpstan` / `phpcs` / `phpunit`. No extra tool needed. |

### B. Copy-Paste / Duplication Detection

| Area | Recommended Tool | Why / Notes |
|---|---|---|
| PHP, JS, SCSS, tests | **jscpd** (`npx jscpd`) | Fast token-based clone detector covering both PHP and JS in one tool. Run separately on `includes/`, `src/` (splitting JSX admin UI from `src/formats/`, `src/metadata/`, `src/runner/`, `src/worker/`), and `tests/` so repetitive UI markup or test setup does not drown out real logic duplication. |

### C. Dependency Graphs and Architecture Coupling

| Area | Recommended Tool | Why / Notes |
|---|---|---|
| JS module graph & cycles | **dependency-cruiser** (`npx dependency-cruiser`) | Actively maintained (v18.7.x), fast, detects circular dependencies, orphans, and cross-layer imports, and exports JSON/DOT/Mermaid diagrams directly. Preferred over `madge` (last major 8.0.0 in 2024) because it handles modern ESM/JSX cleanly and outputs structured JSON for triage. |
| PHP namespace/class coupling | **Deptrac** (v2+, requires PHP 8.2+) or lightweight PHP AST/regex graph script | Deptrac runs on Local's PHP 8.2.29 and visualizes layer dependencies across `includes/{Admin,Bulk,Front,Install,Log,Media,Originals,Queue,Replace,Rest,Settings}`. For a 49-file PHP codebase, a quick PHP script using PHP's built-in `token_get_all()` can also emit an exact class-to-class dependency graph and metrics table in seconds with zero setup friction. |

### D. Complexity and Code Metrics

| Area | Recommended Tool | Why / Notes |
|---|---|---|
| JS complexity | **ESLint** (built-in `complexity`, `max-depth`, `max-lines-per-function` via one-off `--rule` CLI flags) | Zero new packages needed; reuses the repo's exact parser and `eslint.config.mjs`. |
| PHP complexity & design smells | **PHPMD** (via temp Composer/phar, PHP 8.1+) or **PhpMetrics** | PHPMD flags high cyclomatic complexity, NPath complexity, excessive class/method length, and unused local variables/parameters. PhpMetrics generates an overview of maintainability, coupling, and complexity across `includes/`. |

### E. Dependency Freshness and Security

| Area | Recommended Tool | Why / Notes |
|---|---|---|
| JS / npm | `npm outdated` and `npm audit` | Built-in, read-only, immediate signal for Wave A upgrade planning. |
| PHP / Composer | `composer outdated` and `composer audit` | Built-in, read-only. Note `composer.json` has `platform.php: 8.0.30`, which constrains which dev-tool majors can install (for example, PHPUnit 9.6 vs. 10+ and WPCS 3.x). |

### F. Test Quality, Coverage, and Mutation Testing

| Area | Recommended Tool | Why / Notes |
|---|---|---|
| JS unit test coverage | **Vitest + `@vitest/coverage-v8`** (run ad-hoc without editing repo) | Identifies uncovered branches in `src/formats/`, `src/metadata/`, `src/runner/`, `src/worker/`. Safe to run right now (no Local WP dependency). |
| JS mutation testing | **StrykerJS** (`@stryker-mutator/core` + `@stryker-mutator/vitest-runner >= 10.1.0`) | **Critical compatibility finding**: `package.json` uses `vitest ^5.1.0`. Stryker `vitest-runner` 10.0.0 had a silent bug with Vitest 5 (`stryker-js#6210`) where `testNamePattern` matched zero tests and marked every mutant Survived. Support for Vitest 5 shipped in **v10.1.0** (Oct 2026, PR `#6214`). We must pin `>= 10.1.0` and verify non-zero tests executed per mutant. Scope mutation runs to pure logic modules first (`src/formats/`, `src/metadata/`, `src/runner/`), since full WASM codec tests take several seconds each. |
| PHP test coverage & mutation testing | **PHPUnit + Xdebug (`XDEBUG_MODE=coverage`)** and **Infection** | Xdebug 3.2.1 is already loaded in Local's PHP 8.2.29. **Deferred until Local WP is free**, because PHPUnit runs against the live site's database and `wp-content/uploads`. |

---

## 3. Tools Considered and Skipped (For Now)

- **Rector (PHP)**: Great for large mechanical PHP migrations, but overkill for a clean 49-file PHP 8.0+ plugin that already passes PHPStan level 6 and WPCS. Worth revisiting only if Phase 2 uncovers widespread repetitive PHP transforms.
- **SonarQube / Codacy**: Heavy server/cloud setup that duplicates what PHPStan + PHPCS + ESLint + jscpd + Knip already give locally in seconds.
- **CodeScene**: Strong hotspot/churn analytics, but paid/external; we can get git-churn hotspots directly from `git log` locally.

---

## 4. Recommended Next Step

Run the **safe Phase 0 baseline + Phase 1 automated discovery** (strictly read-only, touching neither Local WP nor `build/`):
1. Static baseline: `phpcs`, `phpstan`, `outbound`, `eslint`, `stylelint`, `vitest`, `npm outdated`, `npm audit`, `composer outdated`, `composer audit`, and `build/` bundle sizes.
2. Phase 1 analyzers: inventory/complexity, `knip`, `jscpd`, `dependency-cruiser`, PHP token/AST metrics + `shipmonk/dead-code-detector` (in a temp dir), and git-churn hotspots.
3. Summarize everything in `notes/refactor/00-baseline.md` and `notes/refactor/01-metrics-and-findings.md` so we can review findings before digging into Phase 2 code review.
