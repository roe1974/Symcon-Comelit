#!/bin/bash
# Liest die Benutzer des Comelit-Monitors aus einem Konfigurations-Backup,
# laesst einen auswaehlen und schreibt dessen Token nach options.json.
# Der Token wird dabei nie angezeigt.
#
# Datenordner: Standard ist ./data neben diesem Skript. Ein anderer Ordner
# wird in der Datei .env neben diesem Skript eingetragen (COMELIT_DATA=/pfad),
# dieselbe Datei wertet auch compose.yaml aus.
#
# Aufruf:  ./token-holen.sh [IP-des-Monitors]
#          ./token-holen.sh --pfad      zeigt nur den Datenordner
set -euo pipefail

DIR="$(cd "$(dirname "$0")" && pwd)"

# Datenordner bestimmen: Umgebung, sonst .env, sonst ./data
DATA="${COMELIT_DATA:-}"
if [ -z "$DATA" ] && [ -f "${DIR}/.env" ]; then
  DATA="$(grep -E '^[[:space:]]*COMELIT_DATA=' "${DIR}/.env" | tail -1 | cut -d= -f2- | tr -d '\r' \
          | sed -E -e 's/^[[:space:]]+//' -e 's/[[:space:]]+$//' -e 's/^"(.*)"$/\1/' -e "s/^'(.*)'\$/\\1/" || true)"
fi
[ -n "$DATA" ] || DATA="./data"
case "$DATA" in /*) ;; *) DATA="${DIR}/${DATA#./}" ;; esac
DATA="${DATA%/}"

if [ "${1:-}" = "--pfad" ]; then echo "$DATA"; exit 0; fi

HOST="${1:-192.168.0.50}"
BASE="http://${HOST}:8080"
OUT="${DATA}/options.json"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

# users.cfg -> Zeilen "slot<TAB>name<TAB>token" (nur Benutzer mit gueltigem Token)
parse_users() {
  grep -E '^[[:space:]]*mspUsersMap\.[0-9]+\.[0-9]+' "$1" | while IFS= read -r line; do
    slot="$(printf '%s' "$line" | sed -E 's/^[[:space:]]*mspUsersMap\.([0-9]+\.[0-9]+).*/\1/')"
    name="$(printf '%s' "$line" | grep -o -E '(^|[[:space:]])6:4:"[^"]*"' | head -1 | cut -d'"' -f2 || true)"
    token="$(printf '%s' "$line" | grep -o -i -E '(^|[[:space:]])9:4:"[a-f0-9]{32}"' | head -1 | cut -d'"' -f2 || true)"
    [ -n "$token" ] || continue
    [ "$token" != "00000000000000000000000000000000" ] || continue
    printf '%s\t%s\t%s\n' "$slot" "${name:-(ohne Namen)}" "$token"
  done
}

if [ "${1:-}" = "--selbsttest" ]; then parse_users "$2" | cut -f1,2; exit 0; fi

read -r -s -p "Passwort der Weboberflaeche: " PW; echo
curl -m 15 -s -e "${BASE}/" --data-urlencode "l-pwd=${PW}" "${BASE}/do-login.html" | grep -q "Access granted" \
  || { echo "Anmeldung fehlgeschlagen."; exit 1; }
unset PW

curl -m 30 -s -X POST -H "X-Requested-With: XMLHttpRequest" -e "${BASE}/config-backup.html" \
  "${BASE}/create-backup.html" | grep -q "Backup successfully created" \
  || { echo "Backup konnte nicht angelegt werden."; exit 1; }
sleep 3
FILE="$(curl -m 15 -s "${BASE}/config-backup.html" | grep -o -E '[0-9]+\.tar\.gz' | sort -u | tail -1)"
[ -n "$FILE" ] || { echo "Keine Backup-Datei gefunden."; exit 1; }
curl -m 60 -s -o "${TMP}/backup.tar.gz" "${BASE}/${FILE}"
tar -xzOf "${TMP}/backup.tar.gz" --wildcards '*/users.cfg' | zcat -f > "${TMP}/users.cfg"

parse_users "${TMP}/users.cfg" > "${TMP}/users.tsv"
[ -s "${TMP}/users.tsv" ] || { echo "Keine Benutzer mit Token gefunden."; exit 1; }

echo "Benutzer am Monitor:"
cut -f1,2 "${TMP}/users.tsv" | sed 's/^/  /'
read -r -p "Welchen Slot verwenden (z. B. 0.1)? " SLOT
TOKEN="$(awk -F'\t' -v s="$SLOT" '$1==s {print $3}' "${TMP}/users.tsv")"
[ -n "$TOKEN" ] || { echo "Slot nicht gefunden."; exit 1; }

# Vorlage: im Datenordner, sonst die aus dem Repository
VORLAGE="${DATA}/options.example.json"
[ -f "$VORLAGE" ] || VORLAGE="${DIR}/data/options.example.json"
[ -f "$VORLAGE" ] || { echo "Vorlage options.example.json nicht gefunden (gesucht in ${DATA} und ${DIR}/data)."; exit 1; }

umask 077
mkdir -p "$DATA"
sed -e "s/\"host\": \"[^\"]*\"/\"host\": \"${HOST}\"/" \
    -e "s/HIER-DEN-32-STELLIGEN-TOKEN-EINTRAGEN/${TOKEN}/" \
    "$VORLAGE" > "${OUT}.neu"
mv "${OUT}.neu" "$OUT"
echo "Geschrieben: ${OUT} (Slot ${SLOT})"
