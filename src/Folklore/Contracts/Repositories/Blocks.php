<?php

namespace Folklore\Contracts\Repositories;

use Folklore\Contracts\Entities\Block;

/**
 * @deprecated Blocks are stored in the JSON data of their page or model (docs/decisions/0023):
 * the contract of the deprecated blocks repository, kept for `folklore:upgrade`. Removed in
 * 3.0.
 */
interface Blocks extends Entities
{
    public function findById(string $id): ?Block;

    public function findByHandle(string $handle): ?Block;

    public function create($data): Block;

    public function update(string $id, $data): ?Block;
}
