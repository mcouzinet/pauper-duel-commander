# Déploiement

Le site est hébergé sur le **VPS Tolarian** (Dokploy, Traefik, HTTPS Let's
Encrypt), dans une image Docker **Apache + PHP 8.3** construite depuis le
`Dockerfile` du dépôt. Il a quitté l'hébergement mutualisé OVH en novembre 2026.
Fiche du serveur : `~/Developer/infra/README.md`.

## Vue d'ensemble

```
merge sur main / cron hebdo / déclenchement manuel
        │
        ▼
Dokploy (application `pauperduelcommander`, projet « Pauper Duel Commander »)
   docker build (Dockerfile) :
   1. étape Node 24 : npm ci + npm run build   → site/dist/ (contient api/)
   2. étape php:8.3-apache : dist/ → /var/www/html
        │
        ▼
   https://pauperduelcommander.fr
```

- **Les tests ne tournent pas au déploiement** : ils tournent sur la PR
  (`ci.yml`), et le ruleset « Protect main » interdit de merger sans eux.
- **Apache lit les `.htaccess`** comme sur OVH : redirections, en-têtes de cache,
  fermeture de `api/lib`, `api/cache`, `api/data`. Réglages du serveur dans
  `docker/zz-pdc.conf`.
- **Adresse des visiteurs** : Traefik est devant. `mod_remoteip` remplace
  `REMOTE_ADDR` par l'adresse de `X-Forwarded-For`, mais seulement quand la
  requête vient des réseaux Docker : le rate limit de l'API voit donc chaque
  visiteur, sans faire confiance à un en-tête envoyé de l'extérieur.
- **Écriture disque** : `api/cache/` (cache Scryfall + état du rate limit) est le
  volume `pdc-api-cache`, il survit aux déploiements.
- **Cache Scryfall du build** : gardé entre deux builds dans un cache BuildKit
  (`id=pdc-scryfall`). Le premier build télécharge tout, les suivants seulement
  ce qui manque ou a expiré. Le build et le validateur partagent l'adresse du VPS
  auprès de Scryfall : un build complet peut faire répondre 429 au validateur
  pendant une minute.

## Déclencher un déploiement

| Déclencheur | Quand |
|---|---|
| push sur `main` | **à chaque merge de PR** : Dokploy construit et remplace le conteneur |
| `schedule` (`deploy.yml`) | tous les lundis 05:00 UTC (rebuild hebdomadaire) |
| `workflow_dispatch` (`deploy.yml`) | à la demande |

Merger une PR suffit donc à mettre en ligne une soumission acceptée. Le
workflow `deploy.yml` déclenche le build par le webhook Dokploy quand aucun
commit ne le fait, puis contrôle la production (`site/scripts/smoke-check.sh`).

```bash
gh workflow run deploy.yml     # rebuild à la demande
gh run watch                   # suivre le contrôle
```

## Configuration

**Variables de build** (Dokploy, onglet Environment → Build-time arguments),
publiques : `PUBLIC_TURNSTILE_SITE_KEY`, `PUBLIC_SUBMISSIONS_ENABLED`.

**Secrets de l'API** (Dokploy, variables d'environnement), lus par
`pdc_secret()` : `PDC_GITHUB_TOKEN`, `PDC_TURNSTILE_SECRET`,
`PDC_ORGANIZER_CODE`. Absents, les formulaires répondent 503. Les poser sans les
afficher :

```bash
read -rs V && printf %s "$V" | node ~/Developer/infra/dokploy.mjs env q7_GNl1ITUGW2tIsjM3TI PDC_GITHUB_TOKEN=-
```

puis redéployer.

**Connexion du CMS du comité** (`/admin`, `api/cms-auth.php`). Elle passe par
une GitHub App, créée une fois à la main :

1. GitHub, Settings → Developer settings → GitHub Apps → New GitHub App :
   - Homepage URL : `https://pauperduelcommander.fr/admin/`
   - Callback URL : `https://pauperduelcommander.fr/api/cms-auth.php`
   - « Expire user authorization tokens » coché ; Webhook désactivé.
   - Permissions du dépôt : Contents (lecture et écriture), Pull requests
     (lecture et écriture), Metadata (lecture).
   - « Any account » (app publique). Une app privée d'un compte personnel ne
     peut être autorisée que par son propriétaire : aucun membre du comité ne
     pourrait se connecter. Le jeton reste limité aux dépôts où l'app est
     installée et où le membre a déjà des droits.
2. L'installer sur le seul dépôt `pauper-duel-commander`.
3. Générer un secret client, puis poser dans Dokploy, sans les afficher :

```bash
read -rs V && printf %s "$V" | node ~/Developer/infra/dokploy.mjs env q7_GNl1ITUGW2tIsjM3TI PDC_CMS_GITHUB_CLIENT_ID=-
read -rs V && printf %s "$V" | node ~/Developer/infra/dokploy.mjs env q7_GNl1ITUGW2tIsjM3TI PDC_CMS_GITHUB_CLIENT_SECRET=-
```

   `PDC_CMS_ALLOWED_ORIGIN` est facultative (défaut
   `https://pauperduelcommander.fr`) : seule origine à qui le jeton est remis.
4. Redéployer. `GET /api/cms-auth.php` répond alors 302 vers
   `github.com/login/oauth/authorize` (503 tant que les deux secrets manquent ;
   `smoke-check.sh` le signale sans échouer).

Essai local, valeurs factices :

```bash
cd site/public
PDC_CMS_GITHUB_CLIENT_ID=x PDC_CMS_GITHUB_CLIENT_SECRET=y php -S 127.0.0.1:8000
curl -i 127.0.0.1:8000/api/cms-auth.php   # 302 vers github.com, cookie pdc_cms_state
```

**Secret GitHub** `DOKPLOY_DEPLOY_URL` : l'URL du webhook de déploiement de
l'application (onglet Deployments de Dokploy), utilisée par `deploy.yml`. Il
vit dans l'**environnement `production`**, restreint à `main` (cf. plus bas) :
un membre du comité a le droit Write et pourrait pousser une branche dont un
workflow lirait un secret de dépôt.

## CMS du comité : mise en service

Le circuit (`docs/cms-comite.md`, 3) : enregistrer dans `/admin` ouvre une PR
`cms/<collection>/<slug>` ; `cms-auto-merge.yml` l'étiquette `cms`, la marque
prête et arme l'auto-merge squash ; GitHub la merge seul quand « build & test »
est vert ; Dokploy reconstruit. Rien n'est commité directement sur `main` (le
ruleset l'interdit). Après la GitHub App et ses secrets (section précédente),
une fois pour toutes :

```bash
R=mcouzinet/pauper-duel-commander

# 1. Supprimer la branche d'une PR mergée. PRÉREQUIS : le CMS nomme la branche
#    d'après l'entrée ; une branche restante entre en collision avec la
#    prochaine modification de la même entrée.
#    Ce réglage ne couvre pas les merges de l'auto-merge du CMS : c'est
#    cms-cleanup.yml qui supprime ces branches.
gh api -X PATCH repos/$R -F delete_branch_on_merge=true
gh api repos/$R --jq '.allow_auto_merge, .delete_branch_on_merge'   # true true

# 2. L'étiquette des PR du CMS (absente, la publication marche, sans tri).
gh label create cms -R $R --color 0E8A16 --description "Publication du CMS du comité"

# 3. Environnement production restreint à main, puis y déplacer le secret
#    (gh secret set lit la valeur sans l'afficher).
echo '{"deployment_branch_policy":{"protected_branches":false,"custom_branch_policies":true}}' \
  | gh api -X PUT repos/$R/environments/production --input -
gh api -X POST repos/$R/environments/production/deployment-branch-policies -f name=main -f type=branch
gh secret set DOKPLOY_DEPLOY_URL -R $R --env production
gh secret delete DOKPLOY_DEPLOY_URL -R $R          # l'ancien, au niveau du dépôt
gh workflow run deploy.yml -R $R                    # doit rester vert

# 4. Inviter chaque membre, droit Write (« push » dans l'API), ni Maintain ni Admin.
gh api -X PUT repos/$R/collaborators/<login> -f permission=push
```

Chaque membre accepte l'invitation, ouvre `https://pauperduelcommander.fr/admin/`
et autorise la GitHub App à sa première connexion. Guide à lui transmettre :
`docs/guide-comite.md`. Retirer un membre = retirer le collaborateur.

**Premier essai** (avec un compte de membre, pas celui du mainteneur) :

1. Modifier un tournoi passé (une virgule dans `details`) et enregistrer. Une PR
   `cms/tournaments/...` s'ouvre, reçoit l'étiquette `cms`, passe « prête »,
   auto-merge armé ; elle est mergée seule quand « build & test » est vert, le
   site est à jour une à deux minutes plus tard.
2. Enregistrer une decklist illégale (une carte bannie). « build & test » échoue,
   la PR reste ouverte avec un commentaire en français qui nomme la carte.
   Corriger la liste et réenregistrer : la PR se publie seule. Ou supprimer le
   brouillon dans `/admin`.
3. Garde-fou : pousser à la main une branche `cms/essai` qui touche `site/src/`,
   ouvrir sa PR. `cms-auto-merge` la commente « publication automatique
   suspendue » et l'auto-merge reste désarmé. Fermer la PR, supprimer la branche.
4. Conflits : `gh workflow run cms-auto-merge.yml` (le job quotidien) ne doit
   rien signaler s'il n'y a pas de PR `cms/...` en conflit.

À trancher au passage (`docs/cms-comite.md`, 11) : `gh pr ready` avec
`GITHUB_TOKEN` (étape « publication » de `cms-auto-merge`), effet de
`require_extra_approval_for_unattributed_changes` du ruleset, indentation des
JSON réécrits par le CMS, comportement de Sveltia quand une PR passe « prête ».

**Limites connues du circuit** :

- Un merge fait par l'auto-merge (armé avec `GITHUB_TOKEN`) ne déclenche aucun
  workflow : le site se met à jour (Dokploy écoute son application GitHub),
  mais le contrôle de prod de `deploy.yml` n'a lieu qu'au rebuild du lundi.
- Une PR en conflit n'a pas de CI, donc pas de commentaire d'échec : le job
  quotidien `conflits` (06:00 UTC) la commente, une fois par état de branche.
- Deux PR vertes séparément peuvent casser ensemble (« Require branches to be up
  to date » est décochée) : le build Dokploy échoue, l'ancien conteneur reste en
  ligne, la CI des PR suivantes est rouge jusqu'à correction.
- Le garde-fou « hors `site/content/` » protège d'une erreur, pas d'un membre
  Write malveillant (il peut merger lui-même une PR verte).

## Rollback

Revenir à un commit sain sur `main` (`git revert <commit-fautif>`, PR, merge) :
Dokploy redéploie. En urgence, Dokploy garde les déploiements précédents
(onglet Deployments → Rollback).

## Vérifications post-déploiement (smoke tests)

```bash
D=https://pauperduelcommander.fr

# Pages
curl -sI  $D/fr/ | head -1                       # 200
curl -sI  $D/fr/regles/ | head -1                # 200

# Redirections 301 des anciennes URLs WordPress (.htaccess racine)
curl -sI  $D/banlist/ | grep -i location         # -> /fr/banlist/
curl -sI  $D/          | grep -i location         # -> /fr/

# 404 + SEO
curl -sI  $D/nexiste-pas/    | head -1           # 404
curl -sI  $D/robots.txt      | head -1           # 200
curl -sI  $D/sitemap-index.xml | head -1         # 200
curl -sI  $D/favicon.ico     | head -1           # 200

# Validateur — deck valide, puis carte bannie
curl -sS -X POST $D/api/validate-deck.php \
  --data-urlencode "commander=Mother of Runes" \
  --data-urlencode "decklist=99 Plains"          # is_valid: true
curl -sS -X POST $D/api/validate-deck.php \
  --data-urlencode "commander=Mother of Runes" \
  --data-urlencode "decklist=98 Plains
1 Goliath Paladin"                               # ban_list, is_valid: false

# Internes verrouillés
curl -sI $D/api/lib/DeckValidator.php | head -1  # 403
curl -sI $D/api/data/banlist.json     | head -1  # 403
```

Si le validateur renvoie **503**, la ban list n'est pas trouvée
(`api/data/banlist.json` absent) — garde-fou volontaire, pas un faux positif.

## Déploiement manuel de secours

Si GitHub ne prévient pas Dokploy, relancer le build depuis le Mac :

```bash
node ~/Developer/infra/dokploy.mjs application.deploy applicationId=q7_GNl1ITUGW2tIsjM3TI
```

## Prévisualisation (staging)

`deploy-staging.sh`, à la racine, publie une branche sur
**staging.pauperduelcommander.fr** (Surge) avant qu'elle n'atteigne la prod. Il
construit le checkout depuis lequel on le lance, donc depuis le worktree de la
branche à montrer :

```bash
cd .claude/worktrees/<branche>
/chemin/vers/pdc/deploy-staging.sh
```

Statique seulement : le PHP (validateur, formulaires) ne tourne pas sur Surge, le
formulaire de soumission y est masqué, et un `robots.txt` interdit l'indexation.
Il faut s'être connecté une fois (`npx surge login`) ; le script ne manipule
aucun identifiant. `main` n'y passe que si on le lance depuis `main`, et le
script prévient.

## Limites connues

- **Le typage est vérifié sur PR, pas au déploiement.** `npm run check` est propre :
  **0 erreur, 0 avertissement, 2 hints** (mesuré le 5 novembre 2026, Astro 7 ;
  `npm run lint`, qui y ajoute `tsc --noEmit`, l'est aussi).
  `deploy.yml` ne lance pas `check` : c'est l'étape « Type check » de `ci.yml` qui
  le fait, et **une erreur de typage bloque le merge** — le job « build & test »
  est dans les required status checks du ruleset « Protect main » (depuis le
  18 août 2026), lequel n'a aucun bypass, admin compris. « Require branches to be
  up to date » est volontairement décochée : elle imposerait un rebase dès qu'une
  autre PR passe devant.
