# edj — site de l'association Envie de Jouer

Depot **public** (AGPL-3.0). Rien de ce qui est committe ne doit contenir de
secret, d'adresse personnelle d'adherent ni de donnee reelle.

## Stack

Symfony 8 (PHP 8.5) sur FrankenPHP en mode worker, PostgreSQL 18, Webpack
Encore + Tailwind 4, Turbo/Stimulus. Tout le code applicatif vit dans `app/` ;
la racine ne porte que l'infrastructure.

## Commandes

Toujours par la cle de service nue, jamais par le `container_name` :

- Demarrer : `docker compose up -d --wait`
- Console : `docker compose exec php php bin/console <...>`
- Tests : `docker compose exec php vendor/bin/phpunit`
- Lints (ceux de la CI) : `php bin/console lint:yaml config --parse-tags`,
  `lint:container`, `lint:twig templates`, `composer audit --locked`
- Front : `cd app && npm run watch` — **depuis l'hote, jamais depuis le
  conteneur** (binaire natif lightningcss propre a la plateforme)
- Raccourcis : `make help`. Tests cibles : `make test-only T=<fichier>` ou `F=<filtre>` ; parcours
  d'interface (Playwright dans l'image officielle, aucun Node requis) : `make test-ui` (tous) ou
  `outils/e2e.sh --smoke` ; avant de fusionner : `make avant-merge`. Le rouge de marque ne passe pas
  le contraste AA (3,15) : `color-contrast` est exclu du smoke, voir `e2e/tests/smoke.spec.ts`.
- Controles avant de rendre la main : `.claude/scripts/check-stack.sh` et
  `.claude/scripts/check-gouvernance.sh`

En developpement, `npm run build` (mode production) casse l'affichage tant que
`cache:clear` n'a pas ete joue : utiliser `npm run dev` ou `npm run watch`.

## Conventions

- Infrastructure Docker : `.claude/rules/stack-conventions.md` fait autorite,
  y compris contre toute skill. Ne pas la reformuler ici.
- Code PHP/Twig : skill `symfony-coding-standards`. Tests : skill
  `phpunit-testing-standards`. Gabarits : skill `tailwind-css-standards`.
  Commits et branches : skill `git-commit-conventions` — **jamais de
  co-auteur ni de mention d'outil dans un commit de ce depot**.
- Workflows CI/CD : skill `ci-pipeline-standards`.
- Le projet est redige **sans accent dans les commentaires de code, les
  messages de commit et les fichiers d'infrastructure** ; les gabarits Twig
  visibles du public, eux, sont en francais accentue correct.

## Architecture

- Deux conteneurs applicatifs partagent la meme image : `php` (le site) et
  `worker` (consommateur Messenger). Les courriels passent par le transport
  `async` et les taches recurrentes par `App\Schedule` : sans le worker, rien
  ne part et aucune tache ne tourne — et aucune erreur ne le signale.
- Un adherent (`App\Entity\Member`) est une personne, un bulletin
  (`MembershipApplication`) un acte d'adhesion : le numero `EDJ-0001` vit sur
  le premier et survit aux readhesions. Le rapprochement passe par
  `MemberDirectory`, le rang par la sequence PostgreSQL `member_number_seq`
  (exclue de Doctrine par `schema_filter` dans `doctrine.yaml`).
- Un seul parcours « Modifier ou renouveler » (`/adhesion/modification`) : `findInSeason` decide. Adhesion de la
  saison : `member_edit` (modification de la fiche, passage consommateur -> annuel par `recordFormulaChange`,
  `clearGuardianUnlessMinor()`) ; sinon renouvellement. L'enregistrement **redirige** vers une page de
  confirmation (Turbo n'affiche pas un 200 a un POST), et les boutons d'envoi portent `data-turbo-submits-with`.
- Pointage : rattache a l'evenement du calendrier du jour (`EventAttendance::$event`) quand il y en a un ; sinon date
  libre (event nul, libelle « Seance »). Contributeur : consommateurs seuls, jamais dans l'avenir ; super-administrateur :
  tout adherent, toute date, gratuit ou paye quelle que soit la formule. Un passage non paye est gratuit, jamais a relancer.
- `amountDue()` est net des seances payees jusqu'au passage consommateur -> annuel (`baseAmountDue` moins
  `consumerCredit`), lu dans l'historique : ecrire `recordFormulaChange` avant de lire le montant. Calcul a la
  volee, y compris apres validation.
- `cashedOn` (bulletin et pointage) est la date de depot ou de paiement, saisie par `app_accounting_cashing`.
- Courriels aux adherents : le corps est du HTML nettoye par `MailingTemplate::normalize`
  (symfony/html-sanitizer) avant tout affichage, stockage ou envoi ; un texte sans balise reste accepte.
  Gabarit `emails/mailing.html.twig` (logo joint en `cid:logo`) : le style est en ligne et en tableaux.
- Production : `deployer.sh` ajoute `compose.redirection.yml` (si `ANCIEN_DOMAINE`) et `compose.www.yml`
  (si `REDIRIGER_WWW=1`, `www.` vers le domaine nu en 301). Domaine definitif : `enviedejouer89.fr`, sans `www`.
- L'espace adherent (`/adhesion/ma-fiche`) est en lecture seule et n'a ni compte ni mot de passe : un
  lien signe par `UriSigner`, expirant en trente minutes, part a l'adresse du
  bulletin. Toute reponse a une demande est identique, numero connu ou non.
- La carte d'adherent est un PDF produit par Dompdf, qui exige `ext-gd` dans
  l'image. Son gabarit (`templates/pdf/`) n'accepte ni flex, ni grid, ni
  positionnement absolu : flux normal et tableaux seulement.
- `RUN_MIGRATIONS` vaut 1 en dev et recette, 0 en production, ou la migration
  est une etape explicite du deploiement.
- Les conteneurs, reseaux et volumes portent le suffixe `${ENV}` :
  `edj-dev-php`, `edj-prod-database-data`. Recette et production peuvent ainsi
  cohabiter sur un meme hote sans partager de volume.
- Le deploiement vit sur le serveur : `outils/deployer.sh`, versionne, appele
  par une forced command SSH. Le workflow n'envoie aucune commande — l'argument
  est fixe par `authorized_keys`. Le serveur porte le clone, construit l'image
  et garde `.env.prod.local` ; aucune valeur applicative n'est un secret GitHub.
- Le site est installable comme application (`public/manifest.webmanifest`, `public/icons/`, `public/sw.js`,
  `app/assets/pwa.js` charge par `site.js` et `app.js`) : **sans cache hors ligne** ni notification, le service
  worker ne repond a aucune requete. Les icones sont generees depuis la mascotte (fond `#a8b7df`, celui de
  `theme_color`) ; si la mascotte change, les regenerer et garder `InstallableAppTest` vert. En
  developpement, le certificat auto-signe empeche l'enregistrement du service worker : seule la production
  (certificat reel) l'enregistre.
- Une etiquette `v*` publie une release GitHub dont le corps est la section
  correspondante de `CHANGELOG.md` (`release.yml`). Completer la section
  « Non publie » fait partie d'un changement visible de l'utilisateur.

## Pieges connus

- Fuseaux : PHP et la base restent en UTC ; Twig affiche a Paris. Cote PHP, « aujourd'hui » est `Day::today()`,
  jamais `new \DateTimeImmutable('today')`, un instant formate passe par `Day::local()`, et une requete sur une date
  de depot utilise `seasonInstantBounds` (`seasonBounds` pour les colonnes `date`).

- Une variable injectee par `compose.yml` (`DATABASE_URL`, `APP_ENV`,
  `MAILER_DSN`, `SYMFONY_TRUSTED_PROXIES`) ne doit jamais etre redefinie dans
  `app/.env` : la valeur concurrente est masquee en conteneur et reprend la
  main hors conteneur, sur une valeur fausse. Elle doit en revanche exister
  dans `app/.env.test` et dans le `env:` du workflow, qui ne passent pas par
  Compose — sinon la compilation du conteneur echoue sur « Environment
  variable not found » dans tous les jobs.
- Derriere Traefik, un conteneur `healthy` ne prouve rien : la verification se
  fait de l'exterieur (`curl -sI https://edj.mmagny.fr/`).
- `POSTGRES_PASSWORD` n'est lu qu'a la premiere initialisation du cluster ; le
  changer ensuite ne change pas le mot de passe de la base existante.
- Aucun transport de courriel reel n'est configure a ce jour : `null://null` en
  production, Mailpit en developpement (http://127.0.0.1:8025).
