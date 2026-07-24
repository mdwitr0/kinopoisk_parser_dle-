#!/bin/bash
# Генерация update-манифеста релиза из git-тега.
# Использование: generate-manifest.sh <путь-к-zip>
# Версия и дата — из последнего тега vX.Y.Z, notes — коммиты между тегами (JSON-массив,
# клиентский SelfUpdater ждёт именно массив), sha1 — от собранного zip.
set -euo pipefail

ZIP_FILE="${1:?Использование: generate-manifest.sh <zip>}"

LATEST_TAG=$(git describe --tags --abbrev=0)
VERSION=${LATEST_TAG#v}
RELEASE_DATE=$(git log -1 --format=%ai "$LATEST_TAG" | cut -d' ' -f1)
SHA1=$(sha1sum "$ZIP_FILE" | cut -d' ' -f1)

PREVIOUS_TAG=$(git describe --tags --abbrev=0 "$LATEST_TAG^" 2>/dev/null || true)
if [ -z "$PREVIOUS_TAG" ]; then
    RANGE="$LATEST_TAG"
else
    RANGE="$PREVIOUS_TAG..$LATEST_TAG"
fi

# requires_reinstall выставляется руками через env, когда релиз меняет XML-хуки или SQL:
# REQUIRES_REINSTALL=true make release
REQUIRES_REINSTALL="${REQUIRES_REINSTALL:-false}"

NOTES=$(git log --pretty=format:'%s' "$RANGE" | python3 -c 'import json,sys; print(json.dumps([l for l in sys.stdin.read().splitlines() if l], ensure_ascii=False))')

OUT="update-v${VERSION}.json"
cat > "$OUT" <<EOF
{
  "version": "${VERSION}",
  "updated_at": "${RELEASE_DATE}",
  "sha1": "${SHA1}",
  "url": "https://poiskkino.dev/downloads/dle/poiskkino-dle.zip",
  "min_dle": "14.0",
  "min_php": "7.4",
  "requires_reinstall": ${REQUIRES_REINSTALL},
  "notes": ${NOTES}
}
EOF

echo "OK: $OUT (v${VERSION}, sha1 ${SHA1}, reinstall=${REQUIRES_REINSTALL})"
