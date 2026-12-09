#!/usr/bin/env bash
# Run the OpenBao and backup scenarios against what setup.sh built.
#
#   sudo e2e/scenarios.sh                 all of them
#   sudo e2e/scenarios.sh rotation backups
#   sudo e2e/scenarios.sh --list
#
# Each check prints PASS or FAIL with what it saw. Exit status 1 if any failed.
#
# shellcheck disable=SC2016  # jq programs and in-container commands are single-quoted on purpose
set -euo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
# shellcheck source=lib/common.sh
. "$HERE/lib/common.sh"

ALL=(secret-deploy daemon-gating gateway-pin token-used token-expired token-stale clock-skew creation-path allowlist
    preview-no-secrets build-only-refused activity-causes usage-count rotation links backups no-leaks)

if [ "${1:-}" = --list ]; then
    printf '%s\n' "${ALL[@]}"
    exit 0
fi
if [ $# -gt 0 ]; then SELECTED=("$@"); else SELECTED=("${ALL[@]}"); fi
for name in "${SELECTED[@]}"; do
    [[ " ${ALL[*]} " == *" $name "* ]] || { echo "No scenario called $name (see --list)." >&2; exit 2; }
done

require_root
[ -f "$STATE/api.headers" ] || die_setup "run setup.sh first"
install -m 0644 "$HERE/lib/panel.php" "$LIB/"
# Commands run as other users start here: they can't read root's own folders.
cd "$E2E_ROOT"

RUN=$(date -u +%m%d%H%M%S)
RESULTS=$E2E_ROOT/results/$RUN
install -d -m 0700 "$RESULTS"
(umask 077 && touch "$STATE/values")

# ------------------------------------------------------------------ reporting

SCN_FAILED=0
pass() { printf '  PASS  %s\n' "$*"; }
fail() { printf '  FAIL  %s\n' "$*"; SCN_FAILED=1; }
die() { fail "$*"; exit 1; }
note() { printf '        %s\n' "$*"; }
show() { sed 's/^/        | /'; }

# check DESCRIPTION COMMAND...
check() {
    local what=$1
    shift
    if "$@" >/dev/null 2>&1; then pass "$what"; else fail "$what"; fi
}
refute() {
    local what=$1
    shift
    if "$@" >/dev/null 2>&1; then fail "$what"; else pass "$what"; fi
}
equals() { [ "$1" = "$2" ]; }
contains() { [[ "$1" == *"$2"* ]]; }

# ------------------------------------------------------------------ helpers

new_value() { printf 'e2eval-%s' "$(openssl rand -hex 20)"; }

# put_secret PATH KEY VALUE, remembering the value for the leak search.
put_secret() {
    printf '%s\n' "$3" >>"$STATE/values"
    bao_put "$1" "$2" "$3"
}

deploy_image() { # MACHINE_ID APP EXTRA_ENV_JSON [BUILD_JSON]
    local build=${4:-}
    [ -n "$build" ] || build='{}'
    api deploy_template "$(jq -n --argjson machine "$1" --arg name "$2" --argjson env "$3" --argjson build "$build" \
        '{machine: $machine, template: "docker-image", name: $name, image: "nginx:alpine", port: 80, free_address: false, extra_env: $env}
         + (if $build == {} then {} else {build: $build} end)')"
}

finish_job() { # JOB_ID [SECONDS]: sets JOB once it has finished
    local deadline=$((SECONDS + ${2:-900}))
    while :; do
        JOB=$(helper job "$1")
        case $(jq -r .state <<<"$JOB") in
            queued|running) ;;
            *) return 0 ;;
        esac
        [ "$SECONDS" -lt "$deadline" ] || die "job $1 did not finish in time"
        sleep 3
    done
}

job_state() { jq -r .state <<<"$JOB"; }
job_error() { jq -r '.error.message // ""' <<<"$JOB"; }
job_next() { jq -r '.error.next_step // .error.nextStep // ""' <<<"$JOB"; }
job_log() { jq -r '(.log // [])[-8:][]' <<<"$JOB" | show; }

queued_job() { # the job the last API call queued; sets JOB and JOB_ID
    [ "$API_STATUS" = 200 ] || die "$1: the API answered $API_STATUS: $(api_error)"
    JOB_ID=$(jq -r .data.jobId <<<"$API_BODY")
    finish_job "$JOB_ID"
}

expect_deploy() {
    queued_job "$1"
    if [ "$(job_state)" = succeeded ]; then
        pass "$1 (job $JOB_ID succeeded)"
    else
        job_log
        die "$1: job $(job_state): $(job_error)"
    fi
}

expect_failed_deploy() { # DESCRIPTION WORDS_IN_THE_ERROR
    queued_job "$1"
    note "job $(job_state): $(job_error)"
    check "$1: the deploy fails" equals "$(job_state)" failed
    check "$1: it says '$2'" contains "$(job_error)" "$2"
}

expect_refused() { # DESCRIPTION WORDS_IN_THE_ERROR
    note "API $API_STATUS: $(api_error)"
    check "$1: refused" equals "$API_STATUS" 422
    check "$1: it says '$2'" contains "$(api_error)" "$2"
}

container_id() { # NODE APP
    local ids
    ids=$(on_node "$1" docker ps -q --filter "label=com.serveros.app=$2")
    printf '%s' "${ids%%$'\n'*}"
}

container_env() {
    local id
    id=$(container_id "$1" "$2")
    [ -n "$id" ] || return 1
    on_node "$1" docker inspect --format '{{range .Config.Env}}{{println .}}{{end}}' "$id"
}

env_has() { # NODE APP NAME VALUE
    local env
    env=$(container_env "$1" "$2") || return 1
    grep -qxF -- "$3=$4" <<<"$env"
}

env_has_name() {
    local env
    env=$(container_env "$1" "$2") || return 1
    grep -q "^$3=" <<<"$env"
}

env_names() { container_env "$1" "$2" | cut -d= -f1 | grep . | sort | tr '\n' ' '; }

activities() { helper activity "$1" "$2"; } # ACTION SUBJECT
activity_count() { activities "$1" "$2" | jq length; }

tap_mode() { echo "$1" >"$TAP/mode"; }
tap_mark() { if [ -f "$TAP/requests.log" ]; then wc -l <"$TAP/requests.log"; else echo 0; fi; }
tap_since() { if [ -f "$TAP/requests.log" ]; then tail -n +"$(($1 + 1))" "$TAP/requests.log"; fi; }
secret_requests_since() { tap_since "$1" | jq -c 'select(.path | startswith("/v1/secret/") or startswith("/v1/sys/wrapping/"))'; }
node_ip() { docker inspect -f "{{(index .NetworkSettings.Networks \"$NET\").IPAddress}}" "$1"; }

openbao_id() { helper openbao "$WORKSPACE" | jq -r .id; }
account_label() { helper openbao "$WORKSPACE" | jq -r .label; }
set_paths() { # JSON array: what the account page's Allowed paths dialog saves
    web PUT "/$WORKSPACE/integrations/$(openbao_id)/openbao-paths" "$(jq -n --argjson paths "$1" '{paths: $paths}')"
}

repair_s3_key() { mc admin user add local "$S3_USER" "$(secret_get S3_SECRET_KEY)" >/dev/null; }

panel_setting() { # KEY VALUE: set it in the panel's .env and reload the panel
    grep -qxF "$1=$2" "$PANEL_DIR/.env" && return 0
    panel_env "$1" "$2"
    restart_panel
    wait_until 60 "the panel" curl -fsS --cacert "$CA" "$PANEL_URL/up"
}
keep_since() { panel_setting DAEMON_BACKUP_KEEP_SINCE "$1"; }

# The gateway the service runs: "test" (built from the daemon under test) or "pinned" (the self-hosted image's).
use_gateway() {
    install -m 0755 "$E2E_ROOT/bin/serveros-gateway-$1" "$E2E_ROOT/bin/serveros-gateway.new"
    mv "$E2E_ROOT/bin/serveros-gateway.new" "$E2E_ROOT/bin/serveros-gateway"
    systemctl restart serveros-e2e-gateway
    wait_until 60 "the gateway" curl -fsS "http://127.0.0.1:$GATEWAY_INTERNAL_PORT/healthz"
}
gateway_is() { cmp -s "$E2E_ROOT/bin/serveros-gateway" "$E2E_ROOT/bin/serveros-gateway-$1"; }
says_secrets() { [ "$(machine_json "$1" | jq -r .deploySecrets)" = "$2" ]; } # NODE true|false
says_path() { [ "$(machine_json "$1" | jq -r .deploySecretsPath)" = "$2" ]; } # NODE true|false
all_online() { machine_online "$NODE" && machine_online "$OLD_NODE" && machine_online "$NODE2"; }

# Whether a wrapping token is still unused, asked as root of the dev OpenBao (token over stdin).
token_unused() { jq -n --arg token "$1" '{token: $token}' | bao write -format=json sys/wrapping/lookup - >/dev/null 2>&1; }

# The scheduler (schedule:run every minute), as a real install has it.
scheduler() { systemctl "$1" serveros-e2e-scheduler.timer; }

# The first container of an app: by the daemon's label, or as a compose project.
any_container() { # NODE NAME
    local ids
    ids=$(on_node "$1" docker ps -q --filter "label=com.serveros.app=$2")
    [ -n "$ids" ] || ids=$(on_node "$1" docker ps -q --filter "label=com.docker.compose.project=serveros-$2")
    printf '%s' "${ids%%$'\n'*}"
}
any_env_has() { # NODE NAME KEY VALUE
    local id
    id=$(any_container "$1" "$2")
    [ -n "$id" ] || return 1
    on_node "$1" docker inspect --format '{{range .Config.Env}}{{println .}}{{end}}' "$id" | grep -qxF -- "$3=$4"
}
last_deploy_env() { # MACHINE_ID APP: the settings its newest deploy job stored
    local id
    id=$(helper jobs "$1" "$2" | jq -r '.[-1].id // empty')
    [ -n "$id" ] || { echo '{}'; return 0; }
    helper job "$id" | jq -c '.command.job.env // {}'
}

# ------------------------------------------------------------------ scenarios

scn_secret_deploy() {
    local app=shop-$RUN value mark requests read
    value=$(new_value)
    put_secret secret/shop DB_PASSWORD "$value"
    mark=$(tap_mark)

    deploy_image "$NODE_ID" "$app" "$(jq -n --arg plain "plain-$RUN" '{DB_PASSWORD: "bao://secret/shop#DB_PASSWORD", PLAIN_SETTING: $plain}')"
    expect_deploy "an app with DB_PASSWORD=bao://secret/shop#DB_PASSWORD deploys"
    printf '%s %s\n' "$app" "$JOB_ID" >"$RESULTS/shop"
    jq -r '(.log // [])[] | select(test("OpenBao"))' <<<"$JOB" | show

    check "the running container has the value OpenBao holds in DB_PASSWORD" env_has "$NODE" "$app" DB_PASSWORD "$value"
    check "the plain setting is there too" env_has "$NODE" "$app" PLAIN_SETTING "plain-$RUN"
    note "container settings: $(env_names "$NODE" "$app")"

    requests=$(secret_requests_since "$mark")
    show <<<"$requests"
    # Which of its own addresses the VM calls from varies, so: not from either machine.
    check "the panel asked for the secret wrapped" jq -se --arg node "$(node_ip "$NODE")" --arg old "$(node_ip "$OLD_NODE")" \
        'any(.[]; .path == "/v1/secret/data/shop" and .wrapped and .from != $node and .from != $old and .status == 200)' <<<"$requests"
    check "the machine unwrapped it, from its own address" jq -se --arg node "$(node_ip "$NODE")" \
        'any(.[]; .path == "/v1/sys/wrapping/unwrap" and .from == $node and .status == 200)' <<<"$requests"
    refute "nothing read a secret's data unwrapped" jq -se \
        'any(.[]; (.path | startswith("/v1/secret/data/")) and (.wrapped | not))' <<<"$requests"

    read=$(activities secret.read "$app")
    jq -c '.[].meta | del(.job)' <<<"$read" | show
    jq -r '.[].sentence' <<<"$read" | show
    check "one secret.read activity, naming secret/shop and DB_PASSWORD" jq -e \
        'length == 1 and .[0].meta.secrets == ["secret/shop"] and .[0].meta.settings == ["DB_PASSWORD"]' <<<"$read"
    check "it names the machine, the app, the job and the OpenBao account" jq -e --argjson machine "$NODE_ID" --arg app "$app" --arg job "$JOB_ID" --arg account "$(openbao_id)" \
        '.[0].machineId == $machine and .[0].subject == $app and (.[0].meta.job | tostring) == $job and (.[0].meta.integration | tostring) == $account and .[0].userId != null' <<<"$read"
    check "a person's deploy has no other cause" jq -e '.[0].meta | (has("trigger") or has("retry") or has("held")) | not' <<<"$read"
    check "the activity line says what was sent from where" equals "$(jq -r '.[0].after' <<<"$read")" "DB_PASSWORD from secret/shop (OpenBao at $(account_label))"
}

scn_daemon_gating() {
    local app=gate-$RUN plain=gate-plain-$RUN mark jobs
    check "$NODE said deploy_secrets in its hello" equals "$(machine_json "$NODE" | jq -r .deploySecrets)" true
    check "$OLD_NODE ($(machine_json "$OLD_NODE" | jq -r .daemonVersion)) did not" equals "$(machine_json "$OLD_NODE" | jq -r .deploySecrets)" false

    deploy_image "$OLD_ID" "$plain" '{"PLAIN_SETTING": "yes"}'
    expect_deploy "control: a plain app deploys on $OLD_NODE"

    trap 'panel_setting DAEMON_DEPLOY_SECRETS_SINCE "" || true' EXIT
    panel_setting DAEMON_DEPLOY_SECRETS_SINCE ""
    note "DAEMON_DEPLOY_SECRETS_SINCE unset: the panel can't tell the daemon from the gateway"
    mark=$(tap_mark)
    deploy_image "$OLD_ID" "$app" '{"DB_PASSWORD": "bao://secret/shop#DB_PASSWORD"}'
    expect_refused "a reference on a daemon without deploy_secrets" "This machine’s daemon, or the gateway between it and ServerOS, is too old to fetch secrets from OpenBao"

    panel_setting DAEMON_DEPLOY_SECRETS_SINCE "${DAEMON_VERSION#v}"
    note "DAEMON_DEPLOY_SECRETS_SINCE=${DAEMON_VERSION#v}: $OLD_NODE runs ${OLD_DAEMON_VERSION#v}, below it"
    deploy_image "$OLD_ID" "$app" '{"DB_PASSWORD": "bao://secret/shop#DB_PASSWORD"}'
    expect_refused "with the version set, the daemon is named" "This machine’s daemon can’t fetch secrets from OpenBao yet. Update it"
    refute "and the gateway isn't blamed" contains "$(api_error)" "gateway"
    panel_setting DAEMON_DEPLOY_SECRETS_SINCE ""
    jobs=$(helper jobs "$OLD_ID" "$app")
    show <<<"$jobs"
    check "the jobs are kept as refused" jq -e 'length == 2 and all(.[]; .state == "refused")' <<<"$jobs"
    check "OpenBao was not asked for anything" equals "$(secret_requests_since "$mark")" ""
    check "no secret.read activity" equals "$(activity_count secret.read "$app")" 0
    check "no container was started" equals "$(container_id "$OLD_NODE" "$app")" ""
}

token_used_logged() { [ "$(activity_count secret.token_used "$1")" -ge 1 ]; }

scn_token_used() {
    local app=used-$RUN first entries
    tap_mode steal
    note "the relay unwraps each token once before the machine gets to it"
    deploy_image "$NODE_ID" "$app" '{"DB_PASSWORD": "bao://secret/shop#DB_PASSWORD"}'
    expect_failed_deploy "a token something else used" "something else unwrapped it first"
    first=$JOB_ID

    wait_until 90 "the secret.token_used activity" token_used_logged "$app" \
        || die "no secret.token_used activity arrived"
    entries=$(activities secret.token_used "$app")
    jq -c '.[].meta' <<<"$entries" | show
    check "one secret.token_used activity, naming the setting" jq -e 'length == 1 and (.[0].meta.settings | index("DB_PASSWORD")) != null' <<<"$entries"

    api redeploy_app "$(jq -n --argjson machine "$NODE_ID" --arg app "$app" --arg job "$first" '{machine: $machine, app: $app, job: $job}')"
    expect_failed_deploy "sent again, used again" "something else unwrapped it first"
    sleep 20
    check "still one secret.token_used activity (once per app and machine in 5 minutes)" equals "$(activity_count secret.token_used "$app")" 1
    check "no container was started" equals "$(container_id "$NODE" "$app")" ""
}

scn_token_expired() {
    local app=expired-$RUN
    tap_mode short-ttl
    note "the relay asks for 5 second tokens and holds the unwrap for 9 seconds"
    deploy_image "$NODE_ID" "$app" '{"DB_PASSWORD": "bao://secret/shop#DB_PASSWORD"}'
    expect_failed_deploy "a token that ran out" "ran out before it could be used"
    sleep 30
    check "no secret.token_used activity for a token that only ran out" equals "$(activity_count secret.token_used "$app")" 0
    check "no container was started" equals "$(container_id "$NODE" "$app")" ""
}

scn_allowlist() {
    local app=allow-$RUN inside outside count mark
    inside=$(new_value)
    outside=$(new_value)
    put_secret secret/apps/ok KEY "$inside"
    put_secret secret/other KEY "$outside"
    trap 'set_paths "[]" || true' EXIT

    set_paths '["secret/apps"]'
    note "allowed paths: secret/apps"
    deploy_image "$NODE_ID" "$app" '{"ALLOWED": "bao://secret/apps/ok#KEY"}'
    expect_deploy "a reference inside the list deploys"

    count=$(helper jobs "$NODE_ID" "$app" | jq length)
    api update_app_settings "$(jq -n --argjson machine "$NODE_ID" --arg app "$app" '{machine: $machine, app: $app, set: {OUTSIDE: "bao://secret/other#KEY"}}')"
    expect_refused "saving a reference outside the list" "secret/other"
    check "the refusal is about the list" contains "$(api_error)" "allow"
    check "no deploy was made for the refused save" equals "$(helper jobs "$NODE_ID" "$app" | jq length)" "$count"

    set_paths '[]'
    note "allowed paths: empty"
    api update_app_settings "$(jq -n --argjson machine "$NODE_ID" --arg app "$app" '{machine: $machine, app: $app, set: {OUTSIDE: "bao://secret/other#KEY"}}')"
    expect_deploy "with an empty list, any path saves and deploys"
    check "the container has both values" env_has "$NODE" "$app" OUTSIDE "$outside"

    set_paths '["secret/apps"]'
    note "allowed paths narrowed to secret/apps again; OUTSIDE is already saved"
    mark=$(tap_mark)
    api redeploy_app "$(jq -n --argjson machine "$NODE_ID" --arg app "$app" '{machine: $machine, app: $app}')"
    expect_refused "deploying a saved reference outside the list" "secret/other"
    refute "OpenBao was not asked for secret/other" grep -q '/v1/secret/data/other' <<<"$(secret_requests_since "$mark")"
    check "the running app is untouched" env_has "$NODE" "$app" ALLOWED "$inside"

    set_paths '["secret/app"]'
    note "allowed paths: secret/app (must not cover secret/apps)"
    api redeploy_app "$(jq -n --argjson machine "$NODE_ID" --arg app "$app" '{machine: $machine, app: $app}')"
    expect_refused "a path that only shares a prefix" "allow"

    set_paths '[]'
    api redeploy_app "$(jq -n --argjson machine "$NODE_ID" --arg app "$app" '{machine: $machine, app: $app}')"
    expect_deploy "the empty list allows it all again"
}

scn_preview_no_secrets() {
    local app=web-$RUN project=e2e-$RUN value opened preview mark job_id env
    value=$(new_value)
    put_secret secret/shop DB_PASSWORD "$value"

    api deploy_from_git "$(jq -n --argjson machine "$NODE_ID" --arg repo "$TEST_REPO" --arg ref "$TEST_REPO_COMMIT" --arg name "$app" --argjson port "$TEST_REPO_PORT" \
        '{machine: $machine, repo: $repo, ref: $ref, name: $name, port: $port}')"
    expect_deploy "the production app builds from $TEST_REPO_NAME"
    api update_app_settings "$(jq -n --argjson machine "$NODE_ID" --arg app "$app" --arg flag "kept-$RUN" \
        '{machine: $machine, app: $app, set: {GREETING: "bao://secret/shop#DB_PASSWORD", PLAIN_FLAG: $flag}}')"
    expect_deploy "production deploys with GREETING from OpenBao"
    check "control: production has the value" env_has "$NODE" "$app" GREETING "$value"

    api_ok create_project "$(jq -n --arg name "$project" '{name: $name}')" || die "could not make a project"
    # The project takes it once the machine's next scan lists its container.
    api rescan_machine "$(jq -n --argjson machine "$NODE_ID" '{machine: $machine}')"
    # shellcheck disable=SC2317  # called by wait_until
    add_to_project() {
        api add_to_project "$(jq -n --arg project "$project" --argjson machine "$NODE_ID" --arg service "$app" \
            '{project: $project, machine: $machine, service: $service}')"
        [ "$API_STATUS" = 200 ]
    }
    wait_until 120 "the app to be added to the project" add_to_project || die "could not add the app to the project: $(api_error)"

    note "opening pull request #1 with Previews::opened(), what the GitHub webhook calls"
    mark=$(tap_mark)
    opened=$(helper preview-open "$WORKSPACE" "$project" 1 "$TEST_REPO_COMMIT" "$NODE_ID" "$TEST_REPO_NAME")
    show <<<"$opened"
    preview=$(jq -r '.apps[0].name // empty' <<<"$opened")
    if [ -z "$preview" ]; then
        activities project.preview_skipped "#1 in $project" | show
        die "no preview app was made"
    fi
    [ "$preview" != "$app" ] || die "the preview has the production app's name"
    job_id=$(helper jobs "$NODE_ID" "$preview" | jq -r '.[-1].id // empty')
    [ -n "$job_id" ] || die "no deploy was queued for $preview"
    finish_job "$job_id"
    check "the preview deploys" equals "$(job_state)" succeeded
    env=$(jq -c '.command.job.env' <<<"$JOB")
    note "preview job settings: $(jq -c 'keys' <<<"$env")"
    check "the preview job has no GREETING" jq -e 'has("GREETING") | not' <<<"$env"
    check "other settings carry over" jq -e 'has("PLAIN_FLAG")' <<<"$env"
    refute "no bao:// anywhere in the preview job" grep -q 'bao://' <<<"$(jq -c .command <<<"$JOB")"
    check "OpenBao was not asked for anything" equals "$(secret_requests_since "$mark")" ""
    check "no secret.read activity for the preview" equals "$(activity_count secret.read "$preview")" 0
    check "the preview container is running" test -n "$(container_id "$NODE" "$preview")"
    refute "the preview container has no GREETING" env_has_name "$NODE" "$preview" GREETING
    helper preview-close "$WORKSPACE" "$project" 1 >/dev/null || note "closing the preview failed (not part of the check)"
}

scn_build_only_refused() {
    local refused=build-only-$RUN app=build-$RUN value mark body id image baked
    value=$(new_value)
    put_secret secret/shop DB_PASSWORD "$value"
    body() {
        jq -n --argjson machine "$NODE_ID" --arg name "$1" --arg flag "$2" --arg repo "$TEST_REPO" --arg ref "$TEST_REPO_COMMIT" --argjson port "$TEST_REPO_PORT" \
            '{machine: $machine, template: "custom-dockerfile", name: $name, repo: $repo, ref: $ref, port: $port, free_address: false,
              extra_env: {BUILD_ONLY: "bao://secret/shop#DB_PASSWORD"}, env_flags: {BUILD_ONLY: $flag}}'
    }

    mark=$(tap_mark)
    api deploy_template "$(body "$refused" build)"
    expect_refused "a build-only reference" "only the running app gets those"
    check "the job is refused" jq -e 'length == 1 and .[0].state == "refused"' <<<"$(helper jobs "$NODE_ID" "$refused")"
    check "OpenBao was not asked for anything" equals "$(secret_requests_since "$mark")" ""

    api deploy_template "$(body "$app" both)"
    expect_deploy "control: the same reference for build and runtime deploys"
    check "the running app has the value" env_has "$NODE" "$app" BUILD_ONLY "$value"
    id=$(container_id "$NODE" "$app")
    image=$(on_node "$NODE" docker inspect -f '{{.Image}}' "$id")
    baked=$(on_node "$NODE" docker history --no-trunc "$image"; on_node "$NODE" docker image inspect "$image")
    refute "the built image holds neither the value" grep -qF -- "$value" <<<"$baked"
    refute "nor the reference" grep -q 'bao://' <<<"$baked"
}

scn_rotation() {
    local app=rot-$RUN path=secret/rot-$RUN v1 v2 v3 changed jobs job_id output since deadline read
    v1=$(new_value) v2=$(new_value) v3=$(new_value)
    newer() { helper openbao "$WORKSPACE" | jq -c --arg key "$NODE_ID:$app" '.settings.apps[$key].newer // {} | keys? // []'; }
    secrets_check() { output=$(artisan secrets:check); show <<<"$output"; }

    put_secret "$path" DB_PASSWORD "$v1"
    deploy_image "$NODE_ID" "$app" "$(jq -n --arg ref "bao://$path#DB_PASSWORD" '{DB_PASSWORD: $ref}')"
    expect_deploy "the app deploys with version 1"
    secrets_check
    check "nothing to notice yet" equals "$(activity_count secret.changed "$app")" 0

    put_secret "$path" DB_PASSWORD "$v2"
    note "version 2 written; running secrets:check (the scheduler runs it every 15 minutes)"
    secrets_check
    changed=$(activities secret.changed "$app")
    jq -c '.[].meta' <<<"$changed" | show
    check "one secret.changed activity naming $path" jq -e --arg path "$path" 'length == 1 and .[0].meta.secrets == [$path]' <<<"$changed"
    check "the account lists the app as waiting" equals "$(newer)" "[\"$path\"]"
    check "the account's page says so" contains "$(helper openbao-usage "$WORKSPACE")" "$app on $NODE was deployed with an older version of $path"
    check "without the switch nothing is deployed" equals "$(helper jobs "$NODE_ID" "$app" | jq length)" 1
    check "the container still has version 1" env_has "$NODE" "$app" DB_PASSWORD "$v1"
    secrets_check
    check "a second check adds no second notice" equals "$(activity_count secret.changed "$app")" 1

    web PUT "/$WORKSPACE/machines/$NODE_ID/apps/$app/settings" '{"redeploy_on_secret_change": true}'
    note "turned on 'Deploy again when a secret changes' (the app page's switch)"
    put_secret "$path" DB_PASSWORD "$v3"
    note "version 3 written; now the panel's scheduler runs (schedule:run every minute, as a real install has it)"
    note "and nothing runs secrets:check by hand: it runs at the next quarter hour ($(date -u +%H:%M:%S) now)"
    since=$(date -u '+%Y-%m-%d %H:%M:%S')
    trap 'scheduler stop || true' EXIT
    scheduler start
    deadline=$((SECONDS + 1080))
    until [ -n "$(helper jobs "$NODE_ID" "$app" | jq -r '[.[] | select(.trigger == "secret")][-1].id // empty')" ]; do
        [ "$SECONDS" -lt "$deadline" ] || die "the scheduler did not deploy the app again within 18 minutes"
        sleep 10
    done
    note "a deploy with trigger 'secret' appeared at $(date -u +%H:%M:%S)"
    sleep 5
    scheduler stop
    journalctl --no-pager -u serveros-e2e-scheduler --since "$since" | grep -F 'secrets:check' | show || true
    check "the scheduler ran secrets:check" grep -qF 'secrets:check' <<<"$(journalctl --no-pager -u serveros-e2e-scheduler --since "$since")"
    changed=$(activities secret.changed "$app")
    jq -c '.[-1].meta' <<<"$changed" | show
    check "a notice that says the deploy started" jq -e 'length == 2 and .[-1].meta.redeploy == "started"' <<<"$changed"
    jobs=$(helper jobs "$NODE_ID" "$app")
    job_id=$(jq -r '[.[] | select(.trigger == "secret")][-1].id // empty' <<<"$jobs")
    [ -n "$job_id" ] || die "no deploy with trigger 'secret' was made"
    finish_job "$job_id"
    check "the deploy again succeeds" equals "$(job_state)" succeeded
    check "the container has version 3" env_has "$NODE" "$app" DB_PASSWORD "$v3"
    read=$(activities secret.read "$app" | jq -c '.[-1]')
    note "$(jq -r .sentence <<<"$read")"
    check "its secret.read names the cause: a secret changed" jq -e --arg job "$job_id" --argjson machine "$NODE_ID" \
        '.meta.trigger == "secret" and (.meta.job | tostring) == $job and .machineId == $machine' <<<"$read"
    check "the line says 'after a secret changed in OpenBao'" contains "$(jq -r .after <<<"$read")" "after a secret changed in OpenBao"
    check "nothing is waiting any more" equals "$(newer)" "[]"
    secrets_check
    check "no further notice or deploy" equals "$(activity_count secret.changed "$app") $(helper jobs "$NODE_ID" "$app" | jq length)" "2 2"
}

# --- daemon#55 and #199: the gateway, the clock, where a token was made ---

SHOP_REF='{"DB_PASSWORD": "bao://secret/shop#DB_PASSWORD"}'
from_node() { # NODE PATH < requests: whether NODE asked for PATH
    jq -se --arg node "$(node_ip "$1")" --arg path "$2" 'any(.[]; .from == $node and .path == $path)'
}

scn_gateway_pin() {
    local ref commit app=pin-$RUN plain=pin-plain-$RUN mark
    read -r ref commit <"$STATE/gateway-pinned.ref"
    note "docker/self-hosted/Dockerfile builds the gateway from $ref ($commit)"
    refute "that gateway's Hello has no deploy_secrets field" grep -q deploy_secrets "$PINNED_GATEWAY_DIR/crates/daemon-protocol/src/messages.rs"
    trap 'use_gateway test || true; panel_setting DAEMON_DEPLOY_SECRETS_SINCE "" || true' EXIT
    panel_setting DAEMON_DEPLOY_SECRETS_SINCE "${DAEMON_VERSION#v}"
    note "DAEMON_DEPLOY_SECRETS_SINCE=${DAEMON_VERSION#v}"

    use_gateway pinned
    note "the gateway service now runs the pinned build"
    wait_until 180 "$NODE's hello through the pinned gateway" says_secrets "$NODE" false \
        || die "$NODE still says deploy_secrets behind the pinned gateway, or never reconnected"
    pass "behind the pinned gateway the panel sees no deploy_secrets from $NODE ($(machine_json "$NODE" | jq -r .daemonVersion))"
    wait_until 120 "the machines" all_online || die "the machines did not come back online behind the pinned gateway"

    deploy_image "$NODE_ID" "$plain" '{"PLAIN_SETTING": "yes"}'
    expect_deploy "control: a plain app deploys through the pinned gateway"
    mark=$(tap_mark)
    deploy_image "$NODE_ID" "$app" "$SHOP_REF"
    expect_refused "a reference on an up-to-date daemon behind the pinned gateway" "the gateway between it and ServerOS is older and leaves that out. Update the gateway"
    deploy_image "$OLD_ID" "$app" "$SHOP_REF"
    expect_refused "on $OLD_NODE, whose daemon is older, the daemon is named" "This machine’s daemon can’t fetch secrets from OpenBao yet"
    check "OpenBao was not asked for anything" equals "$(secret_requests_since "$mark")" ""

    use_gateway test
    wait_until 180 "$NODE's hello through the test gateway" says_secrets "$NODE" true \
        || die "$NODE does not say deploy_secrets again behind the test gateway"
    pass "back on the gateway built from the daemon under test, $NODE says deploy_secrets again"
    wait_until 120 "the machines" all_online || die "the machines did not come back online"
    deploy_image "$NODE_ID" "$app" "$SHOP_REF"
    expect_deploy "the same deploy goes through the gateway under test"
    check "the container has DB_PASSWORD" env_has_name "$NODE" "$app" DB_PASSWORD
}

scn_token_stale() {
    local app=stale-$RUN mark requests token
    tap_mode stale
    note "the relay tells the panel each wrapping token was made 10 minutes ago, so its expires_at has passed when the machine gets it"
    mark=$(tap_mark)
    deploy_image "$NODE_ID" "$app" "$SHOP_REF"
    expect_failed_deploy "a token that ran out before the machine asked OpenBao" "ran out before it could be used: the deploy waited too long to start, or this machine's clock is ahead"
    note "error: $(jq -c .error <<<"$JOB")"
    check "the next step says to check this machine's clock" contains "$(job_next)" "timedatectl status"
    requests=$(secret_requests_since "$mark")
    show <<<"$requests"
    refute "the machine asked OpenBao nothing" jq -se --arg node "$(node_ip "$NODE")" 'any(.[]; .from == $node)' <<<"$requests"
    token=$(tail -n1 "$TAP/tokens")
    check "OpenBao still has the token, unused" token_unused "$token"
    sleep 15
    check "no secret.token_used activity" equals "$(activity_count secret.token_used "$app")" 0
    check "no container was started" equals "$(container_id "$NODE" "$app")" ""
}

scn_clock_skew() {
    local app=skew-$RUN app2=nodate-$RUN
    tap_mode steal-skew
    note "the relay unwraps each token first, and dates its answer to the machine 400 seconds ahead"
    deploy_image "$NODE_ID" "$app" "$SHOP_REF"
    expect_failed_deploy "a token turned down after it ran out by OpenBao's Date" "ran out before it could be used, by OpenBao's own clock"
    check "the message names this machine's clock and by how much" grep -qE "This machine's clock is [0-9]+ seconds behind OpenBao's" <<<"$(job_error)"
    check "and how to check it" contains "$(job_error)" "timedatectl status"
    sleep 20
    check "a token that ran out by OpenBao's clock raises no secret.token_used" equals "$(activity_count secret.token_used "$app")" 0

    tap_mode steal-nodate
    note "the same, but the answer's Date can't be read: the machine goes by its own clock"
    deploy_image "$NODE_ID" "$app2" "$SHOP_REF"
    expect_failed_deploy "a token turned down before it ran out by this machine's clock" "something else unwrapped it first, or this machine's clock is behind"
    note "next step: $(job_next)"
    check "the next step says to look in the audit log, then at the clock" contains "$(job_next)" "If nothing did, the clock is the cause"
    wait_until 90 "the secret.token_used activity" token_used_logged "$app2" || die "no secret.token_used activity arrived"
    activities secret.token_used "$app2" | jq -c '.[].meta' | show
    check "a token turned down before it ran out still raises secret.token_used" equals "$(activity_count secret.token_used "$app2")" 1
    check "no container was started" equals "$(container_id "$NODE" "$app") $(container_id "$NODE" "$app2")" " "
}

scn_creation_path() {
    local good=path-ok-$RUN wrapped=path-wrap-$RUN other=path-other-$RUN older=path-older-$RUN mark requests token
    trap 'tap_mode pass' EXIT
    check "$NODE ($(machine_json "$NODE" | jq -r .daemonVersion)) says deploy_secrets_path in its hello" says_path "$NODE" true
    check "$NODE2, whose daemon is from before #55, does not" says_path "$NODE2" false

    mark=$(tap_mark)
    deploy_image "$NODE_ID" "$good" "$SHOP_REF"
    expect_deploy "control: a token made by reading secret/data/shop deploys on $NODE"
    requests=$(secret_requests_since "$mark")
    show <<<"$requests"
    check "the machine looked the token up (the panel sent its path), then unwrapped it" jq -se --arg node "$(node_ip "$NODE")" \
        '[.[] | select(.from == $node) | .path] | (index("/v1/sys/wrapping/lookup") // 99) < (index("/v1/sys/wrapping/unwrap") // -1)' <<<"$requests"

    tap_mode swap-wrap
    note "the relay answers the panel's wrapped read with a token it made with sys/wrapping/wrap"
    mark=$(tap_mark)
    deploy_image "$NODE_ID" "$wrapped" "$SHOP_REF"
    expect_failed_deploy "a token made with sys/wrapping/wrap" "was made with sys/wrapping/wrap, which wraps whatever it is given, not by reading a secret, so it wasn't unwrapped"
    requests=$(secret_requests_since "$mark")
    show <<<"$requests"
    check "the machine looked it up" from_node "$NODE" /v1/sys/wrapping/lookup <<<"$requests"
    refute "and never unwrapped it" from_node "$NODE" /v1/sys/wrapping/unwrap <<<"$requests"
    token=$(tail -n1 "$TAP/swapped")
    check "OpenBao still has that token, unused" token_unused "$token"

    tap_mode swap-path
    note "the relay answers the panel's wrapped read of secret/shop with a token for secret/e2e-decoy"
    mark=$(tap_mark)
    deploy_image "$NODE_ID" "$other" "$SHOP_REF"
    expect_failed_deploy "a token made by reading another secret" "not secret/data/shop, so it wasn't unwrapped"
    check "the message names where it was made" contains "$(job_error)" "was made for secret/data/e2e-decoy"
    requests=$(secret_requests_since "$mark")
    refute "the machine never unwrapped it" from_node "$NODE" /v1/sys/wrapping/unwrap <<<"$requests"
    token=$(tail -n1 "$TAP/swapped")
    check "OpenBao still has that token, unused" token_unused "$token"
    check "no container was started for either" equals "$(container_id "$NODE" "$wrapped") $(container_id "$NODE" "$other")" " "

    tap_mode pass
    mark=$(tap_mark)
    deploy_image "$NODE2_ID" "$older" "$SHOP_REF"
    expect_deploy "control: on $NODE2, sent no path, it deploys as before"
    requests=$(secret_requests_since "$mark")
    show <<<"$requests"
    check "$NODE2 unwrapped the token" from_node "$NODE2" /v1/sys/wrapping/unwrap <<<"$requests"
    refute "and looked nothing up" from_node "$NODE2" /v1/sys/wrapping/lookup <<<"$requests"
    check "its container has DB_PASSWORD" env_has_name "$NODE2" "$older" DB_PASSWORD
}

# --- #198: what the activity log and the account page say ---

C1=fee28f90e528190aae0a95e6ed7465c896721968 # older commits of $TEST_REPO_NAME, so pushes have something new
C2=b14fbb192182ea532dd43e806ca6dd544f672973

scn_activity_causes() {
    local app=cause-$RUN first retry pushed push_id url status body hook_id reads
    api deploy_from_git "$(jq -n --argjson machine "$NODE_ID" --arg repo "$TEST_REPO" --arg ref "$C1" --arg name "$app" --argjson port "$TEST_REPO_PORT" \
        '{machine: $machine, repo: $repo, ref: $ref, name: $name, port: $port}')"
    expect_deploy "the app builds from $TEST_REPO_NAME at ${C1:0:7}"
    api update_app_settings "$(jq -n --argjson machine "$NODE_ID" --arg app "$app" '{machine: $machine, app: $app, set: {DB_PASSWORD: "bao://secret/shop#DB_PASSWORD"}}')"
    expect_deploy "a person deploys it with DB_PASSWORD from OpenBao"
    first=$JOB_ID

    echo "  -- sent again, and a push held until it finished"
    tap_mode slow
    note "the relay holds each unwrap for 10 seconds (the daemon waits 15), so the deploy is still running when the push comes"
    api redeploy_app "$(jq -n --argjson machine "$NODE_ID" --arg app "$app" --arg job "$first" '{machine: $machine, app: $app, job: $job}')"
    [ "$API_STATUS" = 200 ] || die "redeploy_app answered $API_STATUS: $(api_error)"
    retry=$(jq -r .data.jobId <<<"$API_BODY")
    sleep 3
    pushed=$(helper push "$WORKSPACE" "$NODE_ID" "$app" "$TEST_REPO_NAME" "$C2")
    note "DeployOnPush::handle(), what the GitHub push webhook calls, for ${C2:0:7}: $pushed"
    check "the push started a deploy" jq -e '.started == 1' <<<"$pushed"
    push_id=$(helper jobs "$NODE_ID" "$app" | jq -r '[.[] | select(.trigger == "push")][-1].id // empty')
    [ -n "$push_id" ] || die "no push deploy was queued"
    check "it waits for the deploy before it" jq -e --arg id "$push_id" '.[] | select((.id | tostring) == $id) | .held' <<<"$(helper jobs "$NODE_ID" "$app")"
    finish_job "$retry"
    check "the deploy sent again succeeds" equals "$(job_state)" succeeded
    finish_job "$push_id"
    check "the held push is released and succeeds" equals "$(job_state)" succeeded
    tap_mode pass

    echo "  -- a GitHub push to the app's deploy hook"
    web POST "/$WORKSPACE/machines/$NODE_ID/apps/$app/hook" '{}' || die "could not make a deploy hook"
    url=$(jq -r .url <<<"$WEB_BODY")
    body=$(jq -n --arg ref "refs/heads/$(jq -r .branch <<<"$pushed")" --arg after "$TEST_REPO_COMMIT" '{ref: $ref, after: $after, deleted: false}')
    status=$(curl -sS --cacert "$CA" -o "$RESULTS/hook.json" -w '%{http_code}' -X POST -H 'Content-Type: application/json' -H 'X-GitHub-Event: push' --data-binary "$body" "$url")
    note "the hook answered $status: $(cat "$RESULTS/hook.json")"
    check "the hook took the push" equals "$status" 202
    hook_id=$(jq -r '.jobId // empty' "$RESULTS/hook.json")
    [ -n "$hook_id" ] || die "the hook queued no deploy"
    finish_job "$hook_id"
    check "the hook's deploy succeeds" equals "$(job_state)" succeeded

    reads=$(activities secret.read "$app")
    jq -r '.[].sentence' <<<"$reads" | show
    check "four secret.read entries, each for $app on $NODE" jq -e --argjson machine "$NODE_ID" --arg app "$app" \
        'length == 4 and all(.[]; .subject == $app and .machineId == $machine)' <<<"$reads"
    check "each names its own job" jq -e --arg a "$first" --arg b "$retry" --arg c "$push_id" --arg d "$hook_id" \
        '[.[].meta.job | tostring] == [$a, $b, $c, $d]' <<<"$reads"
    local label
    label="DB_PASSWORD from secret/shop (OpenBao at $(account_label))"
    check "a person's deploy: no cause" equals "$(jq -r '.[0].after' <<<"$reads")" "$label"
    check "sent again: 'for a deploy sent again'" equals "$(jq -r '.[1].after' <<<"$reads")" "$label, for a deploy sent again"
    check "a held push: 'after a push to its repository, once the deploy before it finished'" \
        equals "$(jq -r '.[2].after' <<<"$reads")" "$label, after a push to its repository, once the deploy before it finished"
    check "a GitHub push to the hook: 'from a GitHub push to its deploy hook'" \
        equals "$(jq -r '.[3].after' <<<"$reads")" "$label, from a GitHub push to its deploy hook"
    check "the meta behind them" jq -e '[.[].meta | {trigger, held, retry}] == [{trigger: null, held: null, retry: null}, {trigger: null, held: null, retry: true}, {trigger: "push", held: true, retry: null}, {trigger: "hook:github", held: null, retry: null}]' <<<"$reads"
    note "the rotation scenario checks the cause of a deploy a changed secret started"
}

usage_count() { helper openbao-usage "$WORKSPACE" | jq -r '[.[] | capture("^(?<n>[0-9]+) apps? read")][0].n // "0"'; }
usage_last() { helper openbao-usage "$WORKSPACE" | jq -r '.[] | select(startswith("Last: "))'; }

scn_usage_count() {
    local app=twin-$RUN before
    helper openbao-usage "$WORKSPACE" | jq -r '.[]' | show
    before=$(usage_count)
    note "the account's page counts $before apps now"
    deploy_image "$NODE_ID" "$app" "$SHOP_REF"
    expect_deploy "$app deploys on $NODE"
    check "one more app ($((before + 1)))" equals "$(usage_count)" "$((before + 1))"
    deploy_image "$NODE2_ID" "$app" "$SHOP_REF"
    expect_deploy "an app with the same name deploys on $NODE2"
    check "two apps of the same name on two machines count as two ($((before + 2)))" equals "$(usage_count)" "$((before + 2))"
    check "the last read is $app on $NODE2" contains "$(usage_last)" "Last: $app on $NODE2,"
    api redeploy_app "$(jq -n --argjson machine "$NODE_ID" --arg app "$app" '{machine: $machine, app: $app}')"
    expect_deploy "$app on $NODE deploys again"
    check "the same app again adds nothing ($((before + 2)))" equals "$(usage_count)" "$((before + 2))"
    check "the last read is now $app on $NODE" contains "$(usage_last)" "Last: $app on $NODE,"
    helper openbao-usage "$WORKSPACE" | jq -r '.[]' | show
}

# --- #199: project links when a database's login is in OpenBao ---

link_state() { helper links "$WORKSPACE" "$1" | jq -r --arg app "$2" '.[] | select(.app == $app) | .state'; }
deploys_of() { helper jobs "$NODE_ID" "$1" | jq length; }

wait_new_deploy() { # APP COUNT_BEFORE: the deploy a link queued, finished
    local deadline=$((SECONDS + 60)) id
    until [ "$(deploys_of "$1")" -gt "$2" ]; do
        [ "$SECONDS" -lt "$deadline" ] || die "no deploy of $1 was queued"
        sleep 2
    done
    id=$(helper jobs "$NODE_ID" "$1" | jq -r '.[-1].id')
    finish_job "$id"
    check "$1's deploy for the link succeeds" equals "$(job_state)" succeeded
}

scn_links() {
    local project=links-$RUN pg=pg-$RUN mongo=mongo-$RUN a=links-a-$RUN b=links-b-$RUN c=links-c-$RUN
    local db=secret/db-$RUN mdb=secret/mongo-$RUN pass url mpass muri answer count env
    pass=$(new_value) url="postgres://app:$(new_value)@db.invalid:5432/app" mpass=$(new_value) muri="mongodb://admin:$(new_value)@mongo.invalid:27017"
    printf '%s\n' "$url" "$muri" >>"$STATE/values"
    put_secret "$db" PASSWORD "$pass"
    E2E_PASS=$pass E2E_URL=$url jq -n '{PASSWORD: env.E2E_PASS, URL: env.E2E_URL}' | bao kv put "$db" - >/dev/null
    E2E_PASS=$mpass E2E_URI=$muri jq -n '{PASSWORD: env.E2E_PASS, URI: env.E2E_URI}' | bao kv put "$mdb" - >/dev/null
    printf '%s\n' "$mpass" >>"$STATE/values"

    echo "  -- PostgreSQL with its password in OpenBao"
    api deploy_template "$(jq -n --argjson machine "$NODE_ID" --arg name "$pg" --arg ref "bao://$db#PASSWORD" \
        '{machine: $machine, template: "postgres", name: $name, port: 25432, env: {POSTGRES_PASSWORD: $ref}}')"
    expect_deploy "PostgreSQL deploys with POSTGRES_PASSWORD=bao://$db#PASSWORD"
    check "its container has the password from OpenBao" any_env_has "$NODE" "$pg" POSTGRES_PASSWORD "$pass"
    deploy_image "$NODE_ID" "$a" '{"DATABASE_URL": "postgres://app:stale-plain@10.0.0.9:5432/app"}'
    expect_deploy "app A deploys with a plain DATABASE_URL left from before"
    deploy_image "$NODE_ID" "$b" "$(jq -n --arg ref "bao://$db#URL" '{DATABASE_URL: $ref}')"
    expect_deploy "app B deploys with its own DATABASE_URL=bao://$db#URL"

    api_ok create_project "$(jq -n --arg name "$project" '{name: $name}')" || die "could not make a project"
    api rescan_machine "$(jq -n --argjson machine "$NODE_ID" '{machine: $machine}')"
    # shellcheck disable=SC2317  # called by wait_until
    add() {
        api add_to_project "$(jq -n --arg project "$project" --argjson machine "$NODE_ID" --arg service "$1" \
            '{project: $project, machine: $machine, service: $service}')"
        [ "$API_STATUS" = 200 ]
    }
    for name in "$pg" "$a" "$b"; do
        wait_until 120 "$name to be added to the project" add "$name" || die "could not add $name to the project: $(api_error)"
    done

    count=$(deploys_of "$a")
    api_ok connect_project_app "$(jq -n --arg project "$project" --arg app "$a" --arg resource "$pg" '{project: $project, app: $app, resource: $resource}')" \
        || die "connect_project_app refused: $(api_error)"
    answer=$(jq -c .data.connection <<<"$API_BODY")
    note "A → $pg: $answer"
    check "the link applies" equals "$(jq -r .state <<<"$answer")" applied
    wait_new_deploy "$a" "$count"
    env=$(last_deploy_env "$NODE_ID" "$a")
    note "A's settings now: $(jq -c 'keys' <<<"$env")"
    check "A gets DB_PASSWORD as the reference" equals "$(jq -r .DB_PASSWORD <<<"$env")" "bao://$db#PASSWORD"
    refute "A has no DATABASE_URL: the stale plain one is gone, none is built from the reference" jq -e 'has("DATABASE_URL")' <<<"$env"
    check "A's container has the password's value" env_has "$NODE" "$a" DB_PASSWORD "$pass"
    refute "and no DATABASE_URL" env_has_name "$NODE" "$a" DATABASE_URL

    count=$(deploys_of "$b")
    api_ok connect_project_app "$(jq -n --arg project "$project" --arg app "$b" --arg resource "$pg" '{project: $project, app: $app, resource: $resource}')" \
        || die "connect_project_app refused: $(api_error)"
    check "B's link applies" equals "$(jq -r .data.connection.state <<<"$API_BODY")" applied
    wait_new_deploy "$b" "$count"
    env=$(last_deploy_env "$NODE_ID" "$b")
    check "B keeps its own DATABASE_URL reference" equals "$(jq -r .DATABASE_URL <<<"$env")" "bao://$db#URL"
    check "B's container has the URL's value from OpenBao" env_has "$NODE" "$b" DATABASE_URL "$url"

    api get_connection "$(jq -n --argjson machine "$NODE_ID" --arg service "$pg" '{machine: $machine, service: $service}')"
    note "get_connection $pg: $API_STATUS $(jq -c '.data | {env: (.env | keys), secretReferences}' <<<"$API_BODY" 2>/dev/null)"
    check "get_connection leaves DATABASE_URL out and names the reference" jq -e \
        '(.data.env | has("DATABASE_URL") | not) and .data.env.DB_PASSWORD == "bao://'"$db"'#PASSWORD" and .data.secretReferences.settings == ["DB_PASSWORD"]' <<<"$API_BODY"

    echo "  -- MongoDB with its login in OpenBao"
    api deploy_template "$(jq -n --argjson machine "$NODE_ID" --arg name "$mongo" --arg ref "bao://$mdb#PASSWORD" \
        '{machine: $machine, template: "mongodb", name: $name, port: 27117, env: {MONGO_PASSWORD: $ref}}')"
    expect_deploy "MongoDB deploys with MONGO_PASSWORD=bao://$mdb#PASSWORD"
    deploy_image "$NODE_ID" "$c" '{"PLAIN_SETTING": "c"}'
    expect_deploy "app C deploys"
    api rescan_machine "$(jq -n --argjson machine "$NODE_ID" '{machine: $machine}')"
    for name in "$mongo" "$c"; do
        wait_until 120 "$name to be added to the project" add "$name" || die "could not add $name to the project: $(api_error)"
    done
    count=$(deploys_of "$c")
    api_ok connect_project_app "$(jq -n --arg project "$project" --arg app "$c" --arg resource "$mongo" '{project: $project, app: $app, resource: $resource}')" \
        || die "connect_project_app refused: $(api_error)"
    answer=$(jq -c .data.connection <<<"$API_BODY")
    note "C → $mongo: $answer"
    check "the link fails" equals "$(jq -r .state <<<"$answer")" failed
    check "with the reason: the login is in OpenBao, so it can't build MONGODB_URI" \
        contains "$(jq -r .error <<<"$answer")" "The database’s login (MONGO_PASSWORD) is kept in OpenBao, which ServerOS never reads, so it can’t build MONGODB_URI for the app"
    sleep 5
    check "nothing was deployed for it" equals "$(deploys_of "$c")" "$count"
    api get_connection "$(jq -n --argjson machine "$NODE_ID" --arg service "$mongo" '{machine: $machine, service: $service}')"
    note "get_connection $mongo: $API_STATUS $(api_error)"
    check "get_connection refuses it with the same reason" contains "$(api_error)" "is kept in OpenBao, which ServerOS never reads, so it can’t build MONGODB_URI"

    api update_app_settings "$(jq -n --argjson machine "$NODE_ID" --arg app "$c" --arg ref "bao://$mdb#URI" '{machine: $machine, app: $app, set: {MONGODB_URI: $ref}}')"
    expect_deploy "C now holds MONGODB_URI=bao://$mdb#URI"
    check "C's container has the URI from OpenBao" env_has "$NODE" "$c" MONGODB_URI "$muri"
    api_ok connect_project_app "$(jq -n --arg project "$project" --arg app "$c" --arg resource "$mongo" '{project: $project, app: $app, resource: $resource}')" \
        || die "connect_project_app refused: $(api_error)"
    note "C → $mongo again: $(jq -c .data.connection <<<"$API_BODY")"
    check "now the link applies" equals "$(link_state "$project" "$c")" applied
    check "C keeps its MONGODB_URI reference" equals "$(last_deploy_env "$NODE_ID" "$c" | jq -r .MONGODB_URI)" "bao://$mdb#URI"
    helper links "$WORKSPACE" "$project" | jq -c '.[] | {app, resource, state}' | show
}

# --- backups ---

rows() { helper backups "$NODE_ID" | jq -c --arg app "$APP" '[.[] | select(.serviceName | contains($app))]'; }
row() { rows | jq -r --argjson id "$1" ".[] | select(.id == \$id) | .$2 // empty"; }
marker_write() { on_node "$NODE" docker exec "$(container_id "$NODE" "$APP")" sh -c "echo $1 > /data/marker"; }
marker_read() { on_node "$NODE" docker exec "$(container_id "$NODE" "$APP")" cat /data/marker; }

run_one_backup() { # LABEL: sets BID to the new backup of $APP, once finished
    local before deadline
    marker_write "$1"
    before=$(rows | jq '[.[].id] | max // 0')
    api_ok run_backup "$(jq -n --argjson machine "$NODE_ID" '{machine: $machine}')" || die "run_backup was refused"
    deadline=$((SECONDS + 600))
    while :; do
        BID=$(rows | jq -r --argjson before "$before" '[.[] | select(.id > $before and .state != "queued" and .state != "running")][0].id // empty')
        [ -n "$BID" ] && break
        [ "$SECONDS" -lt "$deadline" ] || die "backup $1 did not finish"
        sleep 3
    done
    note "backup $1 = #$BID: $(row "$BID" state) $(row "$BID" error)"
    sleep 2 # snapshot names carry the second they were taken
}

on_disk() { # BACKUP_ID
    local snapshot
    snapshot=$(row "$1" snapshot)
    [ -n "$snapshot" ] || return 1
    on_node "$NODE" sh -c "ls -d /var/lib/serveros/backups/*/'$snapshot' >/dev/null 2>&1"
}

gone_from_machine() { # BACKUP_ID: it had a snapshot, and the machine no longer has it
    [ -n "$(row "$1" snapshot)" ] && ! on_disk "$1"
}

show_disk() {
    note "snapshots on the machine:"
    on_node "$NODE" sh -c "for dir in /var/lib/serveros/backups/*'$APP'*; do
            [ -d \"\$dir\" ] || continue
            for d in \"\$dir\"/*; do
                m=
                [ -e \"\$d/not-uploaded\" ] && m=' (not uploaded)'
                [ -e \"\$d/restore-unfinished\" ] && m=' (restore unfinished)'
                echo \"\${d##*/}\$m\"
            done
        done" | show || true
}

panel_backups() {
    api_ok list_backups "$(jq -n --argjson machine "$NODE_ID" '{machine: $machine, limit: 100}')" || die "list_backups failed"
    jq -c --arg app "$APP" '[.data.backups[] | select(.serviceName | contains($app))]' <<<"$API_BODY"
}

cannot_restore() { panel_backups | jq -r --argjson id "$1" '.[] | select(.id == $id) | .cannotRestore // empty'; }

# expect_restorable DESCRIPTION ID...: exactly these can be restored, and each is on the machine.
expect_restorable() {
    local what=$1 listed want got id missing=
    shift
    listed=$(panel_backups)
    want=$(printf '%s\n' "$@" | sort -n | tr '\n' ' ')
    got=$(jq -r '.[] | select(.canRestore) | .id' <<<"$listed" | sort -n | tr '\n' ' ')
    check "$what: the panel offers exactly #${want% } (got #${got% })" equals "$got" "$want"
    for id in $got; do on_disk "$id" || missing="$missing #$id"; done
    check "$what: every offered backup is still on the machine${missing:+ (missing:$missing)}" equals "$missing" ""
    show_disk
}

keep() { # N: what the Backups page's menu does
    api update_backup_settings "$(jq -n --argjson machine "$NODE_ID" --arg destination "$DESTINATION" --argjson keep "$1" \
        '{machine: $machine, destination: $destination, schedule: "off", keep: $keep}')"
}

expect_keep() {
    keep "$1"
    [ "$API_STATUS" = 200 ] || die "keep $1 was refused: $(api_error)"
    check "the machine now keeps $1" equals "$(jq -r .data.machine.keep <<<"$API_BODY")" "$1"
}

app_backs_up() { machine_json "$NODE" | jq -e --arg app "$APP" 'any(.backupable[]; .name | contains($app))'; }
app_running() { [ -n "$(container_id "$NODE" "$APP")" ]; }
restore_finished() { [[ "$(row "$1" restoreState)" =~ ^(succeeded|failed)$ ]]; }
uploads() { mc ls --recursive "local/$S3_BUCKET/e2e/" | grep -v serveros-check || true; }

scn_backups() {
    APP=data-$RUN
    local b1 b2 b3 b4 b5 b6 b7 b8 b9 b10 b11 pre name objects state uploaded uploaded_before
    trap 'repair_s3_key || true; keep_since "$BACKUP_KEEP_SINCE" || true' EXIT

    deploy_image "$NODE_ID" "$APP" '{}' '{"volumes": [{"name": "data", "path": "/data"}]}'
    expect_deploy "an app with a volume at /data deploys"
    api rescan_machine "$(jq -n --argjson machine "$NODE_ID" '{machine: $machine}')"
    wait_until 180 "the scan to list $APP as something to back up" app_backs_up \
        || die "the machine does not list $APP as backupable: $(machine_json "$NODE" | jq -c .backupable)"

    echo "  -- keep 2, to MinIO"
    note "destination: $(helper destination "$WORKSPACE" "$DESTINATION" | jq -c '{where, endpoint}')"
    if [ "$S3_PORT" != 443 ]; then
        check "the destination's endpoint names its port" equals "$(helper destination "$WORKSPACE" "$DESTINATION" | jq -r .endpoint)" "$S3_ENDPOINT"
    fi
    expect_keep 2
    uploaded_before=$(uploads | grep -c . || true)
    run_one_backup v1; b1=$BID
    run_one_backup v2; b2=$BID
    run_one_backup v3; b3=$BID
    check "all three backups succeeded" equals "$(row "$b1" state) $(row "$b2" state) $(row "$b3" state)" "succeeded succeeded succeeded"
    expect_restorable "after 3 backups" "$b2" "$b3"
    check "the first one is gone from the machine" gone_from_machine "$b1"
    note "#$b1: $(cannot_restore "$b1")"
    objects=$(uploads)
    tail -n 8 <<<"$objects" | show
    uploaded=$(grep -c . <<<"$objects" || true)
    check "MinIO got the uploads of all three ($((uploaded - uploaded_before)) new objects)" test "$((uploaded - uploaded_before))" -ge 3

    echo "  -- a wrong S3 key must not push out restorable backups"
    mc admin user add local "$S3_USER" "wrong-$(openssl rand -hex 12)" >/dev/null
    run_one_backup bad1; b4=$BID
    run_one_backup bad2; b5=$BID
    check "both uploads failed" equals "$(row "$b4" state) $(row "$b5" state)" "failed failed"
    check "the error is the storage turning the key down" contains "$(row "$b5" error)" "HTTP 403"
    check "nothing new reached MinIO" equals "$(uploads | grep -c . || true)" "$uploaded"
    check "both good backups are still on the machine" eval "on_disk $b2 && on_disk $b3"
    expect_restorable "after 2 failed uploads" "$b2" "$b3"
    repair_s3_key

    echo "  -- restore, the oldest one kept"
    marker_write after-everything
    name=$(row "$b2" serviceName)
    api restore_backup "$(jq -n --argjson backup "$b2" --arg confirm "$name" '{backup: $backup, confirm: $confirm}')"
    [ "$API_STATUS" = 200 ] || die "restore was refused: $(api_error)"
    wait_until 600 "the restore" restore_finished "$b2" || die "the restore did not finish"
    state=$(row "$b2" restoreState)
    check "the restore succeeds" equals "$state" succeeded
    wait_until 60 "the app to be back" app_running || die "the app did not come back after the restore"
    check "/data/marker is back to v2 (read: $(marker_read))" equals "$(marker_read)" v2
    pre=$(rows | jq -r '[.[] | select(.trigger == "pre-restore")][-1].id // empty')
    [ -n "$pre" ] || die "no pre-restore backup is listed"
    expect_restorable "the pre-restore snapshot counts once the restore worked" "$b3" "$pre"
    note "#$b2: $(cannot_restore "$b2")"
    sleep 2
    run_one_backup v6; b6=$BID
    expect_restorable "after the next backup" "$pre" "$b6"
    check "the restored backup has been pruned by now" gone_from_machine "$b2"

    echo "  -- raising keep never offers what was already removed"
    expect_keep 4
    expect_restorable "straight after raising to 4" "$pre" "$b6"
    run_one_backup v7; b7=$BID
    run_one_backup v8; b8=$BID
    expect_restorable "filled up to 4" "$pre" "$b6" "$b7" "$b8"
    run_one_backup v9; b9=$BID
    expect_restorable "one more drops the oldest" "$b6" "$b7" "$b8" "$b9"

    echo "  -- lowering keep removes at the next backup"
    expect_keep 2
    check "nothing is removed from the machine yet" eval "on_disk $b6 && on_disk $b7"
    expect_restorable "straight after lowering to 2" "$b8" "$b9"
    run_one_backup v10; b10=$BID
    expect_restorable "after the next backup" "$b9" "$b10"
    check "the older ones are gone from the machine" eval "gone_from_machine $b6 && gone_from_machine $b7 && gone_from_machine $b8"

    echo "  -- backups made before the daemon could be told a number"
    note "DAEMON_BACKUP_KEEP_SINCE unset, as before a daemon update"
    keep_since ""
    keep 3
    note "API $API_STATUS: $(api_error)"
    check "with it unset the number can't be changed" equals "$API_STATUS" 422
    run_one_backup v11; b11=$BID
    check "that backup was sent no number" equals "$(row "$b11" keep)" ""
    keep_since "$BACKUP_KEEP_SINCE"
    expect_keep 3
    keep 2
    note "API $API_STATUS: $(api_error)"
    check "keeping fewer waits for a backup that carried the number" equals "$API_STATUS" 422
    check "and says to back up once more" contains "$(api_error)" "once more"
    run_one_backup v12
    expect_keep 2
}

# --- last: search everything the runs left behind ---

hits() { # PATTERN_FILE FILE...: how many matches
    local patterns=$1
    shift
    { grep -arhoFf "$patterns" "$@" 2>/dev/null || true; } | wc -l
}

scn_no_leaks() {
    local app job_id tmp node
    if [ ! -f "$RESULTS/shop" ]; then scn_secret_deploy; fi
    read -r app job_id <"$RESULTS/shop"

    finish_job "$job_id"
    check "the stored job has the reference, not a value" equals "$(jq -r '.command.job.env.DB_PASSWORD' <<<"$JOB")" "bao://secret/shop#DB_PASSWORD"
    check "the stored job has no secrets block (no tokens)" jq -e '.command.job | has("secrets") | not' <<<"$JOB"

    tmp=$(mktemp -d "$RESULTS/search.XXXXXX")
    # shellcheck disable=SC2064  # expanded now: tmp is local, and the trap runs after this returns
    trap "rm -rf '$tmp'" EXIT
    sort -u "$TAP/tokens" | grep . >"$tmp/tokens" || die "the relay saw no tokens, so there is nothing to search for"
    sort -u "$STATE/values" | grep . >"$tmp/values" || die "no secret values were recorded"
    note "searching for $(wc -l <"$tmp/tokens") one-time tokens and $(wc -l <"$tmp/values") secret values"

    install -d "$tmp/panel-db" "$tmp/panel-logs"
    runuser -u postgres -- pg_dump "$DB_NAME" >"$tmp/panel-db/dump.sql"
    # Job commands and more are encrypted in the dump: searched in the clear too.
    helper decrypted >"$tmp/panel-db/decrypted.txt"
    cp -r "$PANEL_DIR/storage/logs/." "$tmp/panel-logs/"
    cp -r "$LOGS/panel/." "$tmp/panel-logs/"
    [ ! -f /var/log/php8.4-fpm.log ] || cp /var/log/php8.4-fpm.log "$tmp/panel-logs/"
    journalctl --no-pager -u serveros-e2e-queue -u serveros-e2e-gateway -u php8.4-fpm -u caddy -u serveros-e2e-baotap \
        -u serveros-e2e-scheduler >"$tmp/panel-logs/journal.txt"

    for node in "$NODE" "$OLD_NODE" "$NODE2"; do
        install -d "$tmp/$node-logs" "$tmp/$node-state"
        on_node "$node" journalctl --no-pager -u serverosd >"$tmp/$node-logs/journal.txt"
        docker cp "$node:/var/log/serveros/." "$tmp/$node-logs/"
        docker cp "$node:/var/lib/serveros/state.db" "$tmp/$node-state/state.db"
        docker cp "$node:/var/lib/serveros/state.db-wal" "$tmp/$node-state/state.db-wal" 2>/dev/null || true
        # Dumped from a copy: opening it folds the write-ahead log in, and the raw files are searched too.
        install -d "$tmp/$node-copy"
        cp "$tmp/$node-state/"state.db* "$tmp/$node-copy/"
        sqlite3 "$tmp/$node-copy/state.db" .dump >"$tmp/$node-state/dump.sql"
    done

    check "control: the search reads the panel's database (it names $app)" grep -qF "$app" "$tmp/panel-db/dump.sql"
    # JSON escapes the slashes.
    check "control: it reads the encrypted job commands (they have the reference)" grep -qE '^daemon_jobs\.command: .*bao:\\*/\\*/secret\\*/shop#DB_PASSWORD' "$tmp/panel-db/decrypted.txt"
    refute "every encrypted value could be read" grep -q '^UNREADABLE' "$tmp/panel-db/decrypted.txt"
    note "decrypted: $(cut -d: -f1 "$tmp/panel-db/decrypted.txt" | sort | uniq -c | tr '\n' ' ')"
    check "control: the search reads the panel's side journals (the gateway's log is there)" grep -rqaF 'daemon connected' "$tmp/panel-logs"
    note "panel log files searched: $(cd "$tmp/panel-logs" && wc -c -- * | tr -s ' ' | tr '\n' ';')"
    check "control: the search reads the daemon's logs (they name $app)" grep -rqaF "$app" "$tmp/$NODE-logs"
    check "control: the search reads state.db (it has the shop job)" grep -qF "$job_id" "$tmp/$NODE-state/dump.sql"
    check "the daemon's job ledger has the token as [redacted]" grep -qE '"token":"\[redacted\]"' "$tmp/$NODE-state/dump.sql"

    local what dir count
    for what in tokens values; do
        for dir in panel-db panel-logs "$NODE-logs" "$NODE-state" "$OLD_NODE-logs" "$OLD_NODE-state" "$NODE2-logs" "$NODE2-state"; do
            count=$(hits "$tmp/$what" "$tmp/$dir")
            check "no $what in $dir ($count matches)" equals "$count" 0
        done
    done
    note "by design the values are in each app's env file on the machine and in its container's settings; not searched"
}

# ------------------------------------------------------------------ run

NODE_ID=$(machine_json "$NODE" | jq -r '.id // empty')
OLD_ID=$(machine_json "$OLD_NODE" | jq -r '.id // empty')
NODE2_ID=$(machine_json "$NODE2" | jq -r '.id // empty')
if [ -z "$NODE_ID" ] || [ -z "$OLD_ID" ] || [ -z "$NODE2_ID" ]; then die_setup "the machines are not enrolled; run setup.sh"; fi
gateway_is test || use_gateway test
wait_until 120 "the machines" all_online || true
machine_online "$NODE" || die_setup "$NODE is offline"
machine_online "$OLD_NODE" || die_setup "$OLD_NODE is offline"
machine_online "$NODE2" || die_setup "$NODE2 is offline"

reset_faults() {
    tap_mode pass || true
    repair_s3_key || true
    scheduler stop || true
}

restore_everything() {
    reset_faults
    set_paths '[]' >/dev/null 2>&1 || true
    keep_since "$BACKUP_KEEP_SINCE" || true
    panel_setting DAEMON_DEPLOY_SECRETS_SINCE "" || true
    gateway_is test || use_gateway test || true
}

web_login
reset_faults
set_paths '[]'
keep_since "$BACKUP_KEEP_SINCE"
panel_setting DAEMON_DEPLOY_SECRETS_SINCE ""
trap restore_everything EXIT

log "removing the apps earlier runs left on the test machines"
for node in "$NODE" "$OLD_NODE" "$NODE2"; do
    on_node "$node" sh -c 'ids=$(docker ps -aq --filter label=com.serveros.app; docker ps -aq --filter label=com.docker.compose.project); [ -z "$ids" ] || docker rm -f $ids >/dev/null; docker volume prune -af >/dev/null'
    api rescan_machine "$(jq -n --argjson machine "$(machine_json "$node" | jq .id)" '{machine: $machine}')"
done
sleep 10

declare -A OUTCOME
failed=0
for name in "${SELECTED[@]}"; do
    printf '\n=== %s\n' "$name" | tee "$RESULTS/$name.log"
    set +e
    (
        set -eEuo pipefail
        SCN_FAILED=0
        trap 'printf "  FAIL  a command failed at line %s of scenarios.sh\n" "$LINENO"' ERR
        "scn_${name//-/_}"
        exit "$SCN_FAILED"
    ) 2>&1 | tee -a "$RESULTS/$name.log"
    rc=${PIPESTATUS[0]}
    set -e
    if [ "$rc" -eq 0 ] && ! grep -q '^  FAIL' "$RESULTS/$name.log"; then
        OUTCOME[$name]=PASS
    else
        OUTCOME[$name]=FAIL
        failed=$((failed + 1))
    fi
    reset_faults
done

printf '\n=== summary (run %s)\n' "$RUN"
for name in "${SELECTED[@]}"; do
    printf '%s  %s\n' "${OUTCOME[$name]}" "$name"
done | tee "$RESULTS/summary.txt"
printf 'Logs: %s\n' "$RESULTS"
[ "$failed" -eq 0 ]
