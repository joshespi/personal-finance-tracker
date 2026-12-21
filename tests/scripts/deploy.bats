#!/usr/bin/env bats

# Run on Linux or in WSL with bats tests/scripts. Only the fixture uses Git.
setup() {
    export TMPDIR="$BATS_TEST_TMPDIR" HOME="$BATS_TEST_TMPDIR"
    export GIT_CONFIG_NOSYSTEM=1 GIT_ALLOW_PROTOCOL=file
    unset GIT_DIR GIT_WORK_TREE GIT_INDEX_FILE DEPLOY_REF
    cd "$BATS_TEST_TMPDIR"
    origin="$PWD/origin.git"
    git init -q --bare --initial-branch=main "$origin"
    change docker/Dockerfile
    git clone -q "$origin" server
    cd server
    mkdir scripts "$TMPDIR/bin"
    cp "$BATS_TEST_DIRNAME/../../scripts/deploy.sh" scripts/deploy.sh
    echo 'APP_URL=https://finance.test' > .env

    export CALLS="$TMPDIR/calls" REAL_GIT="$(command -v git)"
    cat > "$TMPDIR/bin/stub" <<'SH'
#!/bin/sh
name=${0##*/}
echo "$name $*" >> "$CALLS"
case "$name" in
    git) exec "$REAL_GIT" "$@" ;;
    flock) exit "${LOCK_STATUS:-0}" ;;
    docker)
        case "$*" in
            'compose ps --status running --services') echo db ;;
            'compose port nginx 80') echo 0.0.0.0:8080 ;;
        esac
        ;;
    curl) [ "$(grep -c '^curl ' "$CALLS")" -gt "${CURL_FAILURES:-0}" ] ;;
esac
SH
    chmod +x "$TMPDIR/bin/stub"
    for tool in git docker flock curl sleep; do
        ln -s stub "$TMPDIR/bin/$tool"
    done
    ln -s "$TMPDIR/bin/stub" scripts/db-backup.sh
}

# Advance the bare fixture directly. The server sees this change only on fetch.
change() {
    local parent=""
    if [ -n "${tip:-}" ]; then
        parent="from $tip"$'\n'
    fi
    git --git-dir="$origin" fast-import --quiet <<EOF
commit refs/heads/main
committer Fixture <fixture@example.test> 1700000000 +0000
data <<MSG
Change $1
MSG
${parent}M 100644 inline $1
data <<DATA
fixture $1
DATA

EOF
    tip=$(git --git-dir="$origin" rev-parse main)
    if [ -n "${2:-}" ]; then
        git --git-dir="$origin" update-ref "refs/tags/$2" "$tip"
    fi
}

deploy() {
    : > "$CALLS"
    run env PATH="$TMPDIR/bin:$PATH" sh scripts/deploy.sh "$@"
}

# .gitattributes forces LF; CRLF breaks the shebang on the server.
@test "deploy.sh has LF line endings" {
    ! grep -q $'\r' "$BATS_TEST_DIRNAME/../../scripts/deploy.sh"
}

@test "unknown option prints usage and exits 2" {
    deploy --unknown
    [ "$status" -eq 2 ]
    [[ "$output" == *'Usage: scripts/deploy.sh [--no-pull] [--rebuild]'* ]]
}

@test "missing .env exits 1" {
    mv .env env.saved
    deploy
    [ "$status" -eq 1 ]
    [[ "$output" == *'No .env found'* ]]
}

@test "absent or empty APP_URL refuses before Git or Docker" {
    for line in APP_ENV=production APP_URL= 'APP_URL=""'; do
        echo "$line" > .env
        deploy
        [ "$status" -eq 3 ]
        [[ "$output" == *'APP_URL is missing or empty'* ]]
        [ "$(grep -Ec '^(git|docker) ' "$CALLS")" -eq 0 ]
    done
}

@test "busy lock refuses before Git or Docker" {
    export LOCK_STATUS=1
    deploy
    [ "$status" -eq 3 ]
    grep -Fx 'flock -w 600 9' "$CALLS"
    [ "$(grep -Ec '^(git|docker) ' "$CALLS")" -eq 0 ]
}

@test "tracked edits refuse and list the path" {
    echo edit >> docker/Dockerfile
    deploy
    [ "$status" -eq 3 ]
    [[ "$output" == *'M docker/Dockerfile'* ]]
    [ "$(grep -c '^docker ' "$CALLS")" -eq 0 ]
}

@test "untracked files do not block deployment" {
    touch untracked
    deploy
    [ "$status" -eq 0 ]
    grep -q '^db-backup.sh ' "$CALLS"
    [ -f untracked ]
}

@test "DEPLOY_REF fetches and detaches even with --no-pull, then plain deploy updates main" {
    change app.php v1.2.3
    DEPLOY_REF=v1.2.3 deploy --no-pull
    [ "$status" -eq 0 ]
    grep -E '^git fetch .*--tags' "$CALLS"
    [ "$(grep -c '^git pull' "$CALLS")" -eq 0 ]
    [ "$(git rev-parse HEAD)" = "$tip" ]
    [ "$(git rev-parse --abbrev-ref HEAD)" = HEAD ]

    change other.php
    deploy
    [ "$status" -eq 0 ]
    grep -Fx 'git pull --ff-only' "$CALLS"
    [ "$(git branch --show-current)" = main ]
    [ "$(git rev-parse HEAD)" = "$tip" ]
}

@test "first deploy and Docker changes rebuild, app-only changes reuse images" {
    deploy
    [ "$status" -eq 0 ]
    grep -Fx 'docker compose up -d --build' "$CALLS"
    for file in docker/entrypoint.sh docker-compose.yml; do
        change "$file"
        deploy
        [ "$status" -eq 0 ]
        grep -Fx 'docker compose up -d --build' "$CALLS"
    done
    change app.php
    deploy
    [ "$status" -eq 0 ]
    grep -Fx 'docker compose up -d' "$CALLS"
    [ "$(grep -c -- '--build' "$CALLS")" -eq 0 ]
}

@test "--rebuild forces a build when nothing changed" {
    deploy
    [ "$status" -eq 0 ]
    deploy --no-pull
    [ "$status" -eq 0 ]
    grep -Fx 'docker compose up -d' "$CALLS"
    deploy --no-pull --rebuild
    [ "$status" -eq 0 ]
    grep -Fx 'docker compose up -d --build' "$CALLS"
}

@test "production skips dev dependencies and caches config" {
    printf 'APP_ENV=production\nAPP_URL=https://finance.test\n' > .env
    deploy
    [ "$status" -eq 0 ]
    grep -Fx 'docker compose exec -T app composer install --no-dev --optimize-autoloader --no-interaction' "$CALLS"
    grep -Fx 'docker compose exec -T app php artisan optimize' "$CALLS"

    echo 'APP_URL=https://finance.test' > .env
    deploy
    [ "$status" -eq 0 ]
    grep -Fx 'docker compose exec -T app composer install --optimize-autoloader --no-interaction' "$CALLS"
    [ "$(grep -c 'artisan optimize$' "$CALLS")" -eq 0 ]
}

@test "latest reachable tag sets APP_VERSION and replaces an existing version" {
    change first.php v1.0.0
    deploy
    [ "$status" -eq 0 ]
    grep -Fx 'APP_VERSION=1.0.0' .env
    change second.php v1.1.0
    change third.php
    deploy
    [ "$status" -eq 0 ]
    [ "$(grep '^APP_VERSION=' .env)" = APP_VERSION=1.1.0 ]
}

@test "health check uses only the host and stops on first success" {
    for url in finance.test https://finance.test finance.test:443/sub '"http://finance.test:80/path"' ; do
        echo "APP_URL=$url" > .env
        deploy --no-pull
        [ "$status" -eq 0 ]
        [ "$(grep -c '^curl ' "$CALLS")" -eq 1 ]
        grep -E '^curl .* -H Host: finance\.test http://localhost:8080/up$' "$CALLS"
    done
}

@test "health check retries until first success" {
    export CURL_FAILURES=2
    deploy
    [ "$status" -eq 0 ]
    [ "$(grep -c '^curl ' "$CALLS")" -eq 3 ]
    [ "$(grep -c '^sleep 3$' "$CALLS")" -eq 2 ]
}

@test "five failed checks exit 1 with the previous revision and backup hint" {
    before=$(git rev-parse HEAD)
    change app.php
    export CURL_FAILURES=5
    deploy
    [ "$status" -eq 1 ]
    [ "$(git rev-parse HEAD)" = "$tip" ]
    [ "$(grep -c '^curl ' "$CALLS")" -eq 5 ]
    [[ "$output" == *"DEPLOY_REF=$before scripts/deploy.sh"* ]]
    [[ "$output" == *'backups/'* ]]
}
