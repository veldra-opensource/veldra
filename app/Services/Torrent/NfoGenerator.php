<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

/**
 * Fabrique une fiche technique quand l'uploader n'en fournit pas.
 *
 * Une release sans NFO oblige chaque téléchargeur à ouvrir la fiche, lire la
 * description et deviner le reste. Plutôt que d'exiger un fichier que peu de
 * gens savent produire, le site reconstitue ce qu'il sait déjà : le .torrent
 * donne le contenu réel, les attributs donnent la qualité, la catégorie et la
 * team donnent la provenance.
 *
 * Ce n'est pas un NFO de groupe de release et cela ne prétend pas l'être — la
 * fiche le dit en toutes lettres, parce qu'un lecteur doit savoir qui affirme
 * ce qu'il lit.
 */
final class NfoGenerator
{
    /** Largeur de l'encadré, en caractères. Compatible avec un terminal 80 colonnes. */
    private const WIDTH = 78;

    /** Au-delà, la liste des fichiers noie la fiche. */
    private const MAX_FILES = 40;

    /**
     * @param array{name: string, info_hash: string, size: int, files: list<array{path: string, size: int}>, private: bool} $metadata
     * @param array<string, mixed> $context
     */
    public function generate(array $metadata, array $context): string
    {
        $lignes = [];

        $lignes[] = $this->rule('═');
        $lignes[] = $this->centered(mb_strtoupper((string) ($context['title'] ?? $metadata['name'])));
        $lignes[] = $this->centered('Veldra');
        $lignes[] = $this->rule('═');
        $lignes[] = '';

        $lignes = [...$lignes, ...$this->section('PROVENANCE', $this->provenance($context))];
        $lignes = [...$lignes, ...$this->section('CONTENU', $this->contenu($metadata))];

        $caracteristiques = $this->caracteristiques($context);

        if ($caracteristiques !== []) {
            $lignes = [...$lignes, ...$this->section('CARACTÉRISTIQUES', $caracteristiques)];
        }

        $fichiers = $this->fichiers($metadata['files']);

        if ($fichiers !== []) {
            $lignes = [...$lignes, ...$this->section('FICHIERS', $fichiers)];
        }

        $notes = $this->notes((string) ($context['description'] ?? ''));

        if ($notes !== []) {
            $lignes = [...$lignes, ...$this->section('NOTES DE L’UPLOADER', $notes)];
        }

        $lignes[] = $this->rule('─');
        $lignes[] = $this->centered('Fiche reconstituée automatiquement par Veldra');
        $lignes[] = $this->centered('à partir du .torrent et des informations de publication.');
        $lignes[] = $this->centered('Elle n’émane pas d’un groupe de release.');
        $lignes[] = $this->rule('═');

        return implode("\n", $lignes);
    }

    /**
     * @param array<string, mixed> $context
     * @return array<int, array{0: string, 1: string}>
     */
    private function provenance(array $context): array
    {
        $lignes = [
            ['Catégorie', (string) ($context['category'] ?? '—')],
            ['Publié par', (string) ($context['uploader'] ?? '—')],
        ];

        if (($context['team'] ?? null) !== null) {
            $lignes[] = ['Team', (string) $context['team']];
        }

        if (($context['exclusive'] ?? false) === true) {
            $lignes[] = ['Exclusivité', 'Oui — release Veldra'];
        }

        $lignes[] = ['Date', date('d/m/Y')];

        return $lignes;
    }

    /**
     * @param array{info_hash: string, size: int, files: list<array{path: string, size: int}>, is_public: bool} $metadata
     * @return array<int, array{0: string, 1: string}>
     */
    private function contenu(array $metadata): array
    {
        $nombre = count($metadata['files']);

        return [
            ['Taille totale', $this->bytes($metadata['size'])],
            ['Fichiers', (string) $nombre . ($nombre > 1 ? ' fichiers' : ' fichier')],
            ['Info hash', $metadata['info_hash']],
            // Par défaut privé : un torrent dont l'origine est inconnue ne doit
            // pas être annoncé comme public dans sa propre fiche.
            ['Origine', ($metadata['is_public'] ?? false) ? 'Public — trackers d\'origine conservés' : 'Privé'],
        ];
    }

    /**
     * Les attributs deviennent des lignes de fiche : c'est exactement ce qu'un
     * NFO sert à dire, et le membre l'a déjà renseigné au formulaire.
     *
     * @param array<string, mixed> $context
     * @return array<int, array{0: string, 1: string}>
     */
    private function caracteristiques(array $context): array
    {
        $lignes = [];

        foreach ((array) ($context['attributes'] ?? []) as $groupe) {
            $valeurs = array_column((array) ($groupe['values'] ?? []), 'name');

            if ($valeurs !== []) {
                $lignes[] = [(string) $groupe['group'], implode(', ', $valeurs)];
            }
        }

        return $lignes;
    }

    /**
     * @param list<array{path: string, size: int}> $files
     * @return array<int, string>
     */
    private function fichiers(array $files): array
    {
        $lignes = [];
        $restants = count($files) - self::MAX_FILES;

        foreach (array_slice($files, 0, self::MAX_FILES) as $fichier) {
            $taille = $this->bytes($fichier['size']);
            $place = self::WIDTH - 4 - mb_strlen($taille) - 3;
            $chemin = mb_strlen($fichier['path']) > $place
                ? '…' . mb_substr($fichier['path'], -($place - 1))
                : $fichier['path'];

            $lignes[] = $this->pad($chemin, $place) . '   ' . $taille;
        }

        if ($restants > 0) {
            $lignes[] = '';
            $lignes[] = sprintf('… et %d fichier%s de plus.', $restants, $restants > 1 ? 's' : '');
        }

        return $lignes;
    }

    /**
     * Reprend la description en texte brut : le Markdown n'a pas sa place dans
     * une fiche destinée à être lue dans un terminal.
     *
     * @return array<int, string>
     */
    private function notes(string $description): array
    {
        $texte = trim($description);

        if ($texte === '') {
            return [];
        }

        $texte = preg_replace('/!?\[([^\]]*)\]\([^)]*\)/u', '$1', $texte) ?? $texte;
        $texte = preg_replace('/[*_`>#]+/u', '', $texte) ?? $texte;

        $lignes = [];

        foreach (explode("\n", $texte) as $ligne) {
            $ligne = trim($ligne);

            if ($ligne === '') {
                $lignes[] = '';
                continue;
            }

            foreach ($this->wrap($ligne, self::WIDTH - 4) as $morceau) {
                $lignes[] = $morceau;
            }
        }

        return array_slice($lignes, 0, 60);
    }

    /**
     * Coupe une ligne à `$largeur` caractères, entre les mots si possible.
     *
     * wordwrap() compte en octets : il coupait au milieu d'un caractère
     * multioctet (un trait « ─ » collé, un accent), et MySQL refusait alors
     * la fiche entière en UTF-8 invalide.
     *
     * @return array<int, string>
     */
    private function wrap(string $ligne, int $largeur): array
    {
        $morceaux = [];
        $courant = '';

        foreach (preg_split('/\s+/u', $ligne, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $mot) {
            foreach (mb_str_split($mot, $largeur) as $bout) {
                if ($courant === '') {
                    $courant = $bout;
                } elseif (mb_strlen($courant) + 1 + mb_strlen($bout) <= $largeur) {
                    $courant .= ' ' . $bout;
                } else {
                    $morceaux[] = $courant;
                    $courant = $bout;
                }
            }
        }

        if ($courant !== '') {
            $morceaux[] = $courant;
        }

        return $morceaux;
    }

    /**
     * @param array<int, array{0: string, 1: string}|string> $entries
     * @return array<int, string>
     */
    private function section(string $titre, array $entries): array
    {
        $lignes = [' ' . $titre, $this->rule('─')];

        foreach ($entries as $entree) {
            $lignes[] = is_array($entree)
                ? '  ' . $this->pad($entree[0], 16) . ' : ' . $entree[1]
                : '  ' . $entree;
        }

        $lignes[] = '';

        return $lignes;
    }

    /**
     * Complète une chaîne à la largeur voulue, en **caractères**.
     *
     * `sprintf('%-16s')` compte les octets : « Catégorie » et « Exclusivité »
     * décaleraient leurs deux-points d'un cran par accent, et l'alignement d'un
     * NFO est tout ce qui le rend lisible.
     */
    private function pad(string $texte, int $largeur): string
    {
        $manque = $largeur - mb_strlen($texte);

        return $manque > 0 ? $texte . str_repeat(' ', $manque) : $texte;
    }

    private function rule(string $caractere): string
    {
        return str_repeat($caractere, self::WIDTH);
    }

    private function centered(string $texte): string
    {
        $texte = mb_substr($texte, 0, self::WIDTH - 4);
        $marge = max(0, (int) floor((self::WIDTH - mb_strlen($texte)) / 2));

        return str_repeat(' ', $marge) . $texte;
    }

    private function bytes(int $octets): string
    {
        $unites = ['o', 'Ko', 'Mo', 'Go', 'To'];
        $valeur = (float) $octets;
        $rang = 0;

        while ($valeur >= 1024 && $rang < count($unites) - 1) {
            $valeur /= 1024;
            ++$rang;
        }

        return number_format($valeur, $rang === 0 ? 0 : 2, ',', ' ') . ' ' . $unites[$rang];
    }
}
