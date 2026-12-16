<?php

declare(strict_types=1);

use AtlasTorrent\Support\ModerationActor;

return static function (TestRunner $test): void {
    $test->suite('Auteur d’une décision de modération');
    $test->same('staff nommé', 'alice', ModerationActor::name('alice', 'torrent.approved'));
    $test->same('validation automatique', 'Système', ModerationActor::name(null, 'torrent.auto_approved_after_seed'));
    $test->same('freeleech automatique', 'Système', ModerationActor::name(null, 'torrent.freeleech_auto_on'));
    $test->same('compte fermé', 'compte supprimé', ModerationActor::name(null, 'torrent.approved'));
};
