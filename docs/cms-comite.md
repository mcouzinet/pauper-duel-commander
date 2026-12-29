# CMS du comité : décision d'architecture

Statut : proposé (décembre 2026). Branche `feat/cms-comite`.

## 1. Le besoin

Le comité PDC change et doit pouvoir éditer le site sans passer par le
mainteneur : tournois (annonce, puis top 8, classement, `metaList`), decklists,
ban list et annonces (`banlist-history`, fr/en/it), textes du site (règles).

Décisions du mainteneur, non rediscutées ici :

1. Les membres du comité ont un compte GitHub : un CMS git sur `/admin` édite
   les JSON de `site/content/`.
2. Publication directe : enregistrer met en ligne, sans relecture humaine.
3. Périmètre v1 : tournois, decklists, ban list + annonces, textes du site.

Contraintes relevées dans le dépôt (vérifiées le 13 décembre 2026) :

- Ruleset « Protect main » (id 20946522) : PR obligatoire, check requis
  « build & test », **aucun bypass**, `required_approving_review_count: 0`,
  `strict_required_status_checks_policy: false`. Un commit direct sur `main`
  est refusé, y compris pour le CMS.
- Dépôt public, `allow_auto_merge: true`, merge, squash et rebase autorisés,
  `delete_branch_on_merge: false`.
- Dokploy reconstruit l'image à chaque push sur `main` (son application GitHub,
  indépendante de GitHub Actions).
- Secret de dépôt `DOKPLOY_DEPLOY_URL` au niveau du dépôt (pas d'environnement).

## 2. Choix du CMS : Sveltia CMS

Les deux candidats lisent la même `config.yml` (Sveltia est une réécriture
compatible de Netlify/Decap CMS) et éditent des fichiers JSON dans le dépôt via
l'API GitHub. Ce qui les départage, d'après leur documentation officielle :

| Critère | Sveltia CMS | Decap CMS |
|---|---|---|
| Maturité | sorti de bêta, publication fréquente | 3.x, maintenu, rythme de publication irrégulier |
| Authentification GitHub | GitHub App (jetons utilisateur de 8 h, rafraîchis) ou OAuth App ; connexion par jeton personnel en secours | OAuth App (portée `repo` ou `public_repo`), ou Decap Turbo (SaaS tiers) |
| Rafraîchissement du jeton | oui (POST sur l'endpoint d'auth) | non |
| Publication par PR | modes `preview` et `editorial_workflow` : une branche et une PR par entrée ; au Publish, si des checks requis tournent, **active l'auto-merge GitHub** et attend | editorial workflow (PR par entrée), merge direct par l'API, sans gestion des checks requis |
| Branche protégée | documenté : le flux par PR continue de marcher | non documenté |
| i18n | natif, plusieurs structures de fichiers | présent, plus limité |
| Embarquement | `dist/` du paquet npm `@sveltia/cms` : `sveltia-cms.js` (2,6 Mo) et 60 morceaux chargés à la demande dans `chunks/` | bundle plus lourd |

**Décision : Sveltia CMS.** Trois raisons décisives :

1. Il sait qu'une branche protégée existe : son mode PR passe par l'auto-merge
   quand des checks requis tournent, exactement notre ruleset.
2. Il fonctionne avec une **GitHub App** : jetons limités au seul dépôt où l'App
   est installée, expirant en 8 h. Une OAuth App donnerait au navigateur du
   membre un jeton `public_repo` valable sur tous ses dépôts publics, sans
   expiration.
3. Un JS que l'on sert nous-mêmes (cf. 3.4). **Pas tout à fait sans CDN** :
   vérifié dans `@sveltia/cms@5.7.5`, l'interface télécharge ses traductions
   (`unpkg.com/@sveltia/cms@<version>/locales/fr.json`) et ses polices
   (`cdn.jsdelivr.net/fontsource/...`) à l'exécution, et retombe sur unpkg pour
   un morceau de `chunks/` introuvable à côté du script. Cela ne touche que
   `/admin` (les membres), pas les pages publiques. Accepté en v1 ; à durcir
   par une CSP sur `/admin` si on veut l'interdire (cf. 9).

Risque accepté : projet porté par un petit nombre de mainteneurs. La sortie
reste du JSON dans git : changer de CMS plus tard ne touche pas au contenu.

## 3. Circuit de publication

```
membre du comité
  │  /admin  (Sveltia, mode preview, jeton GitHub App)
  ▼
Enregistrer  ──►  branche cms/<collection>/<slug> + PR brouillon (créées par Sveltia)
                    │
                    ▼
            cms-auto-merge.yml  (pull_request sur cms/**)
              1. tous les fichiers modifiés sont sous site/content/ ?  sinon : stop, relecture humaine
              2. étiquette « cms », PR marquée prête, auto-merge squash activé
                    │
                    ▼
            ci.yml « build & test » (requis)
              build, astro check, PHPUnit, liens internes
              + validation des decklists modifiées (réseau Scryfall)
              + audit des généraux si des tournois ont changé
                    │
          vert ─────┴───── rouge
            │                 │
            ▼                 ▼
   GitHub merge seul     PR reste ouverte, auto-merge armé ;
   (squash sur main)     commentaire en français sur la PR,
            │            mail GitHub à l'auteur, l'entrée reste
            ▼            dans « Brouillons » du CMS. Corriger et
   Dokploy reconstruit   réenregistrer relance la CI.
   et remplace le conteneur (1 à 2 min)
```

### 3.1 Côté CMS

- `publish_mode: preview` (un seul état, Brouillon) plutôt que
  `editorial_workflow` (trois états de relecture qui n'ont pas de sens ici).
  Sveltia crée une branche `cms/<collection>/<slug>` et une PR brouillon
  (étiquette `sveltia-cms/draft`) à l'enregistrement, et ajoute des commits à la
  même branche aux enregistrements suivants.
- `allow_incomplete_drafts: false` (forme objet de `publish_mode`) : la doc de
  Sveltia indique qu'un brouillon peut être enregistré avec des champs requis
  vides. Ici enregistrer publie : il faut que l'éditeur refuse l'enregistrement
  incomplet, la CI n'étant que le dernier filet.
- Le nom de branche est **déterministe** (une branche par entrée). Une branche
  `cms/...` laissée après un merge entre en collision avec la prochaine
  modification de la même entrée. « Automatically delete head branches » est
  donc un **prérequis** (cf. 10), pas du rangement ; à défaut,
  `cms-auto-merge.yml` doit supprimer la branche après le merge.
- `squash_merges: true` dans `backend`, pour garder l'historique de `main` en
  squash comme aujourd'hui.
- Le bouton « Publier » de Sveltia reste disponible et fait la même chose
  (prête + auto-merge). Le workflow ci-dessous le rend inutile : **enregistrer
  suffit**, c'est la décision 2. La doc membre le dit en une phrase.
- Messages de commit en français (`backend.commit_messages`), par exemple
  `Contenu : {{collection}} « {{slug}} »`.

### 3.2 `.github/workflows/cms-auto-merge.yml`

Déclencheur : `pull_request` (`opened`, `synchronize`, `reopened`) sur `main`,
filtré sur `startsWith(github.head_ref, 'cms/')` et
`github.event.pull_request.head.repo.full_name == github.repository`.
Permissions : `contents: write`, `pull-requests: write`, rien d'autre.

1. Liste des fichiers modifiés (`gh pr diff --name-only`). Si un seul est hors
   de `site/content/` : commentaire « modification hors contenu, relecture du
   mainteneur nécessaire » **et `gh pr merge --disable-auto`**. Désarmer est
   indispensable : l'auto-merge armé au premier commit (contenu seul) reste
   armé quand un commit suivant ajoute du code, GitHub ne le retire pas pour un
   auteur qui a le droit Write. Garde-fou contre une erreur (une branche
   `cms/...` poussée à la main avec du code), **pas une barrière de sécurité** :
   sur `pull_request`, le workflow exécuté est celui de la branche de la PR, et
   un membre Write peut de toute façon merger une PR verte (cf. 9).
2. `gh pr edit --add-label cms`, `gh pr ready`, `gh pr merge --auto --squash`.
   (`gh pr ready` avec `GITHUB_TOKEN` : à vérifier au premier essai.)

Une vingtaine de lignes, aucun secret ajouté (`GITHUB_TOKEN`).

Implémenté (T6) : déclenché aussi sur `converted_to_draft` (repasser une PR en
brouillon désarme l'auto-merge, le workflow le réarme), fichiers lus par l'API
(`pulls/<n>/files`, anciens noms des renommages compris), un commentaire par
commit hors contenu et un par état de branche en conflit (marqueur caché), pas
un par exécution.

**`ci.yml` doit exclure `cms/**` de son déclencheur `push`** (`branches-ignore:
[main, 'cms/**']`). Sveltia pousse la branche avant d'ouvrir la PR : sans
exclusion, deux exécutions publient un check « build & test » sur le même
commit, l'une sur `push` (sans contexte de PR, donc sans base pour lister les
decklists modifiées), l'autre sur `pull_request`. GitHub retient l'une des deux
pour le check requis ; si c'est la verte de `push`, une decklist illégale
passerait. Une seule exécution par commit, sur `pull_request`, lève
l'ambiguïté. À défaut, la validation (7) doit calculer sa base (`origin/main`)
de la même façon sur les deux événements.

Conséquence connue : un merge effectué par l'auto-merge armé avec
`GITHUB_TOKEN` ne déclenche pas d'autre workflow (règle GitHub). Dokploy n'est
pas concerné (il écoute son application GitHub, pas Actions) : **le site se met
bien à jour**. En revanche le contrôle post-déploiement de `deploy.yml` ne
tourne pas après une publication du CMS ; il tourne au rebuild hebdomadaire.
Voir points ouverts (jeton d'une GitHub App dédiée si on le veut).

### 3.3 Quand la CI échoue

- La PR reste ouverte, l'auto-merge reste armé : la prochaine correction verte
  publie seule.
- `ci.yml` gagne une dernière étape `if: failure() && startsWith(github.head_ref, 'cms/')`
  qui commente la PR en français : quelle étape a échoué, lien vers le résumé
  du job. Les scripts de contrôle écrivent leurs erreurs dans
  `$GITHUB_STEP_SUMMARY`, en français, nommant le fichier et la carte.
  (`ci.yml` a alors besoin de `pull-requests: write`.)
- GitHub prévient l'auteur de la PR (le membre, puisque la PR est créée avec son
  jeton) par mail et notification.
- Dans le CMS, l'entrée reste dans « Brouillons » avec le lien vers sa PR.
  Le membre corrige l'entrée et réenregistre : nouveau commit sur la même
  branche, la CI repart.
- Scryfall injoignable : la validation échoue, donc rien n'est publié
  (fail-closed, même logique que la ban list). « Re-run » dans l'onglet Checks.
- Si un merge de PR est en conflit, GitHub ne lance **aucune** exécution
  `pull_request` : pas de check rouge, donc pas de commentaire. La PR attend
  sans rien dire. Voir 3.5.

### 3.5 Deux membres qui éditent en même temps

- **Même entrée** (même tournoi, ou la ban list, fichier unique) : les deux
  éditions visent la même branche `cms/<collection>/<slug>` tant que la
  première n'est pas mergée (comportement exact de Sveltia dans ce cas : à
  vérifier au premier essai) ; après, la seconde part de `main` à jour. Le
  risque est une branche ouverte depuis longtemps sur un fichier modifié
  ailleurs entre-temps : conflit, PR bloquée sans message (cf. 3.3). Parade :
  `cms-auto-merge.yml` tourne aussi sur `schedule` (quotidien) et commente
  toute PR `cms/...` dont `mergeable` vaut `CONFLICTING` ; résolution par le
  mainteneur, ou abandon du brouillon et nouvelle saisie.
- **Entrées différentes** : `strict_required_status_checks_policy: false`,
  donc chaque PR est testée contre `main` tel qu'il était à son dernier
  commit, et n'est pas retestée quand `main` avance. Deux PR vertes séparément
  peuvent casser ensemble (une decklist supprimée par l'une, liée par le
  tournoi de l'autre). Conséquence : le build Dokploy de `main` échoue (le
  conteneur précédent reste en ligne) et la CI de toutes les PR suivantes est
  rouge jusqu'à correction. Risque accepté (rare, visible, sans contenu illégal
  publié) ; « Require branches to be up to date » le supprimerait mais
  obligerait à mettre chaque branche à jour à la main, l'auto-merge ne le fait
  pas.
- **Ordre decklist puis tournoi** : le widget de relation ne propose que les
  decklists déjà sur `main`. Le membre attend le merge de ses decklists, recharge
  `/admin`, puis renseigne le top 8.

### 3.4 `/admin`

- `site/public/admin/index.html` : `<meta name="robots" content="noindex, nofollow">`,
  charge `sveltia-cms.js` servi depuis `/admin/`.
- Le JS vient du paquet npm `@sveltia/cms` (devDependency, version figée dans le
  lockfile), copié dans `public/admin/` par un script `prebuild` (comme
  `copy-banlist.mjs`) et ignoré par git. Copier `sveltia-cms.js` **et le
  dossier `chunks/`** (le script les cherche à côté de lui avant unpkg), sans
  les `.map` (32 Mo inutiles dans l'image). Mise à jour = montée de version
  npm, en PR, testée par la CI.
- `site/public/admin/config.yml` : la configuration (cf. 5).
- `site/public/admin/.htaccess` : `Header set X-Robots-Tag "noindex, nofollow"`
  et `Cache-Control: no-cache` (la config doit être relue après un déploiement).
- `robots.txt` : **pas** de `Disallow: /admin/`. Un robot qui n'a pas le droit
  d'explorer la page ne lit ni la balise ni l'en-tête `noindex`, et l'URL peut
  alors être indexée sans contenu si un lien externe la cite. Le `noindex`
  (balise et `X-Robots-Tag`) suffit.
- Sitemap : `@astrojs/sitemap` ne liste que les pages Astro ; `public/admin/`
  n'en est pas une. Rien à faire, à vérifier dans `dist/sitemap-0.xml`.
- Le site reste 100 % statique : `/admin` est un fichier HTML et un JS ; tout
  le travail se fait dans le navigateur contre l'API GitHub.
- Développement local : Sveltia sait travailler sur le dépôt local (« Work with
  Local Repository », API File System Access de Chrome), sans OAuth.

## 4. Service d'authentification

### Décision : GitHub App + un endpoint PHP sur le site, `api/cms-auth.php`

Le CMS ne peut pas échanger un code OAuth contre un jeton dans le navigateur : il
faut le secret client. GitHub n'offre pas de PKCE côté client (Sveltia le note
« non implémenté »). Il faut donc un petit service.

Options pesées :

| Option | Pour | Contre |
|---|---|---|
| Worker Cloudflare `sveltia-cms-auth` (officiel) | prêt à l'emploi | un compte et une infra hors du VPS, à surveiller ailleurs |
| Service séparé sur Dokploy | isolé du site | un conteneur, un domaine, un certificat et une mise à jour de plus pour ~200 lignes |
| **`api/cms-auth.php`** | même image, même Apache, mêmes secrets Dokploy (`pdc_secret()`), même origine que `/admin` (pas de CORS au rafraîchissement) | élargit la surface PHP d'un point d'entrée ; invariant à mettre à jour |

Retenu : `api/cms-auth.php`, portage en PHP du protocole de `sveltia-cms-auth`
(source lue : `src/index.js`, ~500 lignes dont l'essentiel est de la
documentation et de la gestion de portées OAuth inutile avec une GitHub App).

Configuration Sveltia :

```yaml
backend:
  name: github
  repo: mcouzinet/pauper-duel-commander
  branch: main
  base_url: https://pauperduelcommander.fr
  auth_endpoint: api/cms-auth.php
  squash_merges: true
```

Comportement de l'endpoint (un seul fichier, trois cas) :

- `GET` sans `code` : vérifie `site_id`/origine contre l'allow-list, génère un
  `state` aléatoire (32 hexa), le pose en cookie `HttpOnly; Secure; SameSite=Lax;
  Max-Age=600; Path=/api/`, redirige vers
  `https://github.com/login/oauth/authorize?client_id=…&state=…`.
- `GET` avec `code` et `state` (URL de rappel de la GitHub App) : compare
  `state` au cookie (sinon 400), échange le code contre `access_token` +
  `refresh_token`, renvoie la page HTML qui fait la poignée de main
  `authorizing:github` puis `postMessage("authorization:github:success:{…}")`
  **à la seule origine autorisée** (jamais `*` pour le message qui porte le
  jeton), en-têtes `Cache-Control: no-store`, cookie effacé.
- `POST` (corps **JSON** `{"grant_type":"refresh_token","refresh_token":"…"}`,
  pas un formulaire ; c'est ce qu'envoie Sveltia d'après `sveltia-cms-auth`,
  qui le reçoit sur la même URL que `auth_endpoint`) : relaie le
  rafraîchissement à GitHub avec le secret, renvoie la réponse JSON en
  `no-store`. `/admin` et l'endpoint ont la même origine : **aucun en-tête
  CORS** à émettre (en émettre ouvrirait l'endpoint à d'autres origines pour
  rien) ; refuser un `Origin` présent et différent de l'origine autorisée.
- La page de rappel n'envoie le jeton qu'en réponse au message
  `authorizing:github` reçu de `window.opener`, après avoir vérifié
  `event.origin` contre l'origine autorisée (le Worker officiel saute ce
  contrôle quand `ALLOWED_DOMAINS` est vide : ici l'origine a toujours une
  valeur par défaut). En-têtes `X-Frame-Options: DENY` et
  `Content-Security-Policy: frame-ancestors 'none'` sur toutes les réponses.
- Rate limit par IP (`RateLimiter`, quota propre, ex. 30/min).
- Secrets absents : **503**, comme les formulaires.
- Rien n'est stocké côté serveur.
- Transport HTTP injectable (même schéma que `GitHubClient`) : tests PHPUnit
  hermétiques (state absent ou faux, secrets absents, origine refusée, refresh
  sans jeton, message posté à la bonne origine).

Variables d'environnement Dokploy (préfixe `PDC_`, lues par `pdc_secret()`) :

| Variable | Contenu |
|---|---|
| `PDC_CMS_GITHUB_CLIENT_ID` | Client ID de la GitHub App |
| `PDC_CMS_GITHUB_CLIENT_SECRET` | secret client de la GitHub App |
| `PDC_CMS_ALLOWED_ORIGIN` | facultatif, défaut `https://pauperduelcommander.fr` |

Changements d'invariants à faire **explicitement** dans le même commit que
l'endpoint :

- `site/public/api/.htaccess` : les deux `FilesMatch` passent à quatre noms
  (`validate-deck|submit-decklist|submit-tournament|cms-auth`), commentaire nginx
  compris.
- `CLAUDE.md` : « Seuls les trois points d'entrée sont joignables » devient
  quatre, avec une ligne sur ce que fait `cms-auth.php` et pourquoi il est là.
- `site/scripts/smoke-check.sh` : `GET /api/cms-auth.php` répond 302 vers
  `github.com` (ou 503 si non configuré, à signaler).

Note : la consigne parlait d'« OAuth App ». Une GitHub App utilise le même flux
OAuth (autorisation, code, échange) ; elle est préférée pour les droits limités
au dépôt et l'expiration des jetons. Une OAuth App reste possible sans changer
l'endpoint (pas de `refresh_token`, portée `public_repo` via `auth_scope`).

## 5. Modèle de contenu

Source de vérité des formes : `site/src/content.config.ts` (zod). La config du
CMS la reflète champ par champ ; toute évolution de l'un impose l'autre (ligne à
ajouter dans `CLAUDE.md`). Sortie : `format: json`,
`output.omit_empty_optional_fields: true` (sinon un champ facultatif vide est
écrit `""` et, par exemple, un `signupUrl` vide deviendrait un lien vide).

### Tournois : `site/content/tournaments/*.json` (collection dossier)

| Champ | Widget | Requis | Notes |
|---|---|---|---|
| `title` | string | oui | sert au slug (`slug: "{{title}}"`, modifiable à la création) |
| `date` | datetime, `time_format: false`, `format: YYYY-MM-DD` | oui | |
| `location`, `city` | string | oui | |
| `playerCount` | number `value_type: int`, `min: 0`, défaut 0 | non | 0 = capacité non annoncée |
| `actualPlayerCount` | number int | non | |
| `signupUrl` | string | non | |
| `details` | text | non | **chaîne unique non localisée, délibéré** (aide du champ le rappelle) |
| `top8` | list, `max: 8` | non | `place` (int 1..8), `playerName`, `commanderName`, `score` (chaîne libre, **sans `pattern`** : zod n'en a pas, et le contenu actuel contient 48 scores vides et des bilans à deux nombres, « 3-1 », qu'un motif `V-D-N` rendrait impossibles à réenregistrer), `decklistSlug` (relation vers decklists, facultatif ; 25 entrées actuelles valent `""`, traité comme absent par les pages) |
| `standings` | list | non | mêmes champs, `place` int ≥ 1 |
| `metaList` | list | non | `name`, `count` int ≥ 1 |

Annonce d'abord (top 8 vide), résultats ensuite : c'est la même entrée qu'on
réédite. `hasHappened()` bascule seul le tournoi en « passé » dès que le top 8
est rempli.

Modification de schéma nécessaire : `top8[].decklistSlug` passe de
`z.string().nullable()` à `z.string().nullable().default(null)`. Sans cela, une
relation laissée vide est omise par le CMS et le build casse. Le type
`string | null` vu par les pages ne change pas.

`matches/` n'est pas exposé en v1 (rien ne l'affiche, saisie fastidieuse,
renumérotation liée au classement).

### Decklists : `site/content/decklists/*.json` (collection dossier)

`title` (requis, slug), `commander` (requis), `partner`, `date`, `author`,
`archetype`, `tags` (select multiple, options `debutant` libellé « Pour
commencer »), `cards` (text, requis, aide : « une carte par ligne, quantité
puis nom : 1 Lightning Bolt »).

Ordre de publication à documenter : **la decklist d'abord, le tournoi ensuite**.
Un `decklistSlug` qui pointe vers une decklist encore en PR fait échouer le
contrôle des liens internes du tournoi (comportement voulu).

### Ban list : `site/content/banlist.json` (collection fichier)

`lastUpdated` (date), `bannedAsCommander` (liste de chaînes), `bannedInDeck`
(liste de chaînes). **`cards` disparaît du fichier source** (cf. 6).

### Annonces : `site/content/banlist-history/*.json` (collection dossier)

`date` (requis), `source` (défaut « Comité PDC »), `kind` (select
`initial`/`update`, défaut `update`), `changes` (list : `card`, `type` select
`banned`/`unbanned`/`restricted`, `experimental` booléen défaut false), `notes`
(list d'objets `fr` requis, `en` requis, `it` facultatif). Ce n'est pas l'i18n
de Sveltia : les trois langues vivent dans le même objet, comme aujourd'hui, et
l'italien replie sur l'anglais (`noteText()`). Slug : `{{fields.date}}-{{fields.slug}}`
ou équivalent à valider à l'implémentation (les fichiers existants sont
`AAAA-MM-JJ-sujet.json`).

Une annonce et la ban list restent deux entrées, donc deux PR : la doc membre
le dit (« publier l'annonce ET mettre à jour la ban list »).

### Règles : `site/content/rules/{fr,en,it}.json` (collection fichier, i18n)

Cf. 8.

### Noms de cartes

Orthographe canonique Scryfall exigée partout. Pas de widget d'autocomplétion
Scryfall en v1 ; la CI rattrape les erreurs (validation des decklists, audit
des généraux). Un widget personnalisé est une piste v2.

## 6. Union de la ban list automatique

Aujourd'hui `cards` est tenu à la main et doit être l'union des deux listes
(c'est le cas au 13 décembre : 8 + 13 = 21). Un membre ne doit pas avoir à le
tenir.

Décision : **`cards` n'existe plus dans `content/banlist.json`**, il est calculé.

- `scripts/copy-banlist.mjs` écrit `public/api/data/banlist.json` avec
  `cards = union dédoublonnée de bannedAsCommander et bannedInDeck` (ordre
  alphabétique), et échoue si l'union est vide. Le validateur PHP ne change pas :
  il lit toujours `cards` dans `api/data/banlist.json`, chemin canonique.
- `src/lib/banlist.ts` calcule la même union (une fonction, un seul endroit).
- `scripts/warm-scryfall-cache.mjs` lit les deux listes au lieu de `cards`.
- PHP : le repli `content/banlist.json` de `pdc_resolve_banlist_path()` ne
  contient plus `cards` ; il disparaît (le chemin canonique est toujours généré
  par `predev`, `prebuild` et `pretest`). L'invariant « la ban list n'est jamais
  optionnelle » est intact : fichier absent ou malformé, 503.
- Tests : `BanListTest::testLoadsTheRealBanList` lit le fichier généré
  (`public/api/data/banlist.json`) et vérifie en plus qu'il est bien l'union des
  deux listes de la source. La suite garde sa ban list figée
  (`tests/fixtures/banlist.json`, qui a son propre `cards`).
- `CLAUDE.md` : le paragraphe « En ajoutant une carte, mettre à jour `cards`
  aussi » est remplacé.

## 7. Contrôle des decklists et des tournois en CI

Invariant : une decklist illégale ne devient jamais du contenu publié. Avec la
publication directe, c'est la CI requise qui le garantit.

- `site/scripts/validate-decklists.php` (CLI) : reçoit des chemins de JSON,
  charge `api/lib/config.php`, appelle `DeckValidator::validate(commander,
  partner, cards)` pour chacun, avec la vraie ban list générée et le **vrai
  Scryfall** (cache fichier `api/cache/scryfall`). Sortie : erreurs en français
  (`DeckValidator::MESSAGES`), code 1 au premier deck illégal.
  Vérifie aussi que `cards` est en lignes « quantité nom » (comparaison avec
  `DecklistParser::to_text(parse())`) : un export Moxfield collé brut est refusé
  avec la consigne, sinon la page afficherait « (2X2) 117 » comme une carte.
- Étape de `ci.yml` (`fetch-depth: 0` sur le checkout) :
  `git diff --name-only --no-renames --diff-filter=AM origin/$BASE...HEAD -- site/content/decklists/`
  puis le script sur ces fichiers. `--no-renames` est nécessaire : avec la
  détection de renommage par défaut, un fichier renommé et modifié sort en `R`
  et échappe à `--diff-filter=AM`. Seules les decklists ajoutées ou modifiées
  sont validées : une liste historique devenue illégale par une annonce reste
  publiée (elle était légale quand elle a été jouée).
- **Ne revalider que si `cards`, `commander` ou `partner` ont changé** par
  rapport à la base (le script lit les deux versions du JSON). Sinon corriger
  l'auteur ou poser l'étiquette `debutant` sur une liste historique devenue
  illégale serait refusé, alors que la liste elle-même ne change pas.
- **Forme « quantité nom »** : comparer après normalisation des fins de ligne
  (`\r\n` vers `\n`) et des espaces de bord. Mesuré le 13 décembre : sans
  normalisation, 44 des 131 listes actuelles seraient refusées dès qu'on y
  touche (33 n'ont que des `\r\n`) ; après, 11 restent non canoniques (ligne
  sans quantité, carte en double, général dans la liste). Pour celles-là le
  message d'erreur donne la forme attendue, à recoller dans le champ.
- **Noms canoniques** (lacune existante du validateur, aggravée par la
  publication directe) : `ScryfallService::search_card_by_name()` retombe sur
  une recherche toutes langues, et `check_ban_list()` compare le nom **tel
  qu'il est écrit**. Une carte bannie écrite sous son nom français est donc
  trouvée sur Scryfall et passe la règle 9. Le script exige que chaque nom
  (cartes, général, partenaire) soit égal, à la casse près, au `name` renvoyé
  par Scryfall (ou à sa face avant pour une carte double), et sinon le refuse en
  donnant le nom canonique. Correctif de fond à faire aussi dans
  `DeckValidator` (comparer la ban list au nom Scryfall), avec un test et sa
  fixture : il protège aussi le validateur public et les formulaires.
- Si des fichiers de `site/content/tournaments/` changent :
  `node scripts/check-commander-names.mjs` (nom exact, au moins une impression
  peu commune). Il travaille sur le cache du build et sort en 1 sur une
  anomalie. **À vérifier avant de l'activer** : qu'il passe sur le contenu
  actuel, sinon il bloquerait la première PR du comité.
- Les `decklistSlug` cassés sont déjà détectés par l'étape « Liens internes ».
- PHPUnit reste hermétique : ces contrôles sont des étapes séparées, ils ne
  passent pas par la suite de tests.

Limite assumée : ces contrôles ont besoin du réseau (Scryfall). Le build en a
déjà besoin ; un Scryfall indisponible bloque la publication au lieu de laisser
passer une liste non vérifiée.

## 8. Textes du site

État : l'essentiel des textes est dans `src/i18n/{fr,en,it}.json` (909 lignes
chacun, 31 espaces de noms), lus par `t()` et `messagesFor()`. Le règlement
formel est déjà de la donnée : `rulesDoc` (sections, articles, sous-articles)
et `rules.faq` dans ces catalogues, lus par `RulesPage.astro` et
`FormatComparison.astro`.

**En v1 : le règlement et la FAQ.**

- Déplacement de `rulesDoc` et `rules.faq` des catalogues vers
  `site/content/rules/{fr,en,it}.json` (forme inchangée).
- Une collection Astro `rules` avec son schéma zod (sections → articles →
  `sub`, `link` facultatif), et un accesseur dans `lib/` qui replie `it` sur
  `en` comme `t()`. `RulesPage` le lit au lieu de `messagesFor()` (vérifié :
  `FormatComparison` ne lit pas `rulesDoc`, seul son commentaire le cite ; ses
  cellules viennent des clés `compare.*` de l'i18n). Le repli se fait **par
  fichier entier** (un `it.json` absent ou vide), pas article par article : les
  trois fichiers sont des listes indépendantes, apparier deux listes par indice
  mélangerait des articles quand une langue a un article de plus.
- **Limite à écrire dans la doc membre** : modifier le texte du règlement ne
  change que la page Règles. Le validateur (`DeckValidator`, 9 règles codées en
  PHP), le résumé des règles (`validator.*`), le tableau comparatif
  (`compare.*`) et la vidéo de présentation restent tels quels. Un changement
  de règle (pas de formulation) passe par le mainteneur.
- Côté CMS : collection fichier i18n Sveltia (`structure: multiple_files`,
  `locales: [fr, en, it]`, `default_locale: fr`) avec listes imbriquées
  (sections, articles, sous-articles). L'italien est facultatif à
  l'enregistrement.
- Le reste du catalogue `rules` (titres SEO, libellés de boutons) reste dans
  l'i18n : ce sont des libellés d'interface.

**Reporté (v2 ou jamais) et pourquoi :**

- Les catalogues i18n entiers : 909 clés couplées au code (une clé renommée ou
  supprimée s'affiche brute), des interpolations, des tableaux lus par forme.
  Les déclarer champ par champ dans le CMS est fragile, et un CMS qui réécrit un
  fichier peut perdre les clés qu'il ne connaît pas.
- Accueil, communauté : texte mêlé de mise en page dans les composants ;
  extraction possible ensuite, page par page, sur le modèle des règles.
- Confidentialité : texte juridique, reste au mainteneur.
- Vidéo de présentation : hors CMS (montage).

## 9. Sécurité

**Qui peut éditer.** Les membres du comité invités comme collaborateurs du
dépôt avec le rôle **Write** (ni Maintain, ni Admin), 2FA GitHub recommandée.
Retirer l'accès = retirer le collaborateur ; le jeton du CMS devient inutile.

**Droits minimaux de la GitHub App.** Installée sur ce seul dépôt. Permissions
dépôt : Contents lecture/écriture, Pull requests lecture/écriture, Metadata
lecture. **Pas** de Workflows, Administration, Secrets, Actions. Le jeton
utilisateur est l'intersection de ces droits et de ceux du membre ; il expire en
8 h (refresh 6 mois), stocké dans le `localStorage` de l'origine du site.

**Risques et parades.**

| Risque | Parade |
|---|---|
| Decklist illégale publiée | validation PDC en CI requise (7) |
| Union de la ban list oubliée | calculée au build (6) |
| Contenu cassant le build | CI requise : rien n'est mergé |
| Branche `cms/...` poussée à la main avec du code | `cms-auto-merge.yml` n'arme l'auto-merge que si tout est sous `site/content/`, et le désarme si un commit suivant sort de ce dossier (garde-fou contre l'erreur, pas contre un membre Write malveillant) |
| Contenu HTML dans un champ (`details`, notes) | Astro échappe le texte dans le balisage ; seul le JSON-LD ci-dessus ne l'était pas |
| Un membre Write merge lui-même une PR de code verte (0 approbation requise) | risque résiduel accepté : membres de confiance, tout est tracé. Parade forte possible : CODEOWNERS + revue des propriétaires de code, mais sans bypass elle bloquerait aussi les PR du mainteneur ; à décider (points ouverts) |
| Un membre Write pousse une branche qui modifie un workflow et lit un secret | déplacer `DOKPLOY_DEPLOY_URL` dans l'environnement `production` restreint à `main`, `deploy.yml` déclare `environment: production` |
| Vol du jeton par XSS sur le domaine | **la parade annoncée était fausse.** `Base.astro` écrit les données structurées par `set:html={JSON.stringify(schema)}` dans un `<script type="application/ld+json">`, et ces schémas contiennent du contenu : titre et lieu d'un tournoi, FAQ, decklists. `JSON.stringify` n'échappe pas `</script>` : un titre de tournoi contenant `</script><script>…` exécute du code sur toutes les pages du tournoi, même origine que `/admin`, donc lit le jeton **et le jeton de rafraîchissement** (6 mois) du `localStorage`. **Prérequis de la v1** : échapper `<` en `<` dans ces deux `set:html` (une ligne), avec un contrôle. Restent sur la même origine des scripts tiers (Umami, Turnstile sur les formulaires) : un `/admin` sur un sous-domaine isolerait le jeton (v2). Retirer le collaborateur neutralise un jeton volé (droits = intersection). |
| Abus de `cms-auth.php` | state CSRF en cookie, origine en allow-list, rate limit, aucune donnée stockée, 503 sans secrets |
| Erreur de contenu publiée | chaque publication est une PR avec son auteur : `git revert` en PR, ou réédition dans le CMS |

## 10. Ce que le mainteneur fait à la main

1. **Créer la GitHub App** (Settings → Developer settings → GitHub Apps) :
   - Homepage : `https://pauperduelcommander.fr/admin/`
   - Callback URL : `https://pauperduelcommander.fr/api/cms-auth.php`
   - « Expire user authorization tokens » coché ; Webhook désactivé.
   - Permissions dépôt : Contents RW, Pull requests RW, Metadata R.
   - « Any account » (une app privée n'est autorisable que par son
     propriétaire), puis l'**installer sur le seul dépôt**
     `pauper-duel-commander`.
   - Générer un secret client.
2. **Poser les secrets dans Dokploy** (sans les afficher, cf. `DEPLOY.md`) :
   `PDC_CMS_GITHUB_CLIENT_ID`, `PDC_CMS_GITHUB_CLIENT_SECRET`, puis redéployer.
3. **Réglages du dépôt** :
   - « Allow auto-merge » : déjà actif, à laisser.
   - « Automatically delete head branches » : à activer **avant le premier
     essai** (une branche `cms/...` restante entre en collision avec la
     prochaine édition de la même entrée, cf. 3.1).
   - Créer l'étiquette `cms`.
   - Déplacer `DOKPLOY_DEPLOY_URL` dans l'environnement `production` (branche
     `main` seulement).
4. **Inviter les membres** comme collaborateurs **Write** ; chacun autorise la
   GitHub App à sa première connexion sur `/admin`.
5. **Premier essai** : une PR de contenu depuis le CMS avec un compte de membre,
   pour vérifier le circuit de bout en bout (voir aussi le point ouvert sur
   `require_extra_approval_for_unattributed_changes`).

## 11. Points ouverts

1. **`require_extra_approval_for_unattributed_changes: true`** dans le ruleset :
   pas de documentation officielle GitHub trouvée le 13 décembre. Les sources
   secondaires le décrivent comme une approbation **supplémentaire** pour les
   PR non attribuées à une personne (agents), quand la règle de base en exige
   au moins une. Ici la base est à 0 et les PR du CMS sont attribuées au membre
   (jeton utilisateur) : effet probablement nul. À confirmer au premier essai.
2. **Contrôle post-déploiement après une publication du CMS** : non déclenché
   (merge par `GITHUB_TOKEN`). Accepté en v1. Sinon : jeton d'une GitHub App
   dédiée dans `cms-auto-merge.yml` (actions/create-github-app-token).
3. **CODEOWNERS** pour empêcher un membre de merger du code : incompatible avec
   « aucun bypass » tant que le mainteneur est seul propriétaire. À trancher.
4. **Comportement exact de Sveltia à vérifier à l'implémentation** :
   `omit_empty_optional_fields`, indentation JSON produite (les fichiers actuels
   mélangent 2 et 4 espaces : un premier diff de reformatage est probable), URL
   utilisée pour le rafraîchissement du jeton (POST sur `auth_endpoint`
   supposé), gabarit de slug des annonces, relation vers une collection dossier
   avec valeur `{{slug}}`.
5. **Autocomplétion des noms de cartes** (widget Scryfall) : v2.
6. **Textes de l'accueil et de la communauté** : v2, sur le modèle des règles.
7. **`check-commander-names.mjs` en CI** : vérifier qu'il passe sur le contenu
   actuel avant de le rendre bloquant.

## 12. Plan d'implémentation

Six tranches, dans cet ordre. Chacune est un commit (ou une PR) qui laisse
`main` vert et le site inchangé pour les visiteurs tant que `/admin` n'est pas
ouvert aux membres. Les quatre premières sont utiles même sans CMS. Chaque
tranche met à jour `CLAUDE.md` et `DEPLOY.md` pour ce qu'elle change, pas en fin
de parcours.

Commandes de référence, depuis `site/` : `npm run check` (0 erreur,
0 avertissement), `npm run build`, `npm test`.

### T1. Prérequis : union de la ban list calculée, JSON-LD échappé

But : plus rien à tenir à la main dans `banlist.json`, et aucun champ de
contenu ne peut injecter de script (prérequis de sécurité de la v1, cf. 9).

Fichiers :
- `site/content/banlist.json` : retrait de `cards`.
- `site/scripts/copy-banlist.mjs` : écrit `cards` = union triée et
  dédoublonnée ; échoue si elle est vide.
- `site/src/lib/banlist.ts` : même union, une seule fonction.
- `site/scripts/warm-scryfall-cache.mjs` : lit les deux listes.
- `site/public/api/lib/config.php` : retrait du repli `content/banlist.json`
  dans `pdc_resolve_banlist_path()`.
- `site/tests/BanListTest.php` : le fichier généré est l'union de la source.
- `site/src/layouts/Base.astro` : les deux `set:html` échappent `<` en `<`.
- `site/scripts/check-jsonld.mjs` (nouveau, une vingtaine de lignes) : parcourt
  `dist/**/*.html`, échoue si un bloc `application/ld+json` contient `</` ou
  ne se parse pas en JSON. Étape ajoutée à `ci.yml` après le build.
- `CLAUDE.md` : paragraphe ban list réécrit (« `cards` est calculé »).

Acceptation :
- `npm test` vert ; `node -e` sur `public/api/data/banlist.json` : 21 cartes,
  égales à l'union des deux listes de la source.
- `npm run check` propre, `npm run build` vert, `node scripts/check-jsonld.mjs`
  vert.
- Contre-épreuve : un tournoi temporaire titré `</script><script>alert(1)</script>`
  construit sans alerte et `check-jsonld.mjs` reste vert ; en retirant
  l'échappement, il échoue. Fichier temporaire retiré avant le commit.

### T2. Noms canoniques et contrôle des decklists en CI

But : une decklist illégale ou écrite avec un nom non canonique ne peut plus
être mergée (cf. 7).

Fichiers :
- `site/public/api/lib/DeckValidator.php` : la règle 9 compare la ban list au
  `name` Scryfall (face avant pour une carte double), plus au nom tel qu'écrit.
  Message ajouté dans `MESSAGES` (fr, en, it) si besoin.
- `site/tests/DeckValidatorTest.php` + fixture : une carte bannie de la ban
  list figée écrite sous un autre nom est rejetée. Fixture obtenue par
  `curl` (cf. `CLAUDE.md`), jamais de réseau dans la suite.
- `site/scripts/validate-decklists.php` (nouveau, CLI) : chemins en argument,
  base git en option ; ne revalide que si `cards`, `commander` ou `partner`
  ont changé ; forme « quantité nom » après normalisation des fins de ligne ;
  noms égaux au nom canonique ; erreurs en français vers la sortie et
  `$GITHUB_STEP_SUMMARY` ; code 1 au premier problème.
- `.github/workflows/ci.yml` : `push` en `branches-ignore: [main, 'cms/**']`,
  `fetch-depth: 0`, étape de validation sur
  `git diff --name-only --no-renames --diff-filter=AM origin/$BASE...HEAD`,
  étape `if: failure() && startsWith(github.head_ref, 'cms/')` qui commente la
  PR, `permissions: pull-requests: write`.
- `check-commander-names.mjs` : branché seulement si des tournois changent, et
  seulement après un passage propre sur le contenu actuel ; sinon reporté
  (point ouvert 7), à dire dans le commit.

Acceptation :
- `npm test` vert, dont le nouveau test du nom traduit.
- `php scripts/validate-decklists.php content/decklists/*.json --all` : le
  nombre de listes refusées est connu et noté (les 11 non canoniques, cf. 7),
  aucun refus inattendu.
- Une copie d'une liste légale avec une carte bannie ajoutée : code 1, message
  qui nomme le fichier et la carte. La même avec une carte en français : code 1,
  nom canonique proposé. Une liste dont seul `author` change : code 0.
- `npm run build` vert (le script ne touche pas au build).

### T3. Endpoint d'authentification `api/cms-auth.php`

But : un membre peut se connecter avec GitHub, sans service hors du VPS
(cf. 4).

Fichiers :
- `site/public/api/cms-auth.php` et `site/public/api/lib/CmsAuth.php`
  (logique testable, transport HTTP injectable comme `GitHubClient`).
- `site/public/api/lib/config.php` : constantes et secrets
  `PDC_CMS_GITHUB_CLIENT_ID`, `PDC_CMS_GITHUB_CLIENT_SECRET`,
  `PDC_CMS_ALLOWED_ORIGIN`.
- `site/tests/CmsAuthTest.php`.
- `site/public/api/.htaccess` : quatre points d'entrée, commentaire nginx
  compris.
- `site/scripts/smoke-check.sh` : 302 vers `github.com`, ou 503 signalé.
- `CLAUDE.md` (invariant « quatre points d'entrée ») et `DEPLOY.md` (création
  de la GitHub App, variables Dokploy, cf. 10 points 1 et 2).

Acceptation :
- `npm test` vert, cas couverts : secrets absents (503), `state` absent ou
  faux (400), origine refusée, refresh sans jeton, refresh relayé en JSON
  `no-store`, page de rappel qui poste vers l'origine autorisée et jamais `*`,
  en-têtes `X-Frame-Options` et `frame-ancestors`.
- Local : `php -S 127.0.0.1:8000` depuis `site/public/`, puis
  `curl -i 127.0.0.1:8000/api/cms-auth.php` : 503 sans variables, 302 vers
  `github.com/login/oauth/authorize` avec `state` et cookie quand elles sont
  posées (valeurs factices).
- `grep -c cms-auth site/public/api/.htaccess` : les deux `FilesMatch`.

### T4. `/admin` et collections de contenu

But : le CMS ouvre et édite tournois, decklists, ban list et annonces, en
local d'abord (« Work with Local Repository »), sans circuit de publication
encore.

Fichiers :
- `site/package.json` : `@sveltia/cms` en devDependency, version figée ;
  `copy-admin.mjs` ajouté à `predev` et `prebuild`.
- `site/scripts/copy-admin.mjs` (nouveau) : copie `sveltia-cms.js` et
  `chunks/` vers `public/admin/`, sans les `.map`.
- `.gitignore` : `site/public/admin/sveltia-cms.js`, `site/public/admin/chunks/`.
- `site/public/admin/index.html` (noindex), `config.yml` (cf. 3.1 et 5),
  `.htaccess` (`X-Robots-Tag`, `Cache-Control: no-cache`).
- `site/src/content.config.ts` : `top8[].decklistSlug` en
  `.nullable().default(null)`.
- `site/scripts/check-cms-config.mjs` (nouveau, CI) : lit `config.yml` (paquet
  `yaml`, déjà présent en dépendance transitive d'Astro ; l'ajouter en
  devDependency explicite) et vérifie que chaque clé présente dans les JSON
  existants de chaque collection est déclarée dans le CMS. Il ne remplace pas
  zod, il attrape le champ oublié qu'un enregistrement ferait disparaître.
- `CLAUDE.md` : « toute modification de `content.config.ts` est répercutée dans
  `public/admin/config.yml` ».

Acceptation :
- `npm run build` vert ; `dist/admin/index.html`, `dist/admin/sveltia-cms.js`
  et `dist/admin/chunks/` présents ; `find dist/admin -name '*.map'` vide.
- `grep -c admin dist/sitemap-0.xml` vaut 0 ; `dist/robots.txt` inchangé.
- `node scripts/check-cms-config.mjs` vert ; en retirant un champ de
  `config.yml`, il échoue en le nommant.
- `npm run check` propre (le changement de schéma ne change pas les types).
- Manuel, une fois : `/admin` en local sur le dépôt local, ouvrir et
  réenregistrer sans modification un tournoi, une decklist, la ban list et une
  annonce ; `git diff` ne montre que du reformatage (indentation, cf. point
  ouvert 4) et aucune clé perdue. Si le reformatage est massif, un commit de
  normalisation séparé le précède.

Écarts constatés à l'implémentation de T4 :
- Le contenu laisse vides `city` (6 tournois), `top8[].playerName` (9) et
  `top8[].score` (48) : obligatoires dans le CMS, ces entrées ne se
  réenregistraient plus ; facultatifs, le CMS les omet et zod échouait. Ces
  chaînes (et celles de `standings`) passent en `.default('')`, comme
  `decklistSlug` en `.default(null)`. `check-cms-config.mjs` contrôle aussi
  qu'une clé vide dans le contenu n'est pas obligatoire dans le CMS.
- Sveltia 5.7.5 refuse de démarrer sans `media_folder`, bien que le schéma
  JSON du paquet ne l'exige pas : déclaré (`site/public/img/uploads`), jamais
  écrit.
- Indentation (point ouvert 4) : `output.json.indent_size: 4`, et un commit de
  normalisation a réindenté les 9 fichiers qui ne l'étaient pas.
- `tsconfig.json` exclut `public/admin/` (sinon `astro check` épuise la mémoire
  sur le JS copié) ; `warm-scryfall-cache.mjs` tolère `top8`/`metaList` absents.
- Simulation d'un réenregistrement de tout le contenu (ordre des champs de
  `config.yml`, champs facultatifs vides omis) : `dist/` identique au build
  d'avant, sitemap compris. Le réenregistrement réel en mode dépôt local reste
  à faire à la main (Chrome ou Edge).

### T5. Règles et FAQ en contenu

But : le comité édite le règlement et la FAQ dans les trois langues (cf. 8).

Fichiers :
- `site/content/rules/{fr,en,it}.json` : `rulesDoc` et `rules.faq` extraits
  des catalogues, forme inchangée.
- `site/src/i18n/{fr,en,it}.json` : retrait de ces deux clés, le reste du
  catalogue `rules` reste.
- `site/src/content.config.ts` : collection `rules` et son schéma.
- `site/src/lib/rules.ts` (nouveau) : accesseur, repli de l'italien sur
  l'anglais par fichier entier.
- `site/src/components/pages/RulesPage.astro` : lit l'accesseur ; FAQ du
  JSON-LD comprise.
- `site/src/components/FormatComparison.astro` : commentaire corrigé.
- `site/public/admin/config.yml` : collection fichier i18n `rules`.

Acceptation :
- `npm run check` propre, `npm run build` vert.
- Le HTML de `dist/{fr,en,it}/<route des règles>/index.html` est identique
  avant et après (à l'attribut près) : `diff` sur les trois pages construites
  avant la tranche. C'est un déplacement, rien ne doit changer à l'écran.
- `it.json` retiré temporairement : la page italienne affiche le texte anglais
  et le build passe.
- `node scripts/check-cms-config.mjs` vert avec la collection `rules`.

### T6. Circuit de publication et documentation

But : enregistrer dans `/admin` publie, sans clic humain, et un échec se voit
(cf. 3).

Fichiers :
- `site/public/admin/config.yml` : `publish_mode` preview,
  `allow_incomplete_drafts: false`, `base_url`, `auth_endpoint`,
  `squash_merges`, `commit_messages` en français.
- `.github/workflows/cms-auto-merge.yml` (nouveau) : `pull_request` sur
  `cms/**` (même dépôt seulement) : garde-fou `site/content/` avec
  `--disable-auto`, étiquette `cms`, `gh pr ready`, `gh pr merge --auto
  --squash` ; `schedule` quotidien qui commente les PR `cms/...` en conflit.
- `DEPLOY.md` : section 10 en marche à suivre (GitHub App, secrets Dokploy,
  suppression automatique des branches, étiquette `cms`, environnement
  `production` pour `DOKPLOY_DEPLOY_URL` et `deploy.yml`).
- `docs/guide-comite.md` (nouveau) : guide membre en une page (enregistrer
  publie, decklist avant tournoi, annonce et ban list sont deux
  enregistrements, noms Scryfall, que faire d'un commentaire rouge, ce que le
  règlement modifié ne change pas).
- `CLAUDE.md` : section « CMS du comité » courte qui renvoie à ce document.

Acceptation :
- `actionlint` sur les deux workflows (ou, à défaut, `gh workflow view` après
  poussée par le mainteneur) sans erreur.
- `npm run build` et `npm test` verts, `check-cms-config.mjs` vert.
- Le reste ne se vérifie que sur GitHub, après les réglages de la section 10,
  et c'est le **premier essai** du mainteneur : une entrée enregistrée depuis
  un compte membre ouvre une PR étiquetée `cms`, mergée seule quand la CI est
  verte, site à jour en 2 min ; une decklist illégale enregistrée laisse la PR
  ouverte avec un commentaire en français ; une branche `cms/...` qui touche
  `site/src/` voit son auto-merge désarmé. Points 1 et 4 de la section 11
  tranchés à cette occasion.

### Hors plan (rappel de 8 et 11)

Catalogues i18n entiers, accueil et communauté, confidentialité, `matches/`,
autocomplétion Scryfall, `/admin` sur sous-domaine, CSP de `/admin`,
CODEOWNERS, contrôle post-déploiement après une publication du CMS.

## Sources consultées (13 décembre 2026)

- Sveltia CMS : dépôt `github.com/sveltia/sveltia-cms`, docs
  `sveltiacms.app/docs/backends/github`, `/docs/workflows`,
  `/docs/workflows/preview`, `/docs/workflows/editorial`, `/docs/i18n`.
- `github.com/sveltia/sveltia-cms-auth` (README et `src/index.js`).
- Decap CMS : `decapcms.org/docs/github-backend/`, blog Decap (version 3.17,
  octobre 2026).
- Dépôt : `gh api` (ruleset « Protect main », réglages de merge, secrets,
  environnements), `ci.yml`, `deploy.yml`, `Dockerfile`, `DEPLOY.md`,
  `content.config.ts`, contenu de `site/content/`.
