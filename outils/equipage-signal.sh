#!/usr/bin/env bash
# equipage-signal.sh — un script annonce son début ou sa fin au pont (vue privée de l'équipage).
#
#   equipage-signal.sh debut|fin <genre> <identifiant> [echec]
#
# Le hook Claude Code ne voit que la commande tapée (`make avant-merge`), pas les scripts que make lance.
# Ceux-ci s'annoncent donc eux-mêmes, dans le même journal et au même format que le hook
# (equipage-evenement.py) : ~/.claude/equipage/evenements.jsonl, ou EQUIPAGE_JOURNAL (tests).
# Genres utiles : « test » (poste Sciences) et « outil » (poste du script, lu dans equipage.json).
# Ne journalise que le genre, l'identifiant et le nom du projet : jamais d'argument ni de sortie.
# Silencieux, code de sortie toujours 0 : un journal en panne ne doit jamais gêner un contrôle.
# bash 3.2, bibliothèque standard seulement.
set -u

type=${1:-}
genre=${2:-}
ident=${3:-}
statut=${4:-}
case "$type" in debut | fin) ;; *) exit 0 ;; esac
case "$genre" in test | outil) ;; *) exit 0 ;; esac

# Même jeu de caractères et même longueur que nettoyer() côté hook.
ident=$(printf '%s' "$ident" | tr -cd 'A-Za-z0-9_.:-' | cut -c1-80)
[ -n "$ident" ] || exit 0

journal=${EQUIPAGE_JOURNAL:-$HOME/.claude/equipage/evenements.jsonl}
projet=$(basename "$(git rev-parse --show-toplevel 2> /dev/null || pwd)" | tr -cd 'A-Za-z0-9_.:-' | cut -c1-80)
[ -n "$projet" ] || projet=inconnu
ts=$(date -u +%Y-%m-%dT%H:%M:%SZ)
extra=''
[ "$type" = fin ] && [ "$statut" = echec ] && extra=',"statut":"echec"'

mkdir -p "$(dirname "$journal")" 2> /dev/null || exit 0
(umask 077 && printf '{"ts":"%s","type":"%s","genre":"%s","id":"%s","projet":"%s","session":"script"%s}\n' \
	"$ts" "$type" "$genre" "$ident" "$projet" "$extra" >> "$journal") 2> /dev/null
exit 0
