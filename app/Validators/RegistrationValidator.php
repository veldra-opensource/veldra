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
            'terms' => 'required|accepted',
        ], [
            'username.required' => 'Choisissez un pseudo.',
            'username.alpha_dash' => 'Le pseudo ne peut contenir que des lettres, chiffres, tirets et underscores.',
            'username.between' => 'Le pseudo doit faire entre 3 et 32 caractères.',
            'password.min' => 'Le mot de passe doit faire au moins ' . CredentialStrength::PASSWORD_MIN . ' caractères.',
            'password.confirmed' => 'Les deux mots de passe ne correspondent pas.',
            'terms.accepted' => 'Vous devez accepter le règlement.',
        ])->validate();

        $this->assertPasswordStrength($data);

        return $data;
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
