<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Repositories\UserPreferenceRepository;

/**
 * Préférences d'un membre.
 *
 * Le catalogue vit ici : chaque préférence déclare son type, ses valeurs
 * acceptées et son défaut. Une valeur inconnue est refusée plutôt que stockée —
 * sans quoi un formulaire trafiqué pourrait écrire n'importe quoi en base.
 *
 * Les défauts ne sont jamais écrits : leur absence en base est ce qui permet
 * d'en changer plus tard sans écraser les choix explicites des membres.
 */
final class PreferenceService
{
    /**
     * Catalogue des préférences.
     *
     * @var array<string, array{type: string, default: string, options?: array<int, string>, label: string, group: string}>
     */
    private const CATALOG = [
        // --- Notifications ---
        'notify.forum_reply' => [
            'type' => 'bool', 'default' => '1', 'group' => 'notifications',
            'label' => 'Réponse sur un sujet que je suis',
        ],
        'notify.forum_mention' => [
            'type' => 'bool', 'default' => '1', 'group' => 'notifications',
            'label' => 'Mention de mon pseudo sur le forum',
        ],
        'notify.chat_mention' => [
            'type' => 'bool', 'default' => '1', 'group' => 'notifications',
            'label' => 'Mention de mon pseudo dans le chat',
        ],
        'notify.forum_solution' => [
            'type' => 'bool', 'default' => '1', 'group' => 'notifications',
            'label' => 'Ma réponse retenue comme solution',
        ],
        'notify.torrent_approved' => [
            'type' => 'bool', 'default' => '1', 'group' => 'notifications',
            'label' => 'Ma publication est mise en ligne',
        ],
        'notify.torrent_rejected' => [
            'type' => 'bool', 'default' => '1', 'group' => 'notifications',
            'label' => 'Ma publication est refusée',
        ],
        'notify.torrent_comment' => [
            'type' => 'bool', 'default' => '1', 'group' => 'notifications',
            'label' => 'Commentaire sur un torrent que j’ai publié',
        ],
        'notify.swarm_dead' => [
            'type' => 'bool', 'default' => '1', 'group' => 'notifications',
            'label' => 'Un favori n’a plus aucun seedeur',
        ],
        'notify.message' => [
            'type' => 'bool', 'default' => '1', 'group' => 'notifications',
            'label' => 'Nouveau message privé',
        ],
        'notify.badge' => [
            'type' => 'bool', 'default' => '1', 'group' => 'notifications',
            'label' => 'Badge obtenu',
        ],
        'notify.promotion' => [
            'type' => 'bool', 'default' => '1', 'group' => 'notifications',
            'label' => 'Changement de rôle',
        ],
        'notify.bonus' => [
            'type' => 'bool', 'default' => '1', 'group' => 'notifications',
            'label' => 'Points bonus accordés par le staff',
        ],
        'notify.gift' => [
            'type' => 'bool', 'default' => '1', 'group' => 'notifications',
            'label' => 'Don de points reçu d’un membre',
        ],
        'notify.invitation' => [
            'type' => 'bool', 'default' => '1', 'group' => 'notifications',
            'label' => 'Mon invitation a été utilisée',
        ],
        'notify.warning' => [
            'type' => 'bool', 'default' => '1', 'group' => 'notifications',
            'label' => 'Avertissement reçu',
        ],
        'notify.restriction' => [
            'type' => 'bool', 'default' => '1', 'group' => 'notifications',
            'label' => 'Restriction posée ou levée sur mon compte',
        ],
        'notify.announcement' => [
            'type' => 'bool', 'default' => '1', 'group' => 'notifications',
            'label' => 'Annonce officielle du site',
        ],

        // --- Push (Web Push) ---
        // Préférence globale : coupe tout push si désactivée. Les sous-clés
        // affinent par domaine : un membre peut vouloir les push pour les
        // messages privés mais pas pour le forum. Le défaut est « off » : le
        // push est intrusif, il doit être opt-in, pas opt-out.
        'push.enabled' => [
            'type' => 'bool', 'default' => '0', 'group' => 'push',
            'label' => 'Recevoir des notifications push sur mes appareils',
        ],
        'push.forum' => [
            'type' => 'bool', 'default' => '1', 'group' => 'push',
            'label' => 'Push : réponses, mentions et solutions du forum',
        ],
        'push.torrents' => [
            'type' => 'bool', 'default' => '1', 'group' => 'push',
            'label' => 'Push : publications, commentaires et essaims',
        ],
        'push.messages' => [
            'type' => 'bool', 'default' => '1', 'group' => 'push',
            'label' => 'Push : messages privés',
        ],
        'push.compte' => [
            'type' => 'bool', 'default' => '1', 'group' => 'push',
            'label' => 'Push : badges, promotions, points bonus et dons',
        ],
        'push.moderation' => [
            'type' => 'bool', 'default' => '1', 'group' => 'push',
            'label' => 'Push : avertissements et restrictions',
        ],
        'push.site' => [
            'type' => 'bool', 'default' => '1', 'group' => 'push',
            'label' => 'Push : annonces officielles du site',
        ],

        // --- Confidentialité ---
        'privacy.messages_from' => [
            'type' => 'choice', 'default' => 'all', 'group' => 'privacy',
            'options' => ['all', 'none'],
            'label' => 'Qui peut m’écrire',
        ],
        'privacy.show_activity' => [
            'type' => 'bool', 'default' => '1', 'group' => 'privacy',
            'label' => 'Afficher mes statistiques sur mon profil',
        ],

        // --- Affichage ---
        'display.theme' => [
            'type' => 'choice', 'default' => 'dark', 'group' => 'display',
            'options' => ['auto', 'dark', 'light'],
            'label' => 'Thème',
        ],
        'display.compact' => [
            'type' => 'bool', 'default' => '0', 'group' => 'display',
            'label' => 'Affichage compact des listes',
        ],
        'display.reduce_motion' => [
            'type' => 'bool', 'default' => '0', 'group' => 'display',
            'label' => 'Réduire les animations',
        ],
        // Retenue plutôt que remise à zéro à chaque visite : une préférence de
        // présentation qu'il faut réaffirmer à chaque page cesse d'en être une.
        'display.torrent_view' => [
            'type' => 'choice', 'default' => 'cartes', 'group' => 'display',
            'options' => ['cartes', 'liste', 'galerie'],
            'label' => 'Présentation du catalogue',
        ],
        'display.home_exclusive_view' => [
            'type' => 'choice', 'default' => 'cartes', 'group' => 'display',
            'options' => ['cartes', 'liste', 'galerie'],
            'label' => 'Présentation des exclusivités',
        ],
        'display.home_latest_view' => [
            'type' => 'choice', 'default' => 'cartes', 'group' => 'display',
            'options' => ['cartes', 'liste', 'galerie'],
            'label' => 'Présentation des dernières sorties',
        ],
        'display.hide_adult' => [
            'type' => 'bool', 'default' => '0', 'group' => 'display',
            'label' => 'Masquer le contenu adulte',
        ],
        // Retenue comme la présentation du catalogue : c'est un réglage de
        // présentation, pas un historique. Le bouton du catalogue l'enregistre.
        'display.hide_own_uploads' => [
            'type' => 'bool', 'default' => '0', 'group' => 'display',
            'label' => 'Masquer mes envois dans le catalogue',
        ],
        'display.show_chat' => [
            'type' => 'bool', 'default' => '1', 'group' => 'display',
            'label' => 'Afficher le chat',
        ],
        // Alerte sur les nouveaux messages du chat : désactivée par défaut, car
        // tout le monde ne veut pas être dérangé par un salon animé.
        'display.chat_alerts' => [
            'type' => 'bool', 'default' => '0', 'group' => 'display',
            'label' => 'Être alerté des nouveaux messages du chat',
        ],
        // Petite pochette dans les cartes du catalogue : activée par défaut, car
        // le survol n'existe pas au toucher ; chaque membre peut la désactiver
        // pour retrouver l'ancienne carte.
        'display.list_covers' => [
            'type' => 'bool', 'default' => '1', 'group' => 'display',
            'label' => 'Afficher les pochettes dans la liste',
        ],
        // Catégories écartées des vitrines de l'accueil : une liste d'identifiants
        // séparés par des virgules, vide par défaut (tout est affiché). Elle ne
        // touche que l'accueil : le catalogue complet montre toujours tout.
        'display.home_hidden_categories' => [
            'type' => 'ids', 'default' => '', 'group' => 'display',
            'label' => 'Catégories masquées sur l’accueil',
        ],
        'display.chat_size' => [
            'type' => 'choice', 'default' => 'max', 'group' => 'display',
            'options' => ['max', 'normal'],
            'label' => 'Taille par défaut du chat',
        ],
    ];

    public function __construct(private readonly UserPreferenceRepository $preferences)
    {
    }

    /**
     * Toutes les préférences d'un membre, défauts compris.
     *
     * @return array<string, string>
     */
    public function allFor(int $userId): array
    {
        $stored = $this->preferences->allFor($userId);
        $resolved = [];

        foreach (self::CATALOG as $key => $definition) {
            $resolved[$key] = $stored[$key] ?? $definition['default'];
        }

        return $resolved;
    }

    /**
     * Définitions d'un groupe, pour construire un formulaire.
     *
     * @return array<string, array<string, mixed>>
     */
    public function group(string $group): array
    {
        return array_filter(
            self::CATALOG,
            static fn (array $definition): bool => $definition['group'] === $group,
        );
    }

    public function get(int $userId, string $key): string
    {
        if (!isset(self::CATALOG[$key])) {
            return '';
        }

        return $this->preferences->value($userId, $key) ?? self::CATALOG[$key]['default'];
    }

    public function enabled(int $userId, string $key): bool
    {
        return $this->get($userId, $key) === '1';
    }

    /**
     * Enregistre une préférence isolée.
     *
     * Distinct de `saveGroup()`, qui parcourt tout un groupe et ramène au défaut
     * ce que le formulaire n'a pas envoyé : l'employer pour une seule clé
     * effacerait les autres réglages du même groupe.
     *
     * @return bool false si la clé est inconnue ou la valeur hors catalogue.
     */
    public function set(int $userId, string $key, string $value): bool
    {
        $definition = self::CATALOG[$key] ?? null;

        if ($definition === null) {
            return false;
        }

        if ($definition['type'] === 'choice' && !in_array($value, $definition['options'] ?? [], true)) {
            return false;
        }

        if ($definition['type'] === 'ids') {
            $ids = self::parseIds($value);

            if ($ids === null) {
                return false;
            }

            $value = implode(',', $ids);
        }

        $this->preferences->set($userId, $key, $value);

        return true;
    }

    /**
     * Identifiants de catégories que le membre écarte de l'accueil.
     *
     * @return list<int>
     */
    public function hiddenHomeCategories(int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }

        return self::parseIds($this->get($userId, 'display.home_hidden_categories')) ?? [];
    }

    /**
     * Lit une liste d'identifiants « 3,7,12 » : entiers positifs, sans doublon.
     *
     * @return list<int>|null null si la valeur contient autre chose que des
     *                        chiffres et des virgules, ou dépasse 60 entrées.
     */
    private static function parseIds(string $value): ?array
    {
        $value = trim($value);

        if ($value === '') {
            return [];
        }

        if (preg_match('/^\d+(,\d+)*$/', $value) !== 1) {
            return null;
        }

        $ids = array_values(array_unique(array_map('intval', explode(',', $value))));
        $ids = array_values(array_filter($ids, static fn (int $id): bool => $id > 0));

        return count($ids) > 60 ? null : $ids;
    }

    /**
     * Enregistre les préférences d'un groupe à partir d'une soumission.
     *
     * Les cases décochées n'apparaissent pas dans la requête : on parcourt donc
     * le catalogue et non l'entrée, sinon désactiver une option serait
     * impossible.
     *
     * @param array<string, mixed> $input
     * @return int Nombre de préférences enregistrées.
     */
    public function saveGroup(int $userId, string $group, array $input): int
    {
        $saved = 0;

        foreach ($this->group($group) as $key => $definition) {
            // Une liste d'identifiants se règle depuis l'accueil, pas par un formulaire.
            if ($definition['type'] === 'ids') {
                continue;
            }

            $champ = $this->fieldName($key);

            $valeur = match ($definition['type']) {
                'bool' => isset($input[$champ]) ? '1' : '0',
                'choice' => is_scalar($input[$champ] ?? null) ? (string) $input[$champ] : $definition['default'],
                default => $definition['default'],
            };

            // Une valeur hors catalogue est ramenée au défaut plutôt qu'écrite.
            if ($definition['type'] === 'choice' && !in_array($valeur, $definition['options'] ?? [], true)) {
                $valeur = $definition['default'];
            }

            $this->preferences->set($userId, $key, $valeur);
            ++$saved;
        }

        return $saved;
    }

    /**
     * Nom du champ HTML correspondant à une clé.
     *
     * Le point n'est pas praticable dans un nom de champ : PHP le remplace par
     * un underscore à la réception, ce qui casserait la correspondance.
     */
    public function fieldName(string $key): string
    {
        return str_replace('.', '_', $key);
    }

    /**
     * Préférences de notification, rangées par domaine.
     *
     * Le domaine vient de `NotificationService::TYPES` : c'est lui qui décrit
     * ce que le site sait émettre, et la page de réglages ne doit pas en
     * inventer un second.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function notificationGroups(): array
    {
        $parPreference = [];

        foreach (NotificationService::TYPES as $type) {
            $parPreference[$type['preference']] = $type['group'];
        }

        $groupes = [];

        foreach (array_keys(NotificationService::GROUPS) as $groupe) {
            $groupes[$groupe] = [];
        }

        foreach ($this->group('notifications') as $clef => $definition) {
            $groupe = $parPreference[$clef] ?? 'site';
            $groupes[$groupe][$clef] = $definition;
        }

        // Un groupe vide n'a rien à montrer : l'afficher ferait croire à un
        // réglage manquant.
        return array_filter($groupes, static fn (array $g): bool => $g !== []);
    }
}
