<?php

declare(strict_types=1);

/**
 * Les images du forum doivent répondre à l'adresse que le site écrit dans les messages.
 *
 * Le dépôt d'image insère `/uploads/forum/<fichier>.webp` dans le texte ; sans
 * route pour cette adresse, toutes les images d'un message s'affichent cassées.
 */
return static function (TestRunner $test): void {
    $test->suite('Images du forum : adresses servies');

    $code = (string) file_get_contents(dirname(__DIR__, 2) . '/routes/web.php');
    $handler = preg_quote("[ForumAttachmentController::class, 'show']", '/');

    foreach (['/forum/attachments/{file}', '/uploads/forum/{file}'] as $chemin) {
        $test->same(
            'route GET ' . $chemin,
            1,
            preg_match("/->get\('" . preg_quote($chemin, '/') . "', " . $handler . '\)/', $code),
        );
    }

    $service = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Services/Forum/ForumAttachmentService.php');
    $test->same("l'adresse écrite dans le message est servie", 1, preg_match("#'/uploads/forum/'#", $service));
};
