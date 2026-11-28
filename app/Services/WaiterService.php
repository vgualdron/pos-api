<?php

namespace App\Services;

use App\Models\Waiter;
use Exception;

class WaiterService
{
    public function byPlace(int $placeId, bool $onlyActive = false)
    {
        $query = Waiter::query()
            ->where('place_id', $placeId)
            ->orderBy('name');

        if ($onlyActive) {
            $query->where('status', Waiter::STATUS_ACTIVE);
        }

        return $query->get();
    }

    public function find(int $id): Waiter
    {
        return Waiter::findOrFail($id);
    }

    public function create(array $data): Waiter
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new Exception('El nombre del mesero es obligatorio.');
        }

        return Waiter::create([
            'place_id' => (int) $data['place_id'],
            'name' => $name,
            'status' => ($data['status'] ?? Waiter::STATUS_ACTIVE) === Waiter::STATUS_INACTIVE
                ? Waiter::STATUS_INACTIVE
                : Waiter::STATUS_ACTIVE,
        ]);
    }

    public function update(int $id, array $data): Waiter
    {
        $waiter = $this->find($id);

        if (array_key_exists('name', $data)) {
            $name = trim((string) $data['name']);
            if ($name === '') {
                throw new Exception('El nombre del mesero es obligatorio.');
            }
            $data['name'] = $name;
        }

        if (array_key_exists('status', $data)) {
            $data['status'] = $data['status'] === Waiter::STATUS_INACTIVE
                ? Waiter::STATUS_INACTIVE
                : Waiter::STATUS_ACTIVE;
        }

        $waiter->update($data);

        return $waiter->fresh();
    }

    public function delete(int $id): void
    {
        $this->find($id)->delete();
    }
}
