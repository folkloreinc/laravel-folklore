<?php

namespace Folklore\Tests\Feature\Repositories\RelationsFixtures;

use Folklore\Entities\ModelEntity;

/**
 * @extends ModelEntity<Comment>
 */
class CommentEntity extends ModelEntity
{
    public function body(): ?string
    {
        $body = $this->model->getAttribute('body');

        return is_string($body) ? $body : null;
    }
}
