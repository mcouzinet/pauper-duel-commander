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
| Embarquement | un seul fichier JS, versionné par npm (`@sveltia/cms`) | bundle plus lourd |

**Décision : Sveltia CMS.** Trois raisons décisives :

1. Il sait qu'une branche protégée existe : son mode PR passe par l'auto-merge
   quand des checks requis tournent, exactement notre ruleset.
2. Il fonctionne avec une **GitHub App** : jetons limités au seul dépôt où l'App
   est installée, expirant en 8 h. Une OAuth App donnerait au navigateur du
   membre un jeton `public_repo` valable sur tous ses dépôts publics, sans
   expiration.
3. Un seul fichier JS, que l'on sert nous-mêmes (cf. 3.4) : pas de CDN tiers,
   comme les polices.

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
  Sveltia crée une branche `cms/<collection>/<slug>` et une PR brouillon à
  l'enregistrement, et ajoute des commits à la même branche aux enregistrements
  suivants.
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
   mainteneur nécessaire », pas d'auto-merge. Garde-fou contre une branche
   `cms/...` poussée à la main avec du code.
2. `gh pr edit --add-label cms`, `gh pr ready`, `gh pr merge --auto --squash`.

Une vingtaine de lignes, aucun secret ajouté (`GITHUB_TOKEN`).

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

### 3.4 `/admin`

- `site/public/admin/index.html` : `<meta name="robots" content="noindex, nofollow">`,
  charge `sveltia-cms.js` servi depuis `/admin/`.
- Le JS vient du paquet npm `@sveltia/cms` (devDependency, version figée dans le
  lockfile), copié dans `public/admin/` par un script `prebuild` (comme
  `copy-banlist.mjs`) et ignoré par git. Mise à jour = montée de version npm, en
  PR, testée par la CI.
- `site/public/admin/config.yml` : la configuration (cf. 5).
- `site/public/admin/.htaccess` : `Header set X-Robots-Tag "noindex, nofollow"`
  et `Cache-Control: no-cache` (la config doit être relue après un déploiement).
- `robots.txt` : `Disallow: /admin/`.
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
- `POST` `grant_type=refresh_token` : relaie le rafraîchissement à GitHub
  avec le secret, renvoie la réponse JSON. CORS limité à l'origine du site.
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
| `top8` | list, `max: 8` | non | `place` (int 1..8), `playerName`, `commanderName`, `score` (`pattern` `^\d+-\d+-\d+$\|^\?\?\?$`), `decklistSlug` (relation vers decklists, facultatif) |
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
  `git diff --name-only --diff-filter=AM origin/$BASE...HEAD -- site/content/decklists/`
  puis le script sur ces fichiers. Seules les decklists ajoutées ou modifiées
  sont validées : une liste historique devenue illégale par une annonce reste
  publiée (elle était légale quand elle a été jouée).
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
  `en` comme `t()`. `RulesPage` et `FormatComparison` le lisent au lieu de
  `messagesFor()`.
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
| Branche `cms/...` poussée à la main avec du code | `cms-auto-merge.yml` n'arme l'auto-merge que si tout est sous `site/content/` |
| Un membre Write merge lui-même une PR de code verte (0 approbation requise) | risque résiduel accepté : membres de confiance, tout est tracé. Parade forte possible : CODEOWNERS + revue des propriétaires de code, mais sans bypass elle bloquerait aussi les PR du mainteneur ; à décider (points ouverts) |
| Un membre Write pousse une branche qui modifie un workflow et lit un secret | déplacer `DOKPLOY_DEPLOY_URL` dans l'environnement `production` restreint à `main`, `deploy.yml` déclare `environment: production` |
| Vol du jeton par XSS sur le domaine | le site n'injecte pas de HTML venant du contenu (`set:html` seulement sur des symboles de mana) ; le jeton est limité au dépôt et expire en 8 h |
| Abus de `cms-auth.php` | state CSRF en cookie, origine en allow-list, rate limit, aucune donnée stockée, 503 sans secrets |
| Erreur de contenu publiée | chaque publication est une PR avec son auteur : `git revert` en PR, ou réédition dans le CMS |

## 10. Ce que le mainteneur fait à la main

1. **Créer la GitHub App** (Settings → Developer settings → GitHub Apps) :
   - Homepage : `https://pauperduelcommander.fr/admin/`
   - Callback URL : `https://pauperduelcommander.fr/api/cms-auth.php`
   - « Expire user authorization tokens » coché ; Webhook désactivé.
   - Permissions dépôt : Contents RW, Pull requests RW, Metadata R.
   - « Only on this account », puis l'**installer sur le seul dépôt**
     `pauper-duel-commander`.
   - Générer un secret client.
2. **Poser les secrets dans Dokploy** (sans les afficher, cf. `DEPLOY.md`) :
   `PDC_CMS_GITHUB_CLIENT_ID`, `PDC_CMS_GITHUB_CLIENT_SECRET`, puis redéployer.
3. **Réglages du dépôt** :
   - « Allow auto-merge » : déjà actif, à laisser.
   - « Automatically delete head branches » : à activer (les branches `cms/...`
     s'accumuleraient sinon).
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
   paramètre récent, sa sémantique exacte n'est pas vérifiée. S'il exige une
   approbation pour des commits faits via une App, l'auto-merge attendrait
   indéfiniment. À tester au premier essai ; le désactiver si besoin.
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
