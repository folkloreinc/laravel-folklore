<?php

namespace Folklore\Tests\Feature\Repositories;

use Folklore\Repositories\Query\EntitiesQuery;
use Folklore\Repositories\Query\Sort;
use Folklore\Tests\Feature\Repositories\Fixtures\Note;
use Folklore\Tests\Feature\Repositories\Fixtures\NoteEntity;
use Folklore\Tests\Feature\Repositories\Fixtures\Notes;
use Folklore\Tests\Feature\Repositories\Fixtures\SearchableNote;
use Folklore\Tests\Feature\Repositories\Fixtures\SearchableNotes;
use Illuminate\Support\Facades\DB;
use Laravel\Scout\ScoutServiceProvider;
use LogicException;

/**
 * The typed query of a repository that searches through Laravel Scout: the engine's hits
 * first, then the params in the database. Scout's `collection` engine orders its hits by
 * key, descending.
 */
class QueryEntitiesScoutTest extends NotesTestCase
{
    /**
     * @var array<string, string>
     */
    private array $uids = [];

    protected function getPackageProviders($app)
    {
        return [...parent::getPackageProviders($app), ScoutServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('scout.driver', 'collection');
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            ['Apple pie', 'a', true],
            ['Apple tart', 'b', true],
            ['Banana bread', 'a', true],
            ['Apple crumble', 'a', true],
            ['Apple juice', 'a', false],
            ['Apple cake', 'a', true],
        ] as [$title, $workspace, $published]) {
            $note = SearchableNote::query()->create(['title' => $title, 'workspace' => $workspace, 'published' => $published]);
            $this->uids[$title] = (string) $note->getAttribute('uid');
        }
    }

    /**
     * @param  array<mixed>  $entities
     * @return list<string|null>
     */
    private function titles(array $entities): array
    {
        return array_values(array_map(fn (NoteEntity $entity) => $entity->title(), $entities));
    }

    public function test_a_search_is_filtered_sorted_and_paginated_in_the_database()
    {
        $notes = new SearchableNotes;
        $query = new EntitiesQuery(filters: ['workspace' => 'a'], search: 'apple', sorts: [Sort::ascending('title')], perPage: 2);

        $first = $notes->queryEntities($query);
        $second = $notes->queryEntities($query->withPage(2));

        $this->assertSame(['Apple cake', 'Apple crumble'], $this->titles($first->items()));
        $this->assertSame(['Apple pie'], $this->titles($second->items()));
        $this->assertSame(3, $first->total());
        $this->assertSame(3, $second->total());
    }

    public function test_a_search_without_a_sort_keeps_the_engines_order()
    {
        $notes = new SearchableNotes;
        $query = new EntitiesQuery(search: 'apple', perPage: 3);

        $this->assertSame(['Apple cake', 'Apple crumble', 'Apple tart'], $this->titles($notes->queryEntities($query)->items()));
        $this->assertSame(['Apple pie'], $this->titles($notes->queryEntities($query->withPage(2))->items()));
        $this->assertSame(4, $notes->queryEntities($query)->total());
    }

    public function test_a_search_without_a_sort_keeps_the_engines_order_over_more_than_ten_hits()
    {
        foreach (range(1, 12) as $index) {
            SearchableNote::query()->create(['title' => 'Cherry '.$index, 'workspace' => 'c']);
        }

        $page = (new SearchableNotes)->queryEntities(new EntitiesQuery(search: 'cherry', perPage: 20));

        $this->assertSame(array_map(fn (int $index) => 'Cherry '.$index, range(12, 1)), $this->titles($page->items()));
    }

    public function test_a_search_takes_the_ids_and_exclusions()
    {
        $notes = new SearchableNotes;
        $query = new EntitiesQuery(
            search: 'apple',
            ids: [$this->uids['Apple pie'], $this->uids['Apple tart'], $this->uids['Banana bread']],
            except: [$this->uids['Apple tart']],
        );

        $page = $notes->queryEntities($query);

        $this->assertSame(['Apple pie'], $this->titles($page->items()));
        $this->assertSame(1, $page->total());
        $this->assertSame($this->uids['Apple pie'], $page->items()[0]->id());
    }

    public function test_a_repository_that_doesnt_opt_in_searches_with_its_params()
    {
        Notes::$byUid = true;

        $page = (new Notes)->queryEntities(new EntitiesQuery(search: 'Apple'));

        // The `search` param of buildQueryFromParams(), ordered by entity key
        $this->assertSame(4, $page->total());
        $this->assertEqualsCanonicalizing(
            ['Apple pie', 'Apple tart', 'Apple crumble', 'Apple cake'],
            $this->titles($page->items()),
        );
    }

    public function test_no_hit_is_an_empty_page_without_a_query()
    {
        $notes = new class extends SearchableNotes
        {
            protected function searchKeys(string $search, array $params): ?array
            {
                return [];
            }
        };

        DB::enableQueryLog();
        $page = $notes->queryEntities(new EntitiesQuery(search: 'apple', perPage: 5, page: 2));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame([], $queries);
        $this->assertSame([], $page->items());
        $this->assertSame(0, $page->total());
        $this->assertSame(5, $page->perPage());
        $this->assertSame(2, $page->currentPage());
        $this->assertSame(0, (new SearchableNotes)->queryEntities(new EntitiesQuery(search: 'durian'))->total());
    }

    public function test_the_hook_gets_the_params_without_the_search()
    {
        $notes = new class extends SearchableNotes
        {
            /**
             * @var array<string, mixed>|null
             */
            public ?array $params = null;

            protected function searchKeys(string $search, array $params): ?array
            {
                $this->params = $params;

                return parent::searchKeys($search, $params);
            }
        };

        $notes->queryEntities(new EntitiesQuery(filters: ['workspace' => 'a'], search: 'apple'));

        $this->assertSame(['published' => true, 'workspace' => 'a'], $notes->params);
    }

    public function test_the_search_takes_the_engines_hits_within_the_limit()
    {
        // The engine's first three hits: Apple cake, Apple juice (not published), Apple crumble
        $page = (new SearchableNotes)->withSearchKeysLimit(3)->queryEntities(new EntitiesQuery(search: 'apple'));

        $this->assertSame(['Apple cake', 'Apple crumble'], $this->titles($page->items()));
        $this->assertSame(2, $page->total());
    }

    public function test_get_keeps_its_behaviour()
    {
        // `get()` applies the `search` param of buildQueryFromParams()
        $entities = (new SearchableNotes)->get(['search' => 'Apple', 'workspace' => 'a']);

        $this->assertEqualsCanonicalizing(['Apple pie', 'Apple crumble', 'Apple cake'], $this->titles($entities->all()));
    }

    public function test_a_repository_that_opts_in_needs_a_searchable_model()
    {
        $notes = new class extends Notes
        {
            protected $searchesWithScout = true;
        };

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(Note::class);

        $notes->queryEntities(new EntitiesQuery(search: 'apple'));
    }
}
