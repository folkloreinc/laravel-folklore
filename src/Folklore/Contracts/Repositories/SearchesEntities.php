<?php

namespace Folklore\Contracts\Repositories;

use Folklore\Contracts\Entities\Entity;

/**
 * A repository whose typed query applies its search (`EntitiesQuery::$search`) and never
 * ignores it: the `search` param of `buildQueryFromParams()` on its own fields, or a search
 * engine (`Entities::searchKeys()`, such as Laravel Scout with `$searchesWithScout`). The Panneau
 * plugin offers a search only on the resources whose repository implements it.
 *
 * @template TEntity of Entity = Entity
 *
 * @extends QueriesEntities<TEntity>
 */
interface SearchesEntities extends QueriesEntities {}
