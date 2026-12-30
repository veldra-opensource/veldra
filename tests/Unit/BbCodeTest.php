<?php

declare(strict_types=1);

use AtlasTorrent\Core\Text\BbCode;
use AtlasTorrent\Core\Text\Markdown;

return static function (TestRunner $test): void {
    $markdown = new Markdown();

    $test->suite('BBCode — traduction');

    $test->same('Markdown laissé tel quel', "**a** [lien](https://example.com)\n\n\n![](x)", BbCode::toMarkdown("**a** [lien](https://example.com)\n\n\n![](x)"));
    $test->same('lien Markdown au texte proche d’une balise intact', '[u know](https://example.com)', BbCode::toMarkdown('[u know](https://example.com)'));
    $test->same('gras', '**gras**', BbCode::toMarkdown('[b]gras[/b]'));
    $test->same('italique et barré', '*a* ~~b~~', BbCode::toMarkdown('[i]a[/i] [s]b[/s]'));
    $test->same('gras sur plusieurs lignes', "**a**\n**b**", BbCode::toMarkdown("[b]a\nb[/b]"));
    $test->same('couleur et taille retirées', 'Texte', BbCode::toMarkdown('[size=3][color=#888888]Texte[/color][/size]'));
    $test->same('couleur usuelle : couleur du thème', '{danger|Alerte}', BbCode::toMarkdown('[color=red]Alerte[/color]'));
    $test->same('couleur entre guillemets', '{succes|Ok}', BbCode::toMarkdown('[color="green"]Ok[/color]'));
    $test->same('couleur inconnue : retirée', 'Texte', BbCode::toMarkdown('[color=fuchsia]Texte[/color]'));
    $test->same('couleur avec accolades : texte seul', 'a{b}', BbCode::toMarkdown('[color=red]a{b}[/color]'));
    $test->same('centrage : bloc centré', "\n:::centre\nTitre\n:::\n", BbCode::toMarkdown('[center]Titre[/center]'));
    $test->same('centrage : une balise seule ne centre rien', 'le texte centré () fin', BbCode::toMarkdown('le texte centré ([center]) fin'));
    $test->same('alignement à gauche', "\n:::gauche\nabc\n:::\n", BbCode::toMarkdown('[left]abc[/left]'));
    $test->same('alignement à droite', "\n:::droite\nabc\n:::\n", BbCode::toMarkdown('[right]abc[/right]'));
    $test->same('spoiler avec titre', "\n:::spoiler Mon titre\ncaché\n:::\n", BbCode::toMarkdown('[spoiler=Mon titre]caché[/spoiler]'));
    $test->same('spoiler sans titre', "\n:::spoiler\ncaché\n:::\n", BbCode::toMarkdown('[spoiler]caché[/spoiler]'));
    $test->same('souligné', '{souligne|mot}', BbCode::toMarkdown('[u]mot[/u]'));
    $test->same('souligné avec accolade : texte seul', 'a{b', BbCode::toMarkdown('[u]a{b[/u]'));
    $test->same('left seul : retiré', 'abc', BbCode::toMarkdown('[left]abc'));
    $test->same('grand titre', '# **Titre**', BbCode::toMarkdown('[size=6][b][color=#fff]Titre[/color][/b][/size]'));
    $test->same('grand titre avec fins de ligne Windows', "# **Titre**\nTexte\n", BbCode::toMarkdown("[size=6][b]Titre[/b][/size]\r\nTexte\r\n"));
    $test->same('sous-titre', '## Synopsis', BbCode::toMarkdown('[size=5]Synopsis[/size]'));
    $test->same('image', '![](https://zupimages.net/up/26/49/64zu.png)', BbCode::toMarkdown('[img]https://zupimages.net/up/26/49/64zu.png[/img]'));
    $test->same('image avec largeur', '![](https://zupimages.net/up/26/49/a.png =640)', BbCode::toMarkdown('[img=640]https://zupimages.net/up/26/49/a.png[/img]'));
    $test->same('lien', '[YouTube](https://www.youtube.com/watch?v=wKj1cMz3yfI)', BbCode::toMarkdown('[url=https://www.youtube.com/watch?v=wKj1cMz3yfI][b][/b]YouTube[/url]'));
    $test->same('lien nu', 'https://example.com', BbCode::toMarkdown('[url]https://example.com[/url]'));
    $test->same('citation', "\n>a\n>b\n", BbCode::toMarkdown("[quote]a\nb[/quote]"));
    $test->same('liste', "\n- un\n- deux\n", BbCode::toMarkdown('[list][*]un[*]deux[/list]'));
    $test->same('bloc de code intact', "```\n[b]x[/b]\n```", BbCode::toMarkdown("```\n[b]x[/b]\n```"));

    $test->suite('BBCode — présentation rendue');

    $prez = "[img]https://zupimages.net/up/26/49/64zu.png[/img]\n\n"
        . "[size=7][b][color=#1b5e20]T[/color][color=#2e7d32]E[/color]AM[/b][/size]\n"
        . "[size=6][b][color=#ffffff]The Gilded Age[/color][/b][/size]\n\n"
        . "[quote][b][color=#120228]Ligne un\nLigne deux[/color][/b][/quote]\n\n"
        . "[table]\n[tr][td][img]https://image.tmdb.org/t/p/w185/vWChiHhXFjZVKC6HbACyyRFmdW4.jpg[/img]\n[b]Carrie Coon[/b]\n"
        . "[i][color=#888888]Bertha Russell[/color][/i][/td][/tr]\n[/table]\n\n"
        . "[url=https://www.youtube.com/watch?v=wKj1cMz3yfI][img]https://i.ytimg.com/vi/wKj1cMz3yfI/hqdefault.jpg[/img][/url]\n\n"
        . "[img]https://example.com/pub.jpg[/img]";
    $html = $markdown->render($prez);

    $test->assert('aucune balise BBCode restante', preg_match('#\[/?(?:b|i|img|url|color|size|quote|table|tr|td)\b#', $html) !== 1);
    $test->same('images zupimages et TMDB affichées', 2, substr_count($html, '<img class="markdown__img"'));
    $test->assert('logo zupimages', str_contains($html, 'src="https://zupimages.net/up/26/49/64zu.png"'));
    $test->assert('titre', str_contains($html, '<h1 class="markdown__h markdown__h--1"><strong>The Gilded Age</strong></h1>'));
    $test->assert('citation en gras', str_contains($html, '<blockquote class="markdown__quote"><strong>Ligne un</strong>'));
    $test->assert('italique dans un tableau', str_contains($html, '<em>Bertha Russell</em>'));
    $test->assert('miniature YouTube devenue lecteur', str_contains($html, 'youtube-nocookie.com/embed/wKj1cMz3yfI'));
    $test->assert('image d’un autre hôte jamais chargée', !str_contains($html, 'src="https://example.com'));
};
