<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Torrent;

use AtlasTorrent\Core\Exceptions\ForbiddenException;
use AtlasTorrent\Repositories\TorrentPublishRepository;
use AtlasTorrent\Repositories\TorrentReleaseTagsRepository;
use AtlasTorrent\Services\Messages\MessageService;
use AtlasTorrent\Services\Staff\ModerationLogService;

/**
 * Demande de correction groupée : un seul message privé par auteur.
 *
 * Quand un uploader a plusieurs publications à reprendre, le refuser une à
 * une lui envoie autant de notifications et le pousse à tout renvoyer. Ici le
 * staff coche les publications, et chaque auteur reçoit un message qui les
 * liste avec les anomalies que le site détecte lui-même (fiche qui contredit
 * le titre, éléments absents du titre). Les publications restent en attente :
 * rien n'est refusé, l'auteur corrige puis répond.
 */
final class CorrectionRequestService
{
    private const SUBJECT = 'Tes envois à corriger';

    public function __construct(
        private readonly TorrentPublishRepository $publications,
        private readonly TorrentReleaseTagsRepository $sheets,
        private readonly MessageService $messages,
        private readonly ModerationLogService $log,
    ) {
    }

    /**
     * @param list<int> $torrentIds Publications cochées dans la file.
     * @return array{authors: int, torrents: int, skipped: int, blocked: int}
     *         `skipped` : publications écartées (plus en attente, ou rien à dire à l'auteur) ;
     *         `blocked` : auteurs injoignables (messagerie bloquée ou interdite).
     */
    public function send(int $staffId, array $torrentIds, string $intro): array
    {
        $intro = trim($intro);
        $items = $this->publications->pendingByIds($torrentIds);
        $fiches = $this->sheets->sheetsFor(array_map(static fn (array $i): int => (int) $i['id'], $items));

        $parAuteur = [];
        $skipped = count($torrentIds) - count($items);

        foreach ($items as $item) {
            $id = (int) $item['id'];
            $title = (string) $item['title'];
            $problemes = $this->problems($title, $fiches[$id] ?? []);

            // Sans anomalie détectée ni mot du staff, il n'y a rien à écrire.
            if ($problemes === [] && $intro === '') {
                $skipped++;
                continue;
            }

            $parAuteur[(int) $item['uploader_id']][] = ['id' => $id, 'title' => $title, 'problems' => $problemes];
        }

        $authors = 0;
        $torrents = 0;
        $blocked = 0;

        foreach ($parAuteur as $auteurId => $liste) {
            try {
                $this->messages->start($staffId, [$auteurId], self::SUBJECT, $this->body($intro, $liste));
            } catch (ForbiddenException) {
                $blocked++;
                continue;
            }

            $authors++;
            $torrents += count($liste);

            foreach ($liste as $ligne) {
                $this->publications->markCorrectionRequested($ligne['id']);
                $this->log->record($staffId, 'torrent.correction_requested', 'torrent', $ligne['id']);
            }
        }

        return ['authors' => $authors, 'torrents' => $torrents, 'skipped' => $skipped, 'blocked' => $blocked];
    }

    /**
     * @param list<array{group: string, values: list<string>}> $fiche
     * @return list<string>
     */
    private function problems(string $title, array $fiche): array
    {
        $problemes = TitleSheetChecker::mismatches($title, $fiche);
        $manque = TitleConventionChecker::missing($title);

        if ($manque !== []) {
            $problemes[] = 'Il manque dans le titre : ' . implode(', ', $manque) . '.';
        }

        $site = TitleConventionChecker::siteAsGroup($title);

        if ($site !== null) {
            $problemes[] = TitleConventionChecker::siteSentence($site);
        }

        $conseil = TitleConventionChecker::suggestion($title);

        if ($conseil !== null) {
            $problemes[] = 'Titre conseillé : ' . $conseil;
        }

        return $problemes;
    }

    /** @param list<array{id: int, title: string, problems: list<string>}> $liste */
    private function body(string $intro, array $liste): string
    {
        $lignes = [];

        if ($intro !== '') {
            $lignes[] = $intro;
            $lignes[] = '';
        }

        $lignes[] = 'Merci pour tes envois ! Ceux-ci sont en attente, ils ont besoin d\'une petite correction avant d\'être mis en ligne :';
        $lignes[] = '';

        foreach ($liste as $ligne) {
            $lignes[] = '- ' . $ligne['title'];

            foreach ($ligne['problems'] as $probleme) {
                $lignes[] = '    ' . $probleme;
            }
        }

        $lignes[] = '';
        $lignes[] = 'Modifie le torrent (titre ou fiche) puis réponds-moi ici : je le mets en ligne dès que c\'est corrigé.';

        return implode("\n", $lignes);
    }
}
