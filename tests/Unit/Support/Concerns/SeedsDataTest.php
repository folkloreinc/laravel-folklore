<?php

namespace Folklore\Tests\Unit\Support\Concerns;

use Folklore\Support\Concerns\SeedsData;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('core')]
class SeedsDataTest extends TestCase
{
    use SeedsData;

    public function test_it_replaces_the_values_at_the_matched_paths()
    {
        $data = [
            'cover' => 'one.jpg',
            'blocks' => [['image' => 'two.jpg'], ['image' => null], ['body' => 'Text']],
        ];

        $replaced = $this->replaceDataAtPaths($data, ['cover', 'blocks.*.image'], function ($value, $path) {
            return is_null($value) ? null : $path.':'.$value;
        });

        $this->assertSame([
            'cover' => 'cover:one.jpg',
            'blocks' => [['image' => 'blocks.0.image:two.jpg'], ['image' => null], ['body' => 'Text']],
        ], $replaced);
    }

    public function test_it_keeps_integer_keys()
    {
        $data = ['medias' => [10 => 'a.jpg', 20 => 'b.jpg']];

        $replaced = $this->replaceDataAtPaths($data, 'medias.*', fn ($value) => strtoupper($value));

        $this->assertSame(['medias' => [10 => 'A.JPG', 20 => 'B.JPG']], $replaced);
    }
}
