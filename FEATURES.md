# Veldra — FEATURES.md

## Vision générale

Veldra est un tracker privé nouvelle génération.

L'objectif est de créer une communauté numérique moderne, intuitive, sécurisée et agréable.

Le site doit être plus qu'un simple catalogue de torrents.

Il doit être une véritable plateforme communautaire avec :

- partage
- entraide
- discussion
- récompenses
- progression utilisateur
- outils intelligents

---

## Authentification

### Système sans email

Aucune adresse email.

Connexion uniquement avec :

- pseudo
- mot de passe

Le code secret numérique n'existe plus. Les codes de récupération à usage
unique, remis à l'inscription, restent la seule voie de secours ; la page qui
les affiche exige de cocher « J'ai conservé mes codes » avant de continuer.

La double authentification par application (TOTP) est obligatoire pour le staff
(administration, modération) et facultative pour les membres : Paramètres →
Sécurité → Double authentification. Voir SECURITY.md.

### Lien vers la migration des anciens comptes

Sous le formulaire de connexion, un lien « Migrer mon ancien compte » mène à la
page de migration du serveur dédié (la migration elle-même ne se fait pas sur ce
site). Il n'apparaît que si `MIGRATION_PUBLIC_URL` contient une adresse HTTPS
nette (`MigrationLink`) : vide, ou illisible (HTTP, identifiants dans l'adresse,
guillemets…), le lien disparaît. Le contrôle d'accès au pilote reste sur le
serveur de migration, après l'identification.

### Connexion par téléphone

Facultative : Paramètres → Sécurité → « Connexion avec le téléphone ». Depuis la
page de connexion, « Se connecter avec mon téléphone » affiche un QR code à
confirmer dans l'application, sans retaper le mot de passe.

### Réinitialisation de l'accès par le staff

Fiche d'un membre (Administration → Utilisateurs) → « Réinitialiser l'accès » :
émet un code de récupération à usage unique, affiché une seule fois, à
transmettre au membre qui a tout perdu. Voir SECURITY.md.

### Inscription

Lors de la création du compte, demander :

- pseudo
- mot de passe
- confirmation mot de passe
- acceptation règlement

Vérifications :

- pseudo disponible
- mot de passe sécurisé
- protection anti-bot

**Afficher le mot de passe** : chaque champ de mot de passe du site (connexion,
inscription et sa confirmation, récupération, réglages) porte un œil qui
affiche ou masque ce qui est tapé (`password-toggle.js`, ajouté par le script :
sans JavaScript, le champ reste un champ de mot de passe ordinaire). Le champ
redevient masqué à l'envoi du formulaire.

### Anti-scraping

Le site est privé, mais un compte légitime peut servir à aspirer le catalogue.
Deux verrous transitoires, entièrement volatils (politique Zero Log) :

- **Plafond de connexions réussies** (`LoginSuccessLimit`) : au-delà de
  6 connexions RÉUSSIES par compte et par heure (défaut réglable
  `AUTH_SUCCESS_MAX_PER_WINDOW`), la connexion est refusée poliment et la
  session refermée. Un humain ne dépasse jamais ce plafond ; un bot qui se
  reconnecte en boucle (ex. toutes les 15 minutes) finit bloqué jusqu'à
  l'expiration de la fenêtre.
- **Plafond de pages du catalogue** (`ThrottleCatalog`) : au-delà de 60 pages
  par session et par minute (défaut réglable `SCRAPE_MAX_PER_WINDOW`), le
  catalogue répond HTTP 429. Les flux RSS et Torznab sont exclus : ils sont
  faits pour être consommés par des clients.

Les compteurs vivent dans le cache volatile, sous forme d'empreintes hachées
salées par la clé applicative : aucun pseudo en clair, aucune IP, aucune donnée
persistée. La fenêtre n'est pas repoussée par un flot continu : le blocage
expire tout seul.

Limite assumée : le compteur de connexions est par compte ; une aspiration
répartie sur de nombreux comptes n'est pas détectée, la corrélation exigerait
d'enregistrer des données interdites.

---

## Profil utilisateur

### Page de profil

Chaque membre a une page de profil (`/profil/pseudo/<pseudo>`). Son pseudo y
mène partout où il apparaît : chat, mentions, recherche, forum (auteur d'un
sujet ou d'un message) et messagerie. Le profil montre le rôle, l'ancienneté,
les badges, la réputation, les teams et les publications récentes ; le
partage, le ratio et le temps de seed ne s'affichent que si le membre a activé
« Afficher mes statistiques » (voir SECURITY.md). Un compte supprimé n'a plus de
page. Les membres ordinaires n'ont que le profil et les dernières publications. Sur le
profil d'un autre membre, le staff voit en plus une carte « Modération » qui ne
propose que ce que ses droits permettent : « Dossier du membre » (accès
administration), « Avertir ce membre » (`moderation.warn`, formulaire
d'avertissement prérempli) et le niveau de restriction (`user.restrict`).

### Mentions dans le chat

Taper « @ » suivi d'au moins deux lettres propose les pseudos correspondants
(recherche de membres du site), au-dessus du champ de saisie. Flèches pour
choisir, Tab ou Entrée sur une proposition pour l'insérer, Échap pour fermer ;
Entrée envoie toujours le message quand aucune proposition n'est visée.

### Images dans le chat

Le bouton « image » à gauche du champ de saisie (ou un collage depuis le
presse-papiers) envoie une image dans le salon actif, avec le texte déjà saisi
comme légende. JPEG, PNG, GIF ou WebP, 5 Mo au maximum ; une image au plus par
message, 3 images par membre et par tranche de 5 minutes.

L'image est recompressée en WebP (1280 px au plus) : les métadonnées, position
GPS comprise, disparaissent et le fichier servi est forcément une image. Elle
est rangée dans `storage/uploads/chat`, servie par `/chat/image/{fichier}` aux
seuls membres connectés (le nom est vérifié en base), et ouvre l'original dans
un nouvel onglet au clic. Un message peut n'avoir qu'une image, sans texte.

Une image vit autant que son message : retirée du disque à la suppression (par
son auteur ou un modérateur du forum), à la purge de rétention du chat (7 jours
par défaut) et, pour les fichiers sans message, au balayage de la tâche de
purge. Les comptes en lecture seule ou réduits au silence ne peuvent pas en
envoyer. Les images sont signalables comme n'importe quel message.

### Alertes du chat

Option personnelle, **désactivée par défaut** (menu du compte → Confort →
« Alerter des nouveaux messages du chat »). Activée, le navigateur interroge
`/chat/nouveaux` toutes les 20 secondes tant que le chat n'est pas sous les
yeux du membre et signale les nouveaux messages des autres : pastille sur le
bouton du chat, compteur dans le titre de l'onglet et, si le membre l'accepte,
notification du navigateur. La position de lecture reste dans le navigateur :
le serveur n'enregistre rien (Zero Log).

### Mes envois

La page privée `/mes-envois` liste, paginée (25 par page), tout ce que le membre a
uploadé, quel que soit l'état (en ligne, en attente, refusé ou retiré). Elle ne
montre jamais les envois d'un autre membre. Lien depuis le profil et depuis la
page de publication.

Un champ de recherche cherche dans les titres de ses propres envois : tous les mots
doivent y figurer, séparateurs ignorés (« c'est la famille » retrouve
`C.Est.La.Famille.S08E01…`). Le filtre « Sans seedeur » (`?filtre=sans-seedeur`)
n'affiche que les envois en ligne à zéro seedeur ; c'est la page vers laquelle
renvoie l'alerte d'essaim groupée, pour voir lesquels sont concernés.

### Personnalisation profil

Dans Paramètres → Profil, un membre peut changer son pseudo après confirmation
de son mot de passe. Le nouveau pseudo sert à la
connexion. Les publications et les droits restent liés au même compte.
Les anciens pseudos sont réservés pour empêcher leur réutilisation.

L'utilisateur peut choisir :

- avatar
- bannière
- thème
- signature forum
- préférences interface

---

## Tableau de bord utilisateur

Créer un dashboard intelligent.

Afficher :

- résumé compte
- ratio actuel
- torrents actifs
- messages récents
- notifications
- progression niveau
- objectifs
- recommandations

---

## Système de niveau

Créer un système XP.

L'utilisateur gagne de l'expérience grâce à :

- seed
- aide communauté
- participation forum
- ancienneté
- événements

Niveaux :

- débutant
- membre
- confirmé
- expert
- vétéran
- légende

Les niveaux peuvent débloquer :

- badges
- personnalisation
- avantages communautaires

---

## Système de badges

Créer des badges. Exemples :

- **Seed Master** — pour gros temps de seed
- **Veteran** — pour ancienneté
- **Helpful** — pour aide forum
- **Upload Hero** — pour contributions importantes
- **Community Star** — pour réputation

---

## Système de ratio

Après 500 publications distinctes validées, le compte conserve le ratio
illimité, même lorsque des torrents quittent le catalogue. Le seuil de ratio
au téléchargement et les alertes associées sont levés. Les transferts restent
comptabilisés, et les restrictions ainsi que les obligations de seed
continuent de s’appliquer. Le compteur démarre avec les torrents actifs lors
de l’installation de cette règle.
Le déploiement des fichiers seul conserve le seuil habituel jusqu’à
l’application de la migration SQL.

Le ratio est un élément central.

Calcul : `upload / download`

Afficher :

- ratio actuel
- historique
- évolution
- classement

Le ratio est un **solde par tranches de 10 Gio** : `(envoyé − reçu) ÷ 10 Gio`.
10 Go partagés donnent 1, 10 Go téléchargés retirent 1, et 500 Go de solde net
sont nécessaires pour atteindre 50 (`User::ratio()`). Un nouveau compte reçoit
150 Gio d'upload crédité (`user.initial_buffer`), soit un ratio de 15. Une division envoyé ÷ reçu
s'envolait dès que le téléchargement était faible. Les badges de ratio portent
sur l'upload réel seul, pour que le buffer offert à l'inscription ne les donne pas.

L'upload crédité (acheté avec les points bonus) s'ajoute à l'upload réel pour
le calcul du ratio : il vit dans un compteur séparé (`credited_upload`) qui
survit aux synchronisations du tracker (voir « Bonus points »).

Le tableau de bord expose un **détail du ratio** (page « Détail du ratio ») :
la contribution de chaque torrent au compte — upload, download, temps de seed,
premières et dernières activités — jointe aux titres du catalogue. Ce sont des
compteurs agrégés par torrent (jamais un historique), conformes à la règle
Zero Log ; ils proviennent du tracker via l'API interne.

---

## Hit & Run

Chaque téléchargement d'un torrent **privé** crée une obligation : seed un
temps donné avant une échéance.

Configuration (`config/site.php`) :

- `site.hr.seedtime_seconds` — temps de seed exigé (défaut : 259200 s = 72 h)
- `site.hr.grace_days` — délai accordé pour l'atteindre (défaut : 7 jours)
- `site.hr.evaluate_minutes` — fréquence d'évaluation par le cron (défaut : 6 h)
- `site.hr.skip_on_freeleech` — les téléchargements gratuits ne créent pas
  d'obligation (défaut : true)
- `site.hr.sanctions` — grille des sanctions automatiques :
  - `restriction_from` — nombre d'infractions à partir duquel la restriction
    est posée (défaut : 4)
  - `restriction_level` — niveau de `users.restriction_level` appliqué
    (défaut : 1, cumulatif via GREATEST : jamais abaissé)

Cycle de vie d'une obligation :

- `pending` — téléchargement effectué, échéance en cours
- `cleared` — seed suffisant atteint avant l'échéance
- `expired` — échéance dépassée sans seed suffisant
- `waived` — levée par le staff
- `cancelled` — annulée : torrent retiré du catalogue, obligation sans objet

Fonctionnement :

- L'obligation est créée au téléchargement (génération du fichier .torrent)
  et n'est jamais dupliquée : re-télécharger un même torrent n'empile pas.
  Une obligation expirée ou levée, en revanche, **renaît** avec une nouvelle
  échéance : l'expiration n'est pas une amnistie.
- Un torrent retiré du catalogue ne laisse aucune dette derrière lui : ses
  obligations en cours sont annulées (`cancelled`), puisque plus rien n'est
  annoncé par le tracker et que le seed devient impossible — éviter le faux
  positif.
- Un téléchargement gratuit ne crée pas d'obligation : torrent marqué
  freeleech, freeleech global en vigueur ou freeleech personnel du membre.
  Exiger du seed sur ce que le site offre (y compris le freeleech automatique
  du swarm rescue) serait un faux positif.
- Le **seed réel est mesuré par le tracker** et relu via l'API interne
  (`/api/internal/users/{id}/torrents`) : la politique vit côté web, la
  télémétrie côté tracker, sans accès croisé aux bases (SECURITY.md).
- Une tâche cron (`hit-and-run`) évalue les obligations en attente :
  seed suffisant → clôturée ; échéance dépassée → **infraction** :
  statut `expired`, **sanction automatique** (voir grille) tracée sur la
  ligne (`sanction_level`, `sanctioned_at`) et **notification** au membre,
  nommant le torrent concerné. Le rapport de la passe cite les torrents
  expirés et le nombre de sanctions (identifiants uniquement : règle Zero
  Log) ; la page de modération montre les titres.
- **Sanction automatique à l'expiration** (recidivism, compté sur les
  infractions `expired` non levées) : 1re → rappel ; 2e → avertissement ;
  3e → avertissement sévère ; à partir de la 4e → **restriction du compte**
  (`users.restriction_level`, via GREATEST — une restriction plus forte
  posée par la modération n'est jamais écrasée). La levée (waive) retire la
  ligne du passif et du compte des infractions.
- Pas d'obligation sans vrai téléchargement : à l'échéance, un membre qui n'a pas téléchargé
  au moins `site.hr.min_download_percent` (5 %) de la taille du torrent est levé sans
  sanction. Récupérer un .torrent sans l'injecter, ou couper après quelques ko, ne fait
  pas une dette. À 5 % ou plus, l'obligation tient (sursis, expiration, sanction).
- Page membre : tant que le tracker n'a pas vu le seuil téléchargé, l'obligation s'affiche
  « En attente » en gris (« Rien téléchargé pour l'instant »), sans décompte ni alarme ; elle
  passe en « En cours » avec son décompte au vrai téléchargement. Tracker muet : état neutre.
- **Rappel avant échéance** : la même tâche envoie au membre une notification
  « Rappel Hit & Run » quand l'échéance d'une obligation encore en cours tombe
  dans les `site.hr.reminder_hours` (24 h) — avant, il n'apprenait sa dette
  qu'une fois sanctionné. Un seul rappel par échéance (`hit_and_runs.reminded_at`) ;
  un sursis ou une obligation renouvelée remet le compteur à zéro. L'évaluation
  passe avant le rappel : une obligation remplie n'en reçoit pas. Pas de rappel
  non plus tant que le tracker n'a pas vu de vrai téléchargement (cross-seed :
  l'obligation sera levée à l'échéance) ni si le tracker est muet — le rappel
  part alors à une passe suivante. Le lien de la notification mène au torrent.
- La levée (waive) par le staff reste possible : elle retire la dette du
  passif du membre (réhabilitation). Voir ANTI_ABUSE.md.
- Les torrents publics, qui gardent leur swarm d'origine, ne font pas l'objet
  d'une telle exigence.

Pages :

- Une obligation en cours dont l'échéance est passée affiche « vérification au prochain passage automatique » au lieu de « Reste X de seed » et « Plus atteignable » : la tâche ne tourne que toutes les quelques heures.
- membre : `/parametres/hit-and-run` — **infractions** par défaut (sanction
  appliquée, avec date), historique complet via l'onglet « Historique »
  (progression du seed relevée en temps réel, échéances, statuts)
- staff : `/moderation/hit-and-run` (permission `moderation.warn`) — liste
  filtrable par statut et par **membre** (`?membre=` : pseudo ou début de
  pseudo, sans casse), **infractions par défaut** avec leur sanction et le
  **seed réellement réalisé** (relevé au tracker), levée des dettes. Une obligation en cours affiche l'état de seed relevé en direct
  par le tracker : « En seed » avec le **seed restant** (décompté à la minute
  dans la page), ou « En attente de seed » si le membre n'a pas de pair en
  seed actif. Tracker muet : « En cours », sans reste affiché. Les relevés
  (`seeded-by` par ligne, `users/{id}/torrents` par membre) partent de front.
- profil d'un membre : un encart **Hit & Run** (15 dernières obligations,
  statut, sanction, échéance, compteurs) visible des seuls modérateurs
  (`moderation.warn`) et administrateurs (`admin.access`), jamais du membre
  lui-même ; il renvoie vers la page staff filtrée sur le membre. Aucun appel
  au tracker pour l'afficher.

---

## Bonus points

Créer une monnaie interne communautaire.

Gagnée par :

- seed (proportionnel au temps de seed, multiplié par la réputation)
- événements
- récompenses
- participation

Paliers quotidiens du seed : les points de seed (et de seed rare) gagnés dans
la journée (points bruts, avant amortissement) comptent au taux plein jusqu'à `bonus.daily_full_limit` (2000 par
défaut), à `bonus.daily_half_percent` % (50) jusqu'à `bonus.daily_half_limit`
(5000), puis à `bonus.daily_over_percent` % (10). Le compteur repart à minuit
(heure de la base) ; `bonus.daily_tiers_enabled` coupe le mécanisme. Un gain
amorti à zéro avance quand même la base de seed. Ne s'applique qu'aux gains à
venir. Voir `Services/Bonus/DailyTiers`.

Utilisable pour :

- bonus ratio : conversion de points en upload crédité sur la page
  Récompenses (`/recompenses`), au taux `bonus.points_per_gb` points par
  giga-octet — taux affiché avant conversion, solde revérifié côté serveur,
  achat atomique (verrou de ligne) et enregistré au registre `bonus_events`
  (motif `spend`)
- freeleech personnel
- récompenses
- mini-jeux (`/mini-jeux`) : divertissement payé en points bonus

### Mini-jeux

L’encaissement clôture la partie de Mines ou de Tower dans la même transaction
que le crédit des points. Le Jackpot met à jour son pot avec le règlement de
la mise et du gain.

Treize jeux d'argent, joués avec les points bonus. Chaque partie coûte des
points (tarif configurable en administration) et peut en rapporter. Le RTP
(retour théorique) est volontairement inférieur à 100 % : sur la durée, les
jeux consomment des points — ils ne sont pas une source de revenu.

- **Pile ou Face** (10 pts) : pile ou face, 50 % de chance, gain 1,8× la mise.
  Animation : pièce 3D qui saute et tourne.
- **Dés** (20 pts) : deux dés de 1 à 6, pariez sur la somme (2-12), gain 7× la
  mise. Animation : deux dés 3D qui roulent et rebondissent.
- **Roulette** (25 pts) : rouge (18/37), noir (18/37), vert (1/37). Rouge et
  noir paient 1,8×, le vert paie 8×. Animation : roue européenne 37 segments.
- **Machine à sous** (15 pts) : trois rouleaux de six symboles. Trois
  identiques : 6× la mise. Deux identiques : 0,3×. Animation : rouleaux.
- **Mines** (30 pts) : grille 5×5, 5 mines cachées. Chaque case sûre
  multiplie la mise par 1,15. Animation : grille qui se révèle case par case.
- **Crash** (20 pts) : un multiplicateur monte. Fixez une cible (1,5× à 10×).
  Si le crash survient avant, tout est perdu. RTP 97 %. Animation : courbe.
- **Plinko** (15 pts) : une bille tombe à travers 10 rangées de clous. Les
  bords paient 5×, le centre 0,2×. Animation : bille qui rebondit.
- **Scratch Card** (20 pts) : grille 3×3, 8 lignes gagnantes. 3 symboles
  identiques sur une ligne : 5× la mise. Animation : grille qui se gratte.
- **Blackjack** (30 pts) : hit ou stand. Le croupier tire à 17. Gain 2× la
  mise, égalité rembourse. Animation : cartes distribuées une par une.
- **Wheel of Fortune** (25 pts) : 8 segments pondérés, du ×0 au ×3.
  Animation : roue qui tourne.
- **Higher / Lower** (15 pts) : une carte (1-100) est montrée. La suivante
  sera-t-elle plus haute ou plus basse ? Gain 1,8×. Animation : cartes.
- **Keno** (20 pts) : choisissez 5 numéros parmi 40. 20 sont tirés. 5/5
  rapporte 50× la mise. Animation : numéros qui s'illuminent.
- **Lucky Boxes** (25 pts) : 3 coffres parmi 12 s'ouvrent. Chacun contient
  un multiplicateur (0 à 10). Animation : coffres qui s'ouvrent.

Sécurité :

- Le solde est vérifié sous verrou de ligne (transaction atomique) : pas de
  partie sans solde, pas de double débit.
- Les comptes restreints ne peuvent pas jouer.
- Les coûts et l'activation viennent des réglages d'administration
  (`games.enabled`, `games.coinflip_cost`, etc.).
- Les requêtes AJAX reçoivent le résultat en JSON (pour les animations) ;
  les requêtes classiques reçoivent une redirection avec flash.
- Le résultat du tirage est inclus dans la réponse (`data`) pour que le
  client puisse animer le résultat réel.

---

## Système Freeleech

Support :

- freeleech global (tous les torrents, activable par le staff)
- freeleech hebdomadaire automatique (récurrent, jour configurable)
- freeleech torrent (par uploader autorisé)

Afficher clairement :

- raison (ex. « Mercredi freeleech »)
- jour concerné
- fin du freeleech ponctuel si posé

Réglages (contrôlables par l'admin, table `settings`) :

- `torrent.freeleech_global` : freeleech global actif
- `torrent.freeleech_reason` : raison affichée
- `torrent.freeleech_until` : fin du freeleech ponctuel
- `torrent.freeleech_weekly` : freeleech hebdomadaire automatique
- `torrent.freeleech_weekday` : jour de la semaine (1 = lundi … 7 = dimanche, défaut 3 = mercredi)

### Impact réel sur le ratio

Le freeleech n'est pas décoratif : le tracker est informé et ne débite pas le
download pendant l'événement.

- à la publication, le marquage `is_freeleech` du torrent part au tracker
  (`POST /api/internal/torrents`) ;
- `bin/sync-stats` pousse l'état de l'événement (actif, fin, jour hebdo) à
  chaque passe (`POST /api/internal/freeleech/event`) ;
- le tracker décide à chaque annonce (FreeleechResolver) : upload et temps de
  seed restent crédités, download non. Le pair conserve ses totaux bruts, seul
  l'écart postérieur à l'événement est débité.

Voir TRACKER_ENGINE.md → « Freeleech » pour le détail de l'API interne.

---

## Torrents

Chaque torrent possède :

- titre
- description
- catégorie
- tags
- taille
- fichiers
- uploader
- date ajout
- seeders
- leechers
- hash
- historique

### Catégories et sous-catégories

Hiérarchie à deux niveaux (`parent_id` auto-référencé) :

- catégories de niveau 0 : Films, Séries, Musique, Jeux vidéo, Logiciels, Livres & BD, Autres
- sous-catégories : chaque parent porte ses feuilles (ex. Films → Action, SF, Comédie…)
- un torrent appartient à une seule catégorie, parent ou feuille

Filtrage (`/torrents?categorie=slug`) :

- sélectionner un parent affiche le parent **et** ses sous-catégories
- sélectionner une sous-catégorie ne remonte que ses torrents
- le compteur d'un parent inclut les torrents de ses sous-catégories
- slugs préfixés par le parent (ex. `films-action`) : lisibles et stables

Affichage :

- le sélecteur de filtre regroupe les sous-catégories par parent (`<optgroup>`)
- le fil d'Ariane du détail affiche Parent › Sous-catégorie
- les cartes du catalogue affichent « Parent · Sous-catégorie »

### Contenu adulte

Une catégorie peut être marquée adulte (`torrent_categories.is_adult`), c'est le
cas de « XXX ». Le marquage vit sur la catégorie, pas sur chaque torrent : décider
le statut adulte par release exigerait un jugement par ligne, alors qu'une
catégorie est une déclaration unique.

Le masquage est une **préférence de compte**, pas une permission : `display.hide_adult`,
réglable dans **Paramètres → Affichage**. Désactivée (défaut), tout est visible.

Quand un membre l'active :

- la catégorie adulte disparaît de la barre des catégories du catalogue ;
- ses torrents disparaissent du catalogue, de la recherche, des favoris, des
  listes de team et des vitrines de l'accueil ;
- la fiche, le NFO et le téléchargement du fichier .torrent sont introuvables
  (404), même par URL directe.

Un visiteur non connecté n'a pas de préférence : il voit le contenu adulte,
comme un compte sans masquage.

### Pochette dans la liste

En présentation « Cartes », chaque torrent affiche une petite pochette (64 × 96 px)
sous le titre, à gauche des infos : l'affiche du torrent, posée par TMDB quand
elle a été ajoutée à l'envoi ou par le rattrapage. Sans survol possible au toucher,
c'était la seule façon de la voir.

- Au clic ou au toucher, la pochette s'ouvre en grand dans une fenêtre unique
  (`<dialog>`, fermeture par Échap, par le fond ou par « Fermer »). Le grand aperçu
  au survol ne reste que pour les membres qui ont désactivé la pochette (voir plus bas).
- Le titre garde toute la largeur de la carte, jamais rogné par la pochette : celle-ci
  ne prend la place que des lignes d'infos, déjà aussi hautes qu'elle. Il n'est plus limité à deux lignes : il s'affiche en entier,
  la carte grandit au besoin. Réglage désactivé, la limite d'origine revient.
- Un torrent sans image garde un cadre en pointillés avec sa catégorie : les cartes
  restent alignées.
- Réglage « Afficher les pochettes dans la liste » dans le menu du compte
  (`display.list_covers`, activé par défaut). Désactivé, l'attribut
  `data-no-list-covers` sur la racine masque la pochette et rend à la carte sa
  disposition d'origine, sans recharger la page.
- Seule une image en hauteur (l'affiche) sert de pochette ; une capture en largeur laisse le cadre vide. Le survol garde la première capture.
- Images agrandies au clic ou au toucher, dans la même fenêtre que la pochette (élargie pour les images) : les images des messages, des sujets du forum et des annonces, et les captures d'écran de la fiche d'un torrent. Une image qui est déjà un lien garde son lien ; Ctrl, Maj ou Cmd sur une capture ouvrent le fichier à part. Échap, le fond ou « Fermer » referment. Rien n'est enregistré (Zero Log).
- La tâche `tmdb-posters` (toutes les 5 min, 10 torrents par passage) pose l'affiche TMDB
  des torrents à fiche TMDB qui n'ont que des captures : elle est ajoutée après les
  captures, hors plafond, et la première image du survol ne change pas. Un film sans
  affiche chez TMDB est réessayé au bout de 7 jours (`tmdb_poster_checked_at`).
- La tâche `music-covers` (toutes les 5 min, 5 torrents par passage) pose la pochette des torrents de musique en ligne qui n'ont **aucune** image (`MusicCoverBackfillService`) : l'album est cherché chez iTunes, et la pochette n'est posée que si chaque mot de l'artiste et de l'album figure dans le titre du torrent (`MusicCoverMatcher`). Seules les mentions d'édition (Deluxe, Remastered, « - EP »…) sont ignorées : « (White Album) » fait partie du titre, pour ne pas confondre deux albums du même groupe. Un album introuvable est réessayé au bout de 14 jours (`cover_checked_at`) ; si iTunes est injoignable ou limite ses appels, la passe s'arrête sans rien marquer. Aucun titre n'est journalisé (Zero Log).
- À l'envoi, la fiche TMDB (et l'affiche si le torrent n'a aucune image) est cherchée tout de suite, y compris pour une publication en attente, au lieu d'attendre la prochaine passe du rattrapage. Si TMDB ne répond pas, l'envoi réussit quand même et le rattrapage reprend.
- Recherche TMDB automatique : un titre exact est exigé, sauf si le nom porte une année et que le dernier mot seul est faux (« Dumb and Dumber De » pour « … To », titre d'au moins trois mots) : le film de la même année, seul de son espèce, est alors retenu ; en cas de doute, aucune fiche (choix manuel possible).
- Musique : « Retrouver l'œuvre » interroge MusicBrainz d'abord (album, artiste, année), iTunes en repli quand il ne trouve rien ou ne répond pas (il limite parfois ses appels : réponse 503) : d'abord par album, avec la pochette (CDN d'Apple, en plus de celui de TMDB, seuls hôtes d'images acceptés), puis par morceau pour un fichier seul. Sans MusicBrainz, l'album n'a pas d'identifiant, donc pas de lien sur la fiche. L'album choisi enregistre son identifiant MusicBrainz (UUID, colonne `musicbrainz_id`, corrigeable à la modification) et la fiche affiche un lien « MusicBrainz » vers la page de l'album, à côté de TMDB et IMDb. Seul un UUID devient un lien. La requête part vers un service externe, comme pour TMDB et iTunes : rien n'est journalisé (Zero Log). Discogs n'est pas repris : il demande une clé d'API.
- Panneau « Retrouver l'œuvre » (page de modification d'une publication) : quand aucune correspondance ne commence par le titre cherché, un conseil invite à essayer le titre original (un film récent ou étranger n'a parfois que celui-là chez TMDB, ex. « Assaut » → « Onslaught »). Le conseil s'ajoute au nombre de correspondances, il ne filtre rien.
- Avec la pochette affichée, l'aperçu flottant au survol est coupé en présentation Cartes : il recouvrait la carte et gênait pour cliquer. Réglage désactivé, il revient.
- Pochette affichée, sur écran large (≥ 48 rem), chaque torrent tient sur une ligne pleine largeur (accueil, catalogue, recherche) : pochette à gauche, titre sur une seule ligne le plus souvent, infos dessous, compteurs à droite. En dessous de cette largeur, la carte garde sa disposition à deux colonnes. Pochette désactivée, l'ancienne grille de cartes revient.
- Les présentations « Liste » et « Galerie » ne changent pas.

### Titres à la convention (tâche automatique)

- Quand un titre ne peut pas être rangé sans rien perdre, la tâche corrige quand même la ponctuation (points en double, « .-. » devant le groupe) et retire l'extension de fichier collée à la fin (`.mkv`, `.mp4`…) ; aucun mot n'est déplacé ni retiré. Elle ne passe que sur les publications en ligne.
- Complétion depuis la fiche : quand le titre n'a ni langue ni source et que la fiche les connaît sans ambiguïté, la tâche les glisse à leur place dans la convention (langue avant la résolution, source après la résolution et la plateforme). Exemple : `From.S03.2024.2160p.H265` devient `From.S03.2024.VFF.2160p.WEB-DL.H265` pour une fiche « VFF (France) » et « WEB-DL ». Rien de ce que le titre disait n'est déplacé ni retiré. Les codecs de la fiche (audio commun puis vidéo : `AAC.x265`) sont ajoutés en fin de titre, juste avant le `-GROUPE`, seulement quand le titre n'en nomme aucun, que la fiche a un seul codec vidéo connu de la convention (un seul codec audio, sinon seul le codec vidéo est ajouté) et que le titre a une résolution. Elle n'ajoute rien quand la fiche se contredit (deux sources, deux langues hors « MULTi » + VFF/VFQ), quand la valeur n'a pas d'équivalent exact (« BluRay Remux », « UHD BluRay », « VFI »), quand le titre n'a pas de résolution à laquelle s'accrocher ou quand un autre torrent porte déjà le titre obtenu ; ces titres restent à corriger à la main. La passe parcourt tout le catalogue vidéo en ligne, 25 titres toutes les 30 minutes. Chaque ajout est journalisé sans auteur (`torrent.title_completed`, avec l'ancien titre) et le réglage `torrent.title_completion` l'arrête sans déploiement, sans toucher au simple rangement.

### Rattrapage des titres des fiches reprises (aperçu)

- `php bin/titles-preview --member=ID [--csv=chemin]` (à lancer sur le serveur en tant que `deploy`) lit les fiches reprises encore en ligne d'un membre et dit, pour chacune, si son titre est **conforme** (gardé tel quel : sans espace, avec une résolution et une saison, un épisode ou une année), **à corriger** (titre proposé par `LegacyConventionTitle`, la même règle que la reprise : série « Nom Saison N », film « Nom (année) ») ou **à vérifier** (avec la raison : résolution absente ou ambiguë, NFO contradictoire, découpage contradictoire, forme de titre inconnue…).
- Les noms de fichiers ne servent qu'à recouper (`MigratedTitleCatchUp`) : une autre résolution, une autre saison ou une autre année que celle de la fiche fait passer la fiche en « à vérifier » au lieu de lui donner un titre faux ; quand la fiche n'a pas de résolution, la raison rappelle celle des fichiers.
- Les raisons de résolution sont détaillées (« fiche vide », « plusieurs résolutions cochées », « sans équivalent pour un titre » comme « sd »), et le script compte à part les fiches dont les noms de fichiers donnent une résolution lisible. Le CSV ajoute la catégorie et la résolution vue par la fiche, par les fichiers et par le NFO.
- Le script affiche les totaux, les raisons, dix exemples avant/après et, d'après le journal de modération (`torrent.title_normalized`, `title_completed`, `title_auto_corrected`, `title_corrected`, `title_renamed`), combien de fiches ont déjà changé de titre depuis leur publication. Le détail complet va dans un CSV (`;`, UTF-8) dans le dossier temporaire : ce sont des titres de catalogue, à supprimer après lecture.
- **Aperçu en lecture seule** : aucun `UPDATE`, aucun `INSERT`, aucune écriture en base. L'application des titres est une étape à part, décidée après lecture de l'aperçu (`MigratedTitlePreviewService`).
- **Application** (`php bin/titles-apply --member=ID --by=PSEUDO [--limit=N] [--write] [--undo]`, `MigratedTitleApplyService`) : étape à part, qui ne touche que les fiches « à corriger ». **Simulation par défaut** (mêmes contrôles, rien d'écrit). `--write` rejoue la simulation puis exige un terminal interactif et la saisie de `APPLIQUER <n>`. Garde-fous du renommage manuel : fiche retirée, titre modifié depuis l'aperçu ou titre déjà pris par un autre torrent → fiche laissée telle quelle et listée. Fiches en ligne ou en attente de validation acceptées. Chaque changement est journalisé avec « ancien → nouveau » (`torrent.title_migrated`). `--undo` remet l'ancien titre des fiches dont le dernier changement vient de cette application et dont le titre n'a pas bougé depuis (`torrent.title_migration_undone`) ; un titre réécrit à la main n'est jamais écrasé. `--limit` permet un essai sur quelques fiches. Le démarrage commun aux scripts `titles-*` est dans `bin/titles-boot.php`.
- **Titres voulus par liste** : `php bin/titles-apply --titres=FICHIER --by=PSEUDO [--limit=N] [--write] [--undo]` applique une liste « id;titre » (une fiche par ligne, `#` pour un commentaire) aux titres que le moteur ne peut pas deviner, comme un titre sans année (`MigratedTitleApplyService::fromList()`, `TitleList`). Chaque titre doit suivre la convention, ne pas être déjà pris, et sa résolution ne doit contredire ni les noms de fichiers ni la fiche ; sinon la fiche est laissée telle quelle avec la raison. Même simulation par défaut, même confirmation `APPLIQUER <n>`, même journal et même `--undo` (qui prend la même liste pour désigner les fiches). Une liste mal formée ou avec un identifiant répété est refusée en entier. Ne s'emploie pas avec `--details`, `--member`, `--ids` ni `--all`.
- **Suffixe « [BLURAY] » des films repris** : `Nom (année) [BLURAY]` est converti comme `Nom (année)`, la source BluRay venant du suffixe (refusé si la fiche donne une autre source, remux compris). Les entités HTML des titres de l'ancien site (`l&#039;Ordre`) sont décodées avant la conversion. `[REMUX]` reste à traiter par la liste.
- **Diagnostic des fiches à vérifier** : `php bin/titles-diagnose (--member=ID | --ids=ID,ID,…) [--tous] [--csv=chemin]` (en tant que `deploy`, lecture seule) recoupe, pour chaque fiche au titre non conforme, ce que la fiche coche, ce que la description annonce (« Source : », « Qualité : … (480p) », « Première : »), la taille mesurée dans le MediaInfo et les noms de fichiers (`MigratedSheetDiagnosis`). Il affiche le nombre de constats par type (résolution, source, année, titre) et par confiance, et écrit le détail dans un CSV (id, titre, raison, constat, valeur de la fiche, proposition, confiance, preuve). Confiances : **sûr** (une mesure contredit la fiche), **probable** (la fiche est vide et la description la complète), **à confirmer** (fiche et description se contredisent sans mesure pour trancher, par exemple source « DVD » contre « WEBRip »), **à la main** (rien ne permet de proposer). Il ne modifie ni fiche ni titre : on lit le CSV, on corrige les fiches choisies, puis le titre se reconstruit par les règles habituelles.
- **Correction des fiches d'après le diagnostic** : `php bin/sheets-fix (--member=ID | --ids=ID,ID,…) --type=resolution|source --by=PSEUDO [--confiance=sûr,probable,à confirmer] [--de=SLUG] [--vers=SLUG] [--limit=N] [--tous] [--write] [--undo]` (en tant que `deploy`) pose sur la fiche la résolution (mesurée dans le MediaInfo, niveau « sûr ») ou la source (annoncée par la description) que `bin/titles-diagnose` a lue (`MigratedSheetFixService`, `TorrentAttributeRepository::replaceInGroupBySlug()`). Simulation par défaut ; `--write` demande de taper `CORRIGER <n>` dans un terminal (`RESTITUER <n>` avec `--undo`). Seuls les constats du niveau demandé sont appliqués (« sûr » par défaut ; une source se corrige avec `--confiance="à confirmer"`, de préférence restreinte par `--de=bluray --vers=webrip`). Une fiche modifiée depuis le diagnostic, ou dont la valeur visée n'existe pas dans le groupe, est laissée telle quelle. Chaque changement est journalisé avec les anciens slugs (`torrent.sheet_resolution_fixed`, `torrent.sheet_source_fixed`) ; `--undo` rétablit les fiches qui portent toujours la valeur posée (hors fiches qui avaient plusieurs valeurs, signalées). Le titre n'est pas touché : il se reconstruit ensuite (onglet « Titres non convertis » ou `titles-apply`).
- **Fiches désignées par identifiant** : `php bin/titles-preview --ids=ID,ID,…` et `php bin/titles-apply --ids=ID,ID,… --by=PSEUDO [--limit=N] [--write] [--undo]` traitent des fiches une à une, reprises ou non — par exemple des fiches restaurées sous un autre compte, qui ne portent pas la marque de reprise et échappent donc à `--member` (`MigratedTitlePreviewService::previewIds()`, `MigratedTorrentRepository::titleRowsByIds()`). Même analyse, même simulation par défaut, mêmes garde-fous, même journal et même `--undo` ; fiches retirées et identifiants inconnus ignorés ; fiches en attente acceptées. `--ids`, `--member` et `--all` s'excluent, et `--details` s'emploie avec `--ids` (ajoute alors les codecs de la fiche à ces titres, `MigratedTitleDetailService::applyIds()`/`undoIds()`), mais pas avec `--titres`.
- **Tous les membres d'un coup** : `php bin/titles-preview --all` affiche une ligne par membre ayant des fiches reprises (fiches, conformes, à corriger, à vérifier) et le total ; `php bin/titles-apply --all --by=PSEUDO [--limit=N] [--write] [--undo]` fait la simulation puis l'écriture pour tous, avec une seule confirmation `APPLIQUER <total>`. Mêmes garde-fous et même journal ; `--all` et `--member` s'excluent. Les fiches « à vérifier » restent à traiter à la main.

- **Contrôle des fiches reprises** (`php bin/sheets-audit --member=ID | --all`, lecture seule) : compte les fiches reprises sans fiche TMDB, sans genre coché, sans codec audio coché, et parmi ces dernières combien ont un NFO dont le rapport MediaInfo donne le codec (`MediaInfoReader::audioCodecSlugs` : un codec n'est retenu que si toutes les pistes audio sont reconnues, jamais deviné). Ne remplit rien : sert à décider d'une reprise automatique du codec audio.

- **Codec audio des fiches reprises** : à la reprise, un codec audio vide est comblé depuis le rapport MediaInfo du NFO (`MediaInfoReader::audioCodecSlugs`, `LegacyReleaseAttributes`) ; le nom de release garde la priorité. Pour les fiches déjà reprises : `php bin/audio-codec-apply (--member=ID | --all) --by=PSEUDO [--limit=N] [--write] [--undo]` (`MigratedAudioCodecService`), simulation par défaut, confirmation `APPLIQUER <n>`, jamais de remplacement d'une valeur cochée, journal `torrent.audio_codec_filled`, `--undo` ne retire que ce qui a été posé.

- **Autres attributs des fiches reprises** : codec vidéo (rapport MediaInfo du NFO, sinon ligne « Encodage »), sous-titres (« Sous-titres : Aucun / Français, Anglais » ; un mot inconnu fait taire la ligne), genres (ligne « Genre » de la description ; un genre inconnu est ignoré, TMDB complète ensuite) et décennie des films (ligne « Année ») sont lus à la reprise (`LegacySheetAttributes`, branché dans `LegacyReleaseAttributes` ; le nom de release garde la priorité). Pour les fiches déjà reprises : `php bin/sheet-fill-apply (--member=ID | --all) --by=PSEUDO [--limit=N] [--write] [--undo]` (`MigratedSheetFillService`), simulation par défaut, confirmation `APPLIQUER <n>`, un groupe n'est rempli que s'il est vide, journal `torrent.sheet_attributes_filled`, `--undo` ne retire que ce qui a été posé.

- **Codecs dans le titre des fiches reprises** : le titre proposé à la reprise se termine par le codec audio commun puis le codec vidéo de la fiche, comme le wiki (`Shameless.US.S01.VFF.WEBRip.MP3.XviD`, `LegacyCodecTags`) ; plusieurs codecs audio : seul le codec vidéo est ajouté, un codec vidéo absent ou multiple ne change rien au titre. Pour les titres déjà conformes : `php bin/titles-apply (--member=ID | --all) --by=PSEUDO --details [--limit=N] [--write] [--undo]` (`MigratedTitleDetailService`) ajoute ces codecs, avec les mêmes garde-fous (titre pris, modifié, retiré) que l'application des titres ; un titre qui nomme déjà un codec n'est pas touché. Journal `torrent.title_detailed`, annulation `--undo`.

- **Titres déjà écrits comme une release, avec des espaces** (`Devil May Cry S02 MULTi 1080p WEBRiP x265-GROUPE Saison 2`) : le rattrapage les range sans perte avec le normaliseur de l'upload (`TitleNormalizer`), après retrait d'un « Saison N » qui répète le S0N déjà présent ; sinon la fiche reste « à vérifier ». Les noms de fichiers sont toujours recoupés (saison, résolution).

- **Titres « Nom Intégrale »** (`kaamelott L'integrale`) : pour une série, la forme est reconnue et devient `Kaamelott.INTEGRALE.<langue>.<résolution>.<source>` d'après la fiche, comme une saison. Une fiche au découpage « saison complète » ou « épisode » laisse le titre « à vérifier ». Un nom tout en minuscules prend une majuscule par mot ; un nom qui en porte déjà est gardé. Restent à la main : un titre sans année ni saison (`Kaamelott Premier volet`, l'année n'est pas stockée sur la fiche) et une fiche SD à plusieurs sources.
- **Année et source lues dans la description** (fiches reprises) : un film dont le titre n'a pas d'année (`Kaamelott Premier volet`) prend celle de la ligne « Première : AAAA » de la description, écrite à la reprise ; sans cette ligne, ou si le titre contient des parenthèses, la fiche reste « à vérifier ». Une fiche SD qui coche plusieurs sources prend celle de la ligne « Source : … » de la description, si elle fait partie des sources cochées ; sinon elle reste « à vérifier » (« fiche en SD sans source unique »). Rien n'est appelé sur TMDB.
- **Titres de l'ancien site avec « & », virgule ou « SaisonN » collé** : « Fais pas ci, Fait pas ca Saison 3 » → `Fais.pas.ci.Fait.pas.ca.S03…`, « Fast & Furious 6 (2013) » → `Fast.and.Furious.6.2013…`, « Supernatural Saison12 » → `Supernatural.S12…`. Un « & » ou une virgule entre deux nombres (plusieurs œuvres) laisse le titre « à vérifier ».

- **Contrôle de tout le catalogue** : `php bin/titles-preview --tous` s'ajoute à `--all` ou `--member=ID` pour lire toutes les fiches non retirées (reprises ou déposées sur le site), et non plus les seules fiches reprises ; `--all --tous` donne une ligne par membre ayant des fiches. Lecture seule, même analyse (`MigratedTitlePreviewService::preview($id, false)`). Sert à repérer les titres hors norme des torrents déposés directement ; le renommage reste à faire fiche par fiche (« Fiches à vérifier », `titles-apply --ids` ou `--titres`).
- **Annotations automatiques** : un titre repris qui porte « (non précisé) » ou « (auto, nom / pack / NFO) », laissé par un ancien outil, n'est plus « à vérifier » : l'outil propose le même titre sans ces annotations (`MigratedTitleCatchUp::fromReleaseName()`), quand le résultat est à la convention. Même simulation, même journal et même `--undo` que pour les autres corrections.
- **Retrait groupé** : `php bin/torrents-retire --ids=ID,ID,… --by=PSEUDO [--write]` (à lancer sur le serveur en tant que `deploy`) retire plusieurs fiches d'un coup, par `TorrentBulkRemovalService` puis `TorrentRemovalService::remove()` : même statut « retiré », même journal `torrent.removed` et mêmes Hit & Run annulés que le bouton « Retirer ». Simulation par défaut (statut, seeders, fiches introuvables ou déjà retirées) ; `--write` demande de taper `RETIRER <n>` dans un terminal interactif. Le droit « supprimer un torrent » est exigé. Pour revenir en arrière : page « Torrents refusés ».
- **Nommage : `INTEGRALE` tient lieu de saison** : l'avertissement « il manque année » (`TitleConventionChecker::missing()`) n'est plus donné à un pack `INTEGRALE`, comme pour `S02` ou `S02E05` : la convention (wiki « Publier ») met `INTEGRALE` à la place du numéro d'épisode, et l'année n'est demandée qu'aux films.
- **Année entre parenthèses** : un titre « Film (2023) 2160p » est proposé en `Film.2023.2160p` ; les parenthèses autour de l'année ne restent plus dans le titre proposé (`MigratedTitleCatchUp::fromReleaseName()`).
- **Onglet « Titres non convertis »** (`/moderation/fiches/titres`, droit de validation des torrents) : pour un membre choisi, liste les fiches reprises dont le titre n'est pas à la convention (`UnconvertedTitleService`, même analyse que `bin/titles-preview`). Les fiches « à corriger » viennent d'abord, avec le titre proposé déjà dans le champ ; les « à vérifier » donnent la raison. « Renommer » passe par `PublishedSheetAuditService::rename()` (journal `torrent.title_renamed`) ; la fiche sort de la liste dès que son titre est conforme. Un seul membre est analysé à la fois pour rester léger.

### Mise en forme : alignement, couleurs, tailles et spoiler

- Le Markdown du site (forum, messages, fiches) accepte quelques mises en forme de plus, sans jamais laisser passer de HTML ni de style libre (`MarkdownStyle`) :
  - Blocs : `:::centre`, `:::gauche`, `:::droite` pour aligner, `:::spoiler Titre` pour un texte caché à déplier (`<details>`, sans JavaScript), `:::galerie` pour placer des images côte à côte (une par ligne, retour à la ligne sur écran étroit, mêmes images autorisées que partout : pièces du site, TMDB, zupimages), dans un bloc `:::centre` ou `:::droite`, les images et les galeries suivent l'alignement, tous fermés par `:::`. Pas d'imbrication : la première ligne `:::` ferme le bloc. Une fermeture sans ouverture est ignorée.
  - Texte : `{couleur|texte}` parmi `accent`, `succes`, `attention`, `danger`, `discret`, et `{petit|…}`, `{grand|…}`, `{souligne|…}`. Ce sont des classes CSS liées aux variables du thème, lisibles en thème clair comme sombre. Un style inconnu ou libre (`{#ff0000|…}`) reste du texte brut. Une balise ne traverse pas les lignes. Les styles se combinent en les emboîtant (`{grand|{danger|texte}}`, 4 niveaux au plus). Pas de police au choix. La ligne de séparation est `---` (déjà existante).
- Barre d'outils de l'éditeur : boutons « gauche », « centré », « droite » et « spoiler », menus « Couleur » et « Style ». Ils insèrent la syntaxe, le rendu reste côté serveur. Sur une sélection de plusieurs lignes, le menu pose une balise par ligne. Quand l'aperçu est ouvert, il se met à jour aussi après un clic sur un bouton ou un menu, pas seulement à la frappe.
- Les présentations BBCode collées depuis d'autres trackers gardent leur structure : `[center]`, `[left]`, `[right]` et `[spoiler]` / `[spoiler=Titre]` deviennent des blocs ; `[u]` devient souligné ; `[color=red]` (et les couleurs usuelles : orange, jaune, vert, bleu, gris…) devient la couleur du thème la plus proche ; toute autre couleur est retirée en gardant le texte. Une balise de bloc sans sa fermeture est ignorée. Police et taille hors titres restent retirées.

### Avertissement de nommage

- **Plateforme expliquée** : la plateforme (`NF`, `AMZN`, `DSNP`, `HMAX`, `ATVP`, `CR`) reste facultative et propre aux sources WEB, mais elle est maintenant décrite dans le wiki « Publier un torrent » (exemple Crunchyroll, abréviations) et rappelée sous le champ « Titre affiché » de la page d'upload avec un lien vers la convention. Aucune règle de contrôle ne change.

- Un titre vidéo (résolution ou épisode reconnus) auquel il manque la langue, la source, le codec vidéo (`x264`, `x265`, `H.264`, `HEVC`, `AVC`, `AV1`…) ou l'année d'un film (le groupe est facultatif) déclenche un simple avertissement : message après l'envoi (« Nommage incomplet : il manque langue, groupe. »), badge orange dans la file de modération. Quand le titre peut être remis dans le bon ordre sans rien perdre, le titre conseillé est affiché (message d'envoi et file de modération). Rien n'est refusé. Livres, jeux et musique ne sont pas concernés.
- File de validation : chaque publication en attente porte un champ « Renommer » prérempli du titre actuel, pour corriger ce que le titre conseillé ne devine pas (espaces au lieu de points, mot manquant). Le titre saisi est refusé s'il est vide, trop long (255 caractères), identique ou déjà porté par un autre torrent ; si l'auteur l'a changé entre-temps, rien n'est écrasé. L'ancien titre est journalisé avec le nouveau (`torrent.title_renamed`). Le modérateur clique ensuite sur « Mettre en ligne » (`TitleCorrectionService::renameByModerator()`).
- File de validation : le bouton « Appliquer ce titre » (et « Corriger et mettre en ligne ») corrige aussi, sans rien taper, un point oublié avant le codec (`DDP2.0x265` → `DDP2.0.x265`, que le site ne lisait pas, d'où « il manque codec vidéo ») et un titre écrit avec des espaces, des parenthèses ou « - » (`TitleConventionChecker::moderatorSuggestion()`, `TitleNormalizer::dotted()`) : espaces, tirets séparateurs et parenthèses deviennent des points, rien ne change d'ordre ni n'est retiré (contrôle mot à mot). Le titre proposé est affiché avant le clic (badge « Titre à corriger »). Le point oublié avant le codec est aussi corrigé par le site seul ; les espaces, eux, restent réservés au modérateur : le site ne renomme jamais seul un titre à espaces qu'il ne sait pas ranger.
- Nom de site à la place du groupe : quand un titre vidéo se termine par le nom d'un site de téléchargement connu (« -Wawacity.red », « -Torrent9 »…), un avertissement le signale (message d'envoi, conseil sur la page d'upload, badge dans la file de modération, message de « Demander une correction »). Rien n'est refusé ni corrigé. La liste des sites est une constante de `TitleConventionChecker` (`SITE_NAMES`) ; seul un nom exact en fin de titre est repéré.
- Titre remis dans l'ordre à la publication : quand la proposition ne perd rien (même garde que la tâche automatique) et qu'aucune autre publication ne porte déjà ce titre, le site corrige le titre tout de suite, avant la recherche TMDB. Le message d'envoi indique « ancien titre » devenu « nouveau titre ». L'ancien titre est noté dans le journal du staff (action `torrent.title_auto_corrected`, sans auteur) : les admins relisent et corrigent derrière, depuis l'historique de modération et la page d'édition du torrent.
- Formulaire d'upload : sous le champ « Titre affiché », un conseil (titre rangé dans l'ordre, éléments manquants) et un bouton « Utiliser ce titre ». Rien n'est changé sans clic. Le calcul se fait sur le serveur (`POST /upload/titre-conseille`), sans service externe ni conservation (Zero Log). Dans la colonne de droite, les boutons de l'en-tête de « Vos derniers envois » passent à la ligne au lieu de déborder de la carte (Firefox). Le même encadré avertit quand le titre contredit la fiche cochée (source ou résolution, ex. titre HDLight et fiche « BluRay Remux ») : « Titre et fiche divergent — … Corrige l'un ou l'autre avant d'envoyer ». Il se recalcule à chaque case cochée, ne bloque rien, et utilise la même comparaison que la modération (`SheetDivergenceService`, `TitleSheetChecker`).
- File de modération : bouton « Appliquer ce titre » sous le titre conseillé (`POST /moderation/torrents/{id}/titre`). Le titre précédent est journalisé (`torrent.title_corrected`).
- File de modération : « Corriger et mettre en ligne » applique le titre conseillé puis valide la publication en un seul geste (`TitleAndPublishService`). Affiché seulement quand le seed de l'auteur est confirmé. Rien n'est publié si le renommage n'a pas eu lieu (titre déjà pris par un autre torrent, publication disparue, titre changé entre-temps) ; les règles de mise en ligne restent celles du bouton « Mettre en ligne ». « Appliquer ce titre » ne fait toujours que renommer.
- File de modération : la sélection des cases suit le staff d'une page à l'autre (sessionStorage, propre à l'onglet) ; le compteur indique combien sont cochées sur d'autres pages, « Vider la sélection » la remet à zéro, et chaque action groupée (approbation, demande de correction, refus) s'applique à toute la sélection, pas seulement à la page affichée. La sélection est vidée à l'envoi. Le refus groupé lisait mal la liste envoyée par son formulaire (une chaîne « 12,15 » prise pour une liste vide) : corrigé.
- File de modération, filtre par auteur : un champ « Auteur » (avec la liste des auteurs ayant des publications en attente) n'affiche que les publications d'un membre ; les onglets, leurs compteurs et la pagination ne parlent plus que de lui. Changer d'auteur vide la sélection cochée, pour ne jamais valider la publication d'un autre. Le bouton « Mettre les fiches sur les titres » applique le geste ci-dessous à toute la sélection (`POST /moderation/torrents/aligner-source-masse`), en un seul retour à la page où l'on était.
- File de modération : quand la source de la fiche contredit celle du titre (ex. titre HDLight, fiche « BluRay Remux »), un bouton « Mettre la fiche sur « BluRay » » aligne la fiche sur le titre, publication par publication (`SheetSourceAlignService`, route `POST /moderation/torrents/{id}/aligner-source`). Geste du modérateur seul, jamais automatique : c'est à lui de juger si le titre ou la fiche a raison. **Fiches à vérifier** (`/moderation/fiches`, permission de validation) : liste les torrents déjà en ligne dont le titre contredit la fiche, filtrable par auteur, avec « Mettre les fiches sur les titres » sur la page cochée. Avec un filtre sur un auteur, « Prévenir l'auteur (récapitulatif) » lui envoie un message privé (mot facultatif du staff en tête) qui liste ses torrents en ligne à vérifier avec les écarts (25 détaillés au plus, les autres comptés) ; rien n'est modifié, l'envoi est journalisé (`torrent.sheet_recap_sent`) et refusé proprement si sa messagerie est fermée. Chaque ligne a un champ « Renommer » (titre précédent journalisé : `torrent.title_renamed`, ancien → nouveau ; refus si le titre est vide, déjà pris, ou modifié entre-temps) et la page signale aussi le nom du film recopié après les infos techniques (« …x265.Romeo.+Juliet-VMPP », repéré par le premier mot de 4 lettres au moins du nom) et un texte collé après le nom du groupe (« …x265-QTZ.Back.To.The.Future »), avec le titre sans cette suite en proposition. Même règle et même journal (`torrent.sheet_source_aligned`, ancienne valeur → nouvelle) que la file d'attente ; une publication au titre ambigu n'a pas de bouton. Le contrôle ne connaît pas la taille du fichier : il signale, le modérateur décide. Le contrôle titre/fiche regarde aussi le codec audio : un seul codec nommé dans le titre (AAC, AC3, DDP, DTS, TrueHD, FLAC) et un seul coché dans « Codec audio », qui ne s'accordent pas, sont signalés, à l'envoi comme en modération. Dès que le titre ou la fiche porte plusieurs codecs (release MULTi à plusieurs pistes), on ne dit rien. Une publication dont une correction avait été demandée à l'auteur quitte l'onglet « Correction demandée » dès qu'il ne reste plus rien à corriger (fiche d'accord avec le titre, titre complet) ; recliquer sur un lot déjà réglé suffit à le libérer. Il ne vaut que pour une publication en attente et ne touche que la Source ; l'ancienne valeur est inscrite au journal de modération (`torrent.sheet_source_aligned`). Un titre ambigu (deux sources) ne propose rien. À l'envoi comme à la modification d'une publication, un titre qui ne diffère de sa version rangée que par la casse (« Multi » → « MULTi », « Bluray » → « BluRay ») est corrigé tout seul (`TitleConventionChecker::cosmeticFix`, appelé par `TorrentSubmissionValidator::title`) : rien n'est signalé au membre ni à la modération. Dès qu'un mot bouge ou disparaît, le titre n'est plus touché et reste une suggestion.
- Recherche TMDB : un nombre en tête de titre est conservé (« 28 Days Later », « 12 Years a Slave »), « & » et « and » se valent, et « SpiderMan » retrouve « Spider-Man » (les espaces ne comptent pas à la comparaison). Une migration remet à l'examen les publications restées sans fiche.
- Recherche TMDB par nom de release : le mot « final » n'est plus supprimé des titres (*Final Destination*) et, pour une série, la requête s'arrête au marqueur d'épisode (« Chicago.Fire.S15E01.NewBlood » cherche « Chicago Fire », l'année placée après le marqueur étant conservée). Une migration remet à l'examen les publications en ligne restées sans fiche, que la tâche de rattrapage `tmdb-backfill` reprend par lots de 10 toutes les 10 minutes ; l'affiche est posée avec la fiche.
- File de modération : « Demander une correction » (barre des actions groupées) envoie un seul message privé par auteur pour toutes ses publications cochées (`CorrectionRequestService`). Le message liste chaque titre avec les anomalies détectées par le site : fiche qui contredit le titre, langue/source/année absentes du titre, titre conseillé. Un mot d'introduction facultatif du staff est placé en tête et permet d'écrire même sans anomalie détectée. Les publications restent en attente (rien n'est refusé) ; les publications déjà traitées, sans anomalie ni mot du staff, sont écartées, et un auteur qui ne reçoit pas de messages est compté à part. L'action est journalisée (`torrent.correction_requested`), sans contenu. Chaque publication concernée porte un badge « Correction demandée — il y a … » (colonne `torrents.correction_requested_at`) et passe dans un onglet « Correction demandée » de la file : elle n'est plus ni dans la liste principale (« Tous ») ni comptée dans « Prêts à valider », puisqu'elle attend l'auteur et non le staff. Dès que l'auteur modifie sa publication, la demande est levée, elle revient dans la liste principale et le staff reçoit une alerte « Corrigé par son auteur » (type `torrent.correction_done`, vue à l'ouverture de la file) ; une modification par le staff ne lève rien.
- File de modération : la fiche renseignée par l'auteur est affichée sous chaque titre, un groupe par ligne dans l'ordre du formulaire (résolution, source, codecs, langue, sous-titres, genres, édition…), pour la comparer au titre. Une publication sans aucun attribut affiche « Fiche vide ». Lecture seule, une requête pour toute la page.
  Un badge rouge « Titre et fiche divergent » signale les contradictions franches entre le titre et la fiche (`TitleSheetChecker`) : résolution (titre 720p, fiche 1080p) et source (titre HDLight ou WEB-DL, fiche BluRay Remux). Dans le doute (titre à plusieurs sources, valeur de fiche vague comme « UHD BluRay », « SD » ou « Variable », source inconnue) rien n'est signalé. Simple avertissement, rien n'est refusé ni corrigé.

### Catégories masquées sur l'accueil

- Bouton « Catégories » dans l'en-tête de « Les dernières sorties » (membres connectés) :
  une case par catégorie de premier niveau, cochée = visible. « Appliquer » enregistre
  le choix (`display.home_hidden_categories`, liste d'identifiants, vide par défaut) et
  recharge l'accueil.
- Les catégories décochées, sous-catégories comprises, disparaissent des deux vitrines
  de l'accueil (dernières sorties et exclusivités). Le catalogue, la recherche, les
  favoris et les flux ne changent pas : ce n'est qu'un confort d'affichage.
- Reprise différée des fiches (page « À compléter », administrateurs d'abord) : le lot d'un membre est enregistré en base (`deferred_migration_batches`, un lot par compte, verrou par compte pendant un traitement) et non plus en session, donc il survit à une reconnexion. L'administration peut désigner un aidant par membre (dossier du membre, « Suivi de la reprise des fiches », table `deferred_migration_helpers`, `MigrationHelperService`) : il ouvre `/migration/suivi/{id}`, voit l'avancement (fiches dans le lot, restantes, en erreur), les fiches encore en attente dans le registre avant tout lancement (titre et état : prête, à compléter, fichier à vérifier, déjà en ligne ; détaillées par pages de 50 avec `?page=N`, et filtre `?filtre=completer` qui ne garde que les fiches à compléter ou à vérifier ; chaque fiche se déplie en lecture seule sur ce que la reprise propose (résolution, source, langue, découpage…) et les remarques à vérifier ; le total vient du registre seul) et peut remettre les échecs en file. La page « À compléter » affiche 50 fiches par page (`?page=N`, chaque fiche ouvre son fichier .torrent) ; les fiches reprises quittent le registre, donc les suivantes remontent. Quand ni le titre, ni `video_quality`, ni les noms de fichiers ne donnent la résolution, elle est lue dans le rapport MediaInfo du NFO (`MediaInfoReader` : un seul rapport vidéo ou plusieurs qui concordent, taille franchement dans une résolution connue, sinon rien n'est deviné ; elle ne remplace jamais une valeur déjà trouvée). La source vient du nom d'origine inscrit dans le NFO ou d'une ligne « Source : … » de la description (`LegacyLabelledTags`), jamais du texte libre ni de la ligne « Qualité » (qui décrit l'encodage, par exemple « DVDRip (480p) », et ne sert qu'à la résolution) ; si les deux se contredisent, rien n'est proposé. Une saison de série écrite « Nom Saison N » ou un film écrit « Nom (année) » reçoit un titre à la convention (`Shameless.US.S01.VFF.1080p.WEB-DL`, `Le.Parrain.1972.MULTi.1080p.BluRay`, `LegacyConventionTitle`) quand la fiche donne la résolution sans ambiguïté ; langue et source ne sont ajoutées que si elles sont uniques et ont un équivalent exact, et l'ancien titre est rappelé dans une remarque à vérifier. Une fiche en **SD** ne porte pas de résolution dans son titre (`Brassic.S03.VFF.DVDRip`) : c'est la source, alors obligatoire et unique, qui décrit la version ; sans source unique, le titre de l'ancien site est gardé. Quand la résolution mesurée dans le NFO diffère de celle de la fiche, une remarque le signale (`LegacyReleaseAttributes::resolutionNote`), sans rien corriger. Sans résolution, avec plusieurs saisons, avec un nom qui est déjà un nom de release (« Devil May Cry S01 MULTi 1080p… ») ou quand la résolution mesurée dans le NFO contredit celle de la fiche, le titre de l'ancien site est gardé. Pour les séries, le découpage est démontré par le titre (« saison complète », « série complète », « l'intégrale » sans numéro de saison, plusieurs saisons nommées comme « Saison 1, 2 et 3 ») ou par les fichiers (plusieurs saisons) ; le champ « épisode » de l'ancien site ne vaut « Épisode » que pour un torrent d'une seule vidéo (un pack le remplit aussi, ce sont alors les fichiers qui décident), et les fichiers nommés « sample » ou « trailer » ne sont écartés que s'il en reste d'autres (Trailer Park Boys) ; une saison unique de six épisodes contigus au moins depuis E01, à la saison du titre, est proposée « Saison complète » avec la mention de vérifier qu'il ne manque aucun épisode (`LegacySeriesSplit`). À l'envoi, seules les fiches du formulaire sont relues, et les saisies des autres pages sont conservées en session. Pour tout autre compte, et tant que `migration.deferred_enabled` est faux, la page est introuvable (404). L'aidant ne publie rien à la place du membre.
- Dossier membre (administration) : « Rattacher les fiches reprises à une team » rattache d'un coup les fiches reprises du membre qui n'ont pas de team (celles portant `migration_seed_started_at`), à l'une de **ses** teams, sans changer statut ni validation ; les fiches déjà dans une team et les uploads ordinaires ne sont pas touchés (`MigratedTorrentTeamService`).
- Une exclusivité est limitée dans le temps : la tâche `exclusive-expiry` (toutes les heures, `ExclusiveExpiryService`) retire le marquage « exclusif » des torrents mis en ligne depuis plus de `torrent.exclusive_days` jours (21 par défaut, 0 = jamais). Le torrent reste en ligne, il quitte seulement la vitrine et le filtre ; chaque fin est inscrite au journal de modération (`torrent.exclusive_ended`, titre) et se remet à la main depuis la fiche.
- Réglage de présentation uniquement : rien n'est enregistré sur ce que le membre
  consulte (Zero Log). Valeur refusée si elle contient autre chose que des identifiants
  (60 au plus).

### Page torrent

Créer une page moderne.

Afficher :

- informations principales
- description
- fichiers
- screenshots
- commentaires
- statistiques
- utilisateurs seedant

Actions :

- télécharger
- ajouter favoris
- commenter
- signaler

### Recherche torrents

Créer une recherche avancée.

Fonctions :

- recherche instantanée
- filtres
- catégories
- tags
- taille
- date
- seeders
- uploader

### Masquer mes envois (catalogue)

Un bouton à cocher du formulaire de filtres du catalogue (`?masquer_mes_envois=1`) cache les torrents que le membre a lui-même publiés, dans la liste comme dans le décompte (filtre `exclude_uploader_id`, `TorrentRepository::advancedClauses`). Il se combine aux autres filtres et survit au changement de catégorie ou de page. Les cases et listes du formulaire s'appliquent d'un clic (`torrent-filters.js`), sans bouton « Filtrer ». Le dernier choix du membre est retenu comme préférence d'affichage (`display.hide_own_uploads`, modifiable aussi dans les réglages d'affichage) : le formulaire envoie `filtres=1`, son état fait alors foi ; sans formulaire (menu, pagination, catégories), un `masquer_mes_envois` explicite reste valable pour un lien partagé, à défaut on reprend la préférence. C'est un réglage de présentation, pas un historique (Zero Log). Il ne cache pas ce que le membre seede sans l'avoir publié : cette information vient du tracker, qui reste séparé du site.

### Repères de nouveautés du catalogue

Chaque torrent du catalogue affiche sa date de mise à disposition
(`published_at`, la validation pour un torrent passé par la file, sinon
`created_at`). Le formulaire propose une période : « Dernières 24 h »
(`?periode=24h`) ou « 7 derniers jours » (`?periode=7j`), liste fermée
validée par `TorrentRequestFilters::period()`.

Le badge « Nouveau », le compteur et la ligne « Déjà en ligne lors de votre
dernière visite » sont posés par `catalog-news.js` à partir d'une date gardée
dans le `localStorage` du navigateur : le serveur n'enregistre aucune visite
(Zero Log), le repère est donc propre à chaque appareil. Une visite se termine
après 30 minutes sans ouvrir le catalogue.
Le bouton « Tout marquer comme vu », à côté du compteur, fait de l'instant
présent la nouvelle référence : les repères disparaissent sans recharger la
page et ne reviennent qu'avec les torrents mis en ligne ensuite.

### Moteur de recherche du catalogue

La recherche du catalogue (`/torrents?q=…`) s'appuie sur un index FULLTEXT
InnoDB (`ft_torrents_search` sur `title` + `description`, migration 0068),
choisi pour tenir un catalogue de 50 000 à 100 000 torrents : le `LIKE %…%`
qui balayait toute la table à chaque requête ne tiendrait plus la charge à ce
volume.

Comportement :

- les mots sont cherchés séparément (OU implicite) : « avatar dune » retrouve
  les deux, le tri par pertinence place le titre complet en premier ;
- les opérateurs de syntaxe FULLTEXT (`+ - < > ( ) ~ * " @`) saisis par un
  membre sont neutralisés (chaque mot est cité) ;
- un mot de moins de 3 caractères (« 4K », « UHD », « HD ») n'est pas indexé
  par MariaDB (`innodb_ft_min_token_size = 3`) : si la recherche n'en contient
  que de tels, elle retombe sur le LIKE, qui balaie la table mais répond.

### Une place par version (upload)

Une œuvre (et, pour une série, son découpage S01 ou S01E02) ne peut porter qu'une version par **place** : une résolution, une source et une langue. Le codec vidéo et la dynamique n'en font pas partie. Les langues se recoupent : un MULTi prend la place d'un VFF s'il en contient un.

- Le formulaire d'upload montre, dès que la fiche TMDB est choisie, une grille résolution (lignes) × source (colonnes) : case libre, ou langue, codec, taille et seeders de ce qui l'occupe (`upload-versions-grid.js`). La case choisie dans le formulaire est entourée, en rouge quand elle est prise.
- Au dépôt, `TorrentPublishService::assertSlotFree` refuse l'envoi si la place est prise (`VersionSlotTakenException`), pour tous les membres, staff compris. Un retrait ou un refus libère la place ; en ligne et en attente la tiennent.
- Rien n'est refusé sans fiche TMDB, ni quand résolution, source ou langue manque au dépôt. Une fiche reprise sans ces attributs n'occupe aucune place. La reprise de l'ancien site (`legacyImport`) n'est pas concernée.
- L'API de Veldra Upload reçoit un 409 `version_existante` (avec la fiche qui occupe la place), distinct du 409 `torrent_en_double` (même empreinte).
- La modification d'un torrent existant n'est pas contrôlée : elle ne doit pas coincer une fiche déjà en double.

### Choisir la fiche TMDB à l'upload

Le formulaire d'upload propose « Chercher la fiche » : le membre tape un titre, les correspondances s'affichent dans la boîte habituelle (même service que la recherche lancée par le .torrent, `POST /upload/suggestions`), et un clic choisit la fiche : catégorie, genres, identifiants, description, captures et grille des versions se remplissent comme avant. Entrée lance la recherche sans envoyer le formulaire. Le terme tapé part vers le service externe, comme le titre du .torrent, et rien n'est conservé (Zero Log). Le lien TMDB reste un recours, replié sous « J'ai déjà le lien de la fiche » (ouvert au réaffichage si un lien avait été saisi). Code : `upload-tmdb-picker.js`, `chercher(requete)` dans `upload.js`.

### Upload torrent

Créer un assistant intelligent.

Étapes :

1. Upload fichier torrent
2. Analyse automatique
3. Récupération métadonnées
4. Choix catégorie
5. Ajout description
6. Ajout images
7. Validation

**Anti-doublon (empreinte exacte)** : deux fichiers `.torrent` qui décrivent
le même contenu partagent le même `info_hash` (SHA-1 de la section `info`,
calculée sur les octets d'origine du fichier). Un dépôt portant un `info_hash`
déjà présent est refusé sans rien insérer, et la page upload explique la
situation en dirigeant le membre vers la fiche existante :

- il ne possède pas encore le contenu : télécharger le `.torrent` de la fiche
  et mettre son client en seed ;
- il possède déjà les données : ouvrir le `.torrent` de la fiche dans son
  client — celui-ci reconnaît les fichiers (même empreinte) et rejoint le
  swarm en seed, sans retélécharger les données.

La clé unique `uq_torrents_info_hash` rend de toute façon un doublon
impossible au niveau de la base : la vérification ne sert qu'à refuser avant
insertion et à orienter le membre.

### Torrents publics

Un .torrent portant des trackers publics (sans drapeau privé) est accepté tel
quel : il est dit **public** et aucune différence visuelle ne le distingue
d'un torrent du site.

- **Détection automatique** à la lecture du fichier : un torrent est public
  s'il contient des URLs d'annonce http/https et pas de drapeau `private`
  (max. 16 annonceurs, dédupliqués). Ces URLs sont conservées.
- **Compteurs de swarm** : le web relève périodiquement (tâche cron) les
  seeders/leechers/completed auprès des trackers publics par scrape, et les
  additionne à ceux du tracker du site. Un tracker muet laisse les compteurs
  précédents intacts (jamais zéro en lieu d'une absence de réponse).
  Le relevé est aussi **déclenché immédiatement à la publication** (et à la
  mise en ligne d'une publication en attente) : la fiche montre dès le premier
  instant les seedeurs réels — ceux du tracker du site comme ceux des trackers
  d'origine — sans attendre le prochain passage du cron.
- **Freeleech de sauvetage plafonné** : la tâche `swarm-rescue` ne met en freeleech
  automatique que les torrents les plus en danger (le moins de seedeurs d'abord), dans
  la limite de `swarm.rescue_max_percent` du catalogue actif (5 % par défaut, 0 = sans
  plafond ; `RescueQuota`). Sans cela, un tracker jeune, où presque tout a un ou deux
  seedeurs, voyait tout son catalogue passer en freeleech. Un freeleech automatique
  qui sort du plafond est levé à la passe suivante (le bilan l'indique « hors
  plafond ») ; un freeleech décidé par le staff n'est jamais touché.
- **Essaim éteint** : quand un torrent en ligne tombe à zéro seedeur (tâche
  `swarm-rescue`, toutes les 6 h), les membres qui l'ont en favori sont prévenus,
  **et son auteur aussi** (réglage `swarm.alert_uploader`, activé par défaut) :
  c'est lui qui détient le fichier. L'auteur reçoit une seule notification
  groupée par passe, quel que soit le nombre de ses torrents touchés. Au plus une
  alerte par torrent tous les `swarm.alert_cooldown_days` jours (14 par défaut),
  et rien si le tracker ne répond pas. Le membre peut couper ces alertes dans ses
  notifications (« essaim éteint »). Aucun retrait automatique : la publication
  reste au catalogue.
- **Téléchargement** : le fichier reconstruit garde les trackers d'origine et
  y ajoute le tracker d'Veldra avec la passkey du membre. Il reste non
  privé (`private = 0`), donc ouvert à DHT/PEX et aux pairs des trackers
  publics.
- **Ratio** : la passkey ajoutée fait compter l'upload/download du membre via
  le tracker du site, comme pour tout torrent.

La publication d'un torrent privé du site est inchangée.

### Système de validation torrent

Selon permissions :

- validation automatique
- validation uploader confirmé
- validation staff

**Preuve de seed — « soit tu seed, soit on valide pas ».** Toute publication
soumise à validation est poussée au tracker **dès l'upload** (statut
`pending`) : l'auteur peut donc annoncer et mettre son client en seed avant
même la mise en ligne. La file de modération affiche l'état de seed de
l'auteur pour chaque publication et place **en tête** celles dont l'auteur
seede (puis état inconnu, puis sans seed ; ancienneté dans chaque groupe),
et le geste de validation est refusé tant
qu'un pair en seed frais de l'auteur n'est pas visible. Si le tracker est
muet ou non configuré, la validation est suspendue : on ne valide jamais une
publication dont le seed n'a pas pu être vérifié.

**Refus automatique sans seed.** Une tâche cron (`unseeded-rejection`, toutes
les heures) refuse les publications en attente depuis plus de
`torrent.auto_reject_unseeded_hours` heures (48 par défaut, réglable dans
l'administration, 0 = désactivé) dont l'auteur ne seede toujours pas. Le
refus suit le chemin normal (statut retiré, notification à l'auteur avec le
motif « Torrent non mis en seed dans les 48 heures… », journal de modération
sous l'action `torrent.auto_rejected`). Seule une absence de seed confirmée
par le tracker fait refuser : un tracker muet ne refuse rien. Une publication
déjà validée une fois puis repassée en attente après modification n'est pas
concernée. **Torrents repris de l'ancien site** (socle de la migration, aucune
interface encore) : le délai part de `torrents.migration_seed_started_at`
(jour de la reprise) et non de `created_at`, qui reprend la date d'origine ;
une reprise différée (`torrents.deferred_migration`) suit la même règle : son
délai part du jour où le membre publie la fiche, et sans seed confirmé dans les
48 heures elle est refusée comme les autres (plus aucune exemption). Seul l'import
interne (`TorrentPublishService::publish(..., legacyImport: true)`) pose ces
colonnes et lit les anciens fichiers jusqu'à 3 Mo ; un envoi ordinaire ne le
peut pas. Le hash d'un torrent en
attente n'est visible de personne côté site ; le tracker l'accepte comme
torrent « en attente » et n'expose rien tant que la fiche n'est pas en ligne.

**Fiches à compléter de l'ancien site** (`/migration/completer`). L'identification
de l'ancien compte, la création ou le rattachement du compte Veldra et la
migration initiale se font ailleurs (serveur de migration) ; ce site ne reprend
que les fiches dont un champ obligatoire n'a pas pu être deviné, lues dans le
registre partagé. Le membre connecté ne voit que les fiches que le registre
rattache à son compte (aucun identifiant de fiche ne vient de la requête), les
complète (titre, catégorie, attributs, description), coche celles à reprendre,
puis la page les publie par petits lots, par le même chemin qu'un upload
(mêmes contrôles de catégorie, d'attributs et de team, même validation par le
staff, enregistrement au tracker). Une reprise interrompue puis relancée ne
crée aucun doublon : une fiche n'est retirée du registre qu'une fois publiée ou
reconnue comme déjà présente (même empreinte), et n'est comptée qu'une fois.
Quand le lot est terminé et que des fiches sont restées en erreur (non reprises
ou incomplètes, par exemple un `.torrent` défectueux remplacé depuis), le bouton
« Réessayer les fiches en erreur » les remet seules en file, sans toucher aux
fiches déjà publiées : elles ne sont ni dupliquées ni recomptées.
**Pas de seeder, pas de reprise.** Une fiche dont l'ancien site ne comptait aucun
seeder (`seeders = 0`, valeur de la dernière synchronisation) n'est pas reprise :
l'aperçu la signale (« Aucun seeder sur l'ancien site : fiche non reprise »), la case
est grisée et `LegacyTorrentImporter::import()` la refuse (`SKIPPED`). Le compte est
migré normalement, sans cette fiche. Une fiche déjà présente sur Veldra reste
rattachée. La migration initiale tourne sur le serveur de migration : la même règle
doit y être appliquée.
Page **désactivée par défaut** (`MIGRATION_DEFERRED_ENABLED`, introuvable
sinon), puis **réservée aux administrateurs, contrôle côté serveur**
(`RequireDeferredMigration`, permission `admin.access`) tant que
`MIGRATION_DEFERRED_ADMIN_ONLY` n'est pas explicitement `false` ou `0` : une
valeur illisible garde la page réservée. Aucun lien dans le menu.

**Torrents refusés (`/moderation/torrents/refuses`).** Liste des publications
dont la dernière décision est un refus (manuel ou automatique), avec le bouton
« Remettre en attente » (permission `torrent.validate`, jeton CSRF). La
publication repasse en `pending` et son délai repart de maintenant
(`created_at`, et `migration_seed_started_at` s'il existe), sans quoi le refus
automatique la refuserait aussitôt. Rien n'est mis en ligne : elle doit de
nouveau prouver son seed dans la file de validation. Un torrent retiré pour une
autre raison n'est pas listé. Décision journalisée `torrent.reopened`
(`TorrentReopenService`, `RefusedTorrentRepository`).

**Relances avant refus.** Une tâche cron (`seed-reminder`, tous les quarts
d'heure) prévient l'auteur d'une publication en attente qui n'est pas en seed,
1 h, 6 h, 12 h, 24 h, 36 h et 44 h après la publication (seuls les paliers
antérieurs au refus automatique sont gardés). Notification
`torrent.unseeded`, non désactivable, qui mène à « Vos envois en cours » et
annonce l'échéance du refus. Anti-spam : une relance par palier et par
publication ; une seule notification par auteur et par passe, qui regroupe
ses publications concernées ; rien tant que la relance précédente n'est pas
lue (le palier est alors considéré comme fait) ; au moins 3 h entre deux
relances. Tracker muet : personne n'est relancé. La file de modération
affiche « Auteur relancé · 3 h » à côté du badge « Pas encore en seed ». Les
paliers atteints sont dans `torrent_seed_reminders` (une ligne par
publication, supprimée avec elle).

**Modification d'une publication.** Ce qui a été validé une fois peut être
détourné ensuite (titre, catégorie, description) : quand **l'auteur** modifie
une publication en ligne, elle repasse en attente (`pending`) et le staff doit
la revoir avant qu'elle ne revienne au catalogue. Une modification par le
staff n'a pas à se valider elle-même.

**Retrait d'une publication.** Retirer sa publication ne la supprime pas quand
d'autres membres la seedent : le but est de garder la release quoi qu'il
arrive tant que quelqu'un la partage. L'uploader se **désengage**
(`uploader_retired_at`) — il n'est plus attribué, son pseudo n'apparaît plus
sur la fiche, il ne peut plus modifier ni retirer — et le torrent reste actif
au catalogue et annoncé par le tracker. Elle ne quitte le catalogue que si
plus personne ne la seede, ou si le staff (décision de modération,
`torrent.delete`) la retire. Un torrent retiré est marqué `removed` (jamais
supprimé : commentaires, favoris et historique de partage sont conservés) et
le tracker cesse de l'annoncer.

### Commentaires torrents

Chaque torrent possède :

- commentaires
- réponses
- votes
- signalements

---

## Demandes de contenu

- Tout membre ouvre une demande (`/demandes/creer`) : titre, année, catégorie,
  qualité souhaitée (480p à 2160p), précisions, lien de référence, option
  « anonyme » (pseudo masqué sauf pour l'auteur et le staff).
- Si le lien est une fiche TMDB, la fiche (affiche, synopsis, genres,
  réalisation, distribution) est lue une fois à la création et conservée ;
  la page `/demandes/{id}` ne rappelle jamais TMDB.
- **Prime en points** (100 à 50 000) : posée à la création ou ensuite, une
  seule par demande, par l'auteur. Les points quittent son solde tout de suite
  (registre `bonus_events`, raison `request_bounty`), sont versés à l'uploader
  du torrent qui remplit la demande (`request_reward`) ou rendus si la demande
  est supprimée par le staff (`request_refund`) ou remplie par son propre auteur. Les trois
  mouvements sont idempotents.
- **Suppression** : réservée au staff (`torrent.validate`). L'auteur ne peut pas
  retirer sa demande.
- **Votes « moi aussi »** : un membre appuie la demande ouverte d'un autre
  (un vote, retirable). Le compteur classe la liste (ouvertes d'abord, les plus
  votées en tête). **Commentaires** à plat (2 000 caractères, texte brut) ;
  l'auteur de la demande est notifié ; chacun supprime les siens, le staff
  tous.
- **Répondre à une demande à l'envoi** : le formulaire d'upload (et l'API, champ
  `request_id`) propose les demandes ouvertes. Le lien est posé à l'envoi ; la
  demande n'est remplie — prime versée à l'uploader, demandeur notifié —
  que quand le torrent passe en ligne (publication directe, validation par le
  staff ou mise en ligne après seed confirmé) **et** que sa fiche TMDB est celle
  de la demande. Fiche différente ou absente : la demande reste ouverte, le
  staff voit le torrent proposé (file de validation et fiche de la demande) et
  confirme ou ignore ; le remplissage manuel avertit en cas de fiche différente. Une demande fermée entre-temps
  n'empêche jamais la mise en ligne. `GET /api/v1/demandes` (portée `upload`)
  liste les demandes ouvertes (id, titre, année, qualité, prime, votes, TMDB),
  jamais le demandeur. `GET /api/v1/tmdb/recherche?q=&tmdb_type=movie|tv` (portée
  `upload`, 15 recherches par minute et par compte) renvoie les fiches TMDB
  (id, titre, année) : Veldra Upload n'a plus besoin d'une clé TMDB personnelle.
- Le staff (`torrent.validate`) remplit une demande en la liant à un torrent
  publié ; elle ne se remplit qu'une fois. Le demandeur, et l'uploader s'il y a
  une prime, sont notifiés.

## Favoris

L'utilisateur peut sauvegarder :

- torrents
- sujets forum
- utilisateurs

---

## Forum complet

Créer un vrai forum communautaire.

Fonctions :

- catégories
- forums
- sujets
- messages
- réponses
- citations
- réactions
- abonnements
- recherche

### Fonctionnalités forum avancées

- éditeur riche
- Markdown
- pièces jointes
- brouillons
- prévisualisation
- mentions utilisateurs
- notifications

### Réputation forum

Les utilisateurs peuvent recevoir :

- likes
- réputation
- badges

La réputation peut débloquer :

- rôles
- avantages

---

## Messagerie privée

Créer un système complet.

Fonctions :

- conversations
- messages
- pièces jointes
- suppression
- archivage
- notifications

---

## Notifications

Système temps réel.

Types :

- réponse forum
- message privé
- récompense
- annonce
- torrent validé
- avertissement

Contenu disparu : une notification garde son lien, mais le torrent, la demande, le sujet
de forum ou l'annonce visés peuvent être supprimés ou retirés. Au clic, le site vérifie
d'abord que la cible existe (`NotificationTargetChecker`). Si elle a disparu, la
notification est marquée lue et le membre revient sur la liste avec le message « Ce
contenu n'existe plus : il a été supprimé ou retiré », au lieu d'une page 404. Les liens
vers une page fixe ou un réglage ne sont jamais bloqués.

---

## Classements

Créer des classements. Exemples :

- meilleur seed
- meilleur uploader
- meilleure réputation
- plus ancien membre
- meilleur contributeur

« Meilleur uploader » compte l'upload envoyé sur le site **et** le crédit de migration (`credited_upload`), comme le ratio du membre (`User::effectiveUpload`). Les comptes restreints restent exclus de tous les classements.

---

## Teams

Une team regroupe les membres d'un groupe de release : ses torrents portent
son nom, et elle peut être autorisée par le staff à publier sans validation.

### Création sur demande

- Tout membre peut demander l'ouverture de sa team (`/teams/demande`) : nom,
  présentation, couleur, et **preuves** que la team est bien la sienne (liens
  vers ses releases ou ses NFO, profil de membre de la team sur d'autres
  trackers, explication de son rôle). Les preuves ne sont lues que par le staff.
- Un nom est protégé dès le dépôt : impossible de demander une team qui existe
  déjà sur le site ou un nom déjà en cours d'examen. Une seule demande en
  attente par membre ; il peut la retirer.
- Le staff (`team.manage`) traite la file `/moderation/teams/demandes` : les
  liens des preuves y sont cliquables. Accepter crée la team et en nomme le
  demandeur responsable ; refuser exige un motif, que le demandeur lit sur sa
  page de demande. Les deux décisions sont notifiées et tracées au journal de
  modération.
- Le staff peut toujours créer une team directement (`/moderation/teams`).

### Adhésion gérée par le responsable

Rejoindre une team n'est pas libre : un membre peut publier sous le nom de sa
team, entrer sans accord revenait à pouvoir signer ses releases. Le membre
demande à rejoindre, le responsable accepte ou refuse depuis la fiche de la
team. Le responsable peut aussi retirer un membre, passer la main à un autre,
et personnaliser la team (nom affiché, présentation, couleur, animation). Il ne
peut pas quitter la team tant qu'il y reste d'autres membres.

---

## Événements communautaires

### Concours (implémenté)

Le staff ouvre des concours depuis la modération (`/moderation/evenements`,
permission `moderation.events`) : un titre, une période bornée et jusqu'à trois
prix versés en points bonus.

La page publique `/evenements` présente les concours en cours, à venir et
terminés, avec le classement des trois premiers.

**Contrainte Zero Log** : un concours ne peut mesurer que des actions datées
(dont `created_at` est conservé sans constituer un historique de navigation) :

- torrents publiés
- messages de forum postés
- commentaires laissés
- points bonus gagnés

Les compteurs cumulés (seed, upload sur période) ne sont **pas** mesurables sur
une fenêtre : la Zero Log ne conserve pas ces séries temporelles.

**Clôture** : manuelle depuis la modération, ou automatique par la tâche
`event-closure` du cron (5 min). Les trois premiers reçoivent leurs points en
une seule passe, tracée (raison `event`) ; un concours clôturé ne se modifie ni
ne se supprime plus. Les actions d'un membre restreint ou sanctionné ne
comptent pas dans le classement.

### Objectifs communautaires (implémenté)

Le staff définit des objectifs (permission `moderation.goals`) affichés sur le
tableau de bord de chaque membre : une métrique, une cible, une période
(`ever`, `month`, `week`) et une récompense en points. Seules les métriques
datées acceptent une période courte ; les compteurs cumulés se mesurent
« depuis toujours ».

---

## Système d'invitations

### Décision — pas de système d'invitation

**Il n'existe aucun système d'invitation.** Le site est ouvert en permanence
aux inscriptions (`site.registration_open` = 1, `site.invite_only` = 0). Le
champ `user.default_invites` est conservé mais inutilisé. Aucun code
d'invitation, aucune limite, aucun historique à créer.

### Achat d'une invitation en boutique

Le code d'invitation existe malgré tout (page Paramètres → Invitations, crédit
par compte, permission `user.invite`), et la boutique en vend un crédit. La
boutique ne le vend que si cela sert à quelque chose : l'inscription doit
exiger une invitation (`site.invite_only` = 1) et le rôle du membre doit avoir
la permission `user.invite`. Sinon l'article est grisé avec le motif, et
l'achat est refusé côté serveur sans rien débiter. Un crédit acheté sans
pouvoir l'envoyer faisait perdre des points pour rien.

---

## Administration

Créer un panneau complet.

Gestion :

- utilisateurs
- torrents
- forum
- rôles
- permissions
- paramètres
- annonces
- événements

### Actualités (annonces)

Le module « Actualités » de l'administration (`/administration/annonces`)
permet de publier des annonces officielles. À la publication :

- chaque membre reçoit une notification (l'auteur compris — « tous les
  membres sans exception ») ; la préférence `notify.announcement` reste
  respectée : un membre qui l'a désactivée garde la notification dans son
  historique, sans la voir dans la cloche ;
- le clic sur la notification mène au post lui-même (`/annonces/{id}`) et la
  marque comme lue ;
- l'accueil ne liste plus les annonces : un bouton « Actualités » dans le
  bandeau mène à la liste publique (`/annonces`), qui montre les posts actifs
  en extrait avec pagination ;
- une annonce masquée ou supprimée n'est plus lisible ni listée : la page
  publique répond 404, pour ne pas laisser ouverte une URL que le staff a
  retirée.

Toute action (publication, masquage, réactivation, suppression) laisse une
trace dans le journal de modération.

### Console du propriétaire

`/administration/console` donne au propriétaire un terminal (serveur web, ou
serveurs déclarés en SSH) et une console MySQL. Elle est **éteinte par
défaut** : `OWNER_CONSOLE_ENABLED=true` dans le `.env` l'allume, ce qui permet
de la garder en préproduction et de la couper en production.

Verrous, tous côté serveur :

- console allumée et rôle principal « propriétaire » (compte d'aperçu exclu),
  sinon la page répond 404 ;
- permission `admin.maintenance` et double authentification (TOTP) re-vérifiée, comme toute page
  d'administration sensible ;
- la console a sa propre ressaisie, valable 15 minutes, 5 essais par quart d'heure ;
- jeton CSRF, durée et taille de sortie bornées, réponses `no-store`.

Zero Log : ni commande, ni requête, ni résultat n'est enregistré, pas même en
session. Le journal de modération note seulement l'ouverture et la fermeture.
Les cibles SSH (`OWNER_CONSOLE_SSH_TARGETS`) utilisent une clé dédiée et une
vérification stricte de l'empreinte du serveur ; le compte MySQL est celui des
migrations, sauf `OWNER_CONSOLE_DB_*`.

### Modération

Outils :

- signalements
- sanctions
- historique décisions
- notes internes staff
- **historique des restrictions** : chaque changement de niveau de
  restriction est enregistré dans `user_restrictions` avec son auteur,
  sa raison et sa date de levée — la timeline complète est visible sur
  le dossier membre
- **actions en masse** : la file de validation des torrents propose une
  sélection par checkboxes avec approbation ou refus groupé (le refus
  en masse transmet un motif commun à chaque auteur)
- **activité du staff** : page `/moderation/journal/activite-staff`
  agrégeant les décisions par modérateur sur une période configurable
  (torrents validés, signalements traités, sanctions émises, etc.)
- **alertes de seuils** : le hub de modération affiche automatiquement
  des alertes quand une file s'accumule (≥ 10 torrents en attente,
  ≥ 5 demandes d'aide, ≥ 20 H&R en attente, signalements > 48h)
- **notes partagées** : post-it persistants à côté du chat du staff
  (`/moderation/notes`), pour les rappels et procédures — contrairement
  au chat (fil conversationnel, rétention 14 jours), les notes restent
  jusqu'à suppression manuelle

**Interdictions par module** (forum, jeux, messagerie, envoi de torrents) : posées et levées
depuis le dossier membre sous la permission `user.restrict`, elles coupent une
seule activité sans restreindre le compte entier (ANTI_ABUSE.md —
Interdictions par module). « Envoi de torrents » refuse les nouveaux envois (site : page « Envois suspendus » ; API : `envoi_suspendu`) mais laisse modifier les torrents existants.

**Modération du forum** (permission `forum.moderate`) : épingler, verrouiller,
déplacer et supprimer un sujet entier depuis la page du sujet ; la suppression
d'un message individuel reste sous `forum.delete`. Toutes ces décisions sont
traçées au journal de modération.

**Raccourcis clavier — décision** : les raccourcis clavier existent pour la
navigation membre (`Ctrl+K`, touches simples `t`, `f`, `m`, etc. depuis le
tableau de bord). Aucun raccourci clavier n'est prévu pour les outils de
modération : les actions de modération sont suffisamment rares et engageantes
pour justifier une interaction explicite à la souris, et un raccourci
involontaire sur une action de sanction serait contre-productif.

**Garde automatique des routes du staff** : un test (`StaffRoutesAccessTest`)
lit toutes les routes de `/administration` et `/moderation` et échoue si l'une
n'a pas de garde de permission. Exceptions voulues : la saisie du code 2FA et
l'accueil de la modération (qui répond 403 s'il n'a aucun module à montrer).

**Permissions du staff réservées au staff** : un second test
(`StaffPermissionsTest`) relève les permissions exigées par ces routes et
vérifie que, telles que les migrations créent les rôles, aucun rôle hors staff
(du visiteur au super-uploader) n'en détient une. Il ne voit pas les réglages
faits ensuite depuis l'administration.

---

## Statistiques

### Décision — pas de page de statistiques générales

Aucune page publique de statistiques (nombre de torrents, espace total,
activité) n'est prévue. Le tracker garde ses propres compteurs globaux via
l'API interne, non exposés au web. La règle Zero Log s'applique inchangée :
aucun tracking individuel.

---

## Recherche globale

Moteur unifié (`/recherche`), dans la barre supérieure.

Recherche :

- torrents
- utilisateurs (pseudos affichés sans page de profil — voir « Profil utilisateur »)
- forum
- messages autorisés (conversations du demandeur uniquement)

Chaque section est bornée et renvoie vers la recherche détaillée de son module
quand il y a plus de résultats.

Les propositions de titres à la frappe cherchent chaque mot à part, séparateurs
ignorés, et tous doivent figurer dans le titre : « c'est la famille » retrouve
`C.Est.La.Famille.S08E01…` (avant, la phrase entière était cherchée telle quelle,
sans jamais correspondre aux points des noms de release). Même règle pour
l'autocomplétion de titres du staff et pour « Mes envois » (`TitleWords`).

---

## Système intelligent

Le site aide l'utilisateur au quotidien. Ce qui est en place :

- **aide contextuelle** : encart repliable (`components/help`) sur les pages
  sensibles — inscription, upload, sécurité du compte ;
- **détection d'erreurs de saisie** : validation immédiate pendant la frappe
  (`live-errors.js`) sur les mêmes formulaires, en plus de la validation
  serveur toujours refaite (SECURITY.md) ;
- **raccourcis clavier** : `Ctrl` + `K` pour la recherche, touches de
  navigation (`t` catalogue, `f` forum, `m` messages, `j` jeux, `b` boutique,
  `r` classements) et fenêtre d'aide `?`, disponibles depuis le tableau de
  bord ;
- **recommandations** : torrents suggérés d'après les favoris sur le tableau
  de bord.

---

## API

### Jetons personnels

Les applications externes s'authentifient par **jeton d'API personnel**, créé
et révoqué dans **Réglages → Accès et API**. Le jeton permet d'agir au nom
d'un membre sans connaître son mot de passe.

Un jeton lit par défaut. La **portée « Publier des torrents »** (`upload`),
cochée à la création, est la seule qui autorise la publication ; les jetons
créés avant son introduction ne l'ont pas.

Routes `/api/v1` :

- `GET /moi` — profil du porteur du jeton, grade, droit de publier et, pour
  un nouveau membre, temps restant avant de pouvoir publier
- `GET /derniers` — dernières sorties et exclusivités
- `GET /categories` — catégories avec leur id, le droit d'y publier et leurs
  groupes d'attributs (obligatoires ou non, options avec id)
- `GET /torrents` — recherche avec filtres
- `GET /torrents/{id}` — fiche d'un torrent
- `GET /torrents/{id}/fichier` — téléchargement du `.torrent`
- `POST /torrents` — publication (désactivée par défaut, portée `upload`,
  limite d'envois par minute) ; avec `tmdb_lookup=1`, le site complète
  description, identifiants, genres et affiches depuis TMDB avec sa propre
  clé : voir `docs/api-torrent-submission.md`

### Application mobile

L'application mobile Veldra (Android, code source public) parle à
`/api/mobile/v1`. La connexion demande les **mêmes éléments** que le site
(pseudo, mot de passe) et subit les mêmes limites (blocage après
trop d'échecs par pseudo et par origine, plafond de connexions réussies,
maintenance). Elle délivre un **jeton de session mobile** (préfixe `veldra_m_`)
valable `mobile.session_days` jours (30 par défaut), révocable depuis
l'application. Ce jeton porte la portée `mobile`, jamais accordée à un jeton
personnel : un outil tiers ne peut ni parler dans le chat ni jouer au nom du
membre. L'application couvre l'accueil, le chat, la messagerie, le forum,
le catalogue, les favoris et les mini-jeux. Les jeux joués depuis l'application
bénéficient d'une **seconde chance** décidée par le serveur
(`games.mobile_second_chance_percent`, 10 % par défaut) : une partie perdue
peut être rejouée une fois, sans second débit. Les réglages `mobile.*` se
trouvent dans l'administration. Détail des
routes : `docs/api-mobile.md`.

Les visiteurs du site sur Android (téléphone ou tablette, hors WebView) se
voient proposer l'application une fois, dans une fenêtre
(`views/partials/app-invite.php`, `app-invite.js`) qui rappelle qu'elle est
open source et se met à jour depuis GitHub, avec un lien vers la dernière
version publiée (`Veldra-opensource/veldra-mobile`, Releases). La décision se
prend dans le navigateur, à partir de l'agent utilisateur : le serveur ne lit
ni ne garde rien (Zero Log). La réponse est mémorisée dans le `localStorage` :
« Plus tard » (ou Échap) la fait taire 30 jours, le téléchargement un an. Rien
n'est proposé sur iOS, faute d'APK, ni si le stockage local est refusé.

L'API interne `/api/internal/*` reste réservée à la communication
serveur-à-serveur avec Veldra Tracker (TRACKER_ENGINE.md).

### Torznab (Radarr / Sonarr)

Le site expose un endpoint **Torznab** — le protocole qu'utilisent Radarr et
Sonarr pour interroger un indexeur. L'URL à configurer dans Radarr/Sonarr est :

```
https://votre-site/api/v1/torznab
```

La clé d'API est le jeton personnel du membre (préfixe `atlas_`), à saisir
dans le champ « API Key » de Radarr/Sonarr.

Prowlarr (indexeur « Generic Torznab ») ajoute `/api` à l'adresse saisie : le site répond
aussi sur `/api/v1/torznab/api`, avec le même comportement. Dans Prowlarr, saisir
`https://votre-site/api/v1/torznab`.

Actions supportées :

- `t=caps` — capacités de l'indexeur (catégories, types de recherche)
- `t=search` — recherche générique par titre (`q=`)
- `t=movie` — recherche de films (`q=`, `imdbid=`, `tmdbid=`, `cat=`)
- `t=tvsearch` — recherche de séries (`q=`, `tvdbid=`, `imdbid=`, `season=`, `ep=`, `cat=`)

**Stratégie « toujours trouvé en premier »** : la recherche par ID externe
(TMDB, IMDB, TVDB) est tentée d'abord — précis et immédiat. Si l'ID n'existe
pas encore sur nos torrents, la recherche retombe sur le titre (`q=`). Le
site répond toujours, même quand les IDs n'ont pas été renseignés à la
publication. Pour garantir la priorité du site dans Radarr/Sonarr, réglez
l'indexeur en **priorité 1** dans les paramètres de l'application.

**IDs externes** : à la publication, le service de suggestions récupère
automatiquement les IDs TMDB (films/séries) et TVDB/IMDB (séries via TVMaze)
quand le membre choisit une suggestion. Ces IDs sont stockés sur le torrent
et exposés dans la réponse Torznab, ce qui permet à Radarr/Sonarr de faire
le lien entre une recherche par ID et le torrent correspondant.

**Téléchargement** : le `.torrent` est servi via
`/api/v1/torznab/download?id={id}&apikey={clé}`, reconstruit avec la passkey
du membre — comme pour le flux RSS.

**Catégories** : les catégories du site sont mappées vers les codes Newznab
standards (Films → 2000, Séries → 5000, Musique → 3000, Jeux → 1000,
Logiciels → 4000, Livres → 7000, XXX → 6000). Radarr/Sonarr peuvent filtrer
par catégorie avec le paramètre `cat=`.

---

## Design futuriste

Toutes les fonctionnalités doivent respecter :

- interface moderne
- animations fluides
- responsive
- expérience premium

---

## Règle finale

Veldra doit être :

- un tracker performant
- une communauté active
- une plateforme moderne
- simple pour les nouveaux
- complète pour les experts

Chaque fonctionnalité doit améliorer l'expérience utilisateur.

## Accueil : torrents sans seeder

Les deux vitrines de l'accueil (exclusivités et dernières sorties) masquent les
torrents sans aucun seeder. Ils restent dans le catalogue et sur leur fiche, et
reviennent à l'accueil après la recopie des compteurs (tâche `torrent-swarm`).

**Recherche de fiches (publication et modification)** : jusqu'à dix fiches par
source (`suggestions.max_results`), car une série à plusieurs éditions nationales
(LEGO Masters : USA, Australie, Royaume-Uni, Allemagne, Pays-Bas, France…) en
dépassait cinq et l'édition cherchée restait cachée. Les genres TMDB sont traduits
vers le classement du site, « Reality » devenant « Téléréalité » ; un genre sans
équivalent est omis et les cases se cochent à la main.

### Couleurs sur plusieurs lignes et balise `[center]` seule
Le menu « Couleur » de l'éditeur ajoute une balise par ligne quand la sélection couvre plusieurs lignes (une couleur ne traverse pas les paragraphes). Une balise BBCode `[center]` sans `[/center]` n'ouvre plus de bloc centré : elle est ignorée.
