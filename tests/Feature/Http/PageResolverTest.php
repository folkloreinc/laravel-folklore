<?php

namespace Folklore\Tests\Feature\Http;

use Folklore\Support\OffsetPaginator;
use Folklore\Tests\TestCase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The `http` module sets the page resolver of OffsetPaginator. The resolver is static on
 * AbstractPaginator, so it is the resolver of every paginator: a missing or invalid page
 * resolves to 0, where Laravel resolves it to 1. Decision 0012 plans to remove this
 * override; until then, this test describes it (docs/decisions/0012-other-modules.md).
 */
class PageResolverTest extends TestCase
{
    protected function modules(): array
    {
        return ['http'];
    }

    /**
     * @return array<string, array{0: string|null, 1: int}>
     */
    public static function pages(): array
    {
        return [
            'missing' => [null, 0],
            'not a number' => ['not-a-page', 0],
            'negative' => ['-2', 0],
            'zero' => ['0', 0],
            'a page' => ['3', 3],
        ];
    }

    #[DataProvider('pages')]
    public function test_the_page_of_every_paginator_resolves_as_an_offset(?string $page, int $resolved)
    {
        if (! is_null($page)) {
            $this->app['request']->query->set('page', $page);
        }

        $this->assertSame($resolved, Paginator::resolveCurrentPage());
        $this->assertSame($resolved, LengthAwarePaginator::resolveCurrentPage());
    }

    public function test_a_length_aware_paginator_still_starts_at_page_1()
    {
        $paginator = new LengthAwarePaginator([], 0, 15);

        $this->assertSame(1, $paginator->currentPage());
    }

    public function test_the_offset_paginator_reads_the_offset()
    {
        $this->app['request']->query->set('offset', '30');

        $this->assertSame(30, OffsetPaginator::resolveCurrentPage('offset', 0));
    }
}
