<?php

declare(strict_types=1);

use AtlasTorrent\Core\Database\Connection;
use AtlasTorrent\Core\Database\Migration;

/**
 * La description de Super Uploader annonçait un droit qu'il n'a pas.
 *
 * Elle promettait d'« habiliter à valider du contenu ». Relire les
 * publications d'autrui est un acte de modération, et `torrent.validate` a été
 * retiré de ce rôle précisément pour cette raison : le texte est resté sur une
 * décision qui avait changé. Un membre qui lit la liste des rôles doit y voir
 * ce que le site fait, pas ce qu'il faisait.
 *
 * Les descriptions sont normalement posées par le seeder, qui ne tourne pas au
 * déploiement : sans cette migration, la phrase fausse resterait affichée.
 * L'ancien texte sert de condition, pour ne pas écraser une description que le
 * staff aurait réécrite entre-temps.
 */
return new class implements Migration {
    private const ANCIEN = 'Uploader reconnu, habilité à valider du contenu.';
    private const NOUVEAU = 'Uploader reconnu. Mêmes droits qu\'Uploader, rang supérieur.';

    public function description(): string
    {
        return 'Description de Super Uploader conforme à ses droits réels';
    }

    public function up(Connection $connection): void
    {
        $connection->execute(
            'UPDATE `roles` SET `description` = :nouveau
             WHERE `name` = :role AND `description` = :ancien',
            ['nouveau' => self::NOUVEAU, 'role' => 'super_uploader', 'ancien' => self::ANCIEN],
        );
    }

    public function down(Connection $connection): void
    {
        $connection->execute(
            'UPDATE `roles` SET `description` = :ancien
             WHERE `name` = :role AND `description` = :nouveau',
            ['ancien' => self::ANCIEN, 'role' => 'super_uploader', 'nouveau' => self::NOUVEAU],
        );
    }
};
