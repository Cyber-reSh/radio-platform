#!/usr/bin/env bash
# Prüft den Weg des Zugriffsprotokolls: Vector liefert jede Zeile genau einmal an control, auch wenn control zuerst mit
# 503, 401, 403 oder 413 antwortet und die Datei zwischendurch gedreht wird; überlange Angaben kürzt er vorher; logrotate.sh dreht, erreicht den Prozess mit USR1 und entfernt
# alte Dateien nach LOG_RETENTION_DAYS (Vorgabe und anderer Wert).
# Braucht Docker. Abbilder über VECTOR_IMAGE, PYTHON_IMAGE, ALPINE_IMAGE.
set -uo pipefail
export MSYS_NO_PATHCONV=1
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ORIGIN="$HERE/../.."
VECTOR_IMAGE="${VECTOR_IMAGE:-timberio/vector:0.64.0-alpine}"
PYTHON_IMAGE="${PYTHON_IMAGE:-python:3.13-alpine}"
ALPINE_IMAGE="${ALPINE_IMAGE:-alpine:3.22}"
WAIT_SECONDS="${VECTOR_TEST_WAIT_SECONDS:-60}"
RUN="vectortest-$$-$RANDOM"
TOKEN="test-token-0123456789abcdef0123456789"
FAILURES=0
report() { if [ "$1" -eq 0 ]; then echo "OK $2"; else echo "FEHLER $2${3:+: $3}"; FAILURES=$((FAILURES + 1)); fi; }
cleanup() {
  docker rm -f "$RUN-mock" "$RUN-vector" "$RUN-target" > /dev/null 2>&1
  docker volume rm "$RUN-logs" "$RUN-out" "$RUN-data" > /dev/null 2>&1
  docker network rm "$RUN" > /dev/null 2>&1
}
trap cleanup EXIT

docker network create "$RUN" > /dev/null
docker volume create "$RUN-logs" > /dev/null
docker volume create "$RUN-out" > /dev/null
docker volume create "$RUN-data" > /dev/null
logs() { docker run --rm -i -v "$RUN-logs:/logs" "$ALPINE_IMAGE" sh -c "$1"; }
accepted() { docker run --rm -v "$RUN-out:/out" "$ALPINE_IMAGE" sh -c 'cat /out/accepted.jsonl 2>/dev/null'; }
line() { printf '{"ClientHost":"203.0.113.%d","RequestPath":"/visador/mp3?src=test","DownstreamStatus":200,"n":%d}' "$1" "$1"; }

# Konfiguration prüfen, wie compose.yaml Vector startet.
vector_env=(-e NODE_NAME=origin-test -e "INGEST_TOKEN=$TOKEN" -e "CONTROL_INGEST_URL=http://$RUN-mock:8080/api/ingest/access-log"
  -e VECTOR_BUFFER_MAX_BYTES=268435488 -e VECTOR_BATCH_MAX_EVENTS=4 -e VECTOR_MAX_FIELD_LENGTH=1000 -e VECTOR_DANGEROUSLY_ALLOW_ENV_VAR_INTERPOLATION=true)
config="$(cat "$ORIGIN/vector/vector.yaml")"
out="$(docker run --rm "${vector_env[@]}" -v "$RUN-logs:/logs" --entrypoint sh "$VECTOR_IMAGE" \
  -c 'printf "%s" "$0" > /tmp/vector.yaml && vector validate --deny-warnings --skip-healthchecks /tmp/vector.yaml' "$config" 2>&1)"
report $? "vector validate mit der konfiguration aus deploy/origin" "$out"

# Attrappe: 503 beim Neustart von control, 401 und 403 bei falschem Token oder Knoten, 413 bei zu kleiner Grenze; danach
# 202. Alle vier lassen sich beheben, die Zeilen dürfen bis dahin nicht verloren gehen.
docker run -d --name "$RUN-mock" --network "$RUN" -v "$RUN-out:/out" -e MOCK_FAILURES=503,401,403,413 -e "MOCK_TOKEN=$TOKEN" \
  "$PYTHON_IMAGE" python -c "$(cat "$HERE/mock_ingest.py")" > /dev/null

# Zehn Zeilen, bevor Vector startet; dann Vector.
lines=""; for i in 1 2 3 4 5 6 7 8 9 10; do lines="$lines$(line "$i")"$'\n'; done
printf '%s' "$lines" | logs 'cat >> /logs/access.log'
docker run -d --name "$RUN-vector" --network "$RUN" "${vector_env[@]}" -v "$RUN-logs:/logs:ro" -v "$RUN-data:/var/lib/vector" \
  --entrypoint sh "$VECTOR_IMAGE" -c 'printf "%s" "$0" > /tmp/vector.yaml && exec vector --config /tmp/vector.yaml' "$config" > /dev/null

wait_for() {
  local want="$1" until=$((SECONDS + WAIT_SECONDS))
  while [ "$(accepted | wc -l | tr -d ' ')" -lt "$want" ] && [ "$SECONDS" -lt "$until" ]; do sleep 1; done
}
wait_for 10
got="$(accepted)"
[ "$(printf '%s\n' "$got" | grep -c '"node": "origin-test"')" = 10 ]
report $? "zehn zeilen kommen mit knoten an" "$got"
rejected="$(docker run --rm -v "$RUN-out:/out" "$ALPINE_IMAGE" sh -c 'wc -l < /out/rejected 2>/dev/null || echo 0' | tr -d ' ')"
[ "$rejected" = 4 ]
report $? "vier lieferungen mit 503, 401, 403 und 413 abgelehnt und wiederholt" "abgelehnt: $rejected"

# Drehen wie logrotate.sh: umbenennen, Traefik schreibt bis zum USR1 in die alte Datei, danach in die neue.
logs "mv /logs/access.log /logs/access.log.20261217T000000Z && printf '%s\n' '$(line 11)' '$(line 12)' >> /logs/access.log.20261217T000000Z"
printf '%s\n' "$(line 13)" "$(line 14)" "$(line 15)" | logs 'cat >> /logs/access.log'
wait_for 15
sleep 3
got="$(accepted)"
dupes="$(printf '%s\n' "$got" | sed -n 's/.*\\"n\\":\([0-9]*\).*/\1/p' | sort | uniq -d | tr '\n' ' ')"
count="$(printf '%s\n' "$got" | sed -n 's/.*\\"n\\":\([0-9]*\).*/\1/p' | sort -u | wc -l | tr -d ' ')"
[ "$count" = 15 ] && [ -z "$dupes" ]
report $? "nach dem drehen kommen alle 15 zeilen genau einmal an" "verschieden: $count, doppelt: ${dupes:-keine}"

# Ein User-Agent mit 20.000 Zeichen: Vector kürzt ihn, damit die Zeile unter der Grenze von control bleibt; der Rest der
# Zeile bleibt gleich. Eine überlange Zeile ohne JSON geht unverändert weiter, control überspringt sie.
long="$(head -c 20000 /dev/zero | tr '\0' x)"
printf '%s\n' "{\"ClientHost\":\"203.0.113.16\",\"RequestPath\":\"/visador/mp3?src=test\",\"request_User-Agent\":\"$long\",\"n\":16}" "kein-json-$long" "$(line 17)" \
  | logs 'cat >> /logs/access.log'
wait_for 18
out="$(docker run --rm -v "$RUN-out:/out" "$PYTHON_IMAGE" python -c '
import json
lines = [json.loads(l)["line"] for l in open("/out/accepted.jsonl")]
row = next(json.loads(l) for l in lines if l.startswith("{") and json.loads(l)["n"] == 16)
print(len(row["request_User-Agent"]), row["RequestPath"], row["ClientHost"], sum(l.startswith("kein-json-") for l in lines), any("\"n\":17" in l for l in lines))')"
[ "$out" = "1000 /visador/mp3?src=test 203.0.113.16 1 True" ]
report $? "vector kürzt überlange angaben und liefert den rest unverändert" "$out"

# logrotate.sh: Prozess „python3“ steht für Traefik und schreibt beim USR1 eine Marke.
docker run -d --name "$RUN-target" -v "$RUN-logs:/logs" "$PYTHON_IMAGE" python3 -c \
  'import signal,time
signal.signal(signal.SIGUSR1, lambda *a: open("/logs/usr1","a").write("1\n"))
while True: time.sleep(1)' > /dev/null
logs 'printf "x\n" > /logs/access.log.20261201T000000Z && touch -d "@$(( $(date +%s) - 10*86400 ))" /logs/access.log.20261201T000000Z
      printf "x\n" > /logs/access.log.20261214T000000Z && touch -d "@$(( $(date +%s) - 3*86400 ))" /logs/access.log.20261214T000000Z'
rotate() { docker run --rm --pid "container:$RUN-target" -v "$RUN-logs:/logs" \
  -e LOG_ROTATE_ONCE=1 -e LOG_ROTATE_PROCESS=python3 "$@" "$ALPINE_IMAGE" sh -c "$(cat "$ORIGIN/logrotate.sh")" 2>&1; }
out="$(rotate)"; rc=$?
state="$(logs 'ls /logs; cat /logs/usr1 2>/dev/null | wc -l')"
[ $rc -eq 0 ] && grep -q '^access.log.2026121[0-9]T[0-9]*Z$' <<< "$state" && ! grep -qx 'access.log' <<< "$state" \
  && printf '%s' "$state" | tail -n 1 | grep -qx '1'
report $? "logrotate dreht die datei und schickt usr1" "$out $state"
! grep -q '20261201T000000Z' <<< "$state" && grep -q '20261214T000000Z' <<< "$state"
report $? "vorgabe 7 tage entfernt die 10 tage alte datei und lässt die 3 tage alte" "$state"
out="$(rotate -e LOG_RETENTION_DAYS=2)"
state="$(logs 'ls /logs')"
! grep -q '20261214T000000Z' <<< "$state"
report $? "mit 2 tagen geht auch die 3 tage alte datei" "$out $state"
out="$(rotate -e LOG_RETENTION_DAYS=0)"; rc=$?
[ $rc -ne 0 ] && grep -q "LOG_RETENTION_DAYS muss zwischen 1 und 90 liegen" <<< "$out"
report $? "aufbewahrung 0 wird erklärt" "$out"

if [ "$FAILURES" -eq 0 ]; then echo "Alle Prüfungen bestanden."; else echo "$FAILURES Prüfung(en) fehlgeschlagen."; exit 1; fi
