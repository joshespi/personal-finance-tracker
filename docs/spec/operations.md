# Operations

This describes the checked-in stack. A self-hoster supplies the environment, database, mail transport and any deployment infrastructure. See [setup](../../README.md#setup).

## Startup and scheduled work

[Compose](../../docker-compose.yml) runs Nginx, MariaDB 11.8, PHP-FPM and a scheduler sharing the app source. The [app entrypoint](../../docker/php/entrypoint.sh) clears the readiness marker, installs Composer dependencies (without dev packages in production), migrates, refreshes Laravel caches and writes `storage/framework/cache/.ready` before starting FPM. The marker alone does not prove HTTP requests succeed.

The scheduler runs `php artisan schedule:work`. Use one scheduler per stack. A second host cron can duplicate work, including emails. Each [scheduled command](../../src/bootstrap/app.php) uses a single-server lock for a given tick and an overlap lock across ticks. Coordination requires a shared cache. Times use the [app timezone](../../src/config/app.php), UTC.

| When | Command | Effect |
| --- | --- | --- |
| Hourly | `assets:fetch-prices` | Refresh market prices |
| Hourly | `assets:process-backfill-queue` | Process historical price requests |
| 00:05 daily | `portfolios:snapshot` | Record portfolio values |
| 00:10 daily | `transactions:materialize` | Catch up due transactions and handle recurring transaction mail |
| 06:00 daily | `email:send-summaries` | Evaluate opt-in account summaries |

Authenticated requests can also create due entries. They do not send the scheduled summary. See [budgeting](budgeting.md) and [platform](platform.md).

## Checks and release selection

The [workflow](../../.github/workflows/ci.yml) checks pull requests, pushes to main and pushes of tags matching `v*`. Hosted jobs run Pint, Composer audit, Vitest, an asset build and SQLite PHPUnit, and Bats. A Docker image build runs only when `docker/`, `docker-compose.yml` or the workflow changed; it checks the image without publishing it. Tag runs skip the checks and the build. Instead they deploy only if a completed push run on main passed the checks for the same commit, with the Docker change check passed and the image build passed or skipped. A tag pushed before main's run finishes fails; re-run it once main passes.

Pull requests cannot select a deploy through this gate. A main push qualifies when the commit's associated pull requests include the `deploy` label. The lookup checks labels, without separately checking merge state. The selected ref is the commit SHA. A tag qualifies only if its commit is an ancestor of main, including main itself. The selected ref is the tag name. These rules do not prescribe when maintainers should label or tag.

After successful checks and a positive gate, the production job uses the self-hosted homelab runner and sends `finance <ref>` over SSH. Deploy jobs share a concurrency group. The remote wrapper and runner configuration live outside this repository.

## Deployment and recovery

1. [deploy.sh](../../scripts/deploy.sh) waits up to 600 seconds for its lock, then parses arguments: unknown arguments exit 2, but only once the lock is held (a busy lock exits 3 first). A missing root `.env` exits 1. Lock contention, a missing or empty host in `APP_URL`, or tracked edits exit 3. Untracked files alone do not block deployment.
2. With `DEPLOY_REF`, the script fetches tags and checks out the ref detached, even with `--no-pull`. Otherwise it pulls fast-forward only unless told to skip. A plain pull from detached HEAD first switches to main.
3. The nearest reachable tag from `git describe --tags --abbrev=0`, minus a leading `v`, supplies `APP_VERSION` in the root environment file. Without a tag, the existing value stays. If the database service is running, [db-backup.sh](../../scripts/db-backup.sh) writes a timestamped SQL dump under `backups/` before Compose starts services. A first start may have no dump.
4. Compose rebuilds when forced with `--rebuild`, when Docker paths changed across checkout, or when the recorded build revision differs from the latest commit touching `docker/` or `docker-compose.yml`. The script waits for readiness, installs dependencies, builds assets, migrates, clears caches, optimizes in production and restarts the scheduler.
5. The smoke test requests `/up` through the mapped Nginx port with the host from `APP_URL`. After five failures it prints app logs, the previous SHA and a reminder to check backups, then exits 1.

CI skips rollback on SSH exit 3. Other deployment failures trigger a request for `finance rollback`. A manual code rollback uses the previous SHA as `DEPLOY_REF`. Neither a successful checkout nor a healthy HTTP response guarantees schema compatibility. Database recovery is separate and can lose writes made since the dump.

## Runner hardening checklist

These are outstanding operator checks. The repository cannot confirm live settings.

- [ ] Check which repositories share the runner, which services need LAN access and which credentials jobs can read. Review external contributions before allowing a run. A pull request can change its own workflow and target the runner directly.
- [ ] Confirm the repository requires approval for all external contributors. Review workflow changes and any scripts they execute before approval.
- [ ] In an isolated test environment, verify that the remote wrapper accepts only the intended application and one approved ref or rollback request. Reject extra arguments. Check a release-tag allowlist against existing tag conventions before enforcing it. The workflow's `v*` filter is broader than numeric three-part versions.
- [ ] Use a harmless stand-in to confirm SSH returns the wrapper's exact exit code for success, refusal (3) and failure (1). A lost refusal code could roll back a healthy release.
- [ ] Test a disposable, single-job runner with only the network access it needs. Verify cleanup after cancellation and confirm other workloads have a separate path before switching.

Changing the production delivery mechanism, deploying releases and restoring live data are outside this specification.
