#!/bin/sh
# 静的書き出しの切断試験（kit だけ・Docker が要る）。
#
#   sh scripts/static-publish-drill/run.sh            … 2 方式とも
#   DRILL_MODES=switch sh scripts/static-publish-drill/run.sh
#   DRILL_ONLY=guard sh scripts/static-publish-drill/run.sh   … 切断の前の「守りの試験」（guard.php）だけ
#   DRILL_KEEP=<フォルダ> を付けると、記録（JSON）と書き出した物を残す
#
# 立てるのは試験用のコンテナ 1 つだけ。127.0.0.1 にだけ開き、終わったらコンテナと image を消す。
# 鍵は毎回作って捨てる。template の vendor と public/build が要る。
set -eu
here=$(cd "$(dirname "$0")" && pwd)
PHP=${PHP:-php}
name="sgk-static-drill-$$"
DRILL_WORK=$(mktemp -d "${TMPDIR:-/tmp}/sgk-drill.XXXXXX")
DRILL_WORK=$(cd "$DRILL_WORK" && pwd -P)
export DRILL_WORK
cleanup() {
  docker rm -f "$name" >/dev/null 2>&1 || true
  docker rmi "$name" >/dev/null 2>&1 || true
  if [ -n "${DRILL_KEEP:-}" ]; then cp -R "$DRILL_WORK"/*.json "$DRILL_WORK"/export-* "$DRILL_KEEP"/ || true; fi
  rm -rf "${DRILL_WORK:?}"
}
trap cleanup EXIT
trap 'exit 130' INT TERM

ssh-keygen -q -t ed25519 -N '' -C drill -f "$DRILL_WORK/id"
docker build -q -t "$name" "$here" >/dev/null
docker run -d --name "$name" -p 127.0.0.1::22 -p 127.0.0.1::8081 -p 127.0.0.1::8082 "$name" >/dev/null
docker exec -i "$name" sh -c 'cat > /etc/ssh/authorized_keys' < "$DRILL_WORK/id.pub"
port() { docker port "$name" "$1/tcp" | head -1 | sed 's/.*://'; }
DRILL_SFTP_PORT=$(port 22); DRILL_HTTP_SWITCH=$(port 8081); DRILL_HTTP_INPLACE=$(port 8082)
DRILL_PROXY_PORT=${DRILL_PROXY_PORT:-42710}
DRILL_FINGERPRINT=$(docker exec "$name" sh -c 'until [ -s /etc/ssh/ssh_host_ed25519_key.pub ]; do sleep 0.1; done; ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub' | cut -d' ' -f2)
export DRILL_SFTP_PORT DRILL_HTTP_SWITCH DRILL_HTTP_INPLACE DRILL_PROXY_PORT DRILL_FINGERPRINT

"$PHP" "$here/guard.php"
if [ "${DRILL_ONLY:-}" = guard ]; then exit 0; fi

APP_ENV=testing APP_DEBUG=false APP_KEY="base64:$(head -c 32 /dev/urandom | base64)" APP_URL=http://cms-host.internal:8180 \
  DB_CONNECTION=sqlite DB_DATABASE="$DRILL_WORK/db.sqlite" CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync \
  MAIL_MAILER=array LOG_CHANNEL=null "$PHP" "$here/drill.php" prepare
"$PHP" "$here/drill.php" plan
docker exec -i "$name" sh -c 'cd /srv/site && while read -r from to; do cp -a "$from" "$to"; done' < "$DRILL_WORK/cases"
"$PHP" "$here/drill.php" cut 0 3 & a=$!
"$PHP" "$here/drill.php" cut 1 3 & b=$!
"$PHP" "$here/drill.php" cut 2 3 & c=$!
# 1 つ落ちても、残りが終わるまでコンテナを消さない。流れなかった分は report が数える
wait $a || true; wait $b || true; wait $c || true
"$PHP" "$here/drill.php" report
