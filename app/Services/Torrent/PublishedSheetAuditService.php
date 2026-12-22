<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Repositories\PublishedTorrentRepository;
use AtlasTorrent\Repositories\TorrentAttributeRepository;
use AtlasTorrent\Repositories\TorrentReleaseTagsRepository;
use AtlasTorrent\Repositories\TorrentRepository;
use AtlasTorrent\Repositories\UserRepository;
use AtlasTorrent\Services\Messages\MessageService;
use AtlasTorrent\Services\Staff\ModerationLogService;

/**
 * Contrôle des torrents déjà en ligne : liste ceux dont le titre contredit la
 * fiche, et permet d'aligner la Source de la fiche sur le titre.
 *
 * Même règle que pour la file d'attente (TitleSheetChecker), même geste que
 * SheetSourceAlignService, mais sur des publications validées avant que le
 * staff puisse voir la fiche. Le geste reste à l'initiative du modérateur :
 * le contrôle ne connaît pas la taille réelle du fichier, il signale.
 * L'ancienne valeur est journalisée, donc la correction se relit et se défait.
 *
 * Le titre se corrige à la main, ligne par ligne : le contrôle signale aussi
 * un texte collé après le nom du groupe, mais ne devine jamais le bon titre.
 */
final class PublishedSheetAuditService
{
    private const CHUNK = 300;

    public function __construct(
        private readonly PublishedTorrentRepository $published,
        private readonly TorrentReleaseTagsRepository $sheets,
        private readonly TorrentAttributeRepository $attributes,
        private readonly TorrentRepository $torrents,
        private readonly MessageService $messages,
        private readonly ModerationLogService $log,
    ) {
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int, page: int, pages: int, author: string, authors: list<array{username: string, total: int}>, fixable: int}
     */
    public function page(int $page, int $perPage, string $author = ''): array
    {
        $author = $author === '' ? '' : UserRepository::canonicalize($author);
        $divergent = $this->divergent($this->published->active());

        $authors = [];
        foreach ($divergent as $item) {
            $authors[$item['uploader_name']] = ($authors[$item['uploader_name']] ?? 0) + 1;
        }
        arsort($authors);

        if ($author !== '') {
            $divergent = array_values(array_filter(
                $divergent,
                static fn (array $item): bool => UserRepository::canonicalize($item['uploader_name']) === $author,
            ));
        }

        $total = count($divergent);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $pages);

        return [
            'items' => array_slice($divergent, ($page - 1) * $perPage, $perPage),
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'author' => $author,
            'authors' => array_map(
                static fn (string $name, int $count): array => ['username' => $name, 'total' => $count],
                array_keys($authors),
                array_values($authors),
            ),
            'fixable' => count(array_filter($divergent, static fn (array $item): bool => $item['fix'] !== null)),
        ];
    }

    /**
     * Aligne la Source de la fiche sur le titre pour les torrents en ligne cochés.
     *
     * @param list<int> $torrentIds
     * @return array{aligned: int, nothing: int}
     */
    public function alignMany(array $torrentIds, int $moderatorId): array
    {
        $bilan = ['aligned' => 0, 'nothing' => 0];
        $ids = array_values(array_unique($torrentIds));
        $lignes = array_column($this->published->byIds($ids), null, 'id');
        $fiches = $this->sheets->sheetsFor(array_keys($lignes));

        foreach ($ids as $id) {
            $ligne = $lignes[$id] ?? null;
            $cible = $ligne === null ? null : TitleSheetChecker::sourceFix($ligne['title'], $fiches[$id] ?? []);
            $avant = $cible === null ? null : $this->attributes->replaceInGroup($id, 'Source', $cible);

            if ($cible === null || $avant === null) {
                ++$bilan['nothing'];

                continue;
            }

            $this->log->record($moderatorId, 'torrent.sheet_source_aligned', 'torrent', $id, implode(', ', $avant) . ' → ' . $cible);
            ++$bilan['aligned'];
        }

        return $bilan;
    }

    public const SENT = 'sent';
    public const NOTHING = 'nothing';
    public const BLOCKED = 'blocked';

    /** Nombre de torrents détaillés dans le message ; au-delà, on compte les autres. */
    private const RECAP_MAX = 25;

    /**
     * Message privé qui récapitule à un auteur ses torrents en ligne à vérifier.
     *
     * Le modérateur l'envoie depuis la page filtrée sur cet auteur. Rien n'est
     * modifié sur les torrents : l'auteur les reprend lui-même.
     *
     * @return array{status: string, torrents: int}
     */
    public function recap(int $staffId, string $author, string $intro): array
    {
        $author = UserRepository::canonicalize($author);

        if ($author === '') {
            return ['status' => self::NOTHING, 'torrents' => 0];
        }

        $liste = array_values(array_filter(
            $this->divergent($this->published->active()),
            static fn (array $item): bool => UserRepository::canonicalize($item['uploader_name']) === $author,
        ));

        if ($liste === []) {
            return ['status' => self::NOTHING, 'torrents' => 0];
        }

        try {
            $this->messages->start($staffId, [(int) $liste[0]['uploader_id']], 'Tes torrents en ligne à vérifier', $this->recapBody(trim($intro), $liste));
        } catch (ForbiddenException) {
            return ['status' => self::BLOCKED, 'torrents' => count($liste)];
        }

        $this->log->record($staffId, 'torrent.sheet_recap_sent', 'user', (int) $liste[0]['uploader_id'], (string) count($liste));

        return ['status' => self::SENT, 'torrents' => count($liste)];
    }

    /** @param list<array<string, mixed>> $liste */
    private function recapBody(string $intro, array $liste): string
    {
        $lignes = $intro === '' ? [] : [$intro, ''];
        $lignes[] = 'Merci pour tes envois ! En relisant les torrents déjà en ligne, le site a repéré des écarts entre le titre et la fiche. Peux-tu les vérifier et les corriger (bouton « Modifier » sur le torrent) ?';
        $lignes[] = '';

        foreach (array_slice($liste, 0, self::RECAP_MAX) as $item) {
            $lignes[] = '- ' . $item['title'] . ' (/torrents/' . $item['id'] . ')';

            foreach ($item['mismatches'] as $message) {
                $lignes[] = '    ' . $message;
            }
        }

        if (count($liste) > self::RECAP_MAX) {
            $lignes[] = '';
            $lignes[] = 'Et ' . (count($liste) - self::RECAP_MAX) . ' autres : le même contrôle s\'applique, regarde la source de la fiche et le codec audio.';
        }

        $lignes[] = '';
        $lignes[] = 'Réponds-moi ici si tu as une question.';

        return implode("\n", $lignes);
    }

    public const RENAMED = 'renamed';
    public const UNCHANGED = 'unchanged';
    public const STALE = 'stale';
    public const TAKEN = 'taken';
    public const INVALID = 'invalid';
    public const GONE = 'gone';

    /**
     * Renomme un torrent en ligne à la main. Le titre précédent est journalisé.
     *
     * « previous » est le titre vu par le modérateur : si quelqu'un l'a changé
     * entre-temps, rien n'est écrasé.
     */
    public function rename(int $torrentId, string $previous, string $new, int $moderatorId): string
    {
        $new = trim(preg_replace('/\s+/u', ' ', $new) ?? '');
        $actuel = $this->torrents->titleAndStatus($torrentId);

        if ($actuel === null || $actuel['status'] !== 'active') {
            return self::GONE;
        }
        if ($new === '' || mb_strlen($new) > 255) {
            return self::INVALID;
        }
        if ($new === $actuel['title']) {
            return self::UNCHANGED;
        }
        if ($this->torrents->titleTakenByOther($torrentId, $new)) {
            return self::TAKEN;
        }
        if (!$this->torrents->correctTitle($torrentId, $previous, $new)) {
            return self::STALE;
        }

        $this->log->record($moderatorId, 'torrent.title_renamed', 'torrent', $torrentId, $actuel['title'] . ' → ' . $new);

        return self::RENAMED;
    }

    /**
     * @param list<array{id: int, title: string, size_bytes: int, created_at: string, uploader_id: int, uploader_name: string}> $rows
     * @return list<array<string, mixed>>
     */
    private function divergent(array $rows): array
    {
        $found = [];

        foreach (array_chunk($rows, self::CHUNK) as $lot) {
            $fiches = $this->sheets->sheetsFor(array_map(static fn (array $row): int => $row['id'], $lot));

            foreach ($lot as $row) {
                $fiche = $fiches[$row['id']] ?? [];
                $messages = TitleSheetChecker::mismatches($row['title'], $fiche);
                $suite = TitleConventionChecker::trailingText($row['title']);

                $propose = $suite['clean'] ?? $row['title'];

                if ($suite !== null) {
                    $messages[] = 'Titre : du texte suit le nom du groupe (« ' . ltrim($suite['trailing'], '.') . ' »).';
                }

                $repete = TitleConventionChecker::repeatedName($propose);

                if ($repete !== null) {
                    $messages[] = 'Titre : le nom du film est répété après les infos techniques (« ' . $repete['repeated'] . ' »).';
                    $propose = $repete['clean'];
                }

                if ($messages === []) {
                    continue;
                }

                $row['mismatches'] = $messages;
                $row['fix'] = TitleSheetChecker::sourceFix($row['title'], $fiche);
                $row['title_suggestion'] = $propose;
                $found[] = $row;
            }
        }

        return $found;
    }
}
