<?php

declare(strict_types=1);

namespace AtlasTorrent\Validators;

/**
 * Normalisation des identifiants avant validation.
 *
 * Partagée par la connexion et l'inscription : les deux doivent traiter une
 * saisie de la même façon, sans quoi un compte créé serait ensuite refusé à la
 * connexion.
 *
 * Ne remplace pas la validation — elle nettoie ce qui relève de la saisie, pas
 * ce qui relève des règles.
 */
final class CredentialsInput
{
    /**
     * Champs dont les espaces internes sont supprimés.
     *
     * Le code secret est une suite de chiffres, pas un nombre : « 06651213 »
     * et « 6651213 » sont deux codes différents, et les zéros initiaux doivent
     * arriver intacts. Seules les espaces sautent — un espace collé au
     * copier-coller ne doit pas faire échouer une connexion.
     *
     * @var array<int, string>
     */
    private const NUMERIC_FIELDS = [];

    /**
     * Champs simplement débarrassés des espaces de bordure.
     *
     * @var array<int, string>
     */
    private const TRIMMED_FIELDS = ['username'];

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function normalize(array $input): array
    {
        foreach (self::TRIMMED_FIELDS as $field) {
            if (is_string($input[$field] ?? null)) {
                $input[$field] = trim($input[$field]);
            }
        }

        foreach (self::NUMERIC_FIELDS as $field) {
            if (is_string($input[$field] ?? null)) {
                $input[$field] = preg_replace('/\s+/u', '', $input[$field]) ?? '';
            }
        }

        // Le mot de passe n'est jamais retouché : une phrase de passe peut
        // légitimement commencer ou finir par une espace, et la rogner
        // rendrait le compte inaccessible à son propriétaire.
        return $input;
    }

    /**
     * Règles du formulaire de connexion.
     *
     * Partagées avec l'ajout d'un compte au sélecteur : les deux formulaires
     * demandent exactement la même preuve.
     *
     * @return array<string, string>
     */
    public static function loginRules(): array
    {
        return [
            'username' => 'required|string|max:32',
            'password' => 'required|string|max:255',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function loginMessages(): array
    {
        return [
            'username.required' => 'Renseignez votre pseudo.',
            'password.required' => 'Renseignez votre mot de passe.',
        ];
    }
}
