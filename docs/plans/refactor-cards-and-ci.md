> Delete this file once every section below is done (or moved elsewhere). Remove a section as soon as it's completed.

# Refactor: donate method component, CI speed-ups, runner hardening

Parked from the 2026-12-06 review of the square-corner sweep, Venmo donate section and new CI workflow.

## 1. Donate method component

- **Why**: in `src/resources/views/donate.blade.php` the Bitcoin and Venmo sections are near copies (card, heading, QR canvas, label, value, action). A third method would copy them again. The "Pay on Venmo" link also hand-rolls button classes instead of `components/btn.blade.php`.
- **Where**: `src/resources/views/donate.blade.php`, `src/resources/views/components/btn.blade.php`, `src/resources/js/donate.js` (renders a QR for every `canvas[data-qr]`, so it needs no change).
- **Proposed approach**: extract `components/donate-method.blade.php` with props `title`, `qr`, `label`, `value`, `qr-label` and a slot for the action (Copy button for BTC, link for Venmo). Use `<x-btn>` for the actions (add a dark-primary variant if the current look must stay).
- **Door**: two-way.
- **Risks / open questions**: keep the output attributes that `tests/Feature/DonatePageTest.php` asserts (`href="https://venmo.com/u/..."`, `data-qr="..."`, `@handle` text). Decide whether the Venmo button's dark style is worth a new `x-btn` variant.
- **Suggested scope**: in: donate page only. Out: about page copy, config.
- **Verify**: `docker compose exec app php vendor/bin/phpunit --filter DonatePageTest`

## 2. Faster CI

- **Why**: `.github/workflows/ci.yml` does more serial and repeated work than it needs. The `docker-build` job runs `docker build -f docker/php/Dockerfile .` cold on every PR and push (several minutes). The `test` job is one serial chain (composer install, audit, Pint, `npm ci`, build, vitest, PHPUnit), so a Pint failure is only reported after the whole build. The full suite re-runs on the merge push and again on the `v*` tag push for a SHA already tested. The `gate` job does a full-history checkout (`fetch-depth: 0`) on every push, only for the tag-on-main ancestry check.
- **Where**: `.github/workflows/ci.yml`, jobs `test`, `docker-build`, `gate`, `deploy` (`needs`).
- **Proposed approach**, pick per item:
  1. Docker layer cache: `docker/setup-buildx-action` + `docker/build-push-action` with `push: false`, `cache-from: type=gha`, `cache-to: type=gha,mode=max`.
  2. Skip `docker-build` when nothing under `docker/**`, `docker-compose.yml`, `src/composer.*` or `src/package*.json` changed (`dorny/paths-filter`).
  3. Split `test` into parallel jobs: `lint` (composer install, Pint, `composer audit`), `js` (`npm ci`, vitest), `phpunit` (needs the built assets). Add all three to `deploy.needs`.
  4. On `v*` tag pushes, skip `test`/`docker-build` and have `gate` require a successful check run for that SHA on main (`gh api repos/$GITHUB_REPOSITORY/commits/$SHA/check-runs`).
  5. `gate`: default shallow checkout, then `git fetch origin main` (enough depth, or use `gh api repos/.../compare/main...$SHA --jq .status`) for the ancestry check.
- **Door**: two-way.
- **Risks / open questions**: if `docker-build` becomes conditional, `deploy`'s `needs` must treat a skipped job as OK (`if: !failure() && !cancelled() && ...`), and any branch protection that requires the check must accept "skipped". Item 4 trusts earlier runs; a tag on a SHA whose main run was cancelled must not deploy. GHA cache is limited to 10 GB per repo.
- **Suggested scope**: in: the jobs above. Out: the deploy job's SSH step and rollback logic.

## 3. Harden the self-hosted homelab runner (security)

- **Why**: the repo is public and `.github/workflows/ci.yml` runs on `pull_request`. GitHub runs the PR's own copy of the workflow, so a fork PR can add a job with `runs-on: [self-hosted, homelab]` and no `environment:`, bypassing the `gate` job and the `production` environment. Such a job would run on a LAN host that holds `/home/runner/.ssh/deploy` and can reach `192.168.86.0/24`. Today only GitHub's fork-PR approval setting stands in the way. The header comment in ci.yml was corrected on 2026-12-06 to say so; nothing else changed.
- **Where**: GitHub repo settings (Actions > General > fork pull request workflows), the runner host, `deploy-app` on the server (not in this repo), `.github/workflows/ci.yml` job `deploy`.
- **Proposed approach**, cheapest first:
  1. Set "Require approval for all external contributors" in the repo's Actions settings (do this now, by hand).
  2. Make `deploy-app` allowlist its argument, e.g. `^v[0-9]+\.[0-9]+\.[0-9]+$`, a 40-char hex SHA, or `rollback`, and pass `scripts/deploy.sh`'s exit code back through ssh (CI's rollback skip relies on exit code 3 reaching it).
  3. Run the runner `--ephemeral` inside a disposable VM/container on an isolated network segment, so a hostile job cannot persist or move sideways.
  4. Or remove the self-hosted runner entirely: the server pulls instead (e.g. a timer that polls the Actions API for a successful run on a new `v*` tag or labelled merge, verifies it, then runs `DEPLOY_REF=<ref> scripts/deploy.sh`). Then no GitHub-scheduled job ever runs on LAN hardware.
- **Door**: one-way-ish for option 4 (changes how production gets deployed). Blast radius: **Hits** every production deploy. **Worst case** deploys stop happening or happen twice; noticed when the footer version lags a tag. **Way back** keep the self-hosted job until the pull-based path has deployed a few releases cleanly. **Make it two-way** run both in parallel with the pull path in dry-run mode first. Options 1-3 are two-way.
- **Risks / open questions**: is `deploy-app` passing exit codes through today? Is the runner shared with other repos? Does anything else on that host need the LAN?
- **Suggested scope**: in: settings, runner hardening, `deploy-app` allowlist, optionally the pull-based deploy. Out: the test/docker-build/gate jobs.
