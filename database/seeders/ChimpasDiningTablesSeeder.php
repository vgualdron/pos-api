<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\DiningTable;
use App\Models\DiningZone;
use App\Models\Place;
use Illuminate\Database\Seeder;

class ChimpasDiningTablesSeeder extends Seeder
{
    public function run(): void
    {
        $company = Company::query()->where('name', 'Chimpas Pizza')->first();
        if (! $company) {
            $this->command?->warn('Chimpas Pizza no existe. Corre ChimpasBootstrapSeeder primero.');

            return;
        }

        $place = Place::query()->where('company_id', $company->id)->orderBy('id')->first();
        if (! $place) {
            $this->command?->warn('Chimpas Pizza no tiene sedes.');

            return;
        }

        $zones = [
            'Salón' => 1,
            'Domicilio' => 2,
            'Para llevar' => 3,
        ];

        $zoneIds = [];
        foreach ($zones as $name => $sort) {
            $zone = DiningZone::updateOrCreate(
                [
                    'place_id' => $place->id,
                    'name' => $name,
                ],
                [
                    'sort_order' => $sort,
                    'status' => DiningZone::STATUS_ACTIVE,
                ]
            );
            $zoneIds[$name] = $zone->id;
        }

        $layout = [];
        for ($i = 1; $i <= 25; $i++) {
            $layout[] = [
                'code' => "MESA {$i}",
                'name' => "MESA {$i}",
                'seats' => 4,
                'zone' => 'Salón',
                'sort_order' => $i,
            ];
        }
        for ($i = 1; $i <= 5; $i++) {
            $layout[] = [
                'code' => "DOMICILIO {$i}",
                'name' => "DOMICILIO {$i}",
                'seats' => 1,
                'zone' => 'Domicilio',
                'sort_order' => 100 + $i,
            ];
        }
        for ($i = 1; $i <= 5; $i++) {
            $layout[] = [
                'code' => "DE LLEVAR {$i}",
                'name' => "DE LLEVAR {$i}",
                'seats' => 1,
                'zone' => 'Para llevar',
                'sort_order' => 200 + $i,
            ];
        }

        foreach ($layout as $row) {
            DiningTable::updateOrCreate(
                [
                    'place_id' => $place->id,
                    'code' => $row['code'],
                ],
                [
                    'name' => $row['name'],
                    'seats' => $row['seats'],
                    'dining_zone_id' => $zoneIds[$row['zone']] ?? null,
                    'operational_status' => DiningTable::OP_FREE,
                    'status' => DiningTable::STATUS_ACTIVE,
                    'sort_order' => $row['sort_order'],
                ]
            );
        }

        $this->command?->info("Zonas y mesas Chimpas cargadas en {$place->name}.");
    }
}
