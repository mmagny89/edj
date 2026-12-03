#!/usr/bin/env bash
# e2e.sh — Playwright dans l'image officielle, sur le réseau du stack de développement.
#
#   outils/e2e.sh                 tous les parcours
#   outils/e2e.sh --smoke         les parcours étiquetés @smoke seulement (court, représentatif)
#   outils/e2e.sh --cible         @smoke, puis les fichiers de parcours modifiés depuis la branche de base
#   outils/e2e.sh <arguments>     passés tels quels à `playwright test`
#
# Aucun Node sur le poste : tout tourne dans mcr.microsoft.com/playwright, dont la version est LUE dans
# e2e/package.json (une seule source). Le stack doit tourner (`docker compose up -d --wait`).
# E2E_MAKE=1 : délègue à `make test-ui E2E_ARGS="…"` (projet avec sa propre préparation, comme evenements) ;
# seuls --smoke et --cible, c'est-à-dire le choix des fichiers, restent calculés ici.
# Dossier des parcours : e2e/, ou app/tests/E2E pour un projet qui l'a déjà ; le service web est lu dans
# <dossier>/e2e.conf (SERVICE=php|web), `php` par défaut.
set -euo pipefail
cd "$(dirname "$0")/.."

DIR=e2e
[ -d "$DIR" ] || DIR=app/tests/E2E
[ -d "$DIR" ] || { echo "e2e : aucun dossier de parcours (e2e/ ou app/tests/E2E)." >&2; exit 2; }

SERVICE=$(sed -n 's/^SERVICE=//p' "$DIR/e2e.conf" 2> /dev/null | head -n1)
SERVICE=${SERVICE:-php}
VERSION=$(sed -n 's/.*"@playwright\/test"[[:space:]]*:[[:space:]]*"\([^"]*\)".*/\1/p' "$DIR/package.json" | head -n1)
[ -n "$VERSION" ] || { echo "e2e : version de @playwright/test introuvable dans $DIR/package.json." >&2; exit 2; }

if [ "${E2E_MAKE:-}" != "1" ]; then
	cid=$(docker compose ps -q "$SERVICE" 2> /dev/null | head -n1)
	[ -n "$cid" ] || { echo "e2e : le service '$SERVICE' ne tourne pas (docker compose up -d --wait)." >&2; exit 1; }
	reseau=$(docker inspect "$cid" --format '{{range $k,$v := .NetworkSettings.Networks}}{{$k}} {{end}}' | awk '{print $1}')
fi

# Branche de base : develop si elle existe, sinon main.
base_ref() {
	local b
	for b in develop main; do
		if git rev-parse --verify -q "$b" > /dev/null; then
			git merge-base HEAD "$b"
			return
		fi
	done
}

# lancer <arguments playwright...>
lancer() {
	# Projet dont `make test-ui` prépare déjà sa base, ses fixtures et son réseau : E2E_MAKE=1 lui délègue les arguments.
	if [ "${E2E_MAKE:-}" = "1" ]; then
		make test-ui E2E_ARGS="$*"
		return
	fi
	docker run --rm --init --ipc=host \
		--network "$reseau" \
		-v "$PWD/$DIR:/e2e" \
		-v "e2e_node_modules_$(basename "$PWD"):/e2e/node_modules" \
		-w /e2e \
		-e CI=1 -e E2E_HOST="$SERVICE" -e BASE_URL="${BASE_URL:-https://localhost}" \
		"mcr.microsoft.com/playwright:v${VERSION}-noble" \
		sh -c 'if [ -f package-lock.json ]; then npm ls >/dev/null 2>&1 || npm ci --no-audit --no-fund --loglevel=error; else npm ls >/dev/null 2>&1 || npm install --no-audit --no-fund --loglevel=error; fi; npx playwright test "$@"' sh "$@"
}

case "${1:-}" in
	--smoke)
		shift
		lancer --grep @smoke "$@"
		;;
	--cible)
		shift
		echo "e2e : @smoke…"
		lancer --grep @smoke "$@"
		ref=$(base_ref)
		changes=$({ git diff --name-only "${ref:-HEAD}" -- "$DIR"; git ls-files --others --exclude-standard -- "$DIR"; } | sort -u)
		if printf '%s\n' "$changes" | grep -qE "^$DIR/(support/|playwright\.config|package)"; then
			echo "e2e : socle modifié (support, config ou dépendances) → tous les parcours."
			lancer "$@"
		else
			fichiers=$(printf '%s\n' "$changes" | sed -n "s#^$DIR/\(tests/.*\.spec\.[jt]s\)\$#\1#p")
			if [ -n "$fichiers" ]; then
				echo "e2e : parcours modifiés depuis la branche de base :"
				printf '%s\n' "$fichiers" | sed 's/^/  /'
				# shellcheck disable=SC2086
				lancer $fichiers "$@"
			else
				echo "e2e : aucun fichier de parcours modifié, @smoke suffit."
			fi
		fi
		;;
	*)
		lancer "$@"
		;;
esac
