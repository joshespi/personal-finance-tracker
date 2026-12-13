> Delete this file once every section below is done (or moved elsewhere). Remove a section as soon as it's completed.

# Tests: cover scripts/deploy.sh

Parked from the 2026-12-06 review. `scripts/deploy.sh` now holds real branching logic that every production deploy depends on, and nothing tests it. The repo has no shell test harness (PHPUnit covers the Laravel app, vitest covers `src/resources/js`).

## 1. Shell tests for deploy.sh's pre-flight and git logic

- **Why**: regressions in deploy.sh only show up during a real deploy. The 2026-12-06 review found one such bug by reading (a plain deploy after a `DEPLOY_REF` deploy failed on a detached HEAD), now fixed but untested.
- **Where**: `scripts/deploy.sh` (lock, argument parsing, dirty-tree guard, `DEPLOY_REF` checkout, detached-HEAD recovery, health-check retry and rollback hint); CI wiring in `.github/workflows/ci.yml` (`test` job) if the tests should run there.
- **Proposed approach**: add [bats-core](https://github.com/bats-core/bats-core) tests under `tests/scripts/` (repo root, beside `scripts/`). Each test makes a throwaway git repo with a bare `origin`, copies `deploy.sh` into it, and puts stub `docker`, `curl` and `flock` executables first on `PATH` that log their arguments and return scripted exit codes. Assert on exit codes and on the stub logs. Run them in the CI `test` job (ubuntu has bats via apt or the `bats-core/bats-action`).
- **Untested behaviours to cover**:
  - unknown argument exits 2 with the usage line;
  - missing `.env` exits 1;
  - `.env` without `APP_URL` (or with an empty one) exits 3 before any git or docker command;
  - lock already held (stub `flock` fails) exits 3 and runs no git or docker command;
  - a hand-edited tracked file exits 3 and lists the file; untracked files do not block;
  - `DEPLOY_REF=<tag>` fetches tags and ends on a detached HEAD at that tag; `--no-pull` is ignored when `DEPLOY_REF` is set;
  - after a `DEPLOY_REF` deploy, a plain deploy checks out `main` and pulls;
  - a change under `docker/` or to `docker-compose.yml` triggers `docker compose up -d --build`, and other changes do not;
  - `APP_VERSION` is written to `.env` from the latest tag, replacing an existing line;
  - health check: succeeds on the first good `curl`; after 5 failures exits 1 and prints the `DEPLOY_REF=<before>` rollback line and the backups/ hint; sends `Host:` taken from `APP_URL` (with and without scheme, port, path, quotes).
- **Door**: two-way (tests only).
- **Risks / open questions**: deploy.sh `cd`s to its parent directory and calls `scripts/db-backup.sh`, so the fixture must mirror that layout (stub `db-backup.sh` too). The `.ready` wait loop sleeps 3 s per try; stub `docker compose exec ... test -f` to succeed at once, or make the sleep overridable. Decide whether bats runs on Windows dev machines (Git Bash) or only in CI.
- **Suggested scope**: in: deploy.sh and running the tests in CI. Out: `db-backup.sh`, the server-side `deploy-app` script, end-to-end deploys against real Docker.
- **Verify**: `bats tests/scripts` locally (Git Bash or WSL) and a green CI `test` job.
