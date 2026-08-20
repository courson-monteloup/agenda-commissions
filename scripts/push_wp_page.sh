#!/bin/bash
# Pousse page/agenda-page-content.html comme content.raw de la page WordPress
# "Activité de l'équipe municipale" (id 2682), via l'API REST WP.
#
# Usage : scripts/push_wp_page.sh
# Prérequis : ~/.netrc-courson-wp (Basic Auth, mot de passe d'application WordPress).
#
# À rejouer après toute modification de page/agenda-page-content.html — ne modifie que le
# contenu de la page, jamais le cron/data côté OVH (déploiement SFTP séparé, voir README).

set -euo pipefail

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
PAGE_FILE="$REPO_DIR/page/agenda-page-content.html"
PAGE_ID=2682
NETRC_FILE="$HOME/.netrc-courson-wp"

if [ ! -f "$PAGE_FILE" ]; then
    echo "Introuvable : $PAGE_FILE" >&2
    exit 1
fi
if [ ! -f "$NETRC_FILE" ]; then
    echo "Introuvable : $NETRC_FILE (voir la note numerique_wordpress_netrc)" >&2
    exit 1
fi

PAYLOAD_FILE="$(mktemp)"
trap 'rm -f "$PAYLOAD_FILE"' EXIT

python3 - "$PAGE_FILE" "$PAYLOAD_FILE" <<'PY'
import json, sys
page_file, payload_file = sys.argv[1], sys.argv[2]
content = open(page_file, encoding="utf-8").read()
with open(payload_file, "w", encoding="utf-8") as f:
    json.dump({"content": content}, f, ensure_ascii=False)
PY

curl -sS --netrc-file "$NETRC_FILE" \
    -X POST "https://courson-monteloup.fr/wp-json/wp/v2/pages/$PAGE_ID" \
    -H "Content-Type: application/json; charset=utf-8" \
    --data-binary @"$PAYLOAD_FILE" \
    | python3 -c "
import json, sys
d = json.load(sys.stdin)
if 'id' in d:
    print(f\"OK : page {d['id']} ({d.get('slug')}) mise à jour, statut={d.get('status')}\")
else:
    print('ERREUR :', d)
    sys.exit(1)
"
