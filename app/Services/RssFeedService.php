<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Core\Config;
use AtlasTorrent\Repositories\TorrentCategoryRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Repositories\UserRssKeyRepository;

/**
 * Flux RSS personnel du catalogue.
 *
 * Un agrégateur ne sait pas se connecter : il présente une URL et lit ce
 * qu'on lui rend. L'identification passe donc par une clé dans le chemin —
 * mais pas la clé d'annonce, qui vaut ratio et n'a rien à faire dans un
 * fichier de configuration d'application tierce.
 *
 * Les liens de téléchargement du flux ne portent pas non plus la clé
 * d'annonce : ils passent par la clé RSS, et c'est le site qui reconstruit le
 * `.torrent` avec la bonne passkey au moment de servir. Révoquer le flux coupe
 * l'automatisation sans obliger à reconfigurer les torrents en cours.
 */
final class RssFeedService
{
    /** Au-delà, un agrégateur relit surtout du déjà-vu. */
    private const MAX_ITEMS = 50;

    public function __construct(
        private readonly UserRssKeyRepository $rssKeys,
        private readonly TorrentRepository $torrents,
        private readonly TorrentCategoryRepository $categories,
        private readonly PreferenceService $preferences,
        private readonly Config $config,
        private readonly ?PublicUrl $publicUrlService = null,
    ) {
    }

    /**
     * Compte associé à une clé de flux, ou null.
     *
     * Ne distingue pas une clé inconnue d'une clé révoquée : la nuance
     * n'apprendrait rien à un agrégateur légitime.
     */
    public function userIdForKey(string $key): ?int
    {
        $key = strtolower(trim($key));

        if (!preg_match('/^[a-f0-9]{32}$/', $key)) {
            return null;
        }

        return $this->rssKeys->idForRssKey($key);
    }

    /**
     * Construit le flux d'un membre.
     *
     * @param array{categorie?: string, q?: string, exclusif?: bool} $filtres
     */
    public function build(int $userId, string $rssKey, array $filtres = []): string
    {
        $base = $this->publicUrl();

        // Le masquage adulte du membre vaut ici comme ailleurs : un flux qui
        // l'ignorerait servirait par la bande ce que le catalogue cache.
        $masquerAdulte = $this->preferences->enabled($userId, 'display.hide_adult');

        $torrents = $this->torrents->forFeed(
            self::MAX_ITEMS,
            $userId,
            $masquerAdulte,
            trim($filtres['categorie'] ?? ''),
            trim($filtres['q'] ?? ''),
            (bool) ($filtres['exclusif'] ?? false),
        );

        $titre = (string) $this->config->get('app.name', 'Veldra');
        $items = '';

        foreach ($torrents as $torrent) {
            $items .= $this->item($torrent, $base, $rssKey);
        }

        $description = $this->description($filtres);

        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<rss version="2.0">' . "\n"
            . "<channel>\n"
            . '<title>' . $this->x($titre) . "</title>\n"
            . '<link>' . $this->x($base . '/torrents') . "</link>\n"
            . '<description>' . $this->x($description) . "</description>\n"
            . '<language>fr</language>' . "\n"
            . '<lastBuildDate>' . date(DATE_RSS) . "</lastBuildDate>\n"
            . $items
            . "</channel>\n"
            . "</rss>\n";
    }

    /**
     * @param array<string, mixed> $torrent
     */
    private function item(array $torrent, string $base, string $rssKey): string
    {
        $id = (int) $torrent['id'];
        $taille = (int) ($torrent['size_bytes'] ?? 0);

        // Le lien mène à la fiche ; l'enclosure au fichier, par la clé RSS.
        $lien = $base . '/torrents/' . $id;
        $fichier = $base . '/rss/' . $rssKey . '/torrents/' . $id . '/telecharger';

        $resume = sprintf(
            '%s · %s · %d seedeur(s), %d leecher(s)',
            (string) ($torrent['category_name'] ?? 'Sans catégorie'),
            format_bytes($taille),
            // Même règle que le catalogue : les compteurs du tracker du site
            // s'additionnent à ceux des trackers d'origine pour un torrent
            // public — sans quoi le flux sous-estime systématiquement l'essaim.
            (int) ($torrent['seeders'] ?? 0) + (int) ($torrent['public_seeders'] ?? 0),
            (int) ($torrent['leechers'] ?? 0) + (int) ($torrent['public_leechers'] ?? 0),
        );

        return "<item>\n"
            . '<title>' . $this->x((string) $torrent['title']) . "</title>\n"
            . '<link>' . $this->x($lien) . "</link>\n"
            . '<guid isPermaLink="true">' . $this->x($lien) . "</guid>\n"
            . '<description>' . $this->x($resume) . "</description>\n"
            . '<pubDate>' . date(DATE_RSS, (int) strtotime((string) $torrent['created_at'])) . "</pubDate>\n"
            . '<category>' . $this->x((string) ($torrent['category_name'] ?? '')) . "</category>\n"
            . '<enclosure url="' . $this->x($fichier) . '" length="' . $taille
            . '" type="application/x-bittorrent"/>' . "\n"
            . "</item>\n";
    }

    /**
     * @param array{categorie?: string, q?: string, exclusif?: bool} $filtres
     */
    private function description(array $filtres): string
    {
        $morceaux = [];

        if (($filtres['categorie'] ?? '') !== '') {
            $categorie = $this->categories->findActiveBySlug((string) $filtres['categorie']);
            $morceaux[] = 'catégorie ' . (string) ($categorie['name'] ?? $filtres['categorie']);
        }

        if (($filtres['q'] ?? '') !== '') {
            $morceaux[] = 'recherche « ' . (string) $filtres['q'] . ' »';
        }

        if ($filtres['exclusif'] ?? false) {
            $morceaux[] = 'exclusivités du site';
        }

        return $morceaux === []
            ? 'Dernières mises en ligne'
            : 'Dernières mises en ligne — ' . implode(', ', $morceaux);
    }

    /**
     * Échappe pour le XML.
     *
     * `htmlspecialchars` seul laisserait passer les caractères de contrôle,
     * qu'un lecteur RSS refuse : un titre en contenant rendrait le flux entier
     * illisible, pas seulement sa ligne.
     */
    private function x(string $valeur): string
    {
        $valeur = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $valeur) ?? $valeur;

        return htmlspecialchars($valeur, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /**
     * Adresse publique du site : jamais une IP (voir PublicUrl).
     */
    private function publicUrl(): string
    {
        return ($this->publicUrlService ?? new PublicUrl($this->config))->base();
    }
}
