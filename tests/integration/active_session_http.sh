#!/usr/bin/env bash
set -Eeuo pipefail

DB_HOST="${DBHOST:-127.0.0.1}"
DB_PORT="${DBPORT:-3306}"
DB_USER="${DBUSER:-root}"
DB_PASS="${DBPASS:-root}"
DB_NAME="${DBNAME:-phase2_hardening}"
BASE_URL="${ACTIVE_SESSION_BASE_URL:-http://127.0.0.1:18088/workspace}"
USERNAME='active-session-user'
PASSWORD='ActiveSessionPassword123!'
COOKIE='/tmp/active-session.cookies'
LOGIN_HTML='/tmp/active-session-login.html'
LOGIN_HEADERS='/tmp/active-session-login.headers'
PROTECTED_HEADERS='/tmp/active-session-protected.headers'
LOGIN_POST_HTML='/tmp/active-session-login-post.html'
BEFORE_HTML='/tmp/active-session-before.html'
AFTER_HTML='/tmp/active-session-after.html'
SECOND_HTML='/tmp/active-session-second.html'

mysql_cmd=(mysql -h "$DB_HOST" -P "$DB_PORT" -u "$DB_USER" "-p${DB_PASS}" "$DB_NAME")

cleanup() {
  set +e
  rm -f "$COOKIE" "$LOGIN_HTML" "$LOGIN_HEADERS" "$PROTECTED_HEADERS" \
    "$LOGIN_POST_HTML" "$BEFORE_HTML" "$AFTER_HTML" "$SECOND_HTML"
  "${mysql_cmd[@]}" -e "DELETE FROM mutation_commands WHERE actor_key=CONCAT('user:',(SELECT id FROM users WHERE username='${USERNAME}' LIMIT 1)) AND command_id IN ('offline:http-task','offline:http-note')" >/dev/null 2>&1 || true
  "${mysql_cmd[@]}" -e "DELETE FROM users WHERE username='${USERNAME}'" >/dev/null 2>&1 || true
}
trap cleanup EXIT

extract_csrf() {
  sed -n 's/.*name="csrf_token" value="\([^"]*\)".*/\1/p' "$1" | head -n1
}

# Derive the expected application prefix from BASE_URL so this contract remains
# valid for both the default /workspace fixture and any future subdirectory name.
BASE_PATH="$(php -r '$p=parse_url($argv[1], PHP_URL_PATH); echo "/" . trim((string)$p, "/");' "$BASE_URL")"
if [[ "$BASE_PATH" == '/' ]]; then
  EXPECTED_LOGIN='/auth/login'
else
  EXPECTED_LOGIN="${BASE_PATH}/auth/login"
fi

assert_prefixed_login_redirect() {
  local headers="$1"
  local location
  location="$(tr -d '\r' < "$headers" | awk 'BEGIN{IGNORECASE=1} /^Location:/{sub(/^[^:]*:[[:space:]]*/, ""); print; exit}')"
  if [[ "$location" != "$EXPECTED_LOGIN" && "$location" != "${EXPECTED_LOGIN}/" ]]; then
    echo "Unavailable session was not redirected to the prefixed login route: ${location:-<missing>}" >&2
    cat "$headers" >&2
    exit 1
  fi
}

HASH="$(php -r 'echo password_hash($argv[1], PASSWORD_ARGON2ID);' "$PASSWORD")"
"${mysql_cmd[@]}" <<SQL
DELETE FROM users WHERE username='${USERNAME}';
INSERT INTO users (uid,username,email,password_hash,firstname,lastname,role,is_active,account_status)
VALUES ('ac710000-0000-4000-8000-000000000001','${USERNAME}','active-session@example.test','${HASH}','Active','Session',888,1,'active');
SQL

USER_ID="$("${mysql_cmd[@]}" -N -B -e "SELECT id FROM users WHERE username='${USERNAME}' LIMIT 1")"
test -n "$USER_ID"
test "$("${mysql_cmd[@]}" -N -B -e "SELECT CONCAT(role,'|',is_active,'|',account_status) FROM users WHERE id=${USER_ID}")" = '888|1|active'
test "$("${mysql_cmd[@]}" -N -B -e "SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=${USER_ID} AND r.code='user'")" = '1'

rm -f "$COOKIE"
curl -sS -c "$COOKIE" -b "$COOKIE" "${BASE_URL}/auth/login" > "$LOGIN_HTML"
TOKEN="$(extract_csrf "$LOGIN_HTML")"
test -n "$TOKEN"

STATUS="$(curl -sS -o "$LOGIN_POST_HTML" -D "$LOGIN_HEADERS" -w '%{http_code}' \
  -c "$COOKIE" -b "$COOKIE" \
  --data-urlencode "login=${USERNAME}" \
  --data-urlencode "password=${PASSWORD}" \
  --data-urlencode "csrf_token=${TOKEN}" \
  "${BASE_URL}/auth/login")"
test "$STATUS" = '302'

STATUS="$(curl -sS -o "$BEFORE_HTML" -w '%{http_code}' -c "$COOKIE" -b "$COOKIE" "${BASE_URL}/notes/")"
test "$STATUS" = '200'

# Область локального хранилища подтверждается только активным сеансом.
SCOPE_BEFORE="$(curl -fsS -c "$COOKIE" -b "$COOKIE" "$BASE_URL/api/offline/session" | php -r '$v=json_decode(stream_get_contents(STDIN),true); if(($v["status"]??null)!=="ok")exit(1); echo $v["scope"]??"";')"
[[ "$SCOPE_BEFORE" =~ ^[a-f0-9]{64}$ ]]
SCOPE_REPEAT="$(curl -fsS -c "$COOKIE" -b "$COOKIE" "$BASE_URL/api/offline/session" | php -r '$v=json_decode(stream_get_contents(STDIN),true); echo $v["scope"]??"";')"
test "$SCOPE_BEFORE" = "$SCOPE_REPEAT"

# К10.4: реальный допуск, квитанции и запрет повтора после изменения доступа.
OFFLINE_TASK_UID='ac710000000040008000000000000002'
OFFLINE_NOTE_UID='ac710000000040008000000000000003'
OFFLINE_CSRF="$(extract_csrf "$BEFORE_HTML")"
test -n "$OFFLINE_CSRF"
"${mysql_cmd[@]}" <<SQL
INSERT INTO tasks (uid,user_id,title,status,priority) VALUES ('$OFFLINE_TASK_UID',$USER_ID,'Offline task','pending','medium');
INSERT INTO notes (uid,user_id,notename,content,content_type,is_encrypted) VALUES ('$OFFLINE_NOTE_UID',$USER_ID,'Offline note','old text','text',0);
SQL

offline_request() {
  local method="$1" kind="$2" uid="$3" payload="$4" expected="$5"
  local -a options=(-X "$method" -H "Accept: application/json" -H "X-Offline-Scope: $SCOPE_BEFORE" -H "X-CSRF-Token: $OFFLINE_CSRF")
  if [[ "$method" == 'POST' ]]; then
    options+=(-H 'Content-Type: application/json' --data "$payload")
  fi
  local code
  code="$(curl -sS -o "$AFTER_HTML" -D "$PROTECTED_HEADERS" -w '%{http_code}' -c "$COOKIE" -b "$COOKIE" "${options[@]}" "$BASE_URL/api/offline/$kind/$uid")"
  test "$code" = "$expected"
  grep -qi '^Cache-Control:.*no-store' "$PROTECTED_HEADERS"
}

offline_request GET tasks "$OFFLINE_TASK_UID" '' 200
php -r '$v=json_decode(file_get_contents($argv[1]),true); if(($v["current"]["version"]??null)!==1)exit(1);' "$AFTER_HTML"
TASK_COMMAND="$(printf '{"schema_version":1,"module":"tasks","entity_type":"task","uid":"%s","command_id":"offline:http-task","expected_version":1,"changes":{"status":"completed"}}' "$OFFLINE_TASK_UID")"
offline_request POST tasks "$OFFLINE_TASK_UID" "$TASK_COMMAND" 200
offline_request POST tasks "$OFFLINE_TASK_UID" "$TASK_COMMAND" 200
test "$("${mysql_cmd[@]}" -N -B -e "SELECT CONCAT(version,'|',status) FROM tasks WHERE uid='$OFFLINE_TASK_UID'")" = '2|completed'
"${mysql_cmd[@]}" -e "UPDATE tasks SET is_profile_public=1 WHERE uid='$OFFLINE_TASK_UID'"
offline_request POST tasks "$OFFLINE_TASK_UID" "$TASK_COMMAND" 404
! grep -q '"current"' "$AFTER_HTML"
"${mysql_cmd[@]}" -e "UPDATE tasks SET is_profile_public=0,archived_at=CURRENT_TIMESTAMP WHERE uid='$OFFLINE_TASK_UID'"
offline_request GET tasks "$OFFLINE_TASK_UID" '' 404
! grep -q 'Offline task' "$AFTER_HTML"

offline_request GET notes "$OFFLINE_NOTE_UID" '' 200
NOTE_REV="$(php -r '$v=json_decode(file_get_contents($argv[1]),true); echo $v["current"]["revision"]??"";' "$AFTER_HTML")"
[[ "$NOTE_REV" =~ ^[a-f0-9]{64}$ ]]
NOTE_COMMAND="$(printf '{"schema_version":1,"module":"notes","entity_type":"note","uid":"%s","command_id":"offline:http-note","revision":"%s","changes":{"content":"OFFLINE_PRIVATE_SENTINEL"}}' "$OFFLINE_NOTE_UID" "$NOTE_REV")"
offline_request POST notes "$OFFLINE_NOTE_UID" "$NOTE_COMMAND" 200
NOTE_APPLIED="$(php -r '$v=json_decode(file_get_contents($argv[1]),true); if(($v["current"]["content"]??null)!=="OFFLINE_PRIVATE_SENTINEL")exit(1); echo $v["applied_revision"]??"";' "$AFTER_HTML")"
[[ "$NOTE_APPLIED" =~ ^[a-f0-9]{64}$ ]]
test "$NOTE_APPLIED" != "$NOTE_REV"
offline_request POST notes "$OFFLINE_NOTE_UID" "$NOTE_COMMAND" 200
test "$(php -r '$v=json_decode(file_get_contents($argv[1]),true); echo $v["current"]["revision"]??"";' "$AFTER_HTML")" = "$NOTE_APPLIED"
test "$("${mysql_cmd[@]}" -N -B -e "SELECT COUNT(*) FROM mutation_commands WHERE actor_key='user:$USER_ID' AND command_id='offline:http-note' AND status='applied' AND response_json NOT LIKE '%OFFLINE_PRIVATE_SENTINEL%'")" = '1'
test "$("${mysql_cmd[@]}" -N -B -e "SELECT COUNT(*) FROM notes WHERE uid='$OFFLINE_NOTE_UID' AND is_encrypted=1 AND content NOT LIKE '%OFFLINE_PRIVATE_SENTINEL%'")" = '1'
"${mysql_cmd[@]}" -e "INSERT INTO shared_notes (note_id,owner_id,share_token,access_type,is_active) SELECT id,user_id,'offline-http-share-test-token','view',1 FROM notes WHERE uid='$OFFLINE_NOTE_UID'"
offline_request POST notes "$OFFLINE_NOTE_UID" "$NOTE_COMMAND" 404
! grep -q 'OFFLINE_PRIVATE_SENTINEL' "$AFTER_HTML"

ROLE_ID="$("${mysql_cmd[@]}" -N -B -e "SELECT id FROM roles WHERE code='user'")"
"${mysql_cmd[@]}" -e "DELETE FROM user_roles WHERE user_id=$USER_ID AND role_id=$ROLE_ID"
offline_request GET notes "$OFFLINE_NOTE_UID" '' 403
"${mysql_cmd[@]}" -e "INSERT INTO user_roles (user_id,role_id) VALUES ($USER_ID,$ROLE_ID)"
"${mysql_cmd[@]}" -e "DELETE FROM mutation_commands WHERE actor_key='user:$USER_ID' AND command_id IN ('offline:http-task','offline:http-note')"

# Отзыв версии сеансов прекращает доступ прежней cookie без блокировки
# самого аккаунта. Новая авторизация получает текущую версию из users.
"${mysql_cmd[@]}" -e "UPDATE users SET auth_session_epoch=auth_session_epoch+1 WHERE id=${USER_ID}"
test "$("${mysql_cmd[@]}" -N -B -e "SELECT auth_session_epoch FROM users WHERE id=${USER_ID}")" = '2'
STATUS="$(curl -sS -o "$AFTER_HTML" -D "$PROTECTED_HEADERS" -w '%{http_code}' -c "$COOKIE" -b "$COOKIE" "$BASE_URL/api/offline/session")"
test "$STATUS" = '401'
grep -qi '^Cache-Control:.*no-store' "$PROTECTED_HEADERS"
! grep -q '"scope"' "$AFTER_HTML"
STATUS="$(curl -sS -o "$AFTER_HTML" -D "$PROTECTED_HEADERS" -w '%{http_code}' \
  -c "$COOKIE" -b "$COOKIE" "${BASE_URL}/notes/")"
test "$STATUS" = '302'
assert_prefixed_login_redirect "$PROTECTED_HEADERS"
STATUS="$(curl -sS -o "$SECOND_HTML" -D "$PROTECTED_HEADERS" -w '%{http_code}' \
  -c "$COOKIE" -b "$COOKIE" "${BASE_URL}/tasks/")"
test "$STATUS" = '302'
assert_prefixed_login_redirect "$PROTECTED_HEADERS"

# Повторная авторизация открывает новую версию, не возвращая старый сеанс.
curl -sS -c "$COOKIE" -b "$COOKIE" "${BASE_URL}/auth/login" > "$LOGIN_HTML"
TOKEN="$(extract_csrf "$LOGIN_HTML")"
test -n "$TOKEN"
STATUS="$(curl -sS -o "$LOGIN_POST_HTML" -D "$LOGIN_HEADERS" -w '%{http_code}' \
  -c "$COOKIE" -b "$COOKIE" \
  --data-urlencode "login=${USERNAME}" \
  --data-urlencode "password=${PASSWORD}" \
  --data-urlencode "csrf_token=${TOKEN}" \
  "${BASE_URL}/auth/login")"
test "$STATUS" = '302'
STATUS="$(curl -sS -o "$BEFORE_HTML" -w '%{http_code}' \
  -c "$COOKIE" -b "$COOKIE" "${BASE_URL}/notes/")"
test "$STATUS" = '200'

SCOPE_AFTER="$(curl -fsS -c "$COOKIE" -b "$COOKIE" "$BASE_URL/api/offline/session" | php -r '$v=json_decode(stream_get_contents(STDIN),true); echo $v["scope"]??"";')"
[[ "$SCOPE_AFTER" =~ ^[a-f0-9]{64}$ ]]
test "$SCOPE_BEFORE" != "$SCOPE_AFTER"

# Блокировка аккаунта по-прежнему действует независимо от версии сеанса
# и сохранённых назначений ролей.
"${mysql_cmd[@]}" -e "UPDATE users SET account_status='blocked' WHERE id=${USER_ID}"
test "$("${mysql_cmd[@]}" -N -B -e "SELECT CONCAT(role,'|',is_active,'|',account_status) FROM users WHERE id=${USER_ID}")" = '888|1|blocked'
test "$("${mysql_cmd[@]}" -N -B -e "SELECT COUNT(*) FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=${USER_ID} AND r.code='user'")" = '1'

STATUS="$(curl -sS -o "$AFTER_HTML" -D "$PROTECTED_HEADERS" -w '%{http_code}' \
  -c "$COOKIE" -b "$COOKIE" "${BASE_URL}/notes/")"
test "$STATUS" = '302'
assert_prefixed_login_redirect "$PROTECTED_HEADERS"

# The second request proves the middleware cleared the old authenticated session,
# not merely denied one route while leaving it reusable.
STATUS="$(curl -sS -o "$SECOND_HTML" -D "$PROTECTED_HEADERS" -w '%{http_code}' \
  -c "$COOKIE" -b "$COOKIE" "${BASE_URL}/tasks/")"
test "$STATUS" = '302'
assert_prefixed_login_redirect "$PROTECTED_HEADERS"

grep -Fq "UserModel::select('id', 'is_active', 'account_status', 'auth_session_epoch')" app/middlewares/LoginRequared.php
grep -Fq "admin.access" app/middlewares/IsAdmin.php
! grep -Fq 'Config::canAuthenticate' app/middlewares/LoginRequared.php
! grep -Fq 'Config::isAdminRole' app/middlewares/IsAdmin.php

echo 'Active-session account-status invalidation contract: OK'
