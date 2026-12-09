<?php

namespace App\Services;

use App\Models\ProductCategory;
use App\Models\Station;
use Exception;

class ProductCategoryService
{
    public function byPlace(int $placeId, bool $onlyActive = false)
    {
        $query = ProductCategory::query()
            ->where('place_id', $placeId)
            ->orderBy('sort_order')
            ->orderBy('name');

        if ($onlyActive) {
            $query->where('status', 'activo');
        }

        return $query->get();
    }

    public function find(int $id): ProductCategory
    {
        return ProductCategory::findOrFail($id);
    }

    public function create(array $data): ProductCategory
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new Exception('El nombre de la categoría es obligatorio.');
        }

        $placeId = (int) $data['place_id'];
        if (ProductCategory::where('place_id', $placeId)->where('name', $name)->exists()) {
            throw new Exception('Ya existe una categoría con ese nombre en la sede.');
        }

        if (array_key_exists('kitchen_station_id', $data) && ! $data['kitchen_station_id']) {
            $data['kitchen_station_id'] = null;
        }
        $this->assertKitchenStationBelongsToPlace($data);

        return ProductCategory::create([
            'place_id' => $placeId,
            'name' => $name,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'status' => $data['status'] ?? 'activo',
            'show_on_register' => array_key_exists('show_on_register', $data)
                ? (bool) $data['show_on_register']
                : true,
            'allows_half_and_half' => array_key_exists('allows_half_and_half', $data)
                ? (bool) $data['allows_half_and_half']
                : false,
            'kitchen_station_id' => $data['kitchen_station_id'] ?? null,
        ]);
    }

    public function update(int $id, array $data): ProductCategory
    {
        $category = $this->find($id);

        if (array_key_exists('name', $data)) {
            $name = trim((string) $data['name']);
            if ($name === '') {
                throw new Exception('El nombre de la categoría es obligatorio.');
            }
            $exists = ProductCategory::where('place_id', $category->place_id)
                ->where('name', $name)
                ->where('id', '!=', $category->id)
                ->exists();
            if ($exists) {
                throw new Exception('Ya existe una categoría con ese nombre en la sede.');
            }
            $data['name'] = $name;
        }

        if (array_key_exists('show_on_register', $data)) {
            $data['show_on_register'] = (bool) $data['show_on_register'];
        }

        if (array_key_exists('allows_half_and_half', $data)) {
            $data['allows_half_and_half'] = (bool) $data['allows_half_and_half'];
        }

        if (array_key_exists('kitchen_station_id', $data) && ! $data['kitchen_station_id']) {
            $data['kitchen_station_id'] = null;
        }

        $this->assertKitchenStationBelongsToPlace([
            ...$data,
            'place_id' => $category->place_id,
        ]);

        $category->update($data);

        return $category->fresh();
    }

    protected function assertKitchenStationBelongsToPlace(array $data): void
    {
        if (! array_key_exists('kitchen_station_id', $data) || $data['kitchen_station_id'] === null) {
            return;
        }

        $station = Station::find((int) $data['kitchen_station_id']);
        if (! $station) {
            throw new Exception('La estación de cocina no existe.');
        }
        if (($station->type ?? Station::TYPE_REGISTER) !== Station::TYPE_KITCHEN) {
            throw new Exception('La estación asignada debe ser de tipo cocina.');
        }

        $placeId = (int) ($data['place_id'] ?? 0);
        if ($placeId && (int) $station->place_id !== $placeId) {
            throw new Exception('La estación de cocina no pertenece a esta sede.');
        }
    }

    public function delete(int $id): void
    {
        $category = $this->find($id);
        if ($category->products()->exists()) {
            throw new Exception('No se puede eliminar una categoría con productos. Márquela inactiva o reasigne los productos.');
        }
        $category->delete();
    }
}
