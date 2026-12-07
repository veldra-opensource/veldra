<?php

declare(strict_types=1);

use AtlasTorrent\Services\TotpService;

/**
 * TOTP (RFC 6238) : vecteurs de référence, fenêtre de tolérance et rejeu.
 *
 * Le secret de l'annexe B de la RFC est « 12345678901234567890 » ; les codes à
 * six chiffres sont les six derniers chiffres des valeurs à huit chiffres.
 */
return static function (TestRunner $test): void {
    $test->suite('TOTP (RFC 6238)');

    $secret = TotpService::base32Encode('12345678901234567890');

    $test->same('base32 : aller-retour', '12345678901234567890', TotpService::base32Decode($secret));

    $test->same('RFC T=59', '287082', TotpService::codeAt($secret, intdiv(59, 30)));
    $test->same('RFC T=1111111109', '081804', TotpService::codeAt($secret, intdiv(1111111109, 30)));
    $test->same('RFC T=1111111111', '050471', TotpService::codeAt($secret, intdiv(1111111111, 30)));

    // Acceptation et fenêtre de ±1 pas.
    $test->same('code exact accepté', intdiv(59, 30), TotpService::matchStep($secret, '287082', 59, 0));
    $test->same('espaces ignorés', intdiv(59, 30), TotpService::matchStep($secret, '287 082', 59, 0));
    $test->same('pas précédent toléré', intdiv(59, 30), TotpService::matchStep($secret, '287082', 59 + 30, 0));
    $test->same('pas suivant toléré', intdiv(59, 30), TotpService::matchStep($secret, '287082', 59 - 30, 0));
    $test->same('deux pas d’écart refusé', null, TotpService::matchStep($secret, '287082', 59 + 90, 0));

    // Rejeu : un pas déjà consommé ne se rejoue pas.
    $test->same('rejeu refusé', null, TotpService::matchStep($secret, '287082', 59, intdiv(59, 30)));

    // Entrées invalides.
    $test->same('code faux refusé', null, TotpService::matchStep($secret, '000000', 59, 0));
    $test->same('code trop court refusé', null, TotpService::matchStep($secret, '28708', 59, 0));
    $test->same('lettres refusées', null, TotpService::matchStep($secret, 'abcdef', 59, 0));
    $test->same('vide refusé', null, TotpService::matchStep($secret, '', 59, 0));

    // Adresse du QR code.
    $uri = TotpService::uri('alice', $secret);
    $test->assert('URI otpauth', str_starts_with($uri, 'otpauth://totp/Veldra:alice?'));
    $test->assert('URI : secret et paramètres', str_contains($uri, 'secret=' . $secret)
        && str_contains($uri, 'issuer=Veldra'));

    foreach (['alice', str_repeat('a', 32), str_repeat('é', 32)] as $username) {
        $uri = TotpService::uri($username, $secret);
        $test->assert('URI TOTP tient dans un QR local', strlen($uri) <= 106);
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $parameters);
        $test->same('secret TOTP conservé', $secret, $parameters['secret']);
        $test->same('émetteur TOTP conservé', 'Veldra', $parameters['issuer']);
        $test->assert('QR TOTP généré sans erreur', str_starts_with(AtlasTorrent\Support\QrCode::svg($uri), '<svg'));
    }
};
