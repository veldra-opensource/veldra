<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Core\Exceptions\UploadException;
use AtlasTorrent\Core\Exceptions\ValidationException;
use AtlasTorrent\Core\Http\Request;

/**
 * Lit ce que le formulaire de publication envoie : fichier .torrent, .nfo et
 * choix de l'œuvre.
 *
 * Partagé par la publication, la modification et l'analyse du fichier avant
 * envoi : une seule lecture, donc les mêmes limites et les mêmes messages
 * partout.
 */
final class UploadFormReader
{
    /** Un envoi PHP plus gros que cela n'est pas un fichier .torrent. */
    private const MAX_TORRENT_BYTES = 2_097_152;

    public function __construct(private readonly TmdbReference $tmdbReference)
    {
    }

    /**
     * Œuvre retenue pour la fiche : celle collée à la main si elle l'a été,
     * celle trouvée automatiquement sinon.
     *
     * L'automatique reste la règle. Le champ n'existe que pour les cas où il
     * se trompe, et il ne pèse que s'il est rempli.
     *
     * @param array<string, mixed> $data
     * @return array{tmdb_id: ?string, tmdb_type: ?string}
     * @throws ValidationException Lien saisi mais illisible : le dire plutôt
     *                             que d'enregistrer une œuvre au hasard.
     */
    public function tmdbChoice(array $data): array
    {
        $saisie = trim((string) ($data['tmdb_url'] ?? ''));

        if ($saisie !== '') {
            $choix = $this->tmdbReference->parse($saisie);

            if ($choix === null) {
                throw new ValidationException([
                    'tmdb_url' => ['Lien TMDB non reconnu. Collez l’adresse de la fiche, par exemple https://www.themoviedb.org/movie/603.'],
                ]);
            }

            return ['tmdb_id' => (string) $choix['id'], 'tmdb_type' => $choix['type']];
        }

        return [
            'tmdb_id' => ($data['tmdb_id'] ?? '') === '' ? null : (string) $data['tmdb_id'],
            'tmdb_type' => ($data['tmdb_type'] ?? '') === '' ? null : (string) $data['tmdb_type'],
        ];
    }


    /**
     * Lit le .nfo s'il y en a un. Son absence n'est pas une erreur : la fiche
     * sera reconstituée à partir de ce que le site sait déjà.
     *
     * @throws UploadException
     */
    public function nfo(Request $request): string
    {
        $file = $request->file('nfo');

        if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            return '';
        }

        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            throw new UploadException('L’envoi du fichier .nfo a échoué.');
        }

        $chemin = (string) ($file['tmp_name'] ?? '');

        if ($chemin === '' || !is_uploaded_file($chemin)) {
            throw new UploadException('Fichier .nfo introuvable.');
        }

        $contents = file_get_contents($chemin);

        if ($contents === false) {
            throw new UploadException('Le fichier .nfo est illisible.');
        }

        return $contents;
    }


    /**
     * Lit le fichier envoyé, sans jamais le conserver sur disque.
     *
     * Seul son contenu décodé nous intéresse : garder le fichier d'origine
     * n'apporterait rien, puisque celui remis au téléchargeur est reconstruit
     * avec sa propre clé d'annonce.
     *
     * @throws UploadException
     */
    public function torrentFile(Request $request): string
    {
        $file = $request->file('torrent');

        if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            throw new UploadException('Choisissez un fichier .torrent.');
        }

        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
            throw new UploadException('L’envoi du fichier a échoué.');
        }

        if ((int) ($file['size'] ?? 0) > self::MAX_TORRENT_BYTES) {
            throw new UploadException('Le fichier .torrent est trop volumineux.');
        }

        $chemin = (string) ($file['tmp_name'] ?? '');

        if ($chemin === '' || !is_uploaded_file($chemin)) {
            throw new UploadException('Fichier envoyé introuvable.');
        }

        $contents = file_get_contents($chemin);

        if ($contents === false) {
            throw new UploadException('Le fichier envoyé est illisible.');
        }

        return $contents;
    }
}
