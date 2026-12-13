> Delete this file once every section below is done (or moved elsewhere). Remove a section as soon as it's completed.

# Spec plan: write the repo's product/behaviour spec

Created during the 2026-12-06 review. The standards/spec review found no spec to check changes against (no issues referenced, no `docs/` spec, no commits for the work under review), so the Spec axis was skipped.

## 1. Write the spec

- **Why**: reviews can only check code against CLAUDE.md conventions, not against intended behaviour. Changes such as the Venmo donate option, the deploy/CI pipeline and design sweeps have no written requirements to verify against.
- **What the repo does (as the code shows)**: a self-hosted Laravel app (`src/`) with two modules plus shared tooling.
  - Investing: portfolios, transactions, shared market-priced `Asset`s (Finnhub, CoinGecko), manual and proxy-ticker assets, FIFO realized gains, tax summary, snapshots, benchmarks, time-weighted return.
  - Budgeting: envelopes, cash accounts (incl. credit cards as debt), transfers, income, "ready to assign", scheduled/recurring transactions materialized lazily, planning calculators (cashflow, spending trends, emergency fund, debt payoff, allocator, budget rule, retirement/FIRE).
  - Cross-cutting: per-user feature toggles (`App\Enums\Feature`), admin area + impersonation, demo mode, CSV import with presets, CSV/full-backup export, opt-in summary emails, donate page (Bitcoin, Venmo, GitHub Sponsors).
  - Operations: Docker Compose stack, in-stack scheduler, `scripts/deploy.sh` (db dump before migrate, optional `DEPLOY_REF`, `/up` health check), GitHub Actions CI with label/tag-gated deploy to a self-hosted runner.
- **Where it should live**: `docs/spec/` with one file per module (`investing.md`, `budgeting.md`, `platform.md` for auth/admin/features/import-export, `operations.md` for deploy/CI/scheduling). Link it from README.md and CLAUDE.md.
- **What it should cover**: per feature, the user-visible behaviours, inputs and outputs (forms, CSV formats, emails), money rules (rounding, FIFO, window conventions such as the current-month-inclusive budget windows vs Forecast's complete months), constraints (feature toggles hide but never delete; materialization cap of 24 cycles; summary email cron-only), and what is explicitly out of scope.
- **Sources to draw from**: README.md, CLAUDE.md, CHANGELOG.md (276 lines, Keep a Changelog, the best history of intent), feature tests in `src/tests/Feature` (one file per domain feature), `src/routes/web.php`, `app/Services`, enums in `app/Enums`.
- **Door**: two-way (documentation only).
- **Open questions only the user can answer**:
  - Is the app meant for other self-hosters, or only for the author's household? (Affects defaults such as the author's Venmo handle in `config/donate.php`.)
  - Which behaviours are intentional product rules vs incidental (e.g. squared vs rounded cards, which planning tabs belong to which feature)?
  - What is the release/deploy policy (when a PR gets the `deploy` label, when to tag)?
  - Should the spec be the source of truth that CHANGELOG entries and tests are checked against?
- **Suggested scope**: in: describing current behaviour and rules. Out: changing any behaviour, rewriting README setup docs.
