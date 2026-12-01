<?php

namespace App\Support;

use Closure;

/**
 * Mot de passe de l'app pro (convoyeurs, techniciens) : exactement 8 chiffres, fixé par la compagnie et envoyé
 * par SMS ; le membre du personnel peut ensuite le changer (8 chiffres aussi).
 */
class StaffPassword
{
    public const LENGTH = 8;

    /**
     * @return list<mixed>
     */
    public static function rules(): array
    {
        return [
            'digits:'.self::LENGTH,
            function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && preg_match('/^\d{8}$/', $value) === 1 && self::isTrivial($value)) {
                    $fail('Choisissez un mot de passe moins évident (pas 12345678 ni 11111111).');
                }
            },
        ];
    }

    /**
     * Mot de passe proposé par le bouton « Générer » (pas de suite évidente comme 12345678 ou 11111111).
     */
    public static function generate(): string
    {
        do {
            $password = str_pad((string) random_int(0, 10 ** self::LENGTH - 1), self::LENGTH, '0', STR_PAD_LEFT);
        } while (self::isTrivial($password));

        return $password;
    }

    public static function isTrivial(string $password): bool
    {
        return count(array_unique(str_split($password))) <= 2
            || str_contains('0123456789012345678', $password)
            || str_contains('9876543210987654321', $password);
    }
}
