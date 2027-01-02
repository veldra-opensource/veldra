<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent\Suggestion;

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Http\HttpClientInterface;
use AtlasTorrent\Core\Log\Logger;
use AtlasTorrent\Core\Session\SessionStore;

/**
 * Récupère, côté serveur et sous quota de session, les affiches et miniatures
 * des correspondances — depuis le CDN TMDB (affiches) ou celui d'Apple
 * (pochettes d'albums), type reconnu sur les octets.
 */
final class SuggestionImageFetcher
{
    /** Une affiche plus grosse que cela n'est pas une affiche. */
    private const IMAGE_MAX_BYTES = 3_000_000;

    /** Fenêtre glissante du quota de suggestions par session. */
    private const RATE_WINDOW_SECONDS = 3600;

    public function __construct(
        private readonly Config $config,
        private readonly HttpClientInterface $http,
        private readonly Logger $logger,
        private readonly SessionStore $session,
    ) {
    }

    /**
     * Télécharge l'affiche d'une correspondance, pour l'ajouter aux captures.
     *
     * Seul le CDN TMDB est accessible, avec une URL d'image typique : ni URL
     * arbitraire (pas de sonde possible), ni redirection suivie. Le type réel
     * est reconnu sur les octets, jamais sur une déclaration : un serveur
     * compromis ne ferait passer aucune charge utile. Rien n'est journalisé
     * au-delà du domaine et du statut (Zero Log).
     *
     * @return array{bytes: string, mime: string, filename: string}|null
     */
    public function image(string $url): ?array
    {
        return $this->fetchImage($url, 'suggestions.images', 'suggestions.max_images_per_hour');
    }

    /**
     * Télécharge la miniature d'une correspondance, pour l'aperçu de la carte.
     *
     * Mêmes garanties que {@see image()} : même CDN, même reconnaissance du
     * type sur les octets. Seul le quota diffère — un panneau de cinq cartes
     * consomme jusqu'à cinq miniatures par recherche, toutes éphémères, et il
     * ne faut pas que ces aperçus vident le quota réservé aux ajouts.
     *
     * @return array{bytes: string, mime: string, filename: string}|null
     */
    public function thumbnail(string $url): ?array
    {
        return $this->fetchImage($url, 'suggestions.thumbs', 'suggestions.max_thumbnails_per_hour');
    }

    /**
     * @param string $url URL d'image du CDN TMDB, déjà formée par le service.
     * @param string $bucket Clé de session du compteur (fenêtre + usages).
     * @param string $limitKey Clé de configuration du plafond.
     *
     * @return array{bytes: string, mime: string, filename: string}|null
     */
    private function fetchImage(string $url, string $bucket, string $limitKey): ?array
    {
        if (!(bool) $this->config->get('suggestions.enabled', true)) {
            return null;
        }

        if (!$this->isTmdbImage($url)) {
            return null;
        }

        if (!$this->consumeImageQuota($bucket, $limitKey)) {
            return null;
        }

        return $this->download($url);
    }

    /**
     * Télécharge une image du CDN TMDB, sans quota de session.
     *
     * Réservé aux appelants qui bornent eux-mêmes leur débit, comme la
     * publication par API (quota par compte, voir TmdbLookupService). Les
     * mêmes garde-fous s'appliquent : hôte unique, type reconnu sur les
     * octets, taille plafonnée.
     *
     * @return array{bytes: string, mime: string, filename: string}|null
     */
    public function download(string $url): ?array
    {
        if (!$this->isTmdbImage($url)) {
            return null;
        }

        $result = $this->http->get($url);

        // Un raté du réseau ou du CDN (aucune réponse, 5xx, 429) se retente une
        // fois : la publication ne garde sinon que l'image qui est passée, et
        // plus rien ne la complète ensuite. Un 404 est définitif.
        if (!$result['ok'] && self::isTransient((int) $result['status'])) {
            $result = $this->http->get($url);
        }

        if (!$result['ok']) {
            $this->logger->warning('Téléchargement d’affiche échoué', [
                'source' => (string) parse_url($url, PHP_URL_HOST),
                'status' => $result['status'],
            ]);

            return null;
        }

        $bytes = $result['body'];
        $mime = $this->imageMime($bytes);

        if ($mime === null || strlen($bytes) > self::IMAGE_MAX_BYTES) {
            return null;
        }

        return [
            'bytes' => $bytes,
            'mime' => $mime,
            'filename' => basename((string) parse_url($url, PHP_URL_PATH)),
        ];
    }

    private static function isTransient(int $status): bool
    {
        return $status === 0 || $status === 429 || $status >= 500;
    }

    /** CDN TMDB (affiches) ou CDN d'Apple (pochettes d'albums), et rien d'autre. */
    private function isTmdbImage(string $url): bool
    {
        return preg_match('#^https://image\.tmdb\.org/t/p/[a-z0-9]+/[a-zA-Z0-9_-]+\.[a-z0-9]+$#i', $url) === 1
            || preg_match('#^https://is\d-ssl\.mzstatic\.com/image/thumb/[A-Za-z0-9/._-]+/\d+x\d+bb\.jpg$#', $url) === 1;
    }

    /**
     * Reconnaît une image sur ses premiers octets, jamais sur son en-tête.
     */
    private function imageMime(string $bytes): ?string
    {
        if (str_starts_with($bytes, "\xFF\xD8\xFF")) {
            return 'image/jpeg';
        }

        if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            return 'image/png';
        }

        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return 'image/webp';
        }

        return null;
    }

    /**
     * Quota des affiches, dans la même fenêtre que les recherches : la page
     * ne doit pas devenir un miroir de la bibliothèque d'un tiers. Chaque
     * usage (ajout aux captures, miniature d'aperçu) a son propre compteur.
     */
    private function consumeImageQuota(string $bucket, string $limitKey): bool
    {
        $now = time();
        $window = (int) $this->session->get($bucket . '.window', 0);
        $used = (int) $this->session->get($bucket . '.used', 0);

        if ($now - $window >= self::RATE_WINDOW_SECONDS) {
            $window = $now;
            $used = 0;
        }

        if ($used >= (int) $this->config->get($limitKey, 12)) {
            return false;
        }

        $this->session->put($bucket . '.window', $window);
        $this->session->put($bucket . '.used', $used + 1);

        return true;
    }
}
