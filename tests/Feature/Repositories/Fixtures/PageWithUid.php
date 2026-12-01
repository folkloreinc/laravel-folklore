<?php

namespace Folklore\Tests\Feature\Repositories\Fixtures;

use Folklore\Contracts\Entities\HasEntityKey;
use Folklore\Models\Page;
use Illuminate\Support\Str;

/**
 * A site's page whose public id is its uid, with the package's `Page` entity.
 */
class PageWithUid extends Page implements HasEntityKey
{
    protected $table = 'pages';

    protected static function booted(): void
    {
        static::creating(function (PageWithUid $page) {
            $page->setAttribute('uid', $page->getAttribute('uid') ?? 'pag_'.Str::lower((string) Str::ulid()));
        });
    }

    public function getEntityKeyName(): string
    {
        return 'uid';
    }

    public function getEntityKey(): mixed
    {
        return $this->getAttribute($this->getEntityKeyName());
    }
}
