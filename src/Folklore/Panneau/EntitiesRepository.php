<?php

namespace Folklore\Panneau;

/**
 * The adapter of a repository with the typed query (`QueriesEntities`), which the panneau
 * module registers with `Panneau::repositoryAdapter()`. Its behaviour is described on
 * `RepositoryAdapter`; it has no search, which `SearchableEntitiesRepository` adds.
 *
 * @internal
 */
final class EntitiesRepository extends RepositoryAdapter {}
