<?php

declare(strict_types=1);

use AtlasTorrent\Core\Text\Markdown;
use AtlasTorrent\Core\Text\VideoEmbed;

return static function (TestRunner $test): void {
    $markdown = new Markdown(['membre']);

    $test->suite('Markdown');

    $test->assert('gras', str_contains($markdown->render('**gras**'), '<strong>gras</strong>'));
    $test->assert('italique', str_contains($markdown->render('*italique*'), '<em>italique</em>'));
    $test->assert('barré', str_contains($markdown->render('~~barré~~'), '<del class="markdown__del">barré</del>'));
    $test->assert('HTML saisi échappé', !str_contains($markdown->render('<script>alert(1)</script>'), '<script>'));

    $test->suite('Markdown — images');

    $joined = $markdown->render(
        "![photo](/uploads/forum/0123456789abcdef0123456789abcdef.webp)\n"
        . "![externe](https://example.com/photo.jpg)\n"
        . "![externe](javascript:alert(1))",
    );
    $test->assert('pièce du site rendue en <img>', str_contains($joined, '<img class="markdown__img"'));
    $test->assert('pièce du site liée à l’URL du site', str_contains($joined, 'src="/uploads/forum/0123456789abcdef0123456789abcdef.webp"'));
    $test->assert('image externe jamais chargée', !str_contains($joined, 'src="https://example.com'));
    $test->assert('image externe devenue lien sûr', str_contains($joined, 'href="https://example.com/photo.jpg"'));
    $test->assert('protocole javascript neutralisé', !str_contains($joined, 'javascript:'));

    $tmdb = $markdown->render(
        "![Affiche](https://image.tmdb.org/t/p/w780/oHTsnadFChkOPfp86qneV4ZpcEM.jpg)\n"
        . "![](https://image.tmdb.org/t/p/w185/nvbJNwyhIICUFcS4lhxj9mGvL5z.jpg)\n"
        . "![](https://example.com/photo.jpg)\n"
        . "![x](https://image.tmdb.org.example.com/t/p/w780/a.jpg)",
    );
    $test->assert('image TMDB rendue', str_contains($tmdb, 'src="https://image.tmdb.org/t/p/w780/oHTsnadFChkOPfp86qneV4ZpcEM.jpg" alt="Affiche"'));
    $test->assert('image TMDB sans texte rendue', str_contains($tmdb, 'src="https://image.tmdb.org/t/p/w185/nvbJNwyhIICUFcS4lhxj9mGvL5z.jpg" alt=""'));
    $test->assert('image TMDB sans referrer', str_contains($tmdb, 'referrerpolicy="no-referrer"'));
    $test->same('seules les images TMDB sont chargées', 2, substr_count($tmdb, '<img'));
    $test->assert('image sans texte d’un autre hôte devenue lien', str_contains($tmdb, '>https://example.com/photo.jpg</a>'));
    $test->assert('pas de syntaxe brute restante', !str_contains($tmdb, '!['));

    $zup = $markdown->render(
        "![](https://www.zupimages.net/viewer.php?id=26/44/9vxf.png)\n"
        . "![Team](https://zupimages.net/up/26/44/9vxf.png)\n"
        . "![x](https://zupimages.net.example.com/up/26/44/9vxf.png)\n"
        . "![x](https://zupimages.net/viewer.php?id=26/44/9vxf.png&x=1)",
    );
    $test->same('visionneuse zupimages convertie en lien direct', 2, substr_count($zup, 'src="https://zupimages.net/up/26/44/9vxf.png"'));
    $test->assert('jamais de visionneuse en src', !str_contains($zup, 'src="https://www.zupimages.net/viewer.php'));
    $test->same('seules les images zupimages valides sont chargées', 2, substr_count($zup, '<img'));
    $test->assert('image zupimages sans referrer', substr_count($zup, 'referrerpolicy="no-referrer"') === 2);

    $test->suite('Markdown — taille d’affichage');

    $sized = $markdown->render(
        "![photo](/uploads/forum/0123456789abcdef0123456789abcdef.webp =640)\n"
        . "![photo](/uploads/forum/0123456789abcdef0123456789abcdef.webp =640x480)\n"
        . "![photo](/uploads/forum/0123456789abcdef0123456789abcdef.webp =9999)",
    );
    $test->assert('largeur seule', str_contains($sized, 'src="/uploads/forum/0123456789abcdef0123456789abcdef.webp" alt="photo" width="640"'));
    $test->assert('largeur + hauteur', str_contains($sized, 'alt="photo" width="640" height="480"'));
    $test->assert('taille plafonnée à MAX_DISPLAY_SIZE', str_contains($sized, 'width="2000"') && !str_contains($sized, 'width="9999"'));
    $test->assert('taille appliquée sans style inline', !str_contains($sized, 'style='));
    $test->assert('texte du site exempt de syntaxe taille', !str_contains($joined, '=640'));

    $videoSized = $markdown->render("![video](https://vimeo.com/123) =640");
    $test->same('taille ignorée pour une vidéo', 1, substr_count($videoSized, '<iframe'));

    $test->suite('Markdown — vidéos');

    $video = $markdown->render(
        "![video](https://www.youtube.com/watch?v=dQw4w9WgXcQ)\n"
        . "![video](https://youtu.be/dQw4w9WgXcQ)\n"
        . "![video](https://vimeo.com/123456789)\n"
        . "![video](https://www.dailymotion.com/video/x8abcdef)",
    );
    $test->assert('YouTube intégré', str_contains($video, 'src="https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ"'));
    $test->same('les quatre vidéos sont intégrées', 4, substr_count($video, '<iframe'));
    $test->assert('Vimeo intégré', str_contains($video, 'src="https://player.vimeo.com/video/123456789"'));
    $test->assert('Dailymotion intégré', str_contains($video, 'src="https://www.dailymotion.com/embed/video/x8abcdef"'));

    $unknown = $markdown->render("![video](https://video.example.net/123)");
    $test->assert('plateforme inconnue : jamais d’iframe', !str_contains($unknown, '<iframe'));
    $test->assert('plateforme inconnue : lien sûr', str_contains($unknown, 'href="https://video.example.net/123"'));

    $trick = $markdown->render("![video](javascript:alert(1))");
    $test->assert('vidéo javascript: neutralisée', !str_contains($trick, 'javascript:'));

    $test->suite('Markdown — bandes-annonces YouTube');

    $trailer = $markdown->render(
        "## Bande annonce\n"
        . "[![0](https://img.youtube.com/vi/FeVuvNm0SsE/0.jpg)](https://www.youtube.com/watch?v=FeVuvNm0SsE)\n\n"
        . "[**▶ Voir la bande annonce**](https://www.youtube.com/watch?v=FeVuvNm0SsE)",
    );
    $test->same('miniature cliquable : un seul lecteur', 1, substr_count($trailer, '<iframe'));
    $test->assert('lecteur youtube-nocookie', str_contains($trailer, 'src="https://www.youtube-nocookie.com/embed/FeVuvNm0SsE"'));
    $test->assert('même vidéo répétée : reste un lien', str_contains($trailer, 'href="https://www.youtube.com/watch?v=FeVuvNm0SsE"'));
    $test->assert('gras dans le texte du lien', str_contains($trailer, '<strong>▶ Voir la bande annonce</strong>'));
    $test->assert('miniature YouTube jamais chargée', !str_contains($trailer, 'img.youtube.com'));

    $bare = $markdown->render("Avant\nhttps://youtu.be/dQw4w9WgXcQ\nAprès");
    $test->same('URL nue seule sur sa ligne : lecteur', 1, substr_count($bare, '<iframe'));

    $inline = $markdown->render("Regardez https://youtu.be/dQw4w9WgXcQ ici\nhttps://vimeo.com/123\n```\nhttps://youtu.be/dQw4w9WgXcQ\n```");
    $test->same('lien dans une phrase, Vimeo nu, bloc de code : aucun lecteur', 0, substr_count($inline, '<iframe'));

    $fake = $markdown->render("https://www.youtube.com.evil.example/watch?v=dQw4w9WgXcQ");
    $test->same('faux domaine YouTube : aucun lecteur', 0, substr_count($fake, '<iframe'));

    $test->suite('Markdown : centrage et couleurs du thème');

    $couleur = $markdown->render('Un {danger|mot} rouge');
    $test->assert('couleur du thème : span à classe', str_contains($couleur, '<span class="markdown__color markdown__color--danger">mot</span>'));
    $test->assert('couleur : aucun attribut style', !str_contains($couleur, 'style='));
    $test->same('couleur inconnue : texte brut', '<p class="markdown__p">Un {rose|mot}</p>', $markdown->render('Un {rose|mot}'));
    $test->same('couleur libre refusée', '<p class="markdown__p">{#ff0000|mot}</p>', $markdown->render('{#ff0000|mot}'));
    $test->assert('gras dans une couleur', str_contains($markdown->render('{succes|**ok**}'), '<span class="markdown__color markdown__color--succes"><strong>ok</strong></span>'));
    $test->assert('HTML dans une couleur : échappé', str_contains($markdown->render('{accent|<script>x</script>}'), '&lt;script&gt;'));
    $test->assert('couleur dans du code en ligne : intacte', str_contains($markdown->render('`{danger|mot}`'), '<code class="markdown__inline-code">{danger|mot}</code>'));

    $centre = $markdown->render(":::centre\n**Titre**\n\n- un\n:::\nSuite");
    $test->assert('bloc centré', str_starts_with($centre, '<div class="markdown__center"><p class="markdown__p"><strong>Titre</strong></p>'));
    $test->assert('liste dans le bloc centré', str_contains($centre, '<ul class="markdown__list"><li>un</li></ul></div>'));
    $test->assert('texte après le bloc : hors du bloc', str_ends_with($centre, '</div>' . "\n" . '<p class="markdown__p">Suite</p>'));
    $test->assert('bloc centré après un paragraphe sans ligne vide', str_contains($markdown->render("Avant\n:::centre\nmilieu\n:::"), '<p class="markdown__p">Avant</p>'));
    $test->assert('HTML dans un bloc centré : échappé', !str_contains($markdown->render(":::centre\n<img src=x onerror=alert(1)>\n:::"), '<img'));

    $test->suite('Markdown : alignement, tailles, souligné et spoiler');

    $test->assert('bloc à gauche', str_starts_with($markdown->render(":::gauche\nabc\n:::"), '<div class="markdown__left">'));
    $test->assert('bloc à droite', str_starts_with($markdown->render(":::droite\nabc\n:::"), '<div class="markdown__right">'));
    $test->assert('texte grand', str_contains($markdown->render('{grand|Titre}'), '<span class="markdown__fx markdown__fx--grand">Titre</span>'));
    $test->assert('texte petit', str_contains($markdown->render('{petit|note}'), 'markdown__fx--petit'));
    $test->assert('texte souligné', str_contains($markdown->render('{souligne|ici}'), 'markdown__fx--souligne'));
    $test->assert('style inconnu : laissé tel quel', !str_contains($markdown->render('{gigantesque|x}'), '<span'));

    $spoiler = $markdown->render(":::spoiler Mon titre\ncaché **fort**\n:::\nSuite");
    $test->assert('spoiler : details avec titre', str_starts_with($spoiler, '<details class="markdown__spoiler"><summary class="markdown__spoiler-title">Mon titre</summary>'));
    $test->assert('spoiler : contenu rendu', str_contains($spoiler, '<strong>fort</strong>'));
    $test->assert('spoiler : suite hors du bloc', str_ends_with($spoiler, '</details>' . "\n" . '<p class="markdown__p">Suite</p>'));
    $test->assert('spoiler sans titre', str_contains($markdown->render(":::spoiler\nx\n:::"), '>Spoiler</summary>'));
    $test->assert('spoiler : titre échappé', !str_contains($markdown->render(":::spoiler <script>alert(1)</script>\nx\n:::"), '<script>'));
    $test->assert('fermeture seule : ignorée', !str_contains($markdown->render("avant\n:::\naprès"), ':::'));
    $test->same('deux-points seuls : texte', '<p class="markdown__p">:::autre</p>', $markdown->render(':::autre'));

    $test->suite('Markdown : galerie');

    $galerie = $markdown->render(
        ":::galerie\n![a](https://image.tmdb.org/t/p/w185/abc.jpg)\n![b](https://image.tmdb.org/t/p/w185/def.jpg)\n:::\nSuite",
    );
    $test->assert('galerie : conteneur dédié', str_starts_with($galerie, '<div class="markdown__gallery">'));
    $test->same('galerie : deux images rendues', 2, substr_count($galerie, '<img class="markdown__img"'));
    $test->assert('galerie : suite hors du bloc', str_ends_with($galerie, '</div>' . "\n" . '<p class="markdown__p">Suite</p>'));

    $galerieExterne = $markdown->render(":::galerie\n![x](https://example.com/photo.jpg)\n![y](javascript:alert(1))\n:::");
    $test->assert('galerie : image tierce jamais chargée', !str_contains($galerieExterne, 'src="https://example.com'));
    $test->assert('galerie : protocole javascript neutralisé', !str_contains($galerieExterne, 'javascript:'));
    $test->assert('galerie : aucun style en ligne', !str_contains($galerie, 'style='));
    $test->assert('galerie : fermeture seule ignorée', !str_contains($markdown->render(":::galerie\n:::\n:::"), ':::'));

    $test->suite('Markdown : styles combinés et galerie centrée');

    $combine = $markdown->render('{grand|{danger|texte}}');
    $test->assert('taille et couleur combinées', str_contains(
        $combine,
        '<span class="markdown__fx markdown__fx--grand"><span class="markdown__color markdown__color--danger">texte</span></span>',
    ));
    $test->assert('style inconnu jamais rendu en span', !str_contains($markdown->render('{rouge|x}'), '<span'));
    $test->assert('accolades en trop laissées telles quelles', !str_contains($markdown->render('{grand|{grand|{grand|{grand|{grand|x}}}}}'), '{grand|x}'));
    $test->assert('aucun style en ligne', !str_contains($combine, 'style='));

    $centre = $markdown->render(":::centre\n![a](https://image.tmdb.org/t/p/w185/abc.jpg)\n:::galerie\n![b](https://image.tmdb.org/t/p/w185/def.jpg)\n![c](https://image.tmdb.org/t/p/w185/ghi.jpg)\n:::\n:::");
    $test->assert('galerie dans un bloc centré : rendue dans le bloc', str_starts_with($centre, '<div class="markdown__center">') && str_contains($centre, '<div class="markdown__gallery">'));
    $test->same('galerie dans un bloc centré : trois images', 3, substr_count($centre, '<img class="markdown__img"'));

    $test->suite('VideoEmbed');

    $test->same('URL YouTube canonique', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', VideoEmbed::embedUrl('https://www.youtube.com/watch?v=dQw4w9WgXcQ'));
    $test->same('URL YouTube courte', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ', VideoEmbed::embedUrl('https://youtu.be/dQw4w9WgXcQ'));
    $test->same('URL Vimeo', 'https://player.vimeo.com/video/123', VideoEmbed::embedUrl('https://vimeo.com/123'));
    $test->same('URL Dailymotion', 'https://www.dailymotion.com/embed/video/x8abcdef', VideoEmbed::embedUrl('https://www.dailymotion.com/video/x8abcdef'));
    $test->same('domaine inconnu refusé', null, VideoEmbed::embedUrl('https://example.com/video/123'));
    $test->same('protocole maison refusé', null, VideoEmbed::embedUrl('javascript:alert(1)'));
};
