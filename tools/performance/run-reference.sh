#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
PROFILE="${PERF_PROFILE:-$ROOT/tools/performance/profile-1.3.json}"
OUTPUT_DIR="${PERF_OUTPUT_DIR:-$ROOT/private/performance/run-$(date -u +%Y%m%dT%H%M%SZ)}"
CONFIRM="${PERF_FIXTURE_CONFIRM:-}"

if [[ "$CONFIRM" != "WORKSPACE_PERFORMANCE_ONLY" || "${PERF_ISOLATED_STAND:-}" != "1" ]]; then
  echo "Нужно подтвердить отдельный стенд: PERF_FIXTURE_CONFIRM=WORKSPACE_PERFORMANCE_ONLY и PERF_ISOLATED_STAND=1." >&2
  exit 2
fi
if [[ -z "${PERF_BASE_URL:-}" || -z "${PERF_CREDENTIALS:-}" ]]; then
  echo "Нужно задать PERF_BASE_URL и PERF_CREDENTIALS." >&2
  exit 2
fi
if [[ ! -f "$PERF_CREDENTIALS" ]]; then
  echo "Файл учётных данных не найден: $PERF_CREDENTIALS" >&2
  exit 2
fi
if [[ ! -f "$PROFILE" ]]; then
  echo "Профиль нагрузки не найден: $PROFILE" >&2
  exit 2
fi

cd "$ROOT"
COMMIT_SHA="$(git rev-parse HEAD)"
if ! git diff --quiet || ! git diff --cached --quiet; then
  echo "Эталонный прогон разрешён только на чистом рабочем дереве exact commit." >&2
  exit 2
fi

# Сам каталог — атомарная заявка владения, не переиспользуем даже пустой.
# Право получаем до создания любых артефактов и запуска наблюдателей.
umask 077
mkdir -p -- "$(dirname "$OUTPUT_DIR")"
if ! mkdir -- "$OUTPUT_DIR"; then
  echo "Каталог уже занят или недоступен. Укажите новый PERF_OUTPUT_DIR; существующие результаты сохранены." >&2
  exit 2
fi

export PERF_MODE=full
export PERF_ISOLATED_STAND=1
export PERF_COMMIT_SHA="$COMMIT_SHA"
export PERF_ENVIRONMENT_NAME="${PERF_ENVIRONMENT_NAME:-reference-1}"
export PERF_PROFILE="$PROFILE"

ENVIRONMENT_FILE="$OUTPUT_DIR/environment.json"
METRICS_FILE="$OUTPUT_DIR/server-metrics.ndjson"
REPORT_FILE="$OUTPUT_DIR/load-report.json"
PARTIAL_FILE="$REPORT_FILE.partial.json"
RUN_LOG="$OUTPUT_DIR/load-runner.log"
METRICS_LOG="$OUTPUT_DIR/metrics.log"
MANIFEST_FILE="$OUTPUT_DIR/manifest.txt"
SQL_BEFORE="$OUTPUT_DIR/sql-before.json"
SQL_AFTER="$OUTPUT_DIR/sql-after.json"
SQL_REPORT="$OUTPUT_DIR/sql-profile.json"

php tools/performance/collect-environment.php \
  --output="$ENVIRONMENT_FILE" \
  --commit="$COMMIT_SHA" \
  --environment="$PERF_ENVIRONMENT_NAME"

# Снимок до запуска рабочих запросов и сборщика.
php tools/performance/sample-metrics.php --sql-snapshot >"$SQL_BEFORE"

TOTAL_SECONDS="$(php -r '
$p=json_decode(file_get_contents($argv[1]), true, 64, JSON_THROW_ON_ERROR);
$total=(int)$p["ramp_seconds"]+(int)$p["steady_seconds"]+(int)$p["soak_seconds"]+(int)$p["peak_seconds"]+(int)$p["recovery_seconds"];
echo $total;
' "$PROFILE")"

COLLECTOR_STATE="$(mktemp -d "$OUTPUT_DIR/.collector.XXXXXXXX")"
METRICS_PID=''
RUNNER_PID=''
METRICS_WATCH_PID=''
RUNNER_WATCH_PID=''
SIGNAL_STATUS=0
OWNER_PID=$$
# SIGKILL не позволяет выполнить trap в оболочке. Наблюдатель проверяет
# своего фактического родителя и завершает только исходный дочерний процесс.
watch_owner() {
  local child="$1" self="$BASHPID" started parent current
  started="$(ps -o lstart= -p "$child" 2>/dev/null)" || return 0
  [[ -n "$started" ]] || return 0
  while current="$(ps -o lstart= -p "$child" 2>/dev/null)" && [[ "$current" == "$started" ]]; do
    parent="$(ps -o ppid= -p "$self" 2>/dev/null)" || return 0
    if [[ "${parent//[[:space:]]/}" != "$OWNER_PID" ]]; then
      kill -TERM "$child" 2>/dev/null || true
      return 0
    fi
    sleep 1
  done
}
stop_watch() {
  local pid="$1"
  if [[ -n "$pid" ]]; then
    kill "$pid" 2>/dev/null || true
    wait "$pid" 2>/dev/null || true
  fi
}
cleanup() {
  if [[ -n "$RUNNER_PID" ]] && kill -0 "$RUNNER_PID" 2>/dev/null; then
    kill -TERM "$RUNNER_PID" 2>/dev/null || true
    wait "$RUNNER_PID" 2>/dev/null || true
  fi
  if [[ -n "$METRICS_PID" ]] && kill -0 "$METRICS_PID" 2>/dev/null; then
    kill "$METRICS_PID" 2>/dev/null || true
    wait "$METRICS_PID" 2>/dev/null || true
  fi
  stop_watch "$RUNNER_WATCH_PID"
  stop_watch "$METRICS_WATCH_PID"
  rm -f "$COLLECTOR_STATE/runner-finished"
  rmdir "$COLLECTOR_STATE" 2>/dev/null || true
}
trap cleanup EXIT
interrupt_run() {
  local signal="$1" status="$2"
  SIGNAL_STATUS="$status"
  if [[ -n "$RUNNER_PID" ]]; then
    kill -s "$signal" "$RUNNER_PID" 2>/dev/null || true
  else
    exit "$status"
  fi
}
trap 'interrupt_run INT 130' INT
trap 'interrupt_run TERM 143' TERM
php tools/performance/sample-metrics.php \
  --duration=14400 \
  --until-file="$COLLECTOR_STATE/runner-finished" \
  --interval="${PERF_METRICS_INTERVAL:-5}" \
  --output="$METRICS_FILE" \
  --commit="$COMMIT_SHA" \
  --environment="$PERF_ENVIRONMENT_NAME" \
  >"$METRICS_LOG" 2>&1 &
METRICS_PID=$!
watch_owner "$METRICS_PID" &
METRICS_WATCH_PID=$!

set +e
node tools/performance/load-runner.mjs \
  --profile="$PROFILE" \
  --output="$REPORT_FILE" \
  >"$RUN_LOG" 2>&1 &
RUNNER_PID=$!
watch_owner "$RUNNER_PID" &
RUNNER_WATCH_PID=$!
wait "$RUNNER_PID"
RUNNER_STATUS=$?
# wait может прерваться сигналом shell раньше, чем runner сохранит отчёт.
if [[ "$SIGNAL_STATUS" -ne 0 ]]; then
  wait "$RUNNER_PID" 2>/dev/null || true
  RUNNER_STATUS="$SIGNAL_STATUS"
fi
RUNNER_PID=''
stop_watch "$RUNNER_WATCH_PID"
RUNNER_WATCH_PID=''
set -e

touch "$COLLECTOR_STATE/runner-finished"
METRICS_STATUS=0
wait "$METRICS_PID" || METRICS_STATUS=$?
METRICS_PID=''
stop_watch "$METRICS_WATCH_PID"
METRICS_WATCH_PID=''
cleanup
trap - EXIT INT TERM

SQL_STATUS=0
if php tools/performance/sample-metrics.php --sql-snapshot >"$SQL_AFTER"; then
  php tools/performance/sample-metrics.php --sql-delta --before="$SQL_BEFORE" --after="$SQL_AFTER" >"$SQL_REPORT" || SQL_STATUS=$?
else
  SQL_STATUS=1
fi

{
  php -r 'require "core/Version.php"; echo "Workspace Organizer ", Core\Version::VERSION, " — эталонный нагрузочный прогон\n";'
  echo "commit=$COMMIT_SHA"
  echo "environment=$PERF_ENVIRONMENT_NAME"
  echo "started_profile_seconds=$TOTAL_SECONDS"
  echo "runner_exit=$RUNNER_STATUS"
  echo "interrupted_exit=$SIGNAL_STATUS"
  echo "metrics_exit=$METRICS_STATUS"
  echo "sql_profile_exit=$SQL_STATUS"
  echo "base_url_host=$(php -r '$u=parse_url($argv[1]); echo is_array($u)?($u["host"]??""):"";' "$PERF_BASE_URL")"
  echo "generated_at=$(date -u +%Y-%m-%dT%H:%M:%SZ)"
  echo
  sha256sum "$ENVIRONMENT_FILE" "$METRICS_FILE" "$REPORT_FILE" "$PARTIAL_FILE" "$RUN_LOG" "$METRICS_LOG" "$SQL_BEFORE" "$SQL_AFTER" "$SQL_REPORT" 2>/dev/null || true
} >"$MANIFEST_FILE"
chmod 600 "$ENVIRONMENT_FILE" "$METRICS_FILE" "$REPORT_FILE" "$PARTIAL_FILE" "$RUN_LOG" "$METRICS_LOG" "$MANIFEST_FILE" "$SQL_BEFORE" "$SQL_AFTER" "$SQL_REPORT" 2>/dev/null || true

echo "Артефакты эталонного прогона: $OUTPUT_DIR"
echo "Exact commit: $COMMIT_SHA"
echo "Код runner: $RUNNER_STATUS; код сборщика метрик: $METRICS_STATUS"

if [[ "$METRICS_STATUS" -ne 0 ]]; then
  exit "$METRICS_STATUS"
fi
if [[ "$SQL_STATUS" -ne 0 ]]; then
  exit "$SQL_STATUS"
fi
exit "$RUNNER_STATUS"
