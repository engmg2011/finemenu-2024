<?php

namespace App\Repository;

use Illuminate\Database\Eloquent\Model;

interface PageRepositoryInterface
{
    /**
     * @return mixed
     */
    public function listModel($businessId, $branchId);

    public function filter($businessId, $branchId);

    public function process($businessId, $branchId, array $data);

    public function createModel($businessId, $branchId, array $data): Model;

    public function updateModel($businessId, $branchId, $id, array $data): Model;

    public function get($businessId, $branchId, int $id);

    public function destroy($businessId, $branchId, $id): ?bool;

    public function updateSort($businessId, $branchId, array $data): bool;

}
