<?php

declare(strict_types=1);

namespace AtlasTorrent\Services;

use AtlasTorrent\Core\Config;
use AtlasTorrent\Core\Http\Request;
use AtlasTorrent\Repositories\RememberLoginRepository;
use AtlasTorrent\Repositories\UserCredentialRepository;
use AtlasTorrent\Repositories\UserRepository;

/** Persistent browser credentials, independent of the short-lived PHP session. */
final class RememberLoginService
{
    public const COOKIE = '__Host-veldra_remember';
    public const TTL = 30 * 86400;

    public function __construct(
        private readonly RememberLoginRepository $tokens,
        private readonly UserCredentialRepository $credentials,
        private readonly UserRepository $users,
        private readonly Config $config,
    ) {}

    public static function tokenHash(?string $token): ?string
    {
        return is_string($token) && preg_match('/\A[a-f0-9]{64}\z/D', $token) === 1
            ? hash('sha256', $token) : null;
    }

    public function stamp(int $userId): ?string
    {
        $key = (string) $this->config->get('app.key', '');
        $secrets = $this->credentials->findCredentialsById($userId);
        if ($key === '' || $secrets === null) {
            return null;
        }
        return hash_hmac('sha256', $userId . "\0" . $secrets['password_hash'] . "\0" . $secrets['secret_code_hash'], $key);
    }

    public function issue(int $userId): void
    {
        if (!(bool) $this->config->get('session.secure', true) || $this->users->findById($userId)?->isPreview !== false) {
            return;
        }
        $stamp = $this->stamp($userId);
        if ($stamp === null) {
            return;
        }
        $now = time();
        $token = bin2hex(random_bytes(32));
        $this->tokens->purge($now);
        $this->tokens->issue(hash('sha256', $token), $userId, $stamp, $now + self::TTL);
        $this->cookie($token, $now + self::TTL);
    }

    /** @return array{user_id:int,stamp:string,expires:int}|null */
    public function restore(Request $request, callable $allowed): ?array
    {
        if (!(bool) $this->config->get('session.secure', true)) {
            return null;
        }
        $hash = self::tokenHash($request->cookie(self::COOKIE));
        if ($hash === null) {
            return null;
        }
        $now = time();
        $row = $this->tokens->findValid($hash, $now);
        if ($row === null) {
            // A concurrent request may already have rotated this token.
            return null;
        }
        $id = (int) $row['user_id'];
        $stamp = $this->stamp($id);
        if ($stamp === null || !hash_equals((string) $row['credential_stamp'], $stamp)) {
            $this->tokens->revoke($hash);
            $this->cookie('', 1);
            return null;
        }
        $user = $this->users->findById($id);
        if ($user === null || $user->isPreview || !$allowed($user)) {
            return null;
        }
        $new = bin2hex(random_bytes(32));
        if (!$this->tokens->rotate($hash, hash('sha256', $new), $now)) {
            return null;
        }
        $expires = (int) $row['expires_at'];
        $this->cookie($new, $expires);
        return ['user_id'=>$id,'stamp'=>$stamp,'expires'=>$expires];
    }

    public function clear(): void
    {
        $raw = $_COOKIE[self::COOKIE] ?? null;
        $hash = self::tokenHash(is_string($raw) ? $raw : null);
        if ($hash !== null) {
            $this->tokens->revoke($hash);
        }
        if ($raw !== null) {
            $this->cookie('', 1);
        }
    }

    private function cookie(#[\SensitiveParameter] string $token, int $expires): void
    {
        setcookie(self::COOKIE, $token, [
            'expires'=>$expires, 'path'=>'/', 'secure'=>true,
            // Lax, pour la même raison que le cookie de session : en Strict,
            // « Rester connecté » ne sert à rien le jour où l'on arrive par un
            // lien extérieur, justement quand il devrait servir.
            'httponly'=>true, 'samesite'=>'Lax',
        ]);
    }
}
