# Veldra — SECURITY.md

## Objectif sécurité

Veldra doit être conçu avec une approche **Security First**.

La sécurité doit être intégrée dès la conception.

Le système doit protéger :

- les comptes utilisateurs
- les données privées
- la base de données
- les fichiers
- les serveurs
- les administrateurs
- l'infrastructure réseau

Aucune fonctionnalité ne doit être développée sans réflexion sécurité.

---

## Principe général

Appliquer :

- Zero Trust
- Least Privilege
- Defense In Depth
- Secure By Design
- Privacy By Design

Ne jamais faire confiance :

- au navigateur
- aux données utilisateur
- aux API externes
- aux fichiers envoyés
- aux paramètres URL
- aux requêtes HTTP

Tout doit être vérifié côté serveur.

---

## Politique Zero Log

Veldra utilise une politique : **ZERO LOG UTILISATEUR**

Interdiction de stocker :

- IP utilisateur
- historique navigation
- pages visitées
- recherches
- torrents consultés
- habitudes utilisateur
- tracking comportemental
- empreinte navigateur
- localisation
- appareil utilisateur

Aucun :

- Google Analytics
- tracker publicitaire
- pixel
- système de tracking tiers

---

## Logs techniques minimum

Les logs utilisateurs sont désactivés.

Autorisé uniquement :

- erreurs PHP critiques
- erreurs serveur
- erreurs MySQL critiques
- crash système

Ne jamais enregistrer :

- pseudo
- IP
- contenu utilisateur
- données privées

Les logs techniques doivent être :

- limités dans le temps
- automatiquement supprimés
- protégés

---

## Anti-indexation

Le site est privé : il ne doit apparaître dans aucun moteur de recherche ni
servir à l'entraînement d'un modèle d'IA. La consigne est appliquée à trois
niveaux, pour couvrir les robots respectueux comme les aspirateurs qui
ignorent les conventions :

1. `public/robots.txt` — refus total (`Disallow: /` pour tous les agents),
   avec rappel explicite pour les aspirateurs IA connus (GPTBot, ClaudeBot,
   CCBot, PerplexityBot, Bytespider, Google-Extended, Applebot-Extended…).
2. Balise `<meta name="robots" content="noindex, nofollow, noarchive,
   noimageindex">` dans `views/partials/head.php` (toutes les pages passent
   par ce partial) et en-tête `X-Robots-Tag` équivalent appliqué par
   `SecurityHeaders` à toutes les réponses, y compris celles sans `<head>`.
3. `BlockIndexingBots` — premier middleware global : tout agent connu
   (moteur de recherche ou aspirateur IA) reçoit 403 avant même l'ouverture
   de session.

Ne jamais publier de sitemap, de flux d'indexation ni d'URL publique vers des
pages du site. Si le site a déjà été indexé par le passé, demander la
désindexation auprès des moteurs concernés (Search Console, Bing Webmaster,
Yandex Webmaster) : le `noindex` sert ensuite de garde-fou.

---

## Authentification

Système :

- Pseudo
- Mot de passe

Le code secret numérique a été retiré : il bloquait des membres légitimes (oubli,
blocage après trois essais) sans protéger davantage qu'un mot de passe solide.
La colonne `secret_code_hash` subsiste, inutilisée, et ne reçoit plus pour les
nouveaux comptes qu'un haché aléatoire : la supprimer invaliderait les sessions
ouvertes et les jetons « rester connecté », qui en portent l'empreinte.
Le mot de passe est redemandé avant les opérations sensibles (suppression de
compte, QR code mobile, activation ou retrait de la double authentification).

### Double authentification (TOTP)

Obligatoire pour tout compte qui détient un droit d'administration, de
modération ou de staff (préfixes `admin.`, `moderation.`, `staff.`,
`user.restrict`, `user.manage_roles`) ; facultative pour les autres membres.

- RFC 6238 : HMAC-SHA1, 6 chiffres, pas de 30 s, tolérance d'un pas de chaque
  côté, compatible avec toute application d'authentification ;
- le secret est chiffré en base (AES-256-GCM, clé `STAFF_CHAT_KEY`) ; changer
  cette clé rend les secrets illisibles, et chaque compte doit alors être
  réinitialisé ;
- un code ne sert qu'une fois (protection contre le rejeu, `last_step`) ;
- le site redemande un code toutes les 12 h pour les droits sensibles, et
  l'application mobile toutes les 15 min ; sans TOTP activé, le staff est mené
  à l'activation et l'API mobile d'administration reste fermée (`403 totp_requis`) ;
- 5 essais par quart d'heure, puis la session est fermée ;
- le staff ne peut pas désactiver sa double authentification ;
- téléphone perdu : le propriétaire exécute `php bin/totp-reset <pseudo>` sur
  le serveur ; aucune route web n'offre cette opération ;
- le mot de passe seul ne lie jamais un téléphone à un compte staff : tant que
  le TOTP n'est pas actif, l'activation exige aussi un **code de récupération**,
  consommé (`StaffSecondFactorGuard`). Pour la même raison, régénérer les codes
  d'un compte staff exige le code TOTP s'il est actif, sinon un code de
  récupération actuel. Un compte staff qui n'a plus ni code ni TOTP en reçoit
  un d'un administrateur (fiche du membre) ou du propriétaire, en ligne de
  commande : `php bin/recovery-codes <pseudo>` (nouveau lot, affiché une fois) ;
- le secret en attente (QR code, clé texte) n'est affiché et confirmable que
  dans la session qui a démarré l'activation.

### Connexion par confirmation sur téléphone

Facultative, désactivée par défaut ; le membre l'active (mot de passe redemandé)
dans Paramètres → Sécurité. La page `/connexion/telephone` affiche un QR code
(`veldra-web:…`, 256 bits, empreinte seule en base, usage unique, 2 minutes) que
l'application, où le membre est déjà connecté, scanne puis approuve
(`POST /api/mobile/v1/connexion-web/approuver`). Seul le navigateur qui a affiché
le code, et qui le garde dans sa session, peut ouvrir la session du site. Les
mêmes refus que la connexion par mot de passe s'appliquent (maintenance). Les
droits sensibles du staff exigent toujours leur code TOTP.

Limite connue de tout QR de connexion : un attaquant qui montre *son* QR à une
victime lui fait ouvrir la session de l'attaquant sur son compte. Avec
`PHONE_LOGIN_NUMBER_MATCH=true`, la page affiche un nombre à deux chiffres que
l'application exige à l'approbation (à activer une fois l'application à jour) ;
cela rend l'attaque plus difficile sans la supprimer.

La première activation du TOTP sur un compte à droits sensibles est consignée au
journal de modération (`totp.enabled`) : un second téléphone lié par quelqu'un
qui connaît le mot de passe laisse une trace.

### Perte du mot de passe et des codes de récupération

Aucune adresse email n'est liée aux comptes. Un membre qui a perdu à la fois son
mot de passe et ses codes de récupération ouvre une demande (`/contacter-le-staff`).
Le staff qui a `user.manage_roles` (les administrateurs ; double authentification à jour) émet depuis la
fiche du membre un **code de récupération unique** qui remplace tous ses codes ;
le membre le saisit sur `/mot-de-passe-oublie` avec son pseudo et choisit un
nouveau mot de passe, ce qui ferme toutes ses sessions. Le staff ne voit ni ne
choisit jamais le mot de passe. Même hiérarchie que les restrictions (rôle
strictement supérieur, jamais soi-même, jamais le compte de démonstration ni les
pseudos réservés) ; chaque émission est consignée au journal de modération
(`user.access_reset`).

### Mot de passe

Obligatoire :

- Argon2id
- sel unique
- jamais en clair

---

## Protection brute force

Mettre en place :

- limitation des tentatives (8 par pseudo et par fenêtre de 15 minutes par défaut, `AUTH_MAX_ATTEMPTS`)
- délai progressif
- blocage temporaire
- protection par IP uniquement technique et temporaire si nécessaire
- protection contre attaques distribuées

Ne jamais révéler :

- pseudo existant
- mot de passe incorrect
- code incorrect

Message unique : `"Identifiants incorrects"`

---

## Anti-scraping

Le site est privé, mais un bot qui possède un compte peut aspirer le catalogue
en se reconnectant en boucle et en enchaînant les pages. Deux verrous
transitoires le freinent, **sans rien enregistrer** (politique Zero Log) :

- **Connexions réussies** (`LoginSuccessLimit`) : au-delà de
  `security.success_limit.max_per_window` connexions RÉUSSIES par compte et par
  fenêtre (défaut : 6 / heure), la connexion est refusée poliment et la session
  refermée. Distinct de la protection brute force, qui ne compte que les échecs.
- **Pages du catalogue** (`ThrottleCatalog`) : au-delà de
  `security.scrape.max_per_window` consultations de pages du catalogue par
  session et par fenêtre (défaut : 60 / minute), réponse HTTP 429. Les flux RSS
  et Torznab ne passent pas par ce verrou : ils sont faits pour être consommés
  par des clients.

Garanties Zero Log :

- les compteurs vivent dans le cache volatile (`RateLimiter`), avec expiration ;
- les clés sont des empreintes hachées, salées par la clé applicative : jamais
  de pseudo en clair, jamais d'IP, jamais de donnée comportementale ;
- la fenêtre n'est pas repoussée par les tentatives suivantes : un flot continu
  ne prolonge pas le blocage au-delà de la fenêtre d'origine ;
- les seuils se règlent par variables d'environnement
  (`AUTH_SUCCESS_MAX_PER_WINDOW`, `AUTH_SUCCESS_WINDOW_SECONDS`,
  `SCRAPE_MAX_PER_WINDOW`, `SCRAPE_WINDOW_SECONDS`).

Limite assumée : le compteur de connexions est par compte. Un aspirateur qui
distribue son travail sur de nombreux comptes n'est pas détecté — la corrélation
inter-comptes exigerait d'enregistrer des données, interdites.

---

## Sessions

Utiliser :

- identifiant session aléatoire
- régénération après connexion
- expiration automatique
- destruction complète à la déconnexion (tous les comptes du navigateur)

Changement de compte (bouton « Switch », `AccountSwitchService`) :

- ajouter un compte exige le pseudo et le mot de passe et passe par les mêmes contrôles que la connexion (`LoginGate` : blocage, plafond anti-scraper, maintenance)
- 5 comptes au plus par navigateur, un seul actif à la fois
- chaque bascule vide la session (re-vérification du mot de passe, console du propriétaire…), régénère l'identifiant et le jeton CSRF
- un compte en attente garde une empreinte HMAC de ses secrets hachés : si le mot de passe change, il faut le reconnecter

Cookies :

- HttpOnly
- Secure
- SameSite=Lax — Strict empêchait le cookie de partir quand un membre arrive
  par un lien extérieur (réseaux sociaux, messagerie) : le site le voyait
  anonyme et lui annonçait une session expirée. La protection contre les
  requêtes mutantes venues d'ailleurs reste le jeton CSRF, exigé sur toute
  route mutante.

Interdire :

- stockage mot de passe navigateur côté serveur
- session permanente non contrôlée

La session expire après douze heures d'inactivité (`SESSION_LIFETIME`). Deux heures déconnectaient un membre entre deux passages dans la journée, au point que « ma session a expiré » soit devenu le signalement le plus fréquent ; douze heures couvrent une journée d'usage sans ouvrir la fenêtre d'un appareil partagé à la nuit entière.

La case facultative « Rester connecté » crée un jeton aléatoire distinct de la session, haché en base, avec une durée absolue de 30 jours. Le cookie est Host-only, Secure, HttpOnly et SameSite=Lax (voir ci-dessus). La reconnexion GET renouvelle le jeton et la session, passe par les plafonds de connexion et la maintenance ; tout changement de secret invalide son empreinte. La déconnexion le révoque. Aucun historique ni IP n'est enregistré.

---

## MySQL / MariaDB Security

### Compte SQL

Ne jamais utiliser : `root`

Créer un utilisateur dédié, exemple : `atlas_app`

Permissions minimales : `SELECT`, `INSERT`, `UPDATE`, `DELETE` — uniquement sur les tables nécessaires.

### Connexion MySQL

Obligatoire :

- SSL/TLS entre PHP et MySQL
- certificat serveur vérifié
- timeout connexion
- charset UTF8MB4

Configuration :

```
PDO
ATTR_EMULATE_PREPARES = false
ATTR_ERRMODE = EXCEPTION
```

### Requêtes SQL

Interdit :

- concaténation SQL
- variables directement dans requêtes

Obligatoire :

- requêtes préparées
- paramètres liés
- validation entrée

Protection :

- SQL Injection
- Blind SQL Injection
- Time Based Injection

### Base de données

Créer :

- index adaptés
- clés étrangères
- contraintes
- transactions

Éviter :

- données dupliquées
- colonnes inutiles
- stockage massif inutile

### Sauvegardes MySQL

Créer un système :

- sauvegarde automatique
- chiffrement sauvegarde
- vérification restauration
- rotation sauvegardes

Ne jamais stocker les sauvegardes publiquement.

---

## Chiffrement données sensibles

Les données sensibles doivent être chiffrées.

Utiliser :

- AES-256 lorsque nécessaire
- clés séparées
- variables environnement

---

## Protection PHP

Obligatoire :

- PHP version récente
- désactivation fonctions dangereuses inutilisées
- erreurs cachées en production
- affichage erreur désactivé

Production :

```
display_errors = Off
log_errors = On
```

Développement (`app.debug = true`) :

- les erreurs PHP vont au flux d'erreurs du serveur (`display_errors = stderr`),
  jamais dans la réponse HTTP : un warning affiché dans le navigateur révélerait
  les chemins serveur.
- la page d'erreur applicative montre la trace d'exception, mais sans chemins
  absolus : le préfixe du projet est remplacé par `{APP}` (fichier et ligne
  restent lisibles). La trace complète ne sort que dans les logs techniques.

---

## Protection HTTP

Headers sécurité à activer :

- Content-Security-Policy
- Strict-Transport-Security
- X-Frame-Options
- X-Content-Type-Options
- Referrer-Policy
- Permissions-Policy

Exception assumée à la règle « aucune ressource tierce » : les images
`https://image.tmdb.org/t/p/…` et `https://zupimages.net/up/…` (le lien de
visionneuse zupimages est converti en lien direct) sont affichées dans les
descriptions (Markdown, `app/Core/Text/Markdown.php`) et autorisées par
`img-src`. Elles sont chargées sans referrer, mais ces hébergeurs voient l'IP
du visiteur. Aucun autre hôte d'images n'est accepté.

Même logique pour les bandes-annonces : une ligne qui ne contient qu'un lien
YouTube (URL nue, lien texte ou miniature cliquable) devient un lecteur
`https://www.youtube-nocookie.com/embed/<id>`, construit depuis l'identifiant
seul et autorisé par `frame-src`. La miniature `img.youtube.com` n'est jamais
chargée. Le lecteur ne charge rien avant d'être visible (`loading="lazy"`).

Une présentation écrite en BBCode (`[img]`, `[b]`, `[url]`, `[color]`…) est
d'abord traduite en Markdown (`app/Core/Text/BbCode.php`), puis rendue par le
même moteur : mêmes échappements, mêmes hôtes d'images et de vidéos. Couleurs,
tailles et alignements sont retirés, jamais transmis au HTML.

### HTTPS

Obligatoire.

Tout accès HTTP doit rediriger vers HTTPS.

Utiliser : TLS moderne.

Désactiver : TLS anciens.

---

## Protection XSS

Toutes les sorties doivent être échappées.

Interdire :

- HTML utilisateur direct
- JavaScript utilisateur
- scripts injectés

---

## Protection CSRF

Tous les formulaires sensibles :

- token CSRF obligatoire
- validation serveur

---

## Upload fichiers

Protection complète.

Vérifier :

- taille
- MIME réel
- extension
- contenu

Obligatoire :

- nouveau nom fichier
- stockage hors dossier public
- permissions limitées

Interdire :

- PHP uploadé
- exécution fichier upload
- fichiers dangereux

---

## Permissions fichiers serveur

Principe : minimum nécessaire.

Interdire : `chmod 777`

Recommandé :

- fichiers : `644`
- dossiers : `755`
- fichiers sensibles : `600`

---

## Serveur Linux

Sécurité :

- mises à jour régulières
- firewall actif
- ports minimum ouverts
- SSH sécurisé
- clé SSH uniquement
- désactivation root SSH
- fail2ban si nécessaire

---

## Nginx / Apache

Protection :

- limitation requêtes
- taille upload limitée
- headers sécurité
- compression contrôlée
- cache sécurisé

Interdire :

- listing dossiers
- accès fichiers sensibles

---

## API

Sécurité :

- authentification obligatoire
- permissions
- rate limiting
- validation entrée
- réponses filtrées

Jamais exposer :

- erreurs SQL
- chemins serveur
- informations internes

---

## Administration

Interface admin protégée.

Obligatoire :

- permissions strictes
- confirmation actions sensibles
- double validation
- protection CSRF
- séparation admin/utilisateur

---

## Code source

Interdit :

- mots de passe dans le code
- clés API dans Git
- informations serveur

Utiliser :

- `.env`
- secrets externes
- variables environnement

---

## Dépendances

Toutes les librairies doivent être :

- maintenues
- mises à jour
- vérifiées

Supprimer : dépendances inutiles.

---

## Tests sécurité

Prévoir :

- tests automatisés
- analyse dépendances
- tests permissions
- tests injections
- tests authentification

---

## Fermeture de compte et notifications push

Le pseudo `compte-supprime` est réservé au compte anonyme. Si un membre actif
le porte déjà, la fermeture est refusée avant toute réattribution : le staff
doit résoudre la collision sans lui attribuer les publications d'autres membres.

Les abonnements Web Push n'acceptent que des endpoints HTTPS des services
Google FCM, Mozilla, Windows et Apple. Les redirections sont désactivées à
l'envoi. Les champs de clés imbriqués sont validés séparément ; les données
supplémentaires ne sont pas retenues. La charge suit RFC 8291 (`aes128gcm`) et
la clé VAPID publique est dérivée de la clé privée configurée.

---

## Règle finale

Veldra doit être :

- sécurisé par défaut
- privé par défaut
- minimaliste en collecte de données
- résistant aux attaques courantes
- évolutif
- maintenable

La sécurité n'est pas une fonctionnalité.

La sécurité est une base du projet.
