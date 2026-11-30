<?php

namespace Folklore\Tests\Feature\Pages\Fixtures;

use Folklore\Contracts\Entities\Block;
use Folklore\Contracts\Entities\Entity;
use Folklore\Contracts\Entities\HasModel;
use Folklore\Pages\BlockRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * An article, whose blocks are read as entities of the types of the `articles` set.
 */
class ArticleEntity implements Entity, HasModel
{
    public function __construct(protected Article $model) {}

    public function id(): string
    {
        return (string) $this->model->getKey();
    }

    public function getModel(): Model
    {
        return $this->model;
    }

    /**
     * @return Collection<int, Block>
     */
    public function blocks(): Collection
    {
        return BlockRegistry::of('articles')->toEntities(data_get($this->model->data, 'blocks', []));
    }

    /**
     * @return Collection<int, Block>
     */
    public function sectionBlocks(int $section): Collection
    {
        return BlockRegistry::of('articles')->toEntities(data_get($this->model->data, "sections.{$section}.blocks", []));
    }
}
