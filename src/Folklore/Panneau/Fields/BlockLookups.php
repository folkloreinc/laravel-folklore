<?php

namespace Folklore\Panneau\Fields;

use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Panneau\Contracts\Repositories\ChunkedQuery;
use Panneau\Query\ResourceQuery;
use Panneau\Resources\Resource;
use Panneau\Resources\ResourceRegistry;

/**
 * The related items and the media that the blocks of a request refer to, found once for every
 * row of a list and every level of blocks: the `Blocks` fields first queue the ids their
 * blocks hold (`collecting`), then find them with one query per related resource or library,
 * within its scope for the request, and the serialization reads them from here (#134).
 *
 * They last for a request: a scoped instance of the container, which a queue worker or Octane
 * forgets after each job or request, started again for each request it serves.
 *
 * @internal
 */
final class BlockLookups
{
    /**
     * Whether the `Blocks` fields only queue the ids of their blocks, without serializing them.
     */
    public bool $collecting = false;

    /**
     * How many `Blocks` fields are serializing their blocks, the outermost first: the
     * outermost collects the ids of the blocks within it.
     */
    public int $depth = 0;

    /**
     * The items found, or null for an id that isn't in its resource, by resource and id.
     *
     * @var array<string, array<string, object|null>>
     */
    private array $found = [];

    /**
     * The ids to find, by resource.
     *
     * @var array<string, array<string, true>>
     */
    private array $queued = [];

    /**
     * The request whose items were found.
     */
    private ?Request $request = null;

    /**
     * The lookups of the current request.
     */
    public static function current(): self
    {
        $container = Container::getInstance();
        if (! $container->bound(self::class)) {
            $container->scoped(self::class, fn (): self => new self);
        }
        $lookups = $container->make(self::class);
        $request = $container->make('request');
        if ($lookups->request !== $request) {
            $lookups->request = $request;
            $lookups->found = [];
            $lookups->queued = [];
        }

        return $lookups;
    }

    /**
     * Queues an id of a resource, to find with the others.
     */
    public function queue(string $resource, string $id): void
    {
        if (! array_key_exists($id, $this->found[$resource] ?? [])) {
            $this->queued[$resource][$id] = true;
        }
    }

    /**
     * Finds the queued ids: one query for each resource.
     */
    public function load(): void
    {
        $queued = $this->queued;
        $this->queued = [];
        if ($queued === []) {
            return;
        }
        $resources = app(ResourceRegistry::class);
        foreach ($queued as $id => $ids) {
            $ids = array_map(strval(...), array_keys($ids));
            foreach ($ids as $itemId) {
                $this->found[$id][$itemId] = null;
            }
            $resource = $resources->find($id);
            if ($resource !== null) {
                $this->find($resources, $resource, $ids);
            }
        }
    }

    /**
     * The item of a resource with this id, once found: null when it isn't in the resource, or
     * within its scope.
     */
    public function item(string $resource, string $id): ?object
    {
        return $this->found[$resource][$id] ?? null;
    }

    /**
     * Finds items of a resource by id, within its scope: without counting them when its
     * repository can walk through the items of a query (`ChunkedQuery`), with a page of them
     * otherwise, which the contract of Panneau's repositories only gives with their count.
     *
     * @param  list<string>  $ids
     */
    private function find(ResourceRegistry $resources, Resource $resource, array $ids): void
    {
        $repository = $resources->repository($resource);
        $query = (new ResourceQuery(perPage: count($ids), scope: $resource->repositoryScope($this->request ?? request())))->withIds($ids);
        $items = [];
        if ($repository instanceof ChunkedQuery) {
            // A single chunk has every item: they have distinct ids
            $repository->chunk($query, count($ids), function (Collection $chunk) use (&$items): bool {
                array_push($items, ...$chunk->values()->all());

                return false;
            });
        } else {
            $items = $repository->query($query)->items();
        }
        $key = $resource->id();
        foreach ($items as $item) {
            $id = $repository->id($item);
            if (array_key_exists($id, $this->found[$key] ?? [])) {
                $this->found[$key][$id] = $item;
            }
        }
    }
}
