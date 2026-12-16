#!/usr/bin/env bash
# ci-local — rejoue les portes de .github/workflows/qualite.yml dans le conteneur php, avec
# l'environnement MINIMAL de la CI (`env -i` : aucune des variables que compose.yml injecte) et
# une base jetable. C'est ce qui révèle une variable oubliée dans le workflow, ce que `make test`
# ne voit jamais puisque le conteneur en porte déjà tout.
#
#   Usage : outils/ci-local.sh        (le stack dev doit tourner : docker compose up -d --wait)
#
# Généralisée à partir du script d'un projet : l'environnement est LU dans le bloc `env:` du
# workflow (ni plus, ni moins que ce que la CI déclare), et chaque porte s'ignore, visiblement,
# quand son outil est absent — comme dans le workflow généré. Une porte qui ne tourne pas ici
# n'est jamais comptée comme réussie.
#
# Rien n'est écrit dans la base de développement : la base jetable `<base>_ci` est créée puis supprimée.
# Les portes du front (npm) se rejouent à part : `docker compose --profile frontend exec node …`.
set -uo pipefail

# Annonce au pont (vue privée de l'équipage) : sans effet si equipage-signal.sh est absent.
SIGNAL="$(cd "$(dirname "$0")" && pwd)/equipage-signal.sh"
signal() { if [ -x "$SIGNAL" ]; then "$SIGNAL" "$@"; fi; return 0; }

cd "$(dirname "$0")/.." || exit 1
projet=$(basename "$PWD")
workflow=.github/workflows/qualite.yml
[ -f "$workflow" ] || { echo "ci-local : $workflow introuvable (projet sans portes qualité générées)." >&2; exit 2; }

php() { docker compose exec -T php "$@"; }

url_dev=$(php sh -c 'printf %s "$DATABASE_URL"') || { echo "ci-local : conteneur php injoignable (stack démarré ?)." >&2; exit 1; }
# Nom de la base de dev, lu dans l'URL (« app » par convention du stack, mais un projet peut
# avoir la sienne : « edj »). La base jetable est « <nom>_ci ».
base_dev=$(printf '%s' "$url_dev" | sed -nE 's#^[a-z+]+://[^/]+/([A-Za-z0-9_]+)(\?.*)?$#\1#p')
case "$base_dev" in
	'') echo "ci-local : DATABASE_URL inattendue (nom de base introuvable)." >&2; exit 1 ;;
	*_ci) echo "ci-local : la base de dev se termine par _ci ($base_dev) : refus, elle serait supprimée." >&2; exit 1 ;;
esac
base_ci=${base_dev}_ci
url_ci=${url_dev/\/$base_dev\?/\/$base_ci\?}
chemin_conteneur=$(php sh -c 'printf %s "$PATH"')

# Variables du bloc `env:` de niveau 0 du workflow. PHP_VERSION ne concerne que le runner ;
# DATABASE_URL est remplacée par celle de la base jetable.
env_ci=()
while IFS= read -r ligne; do
	cle=${ligne%%:*}
	valeur=${ligne#*:}
	valeur=$(printf '%s' "$valeur" | sed -E "s/^[[:space:]]+//; s/^['\"]//; s/['\"]$//")
	case "$cle" in
		PHP_VERSION) continue ;;
		DATABASE_URL) valeur=$url_ci ;;
	esac
	env_ci+=("$cle=$valeur")
done < <(awk '/^env:/{e=1; next} e && /^[^ #]/{exit} e && /^  [A-Z_]+:/{sub(/^  /,""); print}' "$workflow")
env_ci+=("DATABASE_URL=$url_ci")

ci() { docker compose exec -T php env -i PATH="$chemin_conteneur" HOME=/tmp ${env_ci[@]+"${env_ci[@]}"} "$@"; }

journal=$(mktemp)
signal debut outil ci-local.sh
trap 'rc=$?; rm -f "$journal"; if [ "$rc" -eq 0 ]; then signal fin outil ci-local.sh; else signal fin outil ci-local.sh echec; fi' EXIT
echecs=0
ignorees=0

# porte <nom> <test de présence | -> <commande...>
porte() {
	local nom=$1 presence=$2
	shift 2
	if [ "$presence" != "-" ] && ! php sh -c "$presence" > /dev/null 2>&1; then
		echo "  ⊘  $nom — ignorée (outil ou fichier absent)"
		ignorees=$((ignorees + 1))
		return
	fi
	local id
	id="porte-$(printf '%s' "$nom" | sed -e 's/é/e/g' -e 's/è/e/g' -e 's/ê/e/g' -e 's/É/E/g' -e 's/à/a/g' -e 's/ô/o/g' -e 's/î/i/g' -e 's/ç/c/g' | LC_ALL=C tr -cs 'A-Za-z0-9' '-' | cut -c1-40 | sed 's/-*$//')"
	signal debut test "$id"
	if "$@" > "$journal" 2>&1; then
		signal fin test "$id"
		echo "  ok  $nom"
	else
		signal fin test "$id" echec
		echo "  ÉCHEC  $nom"
		tail -n 25 "$journal" | sed 's/^/        /'
		echecs=$((echecs + 1))
	fi
}

echo "── Portes de la CI de $projet, environnement vierge"
porte "Cohérence du dépôt (composer validate)" '[ -f composer.json ]' ci composer validate --strict --no-check-publish
porte "Lints Symfony (yaml)" '[ -f bin/console ]' ci php bin/console lint:yaml config
porte "Lints Symfony (conteneur)" '[ -f bin/console ]' ci php bin/console lint:container
porte "Audit des dépendances" '[ -f composer.lock ]' ci composer audit --abandoned=report
porte "Style (PHP CS Fixer)" '[ -x vendor/bin/php-cs-fixer ] && ls .php-cs-fixer*.php > /dev/null 2>&1' ci vendor/bin/php-cs-fixer fix --dry-run --diff
porte "Analyse statique (PHPStan)" '[ -x vendor/bin/phpstan ]' ci sh -c 'APP_DEBUG=1 php bin/console cache:warmup --env=dev && vendor/bin/phpstan analyse --no-progress'
porte "Frontières du code (Deptrac)" '[ -x vendor/bin/deptrac ] && [ -f deptrac.yaml ]' ci vendor/bin/deptrac analyse --no-progress
# Noyau seul (I2) : seulement un projet à modules (src/Module) ; APP_MODULES=0 décharge les modules.
porte "Noyau seul, sans module (APP_MODULES=0)" '[ -f bin/console ] && [ -d src/Module ]' ci env APP_MODULES=0 php bin/console lint:container
porte "Base de test créée et migrée" '[ -f bin/console ] && [ -d migrations ]' ci sh -c 'php bin/console doctrine:database:create --env=test --if-not-exists --no-interaction && php bin/console doctrine:migrations:migrate --env=test --no-interaction'
# En parallèle quand le projet le prévoit (tests/parallel.sh et ParaTest), sinon en séquence ; la CI
# GitHub reste séquentielle.
porte "Tests PHP (PHPUnit)" '[ -x vendor/bin/phpunit ]' ci sh -c 'if [ -f tests/parallel.sh ] && [ -x vendor/bin/paratest ]; then sh tests/parallel.sh; else vendor/bin/phpunit; fi'

# Nettoyage : la base jetable et ses bases de test (<base>_test, <base>_test1…, créées par PHPUnit) ne doivent pas survivre à l'essai.
docker compose exec -T -e BASE="$base_ci" database sh -c 'for b in $(psql -U "$POSTGRES_USER" -d postgres -Atc "SELECT datname FROM pg_database WHERE datname = '\''$BASE'\'' OR datname LIKE '\''${BASE}\_test%'\''"); do psql -U "$POSTGRES_USER" -d postgres -qc "DROP DATABASE IF EXISTS \"$b\" WITH (FORCE)"; done' > /dev/null 2>&1

if [ "$echecs" -gt 0 ]; then
	echo "── $echecs porte(s) en échec."
	exit 1
fi
[ "$ignorees" -gt 0 ] && echo "── $ignorees porte(s) ignorée(s) : pas de verdict sur elles."
echo "── Toutes les portes exécutées passent."
