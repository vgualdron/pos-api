<?php

namespace Database\Seeders;

use App\Models\Company;
use App\Models\Place;
use App\Models\ProductCategory;
use App\Models\Station;
use Illuminate\Database\Seeder;

class ChimpasBootstrapSeeder extends Seeder
{
    public function run(): void
    {
        $catalog = require __DIR__.'/data/chimpas_catalog.php';

        $company = Company::updateOrCreate(
            ['document_number' => '900CHIMPA1'],
            [
                'name' => 'Chimpas Pizza',
                'document_type' => 'nit',
                'address' => 'Av. 1 Este #1-12, Barrio La Ceiba, Cúcuta',
                'phone' => '3000000000',
                'email' => 'admin@chimpaspizza.local',
                'status' => 'activo',
                'configuration' => [
                    'template_color' => '#C62828',
                    'domain' => 'chimpaspizza.local',
                    'business_mode' => 'restaurant',
                ],
            ]
        );

        $place = Place::updateOrCreate(
            [
                'company_id' => $company->id,
                'name' => 'Los Faroles',
            ],
            [
                'address' => 'Av. 1 Este #1-12, Barrio La Ceiba, Cúcuta',
                'phone' => '3000000000',
                'email' => 'faroles@chimpaspizza.local',
                'status' => 'activo',
            ]
        );

        Station::updateOrCreate(
            [
                'place_id' => $place->id,
                'code' => 'CHI-CAJA-1',
            ],
            [
                'name' => 'Caja Chimpas',
                'type' => Station::TYPE_REGISTER,
                'status' => 'activo',
            ]
        );

        Station::updateOrCreate(
            [
                'place_id' => $place->id,
                'code' => 'CHI-COCINA-1',
            ],
            [
                'name' => 'Cocina Chimpas',
                'type' => Station::TYPE_KITCHEN,
                'status' => 'activo',
            ]
        );

        $kitchen = Station::query()
            ->where('place_id', $place->id)
            ->where('code', 'CHI-COCINA-1')
            ->first();

        foreach ($catalog['categories'] as $row) {
            $isPizza = str_contains(mb_strtoupper($row['name']), 'PIZZA');
            ProductCategory::updateOrCreate(
                [
                    'place_id' => $place->id,
                    'name' => $row['name'],
                ],
                [
                    'status' => 'activo',
                    'show_on_register' => (bool) ($row['show_on_register'] ?? true),
                    'allows_half_and_half' => (bool) ($row['allows_half_and_half'] ?? false),
                    'sort_order' => (int) ($row['sort_order'] ?? 0),
                    'kitchen_station_id' => $isPizza ? $kitchen?->id : $kitchen?->id,
                ]
            );
        }

        $this->command?->info('Chimpas Pizza lista: empresa + sede Los Faroles + caja/cocina + categorías.');
    }
}
