# Makefile standard du stack de l'agence : des raccourcis, pas de logique.
# Chaque cible est une ligne de `docker compose` ou un script d'outils/ ; ce qui compte
# se lit dans le script. Le fichier compose actif vient de COMPOSE_FILE (.env racine).
#
# Ajouter ici les cibles propres au projet (graines de données, build du front…).
.DEFAULT_GOAL := help
.PHONY: help up down logs shell console test test-only stan lint front ci check test-ui test-ui-cible controle-leger avant-merge merger avant-pr hooks sauvegarde audit-securite audit-seo audit-rgaa audit-portee audit-intrusion test-charge

help: ## Liste les cibles
	@grep -E '^[a-z-]+:.*## ' $(MAKEFILE_LIST) | sed -E 's/:.*## /\t/' | sort

up: ## Démarre le stack et attend qu'il soit sain
	docker compose up -d --wait

down: ## Arrête le stack. Jamais --volumes : la base y vit
	docker compose down

logs: ## Journaux du conteneur php
	docker compose logs -f --tail=100 php

shell: ## Shell dans le conteneur php
	docker compose exec php sh

console: ## Console Symfony : make console ARGS="debug:router"
	docker compose exec php php bin/console $(ARGS)

test: ## Tests PHPUnit
	docker compose exec php vendor/bin/phpunit

test-only: ## Tests concernes : make test-only T=tests/Controller/CashTest.php ou F=NomDuTest
	docker compose exec php vendor/bin/phpunit $(if $(F),--filter '$(F)') $(T)

stan: ## Analyse statique (PHPStan n'est pas installe dans ce projet : sans effet)
	@if docker compose exec -T php test -x vendor/bin/phpstan; then docker compose exec php vendor/bin/phpstan analyse --no-progress; else echo "PHPStan absent : porte ignoree."; fi

lint: ## Lints de configuration, du conteneur et des gabarits
	docker compose exec php php bin/console lint:yaml config --parse-tags
	docker compose exec php php bin/console lint:container
	docker compose exec php php bin/console lint:twig templates

front: ## Compile le front en developpement, depuis l'hote (jamais dans le conteneur, jamais `npm run build`)
	cd app && npm run dev

ci: ## Rejoue les portes de la CI, environnement vierge
	outils/ci-local.sh

check: ci ## Tout ce que la CI vérifie (le hook pre-push ne le lance que sur RUN_CHECKS=1)

# Parcours d'interface (Playwright, image officielle, aucun Node sur le poste) : le stack doit tourner.
test-ui: ## Tous les parcours d'interface
	outils/e2e.sh

test-ui-cible: ## En développement : @smoke + les parcours modifiés depuis la branche de base
	outils/e2e.sh --cible

controle-leger: lint stan ## Contrôle léger du push (style, analyse) ; à surcharger si le projet a mieux

# Niveaux de contrôle (rules/tests.md) : branche de travail = ciblé ; fusion dans develop/main = complet
# (ceci, Playwright compris) ; push = léger, sauté si le contenu vient de passer le complet.
avant-merge: check test-ui ## Avant de fusionner dans develop/main : tout, puis empreinte lue par le hook pre-push
	outils/controles.sh marquer complet

merger: ## Fusionne BRANCHE=<branche> dans develop/main, contrôle complet avant le commit de fusion
	outils/controles.sh merger $(BRANCHE)

avant-pr: check ## Avant d'ouvrir une PR : contrôle de la CI, puis @smoke
	outils/e2e.sh --smoke

hooks: ## Active les hooks pre-push et pre-merge-commit (une fois par clone)
	git config core.hooksPath .githooks

sauvegarde: ## Sauvegarde la base de développement, restaurée pour preuve
	outils/sauvegarde-locale.sh

# --- Audits : à la demande, jamais au push. Détail : .claude/references/commandes.md ---------
# URL est l'adresse du site à auditer ; ARGS ses options (voir le --help du script).
URL_REQUISE = $(if $(URL),,$(error URL=https://... requis))

audit-securite: ## Audit de sécurité du code : make audit-securite [ARGS="--env dev"]
	.claude/scripts/audit-securite.sh $(ARGS)

audit-seo: ## Audit SEO : make audit-seo URL=https://... [ARGS="--non-indexable"]
	$(URL_REQUISE)
	.claude/scripts/audit-seo.sh $(ARGS) $(URL)

audit-rgaa: ## Accessibilité automatisable : make audit-rgaa URL=https://... [ARGS="--sitemap"]
	$(URL_REQUISE)
	.claude/scripts/audit-rgaa.sh $(ARGS) $(URL)

audit-portee: ## Portée des audits actifs : make audit-portee ARGS="--init"
	.claude/scripts/audit-portee.sh $(ARGS)

audit-intrusion: ## Intrusion (hôte déclaré) : make audit-intrusion URL=https://... [ARGS="--zap"]
	$(URL_REQUISE)
	.claude/scripts/audit-intrusion.sh $(ARGS) $(URL)

test-charge: ## Montée en charge (hôte déclaré) : make test-charge URL=https://... [ARGS="--profil palier --vu 50"]
	$(URL_REQUISE)
	.claude/scripts/test-charge.sh $(ARGS) $(URL)
