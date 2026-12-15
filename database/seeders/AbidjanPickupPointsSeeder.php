<?php

namespace Database\Seeders;

use App\Models\PickupPoint;
use App\Models\Venue;
use Clickbar\Magellan\Data\Geometries\Point;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Données de référence du grand Abidjan, à charger une fois (prod comprise) :
 * `php artisan db:seed --class=AbidjanPickupPointsSeeder --force`.
 *
 * - Lieux d'événement (stades, salles, esplanades, plages).
 * - Un point de ramassage principal par commune, valable pour tous les lieux, avec au plus 5 arrêts dans la commune,
 *   du plus proche au plus éloigné du point ; passage estimé à 30 km/h sur 1,3 fois la distance à vol d'oiseau.
 *
 * Positions issues d'OpenStreetMap (Nominatim, décembre 2026). Un arrêt introuvable (lat/lng null) est créé à la
 * position de son point et marqué « à vérifier » : l'admin le place sur la carte. Rejouable sans risque : un lieu
 * ou un point qui existe déjà (même nom) est laissé tel quel, corrections de l'admin comprises.
 */
class AbidjanPickupPointsSeeder extends Seeder
{
    /** @var list<array{name: string, address: string, city: string, lat: float, lng: float}> */
    private const VENUES = [
        ['name' => 'Stade Olympique d\'Ebimpé', 'address' => 'Ebimpé, Anyama', 'city' => 'Abidjan', 'lat' => 5.4805, 'lng' => -4.0745],
        ['name' => 'Stade Félix Houphouët-Boigny', 'address' => 'Boulevard Lagunaire, Plateau', 'city' => 'Abidjan', 'lat' => 5.32830, 'lng' => -4.01852],
        ['name' => 'Stade Robert Champroux', 'address' => 'Zone 4, Marcory', 'city' => 'Abidjan', 'lat' => 5.30500, 'lng' => -3.99254],
        ['name' => 'Stade d\'Angré', 'address' => 'Angré, Cocody', 'city' => 'Abidjan', 'lat' => 5.39840, 'lng' => -3.98654],
        ['name' => 'Parc des Sports de Treichville', 'address' => 'Boulevard Philippe Grégoire Yacé, Treichville', 'city' => 'Abidjan', 'lat' => 5.29653, 'lng' => -4.00640],
        ['name' => 'Palais des Sports de Treichville', 'address' => 'Boulevard Philippe Grégoire Yacé, Treichville', 'city' => 'Abidjan', 'lat' => 5.29776, 'lng' => -4.00856],
        ['name' => 'Palais de la Culture de Treichville', 'address' => 'Avenue Victor Biaka Boda, Treichville', 'city' => 'Abidjan', 'lat' => 5.31225, 'lng' => -4.01258],
        ['name' => 'Parc des Expositions d\'Abidjan', 'address' => 'Boulevard de l\'Aéroport, Port-Bouët', 'city' => 'Abidjan', 'lat' => 5.26488, 'lng' => -3.94580],
        ['name' => 'Sofitel Abidjan Hôtel Ivoire', 'address' => 'Boulevard Hassan II, Cocody', 'city' => 'Abidjan', 'lat' => 5.32648, 'lng' => -4.00432],
        ['name' => 'Place de la République', 'address' => 'Plateau', 'city' => 'Abidjan', 'lat' => 5.31630, 'lng' => -4.01967],
        ['name' => 'Institut Français d\'Abidjan', 'address' => 'Avenue Franchet d\'Espèrey, Plateau', 'city' => 'Abidjan', 'lat' => 5.32220, 'lng' => -4.01693],
        ['name' => 'Plage de Grand-Bassam', 'address' => 'Quartier France', 'city' => 'Grand-Bassam', 'lat' => 5.19649, 'lng' => -3.73680],
        ['name' => 'Assinie-Mafia', 'address' => 'Adiaké', 'city' => 'Assinie', 'lat' => 5.14658, 'lng' => -3.27555],
    ];

    /** @var array<string, array{name: string, lat: float, lng: float, stops: list<array{name: string, lat: float|null, lng: float|null, minutes: int}>}> */
    private const PICKUP_POINTS = [
        'ABO' => ['name' => 'Gare d\'Abobo', 'lat' => 5.41947, 'lng' => -4.01535, 'stops' => [
            ['name' => 'Anador', 'lat' => 5.41078, 'lng' => -4.01425, 'minutes' => 3],
            ['name' => 'Carrefour Samaké', 'lat' => 5.41527, 'lng' => -4.00719, 'minutes' => 6],
            ['name' => 'Abobo Baoulé', 'lat' => 5.43429, 'lng' => -3.99602, 'minutes' => 13],
            ['name' => 'Akeikoi', 'lat' => 5.44839, 'lng' => -4.00615, 'minutes' => 19],
            ['name' => 'Avocatier', 'lat' => 5.44391, 'lng' => -4.0298, 'minutes' => 26],
        ]],
        'ADJ' => ['name' => 'Gare d\'Adjamé', 'lat' => 5.35783, 'lng' => -4.02836, 'stops' => [
            ['name' => 'Bracodi', 'lat' => 5.3616, 'lng' => -4.02523, 'minutes' => 3],
            ['name' => 'Williamsville', 'lat' => 5.36866, 'lng' => -4.02383, 'minutes' => 6],
            ['name' => 'Adjamé Liberté', 'lat' => 5.3542, 'lng' => -4.01657, 'minutes' => 11],
            ['name' => '220 Logements', 'lat' => 5.35162, 'lng' => -4.01777, 'minutes' => 14],
            ['name' => 'Mairie d\'Adjamé', 'lat' => 5.34294, 'lng' => -4.02619, 'minutes' => 18],
        ]],
        'ANY' => ['name' => 'Gare d\'Anyama', 'lat' => 5.48076, 'lng' => -4.05305, 'stops' => [
            ['name' => 'Anyama Adjamé', 'lat' => 5.48041, 'lng' => -4.04469, 'minutes' => 3],
            ['name' => 'Mairie d\'Anyama', 'lat' => 5.50716, 'lng' => -4.05382, 'minutes' => 12],
            ['name' => 'Ebimpé', 'lat' => 5.49957, 'lng' => -4.08006, 'minutes' => 20],
            ['name' => 'Grand Marché d\'Anyama', 'lat' => null, 'lng' => null, 'minutes' => 25],
        ]],
        'ATT' => ['name' => 'Mairie d\'Attécoubé', 'lat' => 5.34742, 'lng' => -4.0344, 'stops' => [
            ['name' => 'Boribana', 'lat' => 5.34924, 'lng' => -4.04019, 'minutes' => 3],
            ['name' => 'Agban Village', 'lat' => 5.36023, 'lng' => -4.03334, 'minutes' => 7],
            ['name' => 'Santé', 'lat' => 5.33668, 'lng' => -4.04822, 'minutes' => 16],
            ['name' => 'Locodjoro', 'lat' => 5.32558, 'lng' => -4.03736, 'minutes' => 21],
            ['name' => 'Abobo-Doumé', 'lat' => 5.31521, 'lng' => -4.03598, 'minutes' => 25],
        ]],
        'BIN' => ['name' => 'Mairie de Bingerville', 'lat' => 5.35675, 'lng' => -3.88985, 'stops' => [
            ['name' => 'Jardin botanique', 'lat' => 5.36635, 'lng' => -3.88574, 'minutes' => 4],
            ['name' => 'Gare de Bingerville', 'lat' => 5.35315, 'lng' => -3.87683, 'minutes' => 9],
            ['name' => 'Fêh Kessé', 'lat' => 5.37334, 'lng' => -3.91011, 'minutes' => 21],
            ['name' => 'Akandjé', 'lat' => 5.41526, 'lng' => -3.89566, 'minutes' => 34],
            ['name' => 'Cité Eden', 'lat' => null, 'lng' => null, 'minutes' => 39],
        ]],
        'COC' => ['name' => 'Carrefour Riviera 2', 'lat' => 5.35326, 'lng' => -3.97799, 'stops' => [
            ['name' => 'Université Félix Houphouët-Boigny', 'lat' => 5.34274, 'lng' => -3.98713, 'minutes' => 5],
            ['name' => 'Saint-Jean', 'lat' => 5.33565, 'lng' => -4.00388, 'minutes' => 11],
            ['name' => 'Deux Plateaux Vallons', 'lat' => 5.37326, 'lng' => -3.98945, 'minutes' => 23],
            ['name' => 'Angré', 'lat' => 5.40405, 'lng' => -3.98881, 'minutes' => 32],
            ['name' => 'Riviera Palmeraie', 'lat' => 5.36937, 'lng' => -3.95652, 'minutes' => 46],
        ]],
        'KOU' => ['name' => 'Grand Marché de Koumassi', 'lat' => 5.29278, 'lng' => -3.95828, 'stops' => [
            ['name' => 'Sicogi', 'lat' => 5.28891, 'lng' => -3.96562, 'minutes' => 3],
            ['name' => 'Koumassi Remblais', 'lat' => 5.30038, 'lng' => -3.96443, 'minutes' => 7],
            ['name' => 'Prodomo', 'lat' => 5.30046, 'lng' => -3.95064, 'minutes' => 11],
            ['name' => 'Campement', 'lat' => 5.30439, 'lng' => -3.94388, 'minutes' => 14],
        ]],
        'MAR' => ['name' => 'Cap Sud', 'lat' => 5.29889, 'lng' => -3.98676, 'stops' => [
            ['name' => 'Zone 4', 'lat' => 5.29194, 'lng' => -3.98127, 'minutes' => 3],
            ['name' => 'Biétry', 'lat' => 5.27768, 'lng' => -3.97499, 'minutes' => 8],
            ['name' => 'Anoumabo', 'lat' => 5.30966, 'lng' => -3.96822, 'minutes' => 18],
            ['name' => 'Marcory Résidentiel', 'lat' => 5.31154, 'lng' => -3.99374, 'minutes' => 26],
        ]],
        'PLA' => ['name' => 'Gare Sud', 'lat' => 5.31471, 'lng' => -4.01855, 'stops' => [
            ['name' => 'Place de la République', 'lat' => 5.3163, 'lng' => -4.01967, 'minutes' => 3],
            ['name' => 'Hôtel de Ville', 'lat' => 5.32267, 'lng' => -4.02055, 'minutes' => 6],
            ['name' => 'La Pyramide', 'lat' => 5.32231, 'lng' => -4.01643, 'minutes' => 9],
            ['name' => 'Cathédrale Saint-Paul', 'lat' => 5.33276, 'lng' => -4.02161, 'minutes' => 13],
            ['name' => 'Cité administrative', 'lat' => 5.33407, 'lng' => -4.02279, 'minutes' => 16],
        ]],
        'PBT' => ['name' => 'Mairie de Port-Bouët', 'lat' => 5.25902, 'lng' => -3.96531, 'stops' => [
            ['name' => 'Phare de Port-Bouët', 'lat' => 5.2509, 'lng' => -3.95785, 'minutes' => 4],
            ['name' => 'Aéroport Félix Houphouët-Boigny', 'lat' => 5.26493, 'lng' => -3.92596, 'minutes' => 15],
            ['name' => 'Adjouffou', 'lat' => 5.24925, 'lng' => -3.91052, 'minutes' => 22],
            ['name' => 'Gonzagueville', 'lat' => 5.2399, 'lng' => -3.9008, 'minutes' => 26],
            ['name' => 'Vridi', 'lat' => 5.26486, 'lng' => -4.00232, 'minutes' => 57],
        ]],
        'SON' => ['name' => 'Mairie de Songon', 'lat' => 5.3239, 'lng' => -4.19346, 'stops' => [
            ['name' => 'Songon Dagbé', 'lat' => 5.32237, 'lng' => -4.18684, 'minutes' => 3],
            ['name' => 'Songon Kassemblé', 'lat' => 5.3198, 'lng' => -4.20995, 'minutes' => 10],
            ['name' => 'Songon Té', 'lat' => 5.30509, 'lng' => -4.24984, 'minutes' => 23],
            ['name' => 'Songon M\'Bratté', 'lat' => 5.31465, 'lng' => -4.25822, 'minutes' => 27],
            ['name' => 'Songon Agban', 'lat' => 5.31785, 'lng' => -4.25513, 'minutes' => 30],
        ]],
        'TRE' => ['name' => 'Gare de Bassam', 'lat' => 5.29967, 'lng' => -4.00246, 'stops' => [
            ['name' => 'Palais des Sports', 'lat' => 5.29776, 'lng' => -4.00856, 'minutes' => 3],
            ['name' => 'Grand Marché de Treichville', 'lat' => 5.30888, 'lng' => -4.01362, 'minutes' => 7],
            ['name' => 'Mairie de Treichville', 'lat' => 5.31021, 'lng' => -4.01289, 'minutes' => 10],
            ['name' => 'Biafra', 'lat' => 5.31344, 'lng' => -4.00484, 'minutes' => 13],
            ['name' => 'Marché de Belleville', 'lat' => 5.30461, 'lng' => -3.99714, 'minutes' => 17],
        ]],
        'YOP' => ['name' => 'Siporex', 'lat' => 5.35417, 'lng' => -4.07457, 'stops' => [
            ['name' => 'Mairie de Yopougon', 'lat' => 5.34394, 'lng' => -4.0679, 'minutes' => 4],
            ['name' => 'Selmer', 'lat' => 5.34037, 'lng' => -4.07002, 'minutes' => 7],
            ['name' => 'Kouté', 'lat' => 5.32514, 'lng' => -4.07331, 'minutes' => 12],
            ['name' => 'Sideci', 'lat' => 5.32625, 'lng' => -4.08194, 'minutes' => 15],
            ['name' => 'Toits Rouges', 'lat' => 5.33132, 'lng' => -4.055, 'minutes' => 23],
        ]],
    ];

    public function run(): void
    {
        DB::transaction(function (): void {
            foreach (self::VENUES as $venue) {
                Venue::query()->firstOrCreate(['name' => $venue['name']], [
                    'address' => $venue['address'],
                    'city' => $venue['city'],
                    'location' => Point::makeGeodetic($venue['lat'], $venue['lng']),
                ]);
            }

            foreach (self::PICKUP_POINTS as $communeCode => $data) {
                $this->seedPickupPoint($communeCode, $data);
            }
        });
    }

    /**
     * @param  array{name: string, lat: float, lng: float, stops: list<array{name: string, lat: float|null, lng: float|null, minutes: int}>}  $data
     */
    private function seedPickupPoint(string $communeCode, array $data): void
    {
        if (PickupPoint::query()->where('commune_code', $communeCode)->where('name', $data['name'])->exists()) {
            return;
        }

        $location = Point::makeGeodetic($data['lat'], $data['lng']);

        $point = PickupPoint::query()->create([
            'commune_code' => $communeCode,
            'name' => $data['name'],
            'location' => $location,
            'is_main' => ! PickupPoint::query()->where('commune_code', $communeCode)->where('is_main', true)->exists(),
        ]);

        foreach ($data['stops'] as $position => $stop) {
            $found = $stop['lat'] !== null && $stop['lng'] !== null;

            $point->stops()->create([
                'name' => $stop['name'],
                'location' => $found ? Point::makeGeodetic($stop['lat'], $stop['lng']) : $location,
                'minutes_after_departure' => $stop['minutes'],
                'position' => $position + 1,
                'needs_review' => ! $found,
            ]);
        }
    }
}
