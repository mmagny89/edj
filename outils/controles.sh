#!/usr/bin/env bash
# controles.sh — niveaux de contrôle avant de fusionner et de pousser (rules/tests.md).
#
#   outils/controles.sh complet            contrôle complet (make avant-merge, sinon ci-local + e2e), puis empreinte
#   outils/controles.sh integration        fusion dans develop quand main existe : portes de la CI + Playwright ciblé
#   outils/controles.sh lot                fin de lot, sur sa branche : léger + tests PHP touchés + Playwright ciblé
#   outils/controles.sh leger              contrôle léger du push (make controle-leger, sinon ci-local)
#   outils/controles.sh verifier [arbre] [integration|complet]  code 0 si cet arbre a déjà passé ce niveau (défaut : complet)
#   outils/controles.sh exiger             verifier, sinon le niveau de la branche courante : utilisé par le hook pre-merge-commit
#   outils/controles.sh marquer complet    écrit l'empreinte de l'arbre courant (appelé par `make avant-merge`)
#   outils/controles.sh merger <branche>   intègre <branche> dans develop ou main : rebase, contrôle, avance rapide
#                                          (fusion si la branche est protégée ou déjà poussée), puis nettoyage
#   outils/controles.sh nettoyer           supprime les branches locales déjà intégrées, signale worktrees et distantes
#                                          FORCER=1 RAISON="…" : sans contrôle, journalisé dans .git/derogations.log
#
# L'empreinte est le hash de l'ARBRE (le contenu du commit, pas son historique), écrit dans .git/ : elle ne
# se partage pas et ne prouve rien à un tiers. Elle sert à ne pas rejouer au push ce qui vient de passer
# juste avant la fusion. Le filet côté serveur reste la CI.
# Un fast-forward ou un squash ne déclenche pas le hook pre-merge-commit : passer par `merger`.
set -euo pipefail
# Annonce au pont (vue privée de l'équipage) : sans effet si equipage-signal.sh est absent.
SIGNAL="$(cd "$(dirname "$0")" && pwd)/equipage-signal.sh"
signal() { if [ -x "$SIGNAL" ]; then "$SIGNAL" "$@"; fi; return 0; }
cd "$(dirname "$0")/.."

# Les niveaux qui lancent des contrôles s'annoncent ; verifier et marquer, instantanés, se taisent.
case "${1:-}" in
	complet | integration | lot | leger | merger)
		signal debut outil controles.sh
		trap 'rc=$?; if [ "$rc" -eq 0 ]; then signal fin outil controles.sh; else signal fin outil controles.sh echec; fi' EXIT
		;;
esac

PROTEGEES="develop main"
estampille=$(git rev-parse --git-path controles-ok)

# L'arbre qui sera (ou vient d'être) committé : celui de l'index quand l'arbre de travail lui est identique
# — c'est le cas pendant le hook pre-merge-commit, où MERGE_HEAD n'est pas visible et où HEAD n'est pas
# encore le résultat de la fusion. Sinon, celui de HEAD.
arbre_courant() {
	if git diff --quiet; then
		git write-tree
	else
		git rev-parse 'HEAD^{tree}'
	fi
}

cible_make() { [ -f Makefile ] && make -n "$1" > /dev/null 2>&1; }

marquer() {
	printf '%s %s %s\n' "$(arbre_courant)" "${1:-complet}" "$(date +%F-%H%M)" >> "$estampille"
	echo "controles : empreinte écrite (${1:-complet})."
}

verifier() {
	local arbre=${1:-$(arbre_courant)} niveaux=complet
	[ "${2:-complet}" = integration ] && niveaux='(integration|complet)'
	[ -f "$estampille" ] && grep -qE "^$arbre $niveaux " "$estampille"
}

complet() {
	if cible_make avant-merge; then
		make avant-merge
	else
		outils/ci-local.sh
		if [ -d e2e ] || [ -d app/tests/E2E ]; then outils/e2e.sh; fi
	fi
	marquer complet
}

# Fusion dans develop : les parcours complets attendent la fusion dans main. Les deux viewports restent joués.
integration() {
	if cible_make avant-integration; then
		make avant-integration
	else
		if cible_make check; then make check; else outils/ci-local.sh; fi
		if [ -d e2e ] || [ -d app/tests/E2E ]; then E2E_PROJET=tous outils/e2e.sh --cible; fi
	fi
	marquer integration
}

# Dépôt à une seule branche protégée : elle reçoit le contrôle complet.
niveau_pour() {
	if [ "$1" = develop ] && git rev-parse --verify -q main > /dev/null; then
		echo integration
	else
		echo complet
	fi
}

leger() {
	if cible_make controle-leger; then
		make controle-leger
	elif [ -x outils/ci-local.sh ]; then
		outils/ci-local.sh
	else
		echo "controles : rien à rejouer (ni controle-leger ni outils/ci-local.sh)."
	fi
}

# Tests PHP touchés depuis la base : les *Test.php modifiés et ceux qui portent le nom d'une classe modifiée.
tests_touches() {
	local base=main f nom
	git rev-parse --verify -q develop > /dev/null && base=develop
	git diff --name-only --diff-filter=ACMR "$base...HEAD" -- '*.php' | while IFS= read -r f; do
		case "$f" in
			*Test.php) echo "$f" ;;
			*) nom=$(basename "$f" .php); find . -name "${nom}Test.php" -not -path '*/vendor/*' | sed 's#^\./##' ;;
		esac
	done | sort -u
}

# Fin de lot : rapide et sans suite complète, qui attend la fusion (integration ou complet).
lot() {
	local f fichiers
	leger
	fichiers=$(tests_touches)
	if [ -n "$fichiers" ] && cible_make test-only; then
		# Un fichier par appel ; app/ est la racine vue par le conteneur.
		for f in $fichiers; do make test-only T="${f#app/}" < /dev/null; done
	else
		echo "controles : aucun test PHP ciblé à lancer."
	fi
	if [ -d e2e ] || [ -d app/tests/E2E ]; then outils/e2e.sh --cible; fi
}

# Rebasable : ni develop ni main, et jamais poussée (sinon il faudrait un push forcé).
rebasable() {
	! branche_protegee "$1" && [ -z "$(git for-each-ref "refs/remotes/*/$1")" ]
}

# Supprime les branches locales déjà intégrées (git branch -d : refuse tout travail non fusionné).
# Les worktrees et les branches distantes sont seulement signalés : une autre session peut s'en servir.
nettoyer() {
	local b courante
	courante=$(git rev-parse --abbrev-ref HEAD)
	git worktree prune
	git for-each-ref --merged HEAD --format='%(refname:short) %(worktreepath)' refs/heads | while read -r b chemin; do
		if branche_protegee "$b" || [ "$b" = "$courante" ]; then continue; fi
		if [ -n "$chemin" ]; then
			echo "controles : $b est intégrée mais ouverte dans $chemin : git worktree remove '$chemin' quand elle ne sert plus."
		else
			git branch -q -d "$b" && echo "controles : branche $b supprimée."
		fi
	done
	git for-each-ref --merged HEAD --format='%(refname:short)' refs/remotes/origin | while read -r b; do
		case "$b" in origin | origin/HEAD | origin/main | origin/develop) continue ;; esac
		echo "controles : branche distante intégrée : git push origin --delete ${b#origin/}"
	done
}

branche_protegee() {
	local b
	for b in $PROTEGEES; do [ "$1" = "$b" ] && return 0; done
	return 1
}

case "${1:-}" in
	complet) complet ;;
	lot) lot ;;
	leger) leger ;;
	integration) integration ;;
	verifier) verifier "${2:-}" "${3:-complet}" ;;
	exiger)
		# Appelé par pre-merge-commit : seulement une fusion dans develop ou main.
		courante=$(git rev-parse --abbrev-ref HEAD)
		branche_protegee "$courante" || exit 0
		niveau=$(niveau_pour "$courante")
		if verifier "" "$niveau"; then
			echo "controles : cet arbre a déjà passé le contrôle ($niveau)."
		else
			echo "controles : fusion dans $courante, contrôle $niveau…"
			"$niveau"
		fi
		;;
	marquer) marquer "${2:-complet}" ;;
	merger)
		branche=${2:?usage : controles.sh merger <branche>}
		courante=$(git rev-parse --abbrev-ref HEAD)
		branche_protegee "$courante" || { echo "controles : on ne fusionne que dans develop ou main (branche courante : $courante)." >&2; exit 1; }
		[ -z "$(git status --porcelain --untracked-files=no)" ] || { echo "controles : arbre de travail non propre, committer d'abord." >&2; exit 1; }
		if [ "${FORCER:-}" = 1 ] && [ -z "${RAISON:-}" ]; then echo "controles : FORCER=1 exige RAISON=\"…\"." >&2; exit 1; fi
		git rev-parse --verify -q "refs/heads/$branche" > /dev/null || { echo "controles : branche locale inconnue : $branche." >&2; exit 1; }
		niveau=$(niveau_pour "$courante")
		ailleurs="controles : $branche est ouverte dans un autre worktree, le retirer d'abord (git worktree remove)."
		if rebasable "$branche"; then
			git switch -q "$branche" || { echo "$ailleurs" >&2; exit 1; }
			git rebase -q "$courante" || { git rebase --abort; git switch -q "$courante"; echo "controles : conflit au rebase : \`git switch $branche && git rebase $courante\`, résoudre, puis relancer." >&2; exit 1; }
			git switch -q "$courante"
		fi
		if git merge-base --is-ancestor "$courante" "$branche"; then
			# Avance rapide : on contrôle la branche AVANT d'avancer (--no-commit n'arrête pas une avance rapide).
			if [ "${FORCER:-}" != 1 ]; then
				git switch -q "$branche" || { echo "$ailleurs" >&2; exit 1; }
				if ! verifier "" "$niveau"; then
					echo "controles : contrôle $niveau sur $branche (en cas d'échec, on reste sur cette branche)…"
					"$niveau"
				fi
				git switch -q "$courante"
			fi
			git merge -q --ff-only "$branche"
		else
			# Branche protégée ou déjà poussée, et divergente : fusion, son historique ne se réécrit pas.
			git merge --no-ff --no-commit "$branche" || { echo "controles : conflit, le résoudre puis relancer \`git commit\`." >&2; exit 1; }
			if [ "${FORCER:-}" != 1 ]; then "$niveau"; fi
			git commit --no-edit
		fi
		if [ "${FORCER:-}" = 1 ]; then
			printf '%s\tmerger %s -> %s\t%s\n' "$(date '+%F %H:%M')" "$branche" "$courante" "$RAISON" >> "$(git rev-parse --git-common-dir)/derogations.log"
			echo "controles : fusion SANS contrôle (FORCER=1), journalisée."
		fi
		echo "controles : $branche intégrée dans $courante, rien n'est poussé."
		nettoyer
		;;
	nettoyer) nettoyer ;;
	*) echo "usage : controles.sh complet|integration|lot|leger|verifier|exiger|marquer|merger <branche>|nettoyer" >&2; exit 2 ;;
esac
