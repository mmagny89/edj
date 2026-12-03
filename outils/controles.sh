#!/usr/bin/env bash
# controles.sh — niveaux de contrôle avant de fusionner et de pousser (rules/tests.md).
#
#   outils/controles.sh complet            contrôle complet (make avant-merge, sinon ci-local + e2e), puis empreinte
#   outils/controles.sh leger              contrôle léger du push (make controle-leger, sinon ci-local)
#   outils/controles.sh verifier [arbre]   code 0 si cet arbre (HEAD par défaut) a déjà passé le contrôle complet
#   outils/controles.sh exiger             verifier, sinon complet : utilisé par le hook pre-merge-commit
#   outils/controles.sh marquer complet    écrit l'empreinte de l'arbre courant (appelé par `make avant-merge`)
#   outils/controles.sh merger <branche>   fusionne <branche> dans develop ou main, contrôle complet AVANT le commit de fusion
#
# L'empreinte est le hash de l'ARBRE (le contenu du commit, pas son historique), écrit dans .git/ : elle ne
# se partage pas et ne prouve rien à un tiers. Elle sert à ne pas rejouer au push ce qui vient de passer
# juste avant la fusion. Le filet côté serveur reste la CI.
# Un fast-forward ou un squash ne déclenche pas le hook pre-merge-commit : passer par `merger`.
set -euo pipefail
cd "$(dirname "$0")/.."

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
	local arbre=${1:-$(arbre_courant)}
	[ -f "$estampille" ] && grep -q "^$arbre complet " "$estampille"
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

leger() {
	if cible_make controle-leger; then
		make controle-leger
	elif [ -x outils/ci-local.sh ]; then
		outils/ci-local.sh
	else
		echo "controles : rien à rejouer (ni controle-leger ni outils/ci-local.sh)."
	fi
}

branche_protegee() {
	local b
	for b in $PROTEGEES; do [ "$1" = "$b" ] && return 0; done
	return 1
}

case "${1:-}" in
	complet) complet ;;
	leger) leger ;;
	verifier) verifier "${2:-}" ;;
	exiger)
		# Appelé par pre-merge-commit : seulement une fusion dans develop ou main.
		courante=$(git rev-parse --abbrev-ref HEAD)
		branche_protegee "$courante" || exit 0
		if verifier; then
			echo "controles : cet arbre a déjà passé le contrôle complet."
		else
			echo "controles : fusion dans $courante, contrôle complet (Playwright compris)…"
			complet
		fi
		;;
	marquer) marquer "${2:-complet}" ;;
	merger)
		branche=${2:?usage : controles.sh merger <branche>}
		courante=$(git rev-parse --abbrev-ref HEAD)
		branche_protegee "$courante" || { echo "controles : on ne fusionne que dans develop ou main (branche courante : $courante)." >&2; exit 1; }
		[ -z "$(git status --porcelain --untracked-files=no)" ] || { echo "controles : arbre de travail non propre, committer d'abord." >&2; exit 1; }
		git merge --no-ff --no-commit "$branche" || { echo "controles : conflit, le résoudre puis relancer \`git commit\` (le hook fera le contrôle)." >&2; exit 1; }
		complet
		git commit --no-edit
		echo "controles : fusion de $branche dans $courante faite, rien n'est poussé."
		;;
	*) echo "usage : controles.sh complet|leger|verifier|exiger|marquer|merger <branche>" >&2; exit 2 ;;
esac
