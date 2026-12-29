# Éditer le site PDC : guide du comité

Adresse : **https://pauperduelcommander.fr/admin/**. Il faut un compte GitHub
invité sur le dépôt (demander au mainteneur). À la première connexion, GitHub
demande d'autoriser l'application du site : accepter.

## Enregistrer, c'est publier

Il n'y a pas de bouton à chercher : **« Enregistrer » met en ligne**. Le site
contrôle la modification (quelques minutes), puis la publie seul ; la page est à
jour une à deux minutes plus tard. Le bouton « Publier » fait la même chose, il
n'est pas nécessaire.

Tant que le contrôle n'est pas passé, l'entrée apparaît dans **Brouillons**.
Si elle y reste plus de dix minutes, lire la section « Ça n'a pas été publié ».

Chaque enregistrement est signé de votre nom et conservé : une erreur se
corrige en rééditant l'entrée, et le mainteneur peut toujours revenir en
arrière.

## Ce que vous pouvez éditer

| Rubrique | Pour quoi faire |
|---|---|
| Tournois | annoncer un tournoi (date à venir), puis y ajouter top 8, classement et méta |
| Decklists | publier une liste (celles du top 8, en général) |
| Ban list | les cartes bannies, et la date de la dernière annonce |
| Annonces | le texte d'une annonce du comité (fr, en, it) |
| Règlement | le texte du règlement et la FAQ, en trois langues |

## Les règles à connaître

**Noms de cartes : l'orthographe exacte de Scryfall, en anglais.** Copier le
nom depuis scryfall.com (« Lightning Bolt », pas « lightning bolt » ni « Éclair »).
Le site compare des noms : une faute, et la carte n'est pas reconnue. Une paire
de généraux s'écrit `Général // Partenaire`. Un général inconnu : `???`.

**Decklists d'abord, tournoi ensuite.** Dans un tournoi, le choix « Decklist »
ne propose que les listes déjà en ligne. Enregistrer les decklists du top 8,
attendre qu'elles soient publiées, **recharger `/admin`**, puis remplir le top 8.

**Une decklist illégale n'est jamais publiée.** Chaque liste enregistrée est
passée au validateur PDC (général, ban list, exemplaire unique, couleurs, légalité Pauper, 99 cartes ou 98 avec un partenaire).
Si elle ne passe pas, rien n'est mis en ligne et vous recevez un commentaire
(voir plus bas). Une carte par ligne, quantité puis nom : `1 Lightning Bolt`.
Sans le général.

**Une annonce de ban, c'est deux enregistrements.**
1. **Ban list** : ajouter ou retirer la carte (en tant que général, ou dans le
   deck) et mettre à jour la date. C'est ce que lit le validateur.
2. **Annonces** : créer l'annonce (date, source, changements, explications en
   français et en anglais ; l'italien manquant s'affiche en anglais). C'est ce
   que lisent les joueurs.

L'une sans l'autre : soit le validateur refuse une carte sans explication, soit
l'annonce affiche un ban que le validateur ignore.

**Le détail d'un tournoi est en français, une seule fois.** Horaires, prix,
lots : le même texte s'affiche dans les trois langues, c'est voulu.

**Le classement et la méta comptent les mêmes joueurs.** Un bilan compte tous
les matchs, phase finale comprise (ex. `4-1-0`). La méta liste tous les
généraux joués, top 8 compris.

## Ce que modifier le règlement ne change pas

Le texte du règlement est de l'affichage. **Le validateur de decks applique ses
règles dans le code** : changer un nombre ou une règle dans le texte ne change
pas ce que le validateur accepte. Même chose pour la ban list : c'est la rubrique
Ban list qui compte, pas le texte des annonces. Pour une nouvelle règle de
construction, prévenir le mainteneur.

Les trois premières sections du règlement gardent leur place (des liens
pointent dessus), et l'article 2.7 garde son numéro (il reçoit le lien vers la
ban list).

## Ça n'a pas été publié

Vous recevez une notification GitHub (mail) et un **commentaire en français**
sur la demande de publication (le lien est dans le brouillon, dans `/admin`).

- **« Decklists refusées »** : le commentaire nomme la liste et la règle
  enfreinte. Corriger l'entrée dans `/admin` et réenregistrer : le contrôle
  repart, et la publication se fait seule s'il passe.
- **« Le contrôle du site a échoué »** : ce n'est pas forcément votre faute
  (Scryfall injoignable, par exemple). Prévenir le mainteneur.
- **« Publication bloquée : conflit »** : quelqu'un a modifié la même chose
  entre-temps. Prévenir le mainteneur, ou supprimer le brouillon dans `/admin`
  et refaire la saisie.
- **« Publication automatique suspendue »** : la demande touche autre chose que
  le contenu. Elle attend le mainteneur, rien à faire.

En cas de doute, ne rien supprimer : prévenir le mainteneur avec le lien du
brouillon.
