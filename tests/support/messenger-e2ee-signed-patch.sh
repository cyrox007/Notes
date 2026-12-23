#!/usr/bin/env bash
# Один изолированный fixture после штатного r2→1.3. Старый SDK не публикуется.
set -euo pipefail
DRILL=/tmp/workspace-1200-1300
OLD="$DRILL/e2ee-old13"
LIVE="$E2E_APP_ROOT"
TARGET="$DRILL/workspace-organizer-v1.3.0-alpha.1"
FEED="$DRILL/feed-root/alpha"
BASE_SHA=ec15ed707adff3dd9ac3346ab6f5787604071835
if [[ "${CI:-}" != true || "$LIVE" != "$DRILL/live" || "$DBHOST" != 127.0.0.1 || "$DBNAME" != workspace_upgrade_13_test || ( "$DBPREFIX" != "" && "$DBPREFIX" != nt13_ ) ]]; then
  echo 'Допускается только одноразовый стенд CI' >&2; exit 1
fi
module_disabled() {
  test "$(MYSQL_PWD="$DBPASS" mysql -N -B -h127.0.0.1 -u"$DBUSER" "$DBNAME" -e "SELECT configured_state FROM ${DBPREFIX}module_lifecycle WHERE module_id='messenger'")" = disabled
}
stop_live() {
  local pid
  pid="$(cat "$DRILL/app-http.pid")"
  pkill -TERM -P "$pid" >/dev/null 2>&1 || true
  kill "$pid" >/dev/null 2>&1 || true
  for i in {1..40}; do
    if ! curl --noproxy '*' -sS --max-time 1 "$E2E_ORIGIN$E2E_BASE_PATH/auth/login/" >/dev/null 2>&1; then break; fi
    sleep .25
  done
}
assert_offline() {
  # Ни один HTTP-ответ не допускается, даже 403 или 503. В этом профиле
  # WS-процесс не запущен; отдельно подтверждаем отсутствие слушателя.
  if [[ -n "$(ss -H -ltn | awk '$4 ~ /:18115$|:27815$/ { print $4 }')" ]]; then
    echo 'Слушатель остался активным' >&2; exit 1
  fi
  for route in /auth/login/ /messenger/ /messenger/e2ee/sdk/index.mjs /messenger/e2ee/sdk/19.3.1/index.mjs /messenger/e2ee/inbox /messenger/realtime/poll /messenger/socket-ticket; do
    if curl --noproxy '*' -sS --max-time 1 "$E2E_ORIGIN$E2E_BASE_PATH$route" >/dev/null 2>&1; then
      echo 'HTTP доступен во время закрытого восстановления' >&2; exit 1
    fi
  done
}
start_live() {
  (
    cd "$LIVE"
    SSL_CERT_FILE="$DRILL/ca.crt" E2E_APP_ROOT="$LIVE" E2E_SUPPORT_ROOT="$LIVE" PHP_CLI_SERVER_WORKERS=4 \
    php -d "openssl.cafile=$DRILL/ca.crt" -d log_errors=1 -d error_log=/dev/stderr -d memory_limit=256M -d max_execution_time=80 \
      -d "disable_functions=opcache_reset,proc_open,proc_get_status,proc_terminate,proc_close,exec,system,passthru,shell_exec,popen" \
      -S 127.0.0.1:18115 "$GITHUB_WORKSPACE/tests/e2e/router.php" >>"$DRILL/app-http.log" 2>&1 &
    echo $! > "$DRILL/app-http.pid"
  )
  for i in {1..60}; do
    if curl -fsS --max-time 2 "$E2E_ORIGIN$E2E_BASE_PATH/auth/login/" >/dev/null; then break; fi
    sleep .25
  done
  curl -fsS --max-time 5 "$E2E_ORIGIN$E2E_BASE_PATH/auth/login/" >/dev/null
}
restore_old_tree() {
  local from="$1"
  mkdir "$LIVE"
  rsync -a "$OLD/" "$LIVE/" --exclude '.git' --exclude '.github' --exclude '.env' --exclude 'node_modules' --exclude 'cache/*' --exclude 'compile/*'
  cp "$from/.env" "$LIVE/.env"
  cp "$from/config/"{license_trusted_keys.php,update_trusted_keys.php} "$LIVE/config/"
  cp -a "$GITHUB_WORKSPACE/vendor" "$LIVE/vendor"
  mkdir -p "$LIVE/cache" "$LIVE/compile"
}
if [[ "${1:-}" == offline-old ]]; then
  module_disabled
  stop_live; assert_offline
  mv "$LIVE" "$DRILL/e2ee-fixed-after"
  restore_old_tree "$DRILL/e2ee-fixed-after"
  node "$OLD/tools/install-messenger-e2ee-sdk.mjs" --verify "$LIVE/modules/messenger/crypto/sdk"
  module_disabled; assert_offline
  echo 'Старое дерево восстановлено только на закрытом одноразовом сервере; БД не менялась (схема одинакова, Messenger отключён).'
  exit 0
fi
if [[ "${1:-}" == offline-fixed ]]; then
  assert_offline; module_disabled
  mv "$LIVE" "$DRILL/e2ee-old-offline-restored"
  mv "$DRILL/e2ee-fixed-after" "$LIVE"
  node tools/install-messenger-e2ee-sdk.mjs --verify "$LIVE/modules/messenger/crypto/sdk"
  module_disabled; start_live
  module_disabled
  echo 'Исправленное дерево возвращено до открытия пользовательских маршрутов Messenger.'
  exit 0
fi
if [[ "${1:-}" == prepare ]]; then
  mkdir "$OLD"
  git archive --format=tar "$BASE_SHA" | tar -xf - -C "$OLD"
  if [[ "$UPGRADE_COMPOSITION" == without-defects ]]; then rm -rf "$OLD/modules/defects"; fi
  if [[ "$DBPREFIX" == nt13_ ]]; then npx playwright install --with-deps firefox; fi
  test "$(php -r "require '$OLD/core/Version.php'; echo Core\\Version::VERSION_CODE;")" = 13000
  cmp "$OLD/composer.lock" "$TARGET/composer.lock"
  git diff --exit-code "$BASE_SHA" HEAD -- database ':(glob)modules/**/database/**'
  (cd "$OLD" && node tools/install-messenger-e2ee-sdk.mjs)
  node "$OLD/tools/install-messenger-e2ee-sdk.mjs" --verify "$OLD/modules/messenger/crypto/sdk"
  exit 0
fi
test "${1:-}" = apply
# Используем уже установленную 1.3 БД: между точными исходниками нет изменений миграций.
# В стенде нет открытых E2EE-профилей на этом этапе. Сохраняем исходную сборку.
stop_live; assert_offline
mv "$LIVE" "$DRILL/e2ee-current13"
restore_old_tree "$DRILL/e2ee-current13"
# Новый временный ключ подписывает только стендовый patch; оба дерева доверяют ему.
KEY_ID=ci-e2ee-same-version
KEY="$DRILL/$KEY_ID.update-secret"
trap 'rm -f -- "$KEY"' EXIT
php tools/vendor-update/keygen.php --key-id="$KEY_ID" --private-out="$KEY" > "$DRILL/e2ee-patch-keygen.txt"
PUBLIC_KEY="$(sed -n 's/^Public key: //p' "$DRILL/e2ee-patch-keygen.txt" | head -n1)"
test -n "$PUBLIC_KEY"
for ROOT in "$LIVE" "$TARGET"; do
  TEST_UPDATE_PUBLIC_KEY="$PUBLIC_KEY" php -r '
    $path=$argv[1]; $keys=require $path;
    $keys["ci-e2ee-same-version"]=getenv("TEST_UPDATE_PUBLIC_KEY");
    $bytes="<?php\n\ndeclare(strict_types=1);\n\nreturn ".var_export($keys,true).";\n";
    if(file_put_contents($path,$bytes,LOCK_EX)===false)exit(1);
  ' "$ROOT/config/update_trusted_keys.php"
done
# Второй независимый синтетический пользователь. Никаких внешних уведомлений.
php <<'PHP'
<?php
require_once 'core/PrefixPDO.php';
$db=new Core\PrefixPDO('mysql:host=127.0.0.1;port=3306;dbname=workspace_upgrade_13_test;charset=utf8mb4',getenv('DBUSER'),getenv('DBPASS'));
$db->beginTransaction();
$stmt=$db->prepare("INSERT INTO users(uid,username,email,password_hash,firstname,lastname,role,is_active) VALUES ('ba5e0000-0000-4000-8000-000000001301','s10-peer','s10-peer@example.test',?,'Получатель','С10',1,1)");
$stmt->execute([password_hash(getenv('E2E_PASSWORD'),PASSWORD_ARGON2ID)]);
$id=(int)$db->lastInsertId();
$roles=$db->prepare("SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=? AND r.code='superadmin'");
$roles->execute([$id]);
if((int)$roles->fetchColumn()!==1)throw new RuntimeException('Не назначена штатная роль синтетического пользователя');
$db->commit();
PHP
# Исходная обычная группа через действующий сервис каталога Messenger,
# защищённая копия и обмен далее выполняются по настоящему HTTP.
E2E_SOURCE_GROUP="$(
  cd "$LIVE"
  php <<'PHP'
<?php
require_once 'core/DatabaseManager.php';
require_once 'core/Uuid.php';
require_once 'modules/messenger/services/MessengerService.php';
$db=new Core\PrefixPDO('mysql:host=127.0.0.1;port=3306;dbname=workspace_upgrade_13_test;charset=utf8mb4',getenv('DBUSER'),getenv('DBPASS'));
$service=new App\Services\MessengerService(Core\DatabaseManager::forConnection($db));
$group=$service->createDialog('ba5e0000-0000-4000-8000-000000001300','group',['ba5e0000-0000-4000-8000-000000001301'],'Синтетическая группа С10');
echo $group['uid'];
PHP
)"
export E2E_SOURCE_GROUP
# Пакет подписывается против фактически установленного старого release tree.
(
  cd "$DRILL"
  zip -qr "$DRILL/e2ee-patch-13000.zip" "$(basename "$TARGET")"
)
php tools/vendor-update/build-manifest.php --package="$DRILL/e2ee-patch-13000.zip" --version=1.3.0-alpha.1 --version-code=13000 --channel=alpha --source-commit="$GITHUB_SHA" --min-source-version-code=13000 --requires-php=8.4.0 --patch-base-root="$LIVE" --notes='CI: переход установленного Messenger 18.9.0 → 19.3.1' --out="$DRILL/e2ee-patch-13000.json"
php tools/vendor-update/sign-manifest.php --private-key="$KEY" --key-id="$KEY_ID" --manifest="$DRILL/e2ee-patch-13000.json" --signature-out="$DRILL/e2ee-patch-13000.sig"
rm -f -- "$KEY"
cp "$DRILL"/e2ee-patch-13000.{zip,json,sig} "$FEED/"
printf '%s\n' '{"schema":1,"product":"workspace-organizer","channel":"alpha","manifest":"e2ee-patch-13000.json","signature":"e2ee-patch-13000.sig"}' > "$FEED/feed.json"
jq -e '.version_code==13000 and .min_source_version_code==13000 and (.base_code_sha256|test("^[0-9a-f]{64}$"))' "$DRILL/e2ee-patch-13000.json" >/dev/null
node "$OLD/tools/install-messenger-e2ee-sdk.mjs" --verify "$LIVE/modules/messenger/crypto/sdk"
start_live
browser_status=0
E2E_E2EE_BROWSER="$([[ "$DBPREFIX" == nt13_ ]] && echo firefox || echo chromium)" E2E_SAME_VERSION_PATCH=1 E2E_OLD_SDK_INSTALLER="$OLD/tools/install-messenger-e2ee-sdk.mjs" \
  E2E_SOURCE_VERSION=1.3.0-alpha.1 E2E_SOURCE_VERSION_CODE=13000 E2E_TARGET_USER=s10-peer \
  E2E_STATE_ROOT="$DRILL/private/state" SSL_CERT_FILE="$DRILL/ca.crt" E2E_LEAK_MARKER_FILE="$DRILL/e2ee-marker" \
  node tests/e2e/messenger-e2ee-installed-13.mjs || browser_status=$?
# Независимый поиск маркера выполняется и при неполном браузерном сценарии.
# Нулевой результат относится только к выполненным операциям и не скрывает FAIL.
marker="$(cat "$DRILL/e2ee-marker")"
test -n "$marker"
MYSQL_PWD="$DBPASS" mysqldump -h127.0.0.1 -u"$DBUSER" --single-transaction --skip-lock-tables --no-tablespaces "$DBNAME" > "$DRILL/e2ee-db.sql"
db_scan=0
grep -Fq -- "$marker" "$DRILL/e2ee-db.sql" || db_scan=$?
rm -f "$DRILL/e2ee-db.sql"
if [[ "$db_scan" != 1 ]]; then echo "С10: маркер найден или поиск в БД не завершён: $db_scan" >&2; exit 1; fi
storage_scan=0
grep -aRFq -- "$marker" "$PRIVATE_STORAGE_PATH" "$DRILL/app-http.log" || storage_scan=$?
if [[ "$storage_scan" != 1 ]]; then echo "С10: маркер найден или поиск в файлах/журналах не завершён: $storage_scan" >&2; exit 1; fi
echo "Синтетический контрольный текст отсутствует в проверенных серверных данных и журналах; browser_status=$browser_status (только выполненные операции)."
if [[ "$browser_status" != 0 ]]; then exit "$browser_status"; fi
node tools/install-messenger-e2ee-sdk.mjs --verify "$LIVE/modules/messenger/crypto/sdk"
