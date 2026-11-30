<?php

namespace Folklore\Tests\Feature\Pages\Fixtures;

use RuntimeException;

/**
 * An article whose media can't be synced, as when the process stops between the write of its
 * JSON and the sync of its relations.
 */
class FailingArticle extends Article
{
    public static bool $fails = false;

    public function syncMedias(array $medias): void
    {
        if (self::$fails) {
            throw new RuntimeException('The media could not be synced.');
        }
        parent::syncMedias($medias);
    }
}
