<?php

namespace Folklore\Repositories;

use Folklore\Contracts\Entities\Page as PageContract;
use Folklore\Contracts\Repositories\ChecksSlugs;
use Folklore\Contracts\Repositories\DuplicatesEntities;
use Folklore\Contracts\Repositories\Pages as PagesRepositoryContract;
use Folklore\Contracts\Repositories\SearchesEntities;
use Folklore\JsonData\Contracts\LocaleResolver;
use Folklore\Models\Page as PageModel;
use Folklore\Repositories\Concerns\ChecksSlugs as ChecksSlugsConcern;
use Folklore\Repositories\Concerns\DuplicatesEntities as DuplicatesEntitiesConcern;
use Folklore\Repositories\Concerns\GivesBlockIds;
use Folklore\Repositories\Query\JsonPath;
use Illuminate\Container\Container;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;

/**
 * Checks the slugs of pages in their `slug_{locale}` columns (`ChecksSlugs`), across the
 * types of pages: a pages resource that offers some types still sees the slugs of the others.
 * A page's blocks are in its data (docs/decisions/0023): each block without an id gets one.
 *
 * The `search` param finds the pages whose title has it, in any locale of the site
 * (`SearchesEntities`), and the `order` param sorts by `title` in the current locale.
 *
 * A page is copied with its data, its blocks with new ids and the media of its references
 * (`DuplicatesEntities`, docs/decisions/0027): the copy is not published and has no handle,
 * and its slugs are those given as `slug`, or else made again from its data.
 */
class Pages extends Entities implements ChecksSlugs, DuplicatesEntities, PagesRepositoryContract, SearchesEntities
{
    use ChecksSlugsConcern, DuplicatesEntitiesConcern, GivesBlockIds;

    /**
     * The `type` param keeps the pages of some types (`exclude_type` the others), as the
     * scope of a pages resource that offers only some types (docs/decisions/0022). Like every
     * entry of `$queryColumns`, it also gives `or_type`, `exclude_type` and `or_exclude_type`.
     *
     * @var list<string>
     */
    protected $queryColumns = ['type'];

    /**
     * The model of `site.pages.model` (`Page::pageModel()`), the package's by default.
     */
    protected function newModel(): PageModel
    {
        $model = PageModel::pageModel();

        return new $model;
    }

    public function findById(string $id): ?PageContract
    {
        return parent::findById($id);
    }

    public function findByHandle(string $handle): ?PageContract
    {
        $model = $this->newQueryWithParams()
            ->where('handle', $handle)
            ->first();

        return to_entity($model);
    }

    /**
     * Unpublished pages are returned too. To only find published pages, set
     * the `published` param: `$pages->setGlobalQuery(['published' => true])`.
     */
    public function findBySlug(string $slug, ?string $locale = null): ?PageContract
    {
        if (is_null($locale)) {
            $locale = app()->getLocale();
        }

        $model = $this->newQueryWithParams()
            ->where('slug_'.$locale, $slug)
            ->first();

        return to_entity($model);
    }

    public function create($data): PageContract
    {
        return parent::create($data);
    }

    public function update(string $id, $data): ?PageContract
    {
        return parent::update($id, $data);
    }

    /**
     * The copy of a page is not published, and has no handle: a handle names one page, such
     * as `home`. Its slug columns are made again when it is saved, from the slugs given as
     * `slug`, or else from its data, as for a new page.
     */
    protected function prepareDuplicate(Model $copy, Model $source): void
    {
        $copy->setAttribute('published', false);
        $copy->setAttribute('handle', null);
        foreach (array_keys($copy->getAttributes()) as $attribute) {
            if (str_starts_with((string) $attribute, 'slug_')) {
                $copy->setAttribute((string) $attribute, null);
            }
        }
    }

    /**
     * Besides the common params, `published` (a boolean, or a boolean string
     * such as "1" or "false" from a request) only keeps published or
     * unpublished pages. Without it, pages are returned whatever their state.
     * `search` keeps the pages whose title has it, in any locale of the site.
     */
    protected function buildQueryFromParams($query, $params)
    {
        $query = parent::buildQueryFromParams($query, $params);

        $search = is_array($params) ? ($params['search'] ?? null) : null;
        $search = is_string($search) || is_int($search) ? trim((string) $search) : '';
        if ($search !== '' && $query instanceof Builder) {
            $pattern = '%'.mb_strtolower($search).'%';
            $query->where(function (Builder $query) use ($pattern) {
                foreach ($this->locales() as $locale) {
                    $query->orWhere($this->dataColumn('title', $locale)->lowercase(), 'like', $pattern);
                }
            });
        }

        $published = isset($params['published']) && $params['published'] !== ''
            ? filter_var($params['published'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : null;
        if (! is_null($published)) {
            $query->where('published', $published);
        }

        return $query;
    }

    /**
     * `title` sorts by the title in the current locale, in the page's data.
     *
     * @return array<string, string|Expression>
     */
    protected function getOrderColumns(): array
    {
        return [
            'title' => $this->dataColumn('title', (string) app()->getLocale()),
            ...parent::getOrderColumns(),
        ];
    }

    /**
     * A translatable value of the page's data, in a locale: `data->title->fr`.
     *
     * @internal
     */
    protected function dataColumn(string $key, string $locale): JsonPath
    {
        return new JsonPath($this->newModel()->qualifyColumn('data'), [$key, $locale]);
    }

    /**
     * The locales of the site, which titles are searched in.
     *
     * @return list<string>
     *
     * @internal
     */
    protected function locales(): array
    {
        $container = Container::getInstance();
        $locales = $container->bound(LocaleResolver::class) ? $container->make(LocaleResolver::class)->locales() : [];

        return count($locales) > 0 ? $locales : [(string) app()->getLocale()];
    }

    /**
     * Slugs are unique across the types of pages: the routes of pages don't have the type.
     *
     * @return array<mixed>
     */
    protected function getSlugContextParams(): array
    {
        return Arr::except($this->getContextParams(), ['type', 'or_type', 'exclude_type', 'or_exclude_type']);
    }
}
