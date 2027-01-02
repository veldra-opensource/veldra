<?php

declare(strict_types=1);

use AtlasTorrent\Core\Http\HttpClientInterface;
use AtlasTorrent\Services\Torrent\MusicCoverFinder;
use AtlasTorrent\Services\Torrent\MusicCoverMatcher;
use AtlasTorrent\Services\Torrent\Suggestion\ReleaseNameParser;
use AtlasTorrent\Services\Torrent\Suggestion\SuggestionFactory;

/**
 * Pochettes des torrents de musique : un album n'est retenu que s'il est
 * reconnu avec certitude, et une panne d'iTunes ne marque rien comme essayé.
 */
return static function (TestRunner $test): void {
    $test->suite('Pochettes de musique : reconnaissance de l\'album');

    $titre = 'Weezer.Weezer.(White.Album).2016.FLAC[16bit.44.1kHz]-NOTAG';

    $test->same('même album, même artiste', true, MusicCoverMatcher::matches($titre, 'Weezer (White Album)', 'Weezer'));
    $test->same('mention « Deluxe » ignorée', true, MusicCoverMatcher::matches($titre, 'Weezer (White Album) [Deluxe Edition]', 'Weezer'));
    $test->same('« - EP » ignoré', true, MusicCoverMatcher::matches('Artiste.Mon.Album.2020.FLAC-GRP', 'Mon Album - EP', 'Artiste'));
    $test->same('accents et casse ignorés', true, MusicCoverMatcher::matches('Beyonce.Lemonade.2016.FLAC-GRP', 'Lemonade', 'Beyoncé'));
    $test->same('autre album du même artiste : refusé', false, MusicCoverMatcher::matches($titre, 'Pinkerton', 'Weezer'));
    $test->same('même titre, autre artiste : refusé', false, MusicCoverMatcher::matches($titre, 'Weezer (White Album)', 'Pixies'));
    $test->same('album partiel : refusé', false, MusicCoverMatcher::matches('Weezer.Weezer.2016.FLAC-GRP', 'Weezer (White Album)', 'Weezer'));
    $test->same('couleur de l\'album : « Blue » n\'est pas « White »', false, MusicCoverMatcher::matches('Weezer.Weezer.(Blue.Album).1994.FLAC-GRP', 'Weezer (White Album)', 'Weezer'));
    $test->same('couleur de l\'album : « Blue » reconnu', true, MusicCoverMatcher::matches('Weezer.Weezer.(Blue.Album).1994.FLAC-GRP', 'Weezer (Blue Album)', 'Weezer'));
    $test->same('artiste vide : refusé', false, MusicCoverMatcher::matches($titre, 'Weezer (White Album)', ''));
    $test->same('album vide : refusé', false, MusicCoverMatcher::matches($titre, '', 'Weezer'));
    $test->same('compilation « Various Artists » : refusée', false, MusicCoverMatcher::matches($titre, 'Weezer (White Album)', 'Various Artists'));

    $test->suite('Pochettes de musique : recherche iTunes');

    $http = new class implements HttpClientInterface {
        public string $body = '';
        public int $status = 200;
        public int $calls = 0;
        public string $lastUrl = '';

        public function get(string $url, array $headers = []): array
        {
            ++$this->calls;
            $this->lastUrl = $url;

            return ['ok' => $this->status >= 200 && $this->status < 300, 'status' => $this->status, 'body' => $this->body];
        }

        public function post(string $url, array $payload, array $headers = []): array
        {
            return ['ok' => false, 'status' => 0, 'body' => ''];
        }

        public function delete(string $url, array $headers = []): array
        {
            return ['ok' => false, 'status' => 0, 'body' => ''];
        }

        public function getMany(array $urls, array $headers = []): array
        {
            return [];
        }
    };

    $finder = new MusicCoverFinder($http, new ReleaseNameParser(), new SuggestionFactory());
    $art = 'https://is1-ssl.mzstatic.com/image/thumb/Music124/v4/aa/bb/uuid/source/100x100bb.jpg';

    $http->body = json_encode(['results' => [
        ['collectionName' => 'Pinkerton', 'artistName' => 'Weezer', 'artworkUrl100' => $art],
        ['collectionName' => 'Weezer (White Album)', 'artistName' => 'Weezer', 'artworkUrl100' => $art],
    ]], JSON_THROW_ON_ERROR);
    $trouve = $finder->find($titre);

    $test->same('album reconnu parmi les résultats', MusicCoverFinder::FOUND, $trouve['status']);
    $test->same('pochette en grand format', 'https://is1-ssl.mzstatic.com/image/thumb/Music124/v4/aa/bb/uuid/source/600x600bb.jpg', $trouve['url']);
    $test->same('recherche par album', true, str_contains($http->lastUrl, 'entity=album'));

    $http->body = json_encode(['results' => [
        ['collectionName' => 'Pinkerton', 'artistName' => 'Weezer', 'artworkUrl100' => $art],
    ]], JSON_THROW_ON_ERROR);
    $test->same('aucun album reconnu', MusicCoverFinder::NONE, $finder->find($titre)['status']);

    $http->body = json_encode(['results' => [
        ['collectionName' => 'Weezer (White Album)', 'artistName' => 'Weezer', 'artworkUrl100' => 'https://evil.example/image/thumb/a/100x100bb.jpg'],
    ]], JSON_THROW_ON_ERROR);
    $test->same('pochette d\'un autre hôte : rien', MusicCoverFinder::NONE, $finder->find($titre)['status']);

    $http->status = 503;
    $http->body = '{"error":"busy"}';
    $test->same('iTunes en panne : signalé, pas marqué', MusicCoverFinder::UNAVAILABLE, $finder->find($titre)['status']);

    $http->status = 200;
    $appels = $http->calls;
    $test->same('titre sans requête : aucun appel', MusicCoverFinder::NONE, $finder->find('.flac')['status']);
    $test->same('titre sans requête : réseau intact', $appels, $http->calls);
};
