<?php

declare(strict_types=1);

namespace AtlasTorrent\Validators;

use AtlasTorrent\Core\Exceptions\ValidationException;
use AtlasTorrent\Core\Validation\Validator;
use AtlasTorrent\Services\AuthService;

/**
 * Règles d'inscription.
 *
 * Isolées du contrôleur : elles sont partagées avec l'API et l'administration,
 * et doivent rester identiques partout.
 */
final class RegistrationValidator
{
    public const USERNAME_RULE = 'required|string|alpha_dash|between:3,32';

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     * @throws ValidationException
     */
    public function validate(array $input): array
    {
        $input = CredentialsInput::normalize($input);

        $data = Validator::make($input, [
            'username' => self::USERNAME_RULE,
            'password' => 'required|string|min:' . CredentialStrength::PASSWORD_MIN . '|max:255|confirmed',
            'secret_code' => 'required|integer|range:0,' . AuthService::SECRET_CODE_MAX . '|confirmed',
            'terms' => 'required|accepted',
        ], [
            'username.required' => 'Choisissez un pseudo.',
            'username.alpha_dash' => 'Le pseudo ne peut contenir que des lettres, chiffres, tirets et underscores.',
            'username.between' => 'Le pseudo doit faire entre 3 et 32 caractères.',
            'password.min' => 'Le mot de passe doit faire au moins ' . CredentialStrength::PASSWORD_MIN . ' caractères.',
            'password.confirmed' => 'Les deux mots de passe ne correspondent pas.',
            'secret_code.integer' => 'Le code secret doit être un nombre entier.',
            'secret_code.range' => 'Le code secret doit être compris entre 0 et ' . AuthService::SECRET_CODE_MAX . '.',
            'secret_code.confirmed' => 'Les deux codes secrets ne correspondent pas.',
            'terms.accepted' => 'Vous devez accepter le règlement.',
        ])->validate();

        $this->assertSecretsDiffer($data);
        $this->assertPasswordStrength($data);
        self::assertSecretCodeStrength((string) $data['secret_code']);

        return $data;
    }

    /**
     * Refuse les codes secrets devinables.
     *
     * Publique et statique : la réinitialisation du code doit appliquer
     * exactement les mêmes règles qu'à l'inscription, sinon on rattraperait
     * d'une main ce qu'on relâche de l'autre. Les règles elles-mêmes vivent
     * dans CredentialStrength, que les paramètres du compte consultent aussi.
     *
     * @throws ValidationException
     */
    public static function assertSecretCodeStrength(string $code): void
    {
        $raisons = CredentialStrength::secretCodeFailures($code);

        if ($raisons !== []) {
            throw new ValidationException(['secret_code' => $raisons]);
        }
    }

    /**
     * Le code secret est un second facteur : identique au mot de passe, il
     * n'en serait plus un.
     *
     * @param array<string, mixed> $data
     */
    private function assertSecretsDiffer(array $data): void
    {
        if (CredentialStrength::secretsIdentiques((string) $data['password'], (string) $data['secret_code'])) {
            throw new ValidationException([
                'secret_code' => ['Le code secret doit être différent du mot de passe.'],
            ]);
        }
    }

    /**
     * Refuse les mots de passe manifestement faibles.
     *
     * @param array<string, mixed> $data
     * @throws ValidationException
     */
    private function assertPasswordStrength(array $data): void
    {
        $raisons = CredentialStrength::passwordFailures(
            (string) $data['password'],
            (string) $data['username'],
        );

        if ($raisons !== []) {
            throw new ValidationException(['password' => $raisons]);
        }
    }
}
