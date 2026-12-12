# Veldra — ANTI_ABUSE.md

## Philosophie Anti-Abus

Veldra ne fonctionne pas avec une politique de bannissement classique.

Le principe est : **aucun ban définitif automatique**.

Un utilisateur ne doit pas être supprimé immédiatement.

Le système doit favoriser :

- la correction
- la compréhension
- la réhabilitation
- la transparence

Les sanctions sont uniquement des restrictions fonctionnelles.

---

## Système de confiance

Chaque utilisateur possède un niveau de confiance interne.

Nom : `trust_score`

Valeur : `0 → 1000`

Ce score n'est jamais affiché publiquement.

Il est calculé selon :

- ancienneté
- ratio
- temps de seed
- comportement
- réputation forum
- historique compte
- participation communauté
- bonus obtenus
- dons éventuels
- événements gagnés

---

## Facteurs positifs

### Seed

Récompense :

- temps de seed
- disponibilité fichiers
- partage régulier

Plus un utilisateur aide la communauté, plus son score augmente.

### Bonus seed

Les bonus de seed sont pris en compte. Exemples :

- longues périodes de seed
- seed de torrents rares
- maintien de torrents importants

Les bonus augmentent la confiance.

### Dons

Les dons ne donnent jamais de pouvoir injuste.

Un don peut apporter :

- reconnaissance
- badge
- avantages cosmétiques
- bonus communautaire

Un don ne protège pas contre les règles.

Un utilisateur qui triche reste soumis aux protections.

### Ancienneté

Un ancien membre possède une meilleure tolérance.

Exemple : compte de 5 ans + ratio excellent + historique propre = confiance élevée.

---

## Facteurs négatifs

Réduction du `trust_score` :

- ratio artificiellement manipulé
- activité suspecte
- multiples comptes
- abus système
- automatisation interdite
- comportements anormaux
- faux uploads
- spam forum

---

## Détection triche

### Ratio artificiel

Exemples :

- upload impossible
- progression anormale
- incohérences statistiques

### Multi-compte

Détection intelligente :

- comportements similaires
- connexions inhabituelles
- habitudes identiques

**Attention :** aucune décision automatique définitive. Uniquement augmentation du niveau de surveillance.

### Bots

Détecter :

- automatisation excessive
- requêtes anormales
- scraping
- abus API

**Implémenté** (verrous techniques transitoires, SECURITY.md — Anti-scraping) :

- plafond de connexions réussies par compte et par fenêtre (`LoginSuccessLimit`,
  défaut 6 / heure) : un bot qui se reconnecte en boucle est refusé poliment,
  sans que la fenêtre soit repoussée ;
- plafond de pages du catalogue par session (`ThrottleCatalog`, défaut
  60 / minute) : réponse HTTP 429 au-delà. Les flux RSS/Torznab sont exclus ;
- blocage des robots d'indexation et aspirateurs IA connus par User-Agent
  (`BlockIndexingBots`).

**Non implémenté** (exigerait des données, interdites par la politique Zero Log) :

- corrélation inter-comptes (multi-compte distribué) ;
- décision automatique de sanction : toujours laissée aux modérateurs.

---

## Système de niveaux de restriction

Aucun bannissement. Utiliser des niveaux.

### Niveau 0 — Normal

Accès complet.

### Niveau 1 — Surveillance

L'utilisateur ne remarque presque rien.

Actions :

- surveillance renforcée
- limitation légère

### Niveau 2 — Restrictions légères

Exemples :

- limitation upload
- limitation invitations
- réduction bonus
- limitation certaines fonctions communautaires

### Niveau 3 — Restriction téléchargement

L'utilisateur garde son compte. Mais :

- torrents invisibles
- recherche torrent limitée
- téléchargement impossible

Le forum peut rester accessible.

### Niveau 4 — Compte communautaire limité

Restrictions :

- pas d'upload
- pas de téléchargement
- pas d'invitation
- accès réduit aux fonctions

### Niveau 5 — Compte observation

Compte conservé.

Accès :

- profil
- messages système
- demande de réhabilitation

---

## Interdictions par module

Entre le compte normal et les niveaux de restriction globaux, un membre qui
détériore une seule activité (forum, jeux, messagerie privée) peut être coupé
de cette activité seulement — le reste du compte vit normalement.

- modules : `forum`, `games`, `messages` (table `module_bans`, une entrée par
  membre et par module) ;
- posées et levées depuis le dossier membre (`/administration/utilisateurs`),
  sous la permission `user.restrict`, dans la hiérarchie habituelle — un
  rôle ne sanctionne qu'un rôle de rang inférieur ;
- effet immédiat : création de sujet/réponse refusées au forum, lancement et
  **continuation** de partie refusés aux jeux (un membre interdit ne peut pas
  encaisser une partie commencée avant la sanction), envoi de messages privés
  refusé ;
- la réception des messages privés reste possible : l'interdiction coupe
  l'écriture, pas la lecture d'un échange qui concerne le membre ;
- chaque pose ou levée est notifiée au membre et tracée au journal de
  modération.

---

## Cacher les torrents

Un utilisateur détecté comme abusif ne doit pas voir :

- liste torrents
- recherche complète
- catégories
- pages téléchargement

Afficher une interface neutre. Exemple :

> "Votre compte est actuellement limité. Consultez votre espace membre pour plus d'informations."

---

## Pas de suppression automatique

Interdit :

- suppression compte automatique
- bannissement automatique
- perte définitive compte

Toujours conserver :

- historique minimal
- possibilité retour normal

---

## Réhabilitation

Un utilisateur peut retrouver ses droits.

Conditions possibles :

- temps écoulé
- comportement correct
- amélioration ratio
- participation forum
- validation staff

---

## Système d'avertissements

Créer `user_warnings`, contenant :

- raison
- date
- niveau
- expiration

Les avertissements peuvent expirer.

---

## Système de réputation

Prendre en compte :

**Positif**

- seed
- aide forum
- ancienneté
- dons
- événements
- contributions

**Négatif**

- abus
- triche
- spam
- comportement nuisible

---

## Protection contre abus staff

Même le staff doit respecter des règles.

Toutes les modifications sensibles nécessitent :

- permission
- justification
- historique technique minimal

---

## Bonus et récompenses

Le système doit être intelligent.

Un utilisateur avec beaucoup de seed, une ancienneté importante, des dons et une bonne réputation ne doit pas être traité comme un nouveau compte.

Le contexte complet doit être analysé.

---

## Intelligence anti-abus

Créer un système de score évolutif.

Exemple :

```
Trust Score =
    Seed
  + Ancienneté
  + Réputation
  + Bonus
  + Contribution
  - Suspicion
  - Abus
```

---

## Tables base de données prévues

```sql
user_trust

user_id
trust_score
risk_level
positive_score
negative_score
updated_at
```

```sql
user_restrictions

user_id
restriction_type
reason
created_at
expires_at
active
```

```sql
user_warnings

user_id
level
reason
created_at
expires_at
```

```sql
hit_and_runs

user_id
torrent_id
seedtime_required_seconds
deadline_at
status          -- pending | cleared | expired | waived | cancelled
sanction_level  -- 0 | 1 rappel | 2 avertissement | 3 avertissement sévère | 4 restriction
sanctioned_at   -- date de la sanction automatique
created_at
cleared_at
```

Le Hit & Run suit la même philosophie que les avertissements : l'expiration
d'une obligation (seed insuffisant après l'échéance — mesuré par le tracker,
qui voit le seed cesser d'avancer quand le torrent est supprimé) déclenche
une **sanction automatique**, tracée sur la ligne et proportionnelle à la
récidive :

- 1re infraction → **rappel**
- 2e → **avertissement**
- 3e → **avertissement sévère**
- puis restriction du compte, par paliers (`site.hr.sanctions.restriction_steps`) :
  4e → niveau 1 (surveillance), 5e → niveau 2 (restrictions légères),
  6e et au-delà → niveau 3 (**téléchargement bloqué**, poussé au tracker).
  `users.restriction_level` est élevée via GREATEST — une restriction plus
  forte posée par la modération n'est jamais écrasée.
- chaque infraction est oubliée 14 jours après son échéance
  (`site.hr.sanctions.decay_days`) ; les plus récentes restent comptées. La
  tâche `restriction-decay` (toutes les heures) fait alors redescendre le
  niveau d'autant, débloque le téléchargement au tracker si besoin, et ne
  touche jamais une restriction posée par le staff (`RestrictionDecayService`).

La sanction est idempotente : chaque infraction n'est sanctionnée qu'une fois
(`sanction_level` posé au moment de l'expiration), et les infractions levées
(waive) ne comptent plus dans la récidive. Le staff peut toujours lever une
dette : la levée est tracée par le changement de statut, sans suppression de
ligne — l'historique et la sanction appliquée restent lisibles.
(Implémentation : migrations 0070, 0071, 0082 et 0144, `HitAndRunService`, tâche
cron `hit-and-run`, pages membre et staff.)

Anti-faux-positifs :

- Un torrent retiré du catalogue (`status = 'removed'`) n'est plus annoncé par
  le tracker : ses obligations en cours sont **annulées** (`cancelled`) plutôt
  que laissées expirer — une dette qu'aucun seed ne peut éviter serait un faux
  positif. Le statut annulé se distingue de la levée : ce n'est pas une
  clémence, c'est l'obligation qui devient sans objet.
- Récupérer le `.torrent` ouvre l'obligation, mais ne prouve pas un
  téléchargement : un outil de cross-seed ou un *arr le récupère pour
  comparer, un client peut ne jamais rien recevoir. À l'échéance, si le
  tracker a vu le membre télécharger moins de
  `torrent.hr_min_download_percent` % du torrent (5 par défaut, réglable dans
  l'administration, 0 = désactivé) — jamais annoncé, cross-seed sur des
  données déjà présentes, client resté à zéro —, l'obligation est
  **annulée** (`cancelled`) au lieu d'expirer. Un tracker injoignable, lui,
  ne tranche rien : l'obligation attend la passe suivante.
- L'expiration n'est pas une amnistie : re-télécharger un torrent dont
  l'obligation a expiré (ou a été levée) la **réactive** avec une nouvelle
  échéance. La page de modération montre le torrent et le membre concernés.

---

## Règle finale

Veldra doit protéger la communauté sans détruire les comptes.

Objectif :

- Comprendre.
- Limiter.
- Corriger.
- Réintégrer.

Jamais punir définitivement automatiquement.

La confiance est gagnée avec le temps et peut être récupérée.
