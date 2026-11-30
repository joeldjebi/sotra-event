<?php

namespace App\Imports;

use App\Enums\BusCategory;
use App\Enums\BusFeature;
use App\Enums\BusStatus;
use App\Enums\BusType;
use App\Models\Bus;
use App\Models\Depot;
use Illuminate\Support\Str;

/**
 * Import de la flotte : numero, immatriculation, capacite, gamme, statut, depot, et en option type, equipements
 * (séparés par des virgules), marque, modele, annee. Une immatriculation déjà connue dans la compagnie met le bus
 * à jour ; une colonne facultative laissée vide ne modifie pas la valeur enregistrée.
 */
class BusesImport extends RowImport
{
    public static function headings(): array
    {
        return ['numero', 'immatriculation', 'capacite', 'gamme', 'statut', 'depot', 'type', 'equipements', 'marque', 'modele', 'annee'];
    }

    public static function example(): array
    {
        return ['12', '1234 AB 01', 50, 'Standard', 'En service', 'Dépôt de Yopougon', 'Bus standard', 'Climatisation, Accès PMR', 'Mercedes', 'Citaro', 2019];
    }

    protected function rules(): array
    {
        return [
            'numero' => ['required'],
            'immatriculation' => ['required', 'string', 'max:30'],
            'capacite' => ['required', 'integer', 'between:10,200'],
            'gamme' => ['nullable', 'string'],
            'statut' => ['nullable', 'string'],
            'depot' => ['nullable', 'string'],
            'type' => ['nullable', 'string'],
            'equipements' => ['nullable', 'string'],
            'marque' => ['nullable', 'string', 'max:40'],
            'modele' => ['nullable', 'string', 'max:40'],
            'annee' => ['nullable', 'integer', 'between:1980,'.(now()->year + 1)],
        ];
    }

    protected function check(array $row): ?string
    {
        if (($row['gamme'] ?? '') !== '' && $row['gamme'] !== null && self::matchOption($row['gamme'], BusCategory::options()) === null) {
            return "gamme « {$row['gamme']} » inconnue (Standard, Premium ou Gold).";
        }

        if (($row['statut'] ?? '') !== '' && $row['statut'] !== null && self::matchOption($row['statut'], BusStatus::options()) === null) {
            return "statut « {$row['statut']} » inconnu.";
        }

        if (($row['depot'] ?? '') !== '' && $row['depot'] !== null && $this->depotId((string) $row['depot']) === null) {
            return "dépôt « {$row['depot']} » introuvable. Créez-le d'abord dans Dépôts.";
        }

        if (self::filled($row, 'type') && self::matchOption($row['type'], BusType::options()) === null) {
            return "type « {$row['type']} » inconnu (".implode(', ', BusType::options()).').';
        }

        foreach (self::featureInputs($row) as $feature) {
            if (self::matchOption($feature, BusFeature::options()) === null) {
                return "équipement « {$feature} » inconnu (".implode(', ', BusFeature::options()).').';
            }
        }

        $owner = Bus::query()->withoutGlobalScopes()->where('plate', $this->plate($row))->value('company_id');

        if ($owner !== null && (int) $owner !== $this->companyId) {
            return 'cette immatriculation appartient à une autre compagnie.';
        }

        return null;
    }

    protected function persist(array $row): bool
    {
        $optional = array_filter([
            'type' => self::filled($row, 'type') ? self::matchOption($row['type'], BusType::options()) : null,
            'features' => self::filled($row, 'equipements')
                ? array_values(array_unique(array_map(fn (string $feature): string => (string) self::matchOption($feature, BusFeature::options()), self::featureInputs($row))))
                : null,
            'brand' => self::filled($row, 'marque') ? (string) $row['marque'] : null,
            'model' => self::filled($row, 'modele') ? (string) $row['modele'] : null,
            'year' => self::filled($row, 'annee') ? (int) $row['annee'] : null,
        ], fn ($value) => $value !== null);

        $bus = Bus::query()->withoutGlobalScopes()->updateOrCreate(
            ['plate' => $this->plate($row)],
            [
                'company_id' => $this->companyId,
                'number' => (string) $row['numero'],
                'capacity' => (int) $row['capacite'],
                'category' => self::matchOption($row['gamme'] ?? 'standard', BusCategory::options()) ?? BusCategory::Standard->value,
                'status' => self::matchOption($row['statut'] ?? 'en_service', BusStatus::options()) ?? BusStatus::InService->value,
                'depot_id' => ($row['depot'] ?? null) ? $this->depotId((string) $row['depot']) : null,
            ] + $optional,
        );

        return $bus->wasRecentlyCreated;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function filled(array $row, string $column): bool
    {
        return ($row[$column] ?? null) !== null && $row[$column] !== '';
    }

    /**
     * Équipements saisis dans une seule cellule, séparés par des virgules ou des points-virgules.
     *
     * @param  array<string, mixed>  $row
     * @return list<string>
     */
    private static function featureInputs(array $row): array
    {
        if (! self::filled($row, 'equipements')) {
            return [];
        }

        return array_values(array_filter(array_map('trim', preg_split('/[,;]/', (string) $row['equipements']) ?: []), fn (string $value): bool => $value !== ''));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function plate(array $row): string
    {
        return Str::upper((string) preg_replace('/\s+/', ' ', (string) $row['immatriculation']));
    }

    private function depotId(string $name): ?int
    {
        $id = Depot::query()->withoutGlobalScopes()
            ->where('company_id', $this->companyId)
            ->whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])
            ->value('id');

        return $id === null ? null : (int) $id;
    }
}
