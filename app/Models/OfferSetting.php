<?php

namespace App\Models;

use App\Enums\Offer;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Réglages d'une offre (Standard, Premium, Gold) gérés par l'admin : nom affiché, description, ordre, activation.
 * Lus à chaque affichage d'une offre via Offer::label(), tagline(), ordered() : mis en cache, vidé à l'enregistrement.
 *
 * @property int $id
 * @property Offer $code
 * @property string $name
 * @property string $description
 * @property int $position
 * @property bool $is_active une offre désactivée n'est plus proposée pour un nouvel événement
 */
#[Fillable(['code', 'name', 'description', 'position', 'is_active'])]
class OfferSetting extends Model
{
    use Auditable;

    public const CACHE_KEY = 'offer-settings';

    protected function casts(): array
    {
        return [
            'code' => Offer::class,
            'position' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn () => self::flushCache());
        static::deleted(fn () => self::flushCache());
    }

    public static function flushCache(): void
    {
        Cache::forget(self::CACHE_KEY);
        Cache::memo()->forget(self::CACHE_KEY);
    }

    /**
     * Réglages indexés par code d'offre.
     *
     * @return array<string, array{name: string, description: string, position: int, is_active: bool}>
     */
    public static function byCode(): array
    {
        return Cache::memo()->rememberForever(self::CACHE_KEY, fn (): array => self::query()->get()
            ->mapWithKeys(fn (self $setting): array => [$setting->code->value => [
                'name' => $setting->name,
                'description' => $setting->description,
                'position' => $setting->position,
                'is_active' => $setting->is_active,
            ]])->all());
    }
}
