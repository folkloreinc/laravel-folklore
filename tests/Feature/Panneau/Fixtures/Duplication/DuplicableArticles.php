<?php

namespace Folklore\Tests\Feature\Panneau\Fixtures\Duplication;

use Closure;
use Folklore\Contracts\Entities\HasModel;
use Folklore\Tests\Feature\Panneau\Fixtures\ArticlesResource;
use Illuminate\Http\Request;
use Panneau\Resources\Duplication;

/**
 * Articles that opt in to the duplicate of Panneau: the copy is a draft. A test sets what
 * `duplicating()` does to the copy, before it is saved.
 */
class DuplicableArticles extends ArticlesResource
{
    /**
     * @var (Closure(object, object): void)|null
     */
    public static ?Closure $duplicating = null;

    public function id(): string
    {
        return 'duplicable-articles';
    }

    public function duplication(): ?Duplication
    {
        return Duplication::make();
    }

    public function duplicating(object $item, object $copy, Request $request): void
    {
        if ($copy instanceof HasModel) {
            $copy->getModel()->setAttribute('status', 'draft');
        }
        if (self::$duplicating !== null) {
            (self::$duplicating)($item, $copy);
        }
    }
}
