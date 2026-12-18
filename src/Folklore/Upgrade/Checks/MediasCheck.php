<?php

namespace Folklore\Upgrade\Checks;

use Folklore\Entities\ImageSize;
use Folklore\Upgrade\Finding;
use Folklore\Upgrade\Occurrence;
use Folklore\Upgrade\Site;
use Folklore\Upgrade\SourceFile;
use Folklore\Upgrade\Upgrade;
use ReflectionClass;
use ReflectionMethod;

/**
 * What changes with `laravel-mediatheque` 2 and `laravel-image` 2: the `HasMedias` trait,
 * image sizes as presets and their URLs, and the 1.x API of the media entities.
 *
 * @internal
 */
final class MediasCheck implements Check
{
    /**
     * The methods of 1.1's `MediaResource`, and 2.0's `entity()`, which the fix calls. In a
     * subclass, a call on `$this` to another method than these, Laravel's `JsonResource`'s
     * and the subclass's own reached the entity, through `__call()`.
     *
     * @var list<string>
     */
    public const RESOURCE_METHODS = [
        'toArray',
        'entity',
        'withoutMetadata',
        'withMetadata',
        'withoutFiles',
        'withFiles',
        'withFilesAsMap',
        'withoutImageSizes',
        'withImageSizes',
    ];

    /**
     * The classes of Folklore's images: `setFilters()` is only reported in the files that
     * name one, and in the views, which name no class.
     *
     * @var list<string>
     */
    public const IMAGE_CLASSES = [
        'Folklore\\Entities\\Image',
        'Folklore\\Contracts\\Entities\\Image',
    ];

    /**
     * @param  bool|null  $keepsLegacyHasMedias  Whether the installed mediatheque keeps the 1.x
     *                                           name of `HasMedias`; null: it is looked up.
     */
    public function __construct(private readonly ?bool $keepsLegacyHasMedias = null) {}

    public function title(): string
    {
        return 'Medias';
    }

    public function check(Site $site): iterable
    {
        $hasMedias = $this->locations($site->references(Upgrade::LEGACY_HAS_MEDIAS));
        if (count($hasMedias) > 0 && $this->keepsLegacyHasMedias()) {
            yield Finding::deprecated(
                '`Folklore\\Mediatheque\\Support\\Traits\\HasMedias` is a deprecated alias in `laravel-mediatheque` 2, until its 3.0.',
                'Use `Folklore\\Mediatheque\\Concerns\\HasMedias` (the Rector rules move it).',
                $hasMedias,
            );
        } elseif (count($hasMedias) > 0) {
            yield Finding::breaking(
                '`Folklore\\Mediatheque\\Support\\Traits\\HasMedias` doesn\'t exist in the installed packages: `laravel-mediatheque` 2.0.0-alpha.11 and later keep it as a deprecated alias, its earlier pre-releases don\'t.',
                'Use `Folklore\\Mediatheque\\Concerns\\HasMedias` (the Rector rules move it), or require `folklore/laravel-mediatheque` 2.0.0-alpha.11 or later.',
                $hasMedias,
            );
        }

        if ($site->config('site.medias.image_urls', ImageSize::PRESETS) === ImageSize::LEGACY) {
            yield $this->legacyStep($site);
        } else {
            $legacyUrls = $this->legacyImageUrls($site);
            if (count($legacyUrls) > 0) {
                yield Finding::todo(
                    'Image sizes give the 2.x URLs of `laravel-image` presets in 2.0, which only `Route::image()` serves, and the site has no 2.x image route: every image size would change URL, to one that isn\'t served, and front ends and caches keyed on the 1.x URLs break.',
                    'Set `site.medias.image_urls` to `legacy` (`folklore:upgrade` does), which keeps the 1.x URLs of the sizes of `image.sizes` and their dimensions, as a step of the upgrade: the site then moves to presets and `Route::image()` (docs/upgrade.md, "Moving to presets").',
                    $legacyUrls,
                );
            }

            $sizes = $this->locations($this->imageSizes($site));
            if (count($sizes) > 0) {
                yield Finding::todo(
                    'Image sizes as `laravel-image` 1.x filters (`image.sizes`): 2.0 gives one size per `laravel-image` 2 preset, and reads `image.sizes` only while `site.medias.image_urls` is `legacy`.',
                    'Move each size to a preset of `config(\'image.presets\')`, with `width`, `height`, `fit`, `format` or `quality` (docs/upgrade.md, "Moving to presets"), or set `site.medias.image_urls` to `legacy` until the site serves `Route::image()`.',
                    $sizes,
                );
            }
        }

        $imageSizes = [];
        foreach ($site->matches('/new\s+\\\\?(?:[\w\\\\]*\\\\)?ImageSize\s*\(\s*[^,()]+,\s*+(?![\'"])([^,)]+)/') as $occurrence) {
            if ($this->readsAName($occurrence->groups[1] ?? '')) {
                continue;
            }
            if ($site->fileReferences($occurrence->file, 'Folklore\\Entities\\ImageSize') || $occurrence->file->declaredClass() === 'Folklore\\Entities\\ImageSize') {
                $imageSizes[] = $occurrence->location();
            }
        }
        if (count($imageSizes) > 0) {
            yield Finding::breaking(
                '`new ImageSize($image, $filters)`: in 2.0, its second argument is the name of a `laravel-image` preset.',
                'Pass a preset name: `new ImageSize($image, \'card\', $format)`.',
                $imageSizes,
            );
        }

        $setFilters = [];
        foreach ($site->matches('/->setFilters\s*\(/') as $occurrence) {
            if ($this->mayHoldImages($site, $occurrence->file)) {
                $setFilters[] = $occurrence->location();
            }
        }
        if (count($setFilters) > 0) {
            yield Finding::deprecated(
                '`Image::setFilters()` only understands a preset name, or `width`, `height`, `fit`, `format` and `quality`; the other 1.x filters are ignored.',
                'Use the image\'s sizes, or `Image::for($media)->preset(...)` of `laravel-image`.',
                $setFilters,
            );
        }

        $metadatas = $this->locations($site->matches('/->getMetadatas\s*\(/'));
        if (count($metadatas) > 0) {
            yield Finding::breaking(
                '`getMetadatas()` is removed: the media models of `laravel-mediatheque` 2 keep their metadata in a column.',
                'Read `$media->metadata(\'key\')`, or the metadata entities.',
                $metadatas,
            );
        }

        yield from $this->checkMediaResource($site);

        $medias = [];
        foreach ($site->matches('/new\s+\\\\?(?:[\w\\\\]*\\\\)?Medias\s*\(\s*\$/') as $occurrence) {
            if ($site->fileReferences($occurrence->file, 'Folklore\\Repositories\\Medias')) {
                $medias[] = $occurrence->location();
            }
        }
        if (count($medias) > 0) {
            yield Finding::breaking(
                '`new Medias($typeFactory)`: the medias repository takes no argument in 2.0.',
                'Resolve it from the container, or call `new Medias()`.',
                $medias,
            );
        }
    }

    /**
     * Where the site serves its images at 1.x URLs only: its 1.x sizes (`image.sizes`) and
     * its legacy image routes, when image sizes give the URLs of presets
     * (`site.medias.image_urls` isn't `legacy`) and no 2.x image route (`Route::image()`)
     * serves them. Empty otherwise.
     *
     * @return list<string>
     */
    public function legacyImageUrls(Site $site): array
    {
        if ($site->config('site.medias.image_urls', ImageSize::PRESETS) === ImageSize::LEGACY
            || count($site->matches('/\bRoute::image\s*\(/')) > 0) {
            return [];
        }

        return $this->locations([
            ...$this->imageSizes($site),
            ...$site->matches('/\bimageLegacy\s*\(|\$router->image\s*\(|\bImage::routes\s*\(/'),
        ]);
    }

    /**
     * `site.medias.image_urls` set to `legacy`, a step of the upgrade (docs/decisions/0029): the
     * 1.x URLs of image sizes can't crop, so the edits of Panneau's image editor are ignored.
     * Its locations are what is left to move to presets: the setting, the image routes without
     * `Route::image()`, the sizes without a preset, the media fields that drop their edits, and
     * the images built without them.
     */
    protected function legacyStep(Site $site): Finding
    {
        $locations = array_map(
            fn (Occurrence $occurrence) => $occurrence->location().' (`legacy`)',
            $site->matches('/[\'"]image_urls[\'"]\s*=>/', ['config/site.php']),
        );

        $legacyRoutes = $site->matches('/\bimageLegacy\s*\(|\$router->image\s*\(|\bImage::routes\s*\(/');
        if (count($site->matches('/\bRoute::image\s*\(/')) === 0) {
            $locations = [
                ...$locations,
                ...(count($legacyRoutes) > 0
                    ? array_map(fn (Occurrence $occurrence) => $occurrence->location().' (1.x URLs only: no `Route::image()`)', $legacyRoutes)
                    : ['routes (no `Route::image()`)']),
            ];
        }
        foreach ($this->legacyRoutesNamedImage($site) as $location) {
            $locations[] = $location.' (a route named `image`, the name of `Route::image()`: name the 1.x route `image.legacy`)';
        }

        $locations = [...$locations, ...$this->sizesWithoutPreset($site)];

        foreach ($site->files() as $file) {
            $code = $file->code();
            if (preg_match_all('/\bJson::media\s*\((?!\s*(?:transform\s*:\s*)?true\b)/', $code, $matches, PREG_OFFSET_CAPTURE) > 0) {
                foreach ($matches[0] as [, $offset]) {
                    if ($this->holdsNoImage($code, $offset)) {
                        continue;
                    }
                    $locations[] = $file->path.':'.(substr_count($code, "\n", 0, $offset) + 1).' (`Json::media()` without `transform: true`)';
                }
            }
        }

        foreach ($site->files() as $file) {
            $names = $this->imageClassNames($site, $file);
            if (is_null($names)) {
                continue;
            }
            foreach ($file->lines as $number => $line) {
                if (preg_match('/\bnew\s+(?:'.$names.')\s*\(/', $line) === 1) {
                    $locations[] = "{$file->path}:{$number} (`new Image()`: `Image::fromValue()` reads the edits)";
                }
            }
        }

        return Finding::todo(
            '`site.medias.image_urls` is `legacy`, a step of the upgrade: image sizes keep their 1.x URLs, which can\'t crop, so the crop, rotation, flips and focal point chosen in Panneau\'s image editor are ignored, and the sizes that crop are cropped at the center. The site isn\'t upgraded until it serves presets with `Route::image()`; 3.0 removes the legacy mode.',
            'Move to presets (docs/upgrade.md, "Moving to presets"): register `Route::image()` before the 1.x route, give each size of `image.sizes` a preset of `image.presets`, declare the image fields `Json::media(transform: true)` and read them with `Image::fromValue()`, compute the checksums of the files (`mediatheque:upgrade --checksums`) on each database, plan the disk, the rendering and the CDN, then remove `site.medias.image_urls`. What is left in the code is listed here.',
            $locations,
        );
    }

    /**
     * The keys of JSON fields that name an image, even with a word of `NON_IMAGE_KEYS`
     * (`cover_file`, `video_thumbnail`).
     */
    public const IMAGE_KEYS = '/image|photo|picture|cover|poster|thumbnail|logo|avatar|banner|visual|illustration/i';

    /**
     * The keys of JSON fields whose media are no images, unless they also name an image
     * (`IMAGE_KEYS`): their transform does nothing, so `Json::media()` without
     * `transform: true` is fine there.
     */
    public const NON_IMAGE_KEYS = '/(?:^|_)(?:videos?|audios?|sounds?|podcasts?|files?|documents?|pdfs?|attachments?|downloads?|subtitles?|captions?|tracks?)$/i';

    /**
     * Whether the `Json::media()` at an offset is the value of a key that names media that
     * aren't images (`'video' => Json::media()`, `'files' => Json::list(Json::media())`):
     * the nearest `'key' =>` before it, in the same statement.
     */
    protected function holdsNoImage(string $code, int $offset): bool
    {
        $before = substr($code, 0, $offset);
        if (preg_match_all('/[\'"](\w+)[\'"]\s*=>/', $before, $keys, PREG_OFFSET_CAPTURE) === 0) {
            return false;
        }
        [$key, $position] = $keys[1][count($keys[1]) - 1];
        // Another value between the key and the call: the key isn't the field's
        if (preg_match('/[,;]/', substr($before, $position)) === 1) {
            return false;
        }

        // `cover_file`, `image_file`: an image all the same
        return preg_match(self::NON_IMAGE_KEYS, $key) === 1 && preg_match(self::IMAGE_KEYS, $key) !== 1;
    }

    /**
     * The names a file gives Folklore's `Image` entity, as a pattern: its full name, the alias
     * of a `use`, grouped (`use Folklore\Entities\{Image, ImageSize};`) or not. Null when the
     * file doesn't name it.
     */
    protected function imageClassNames(Site $site, SourceFile $file): ?string
    {
        $code = $file->code();
        $names = [];
        if (preg_match('/^\s*use\s+\\\\?Folklore\\\\Entities\\\\Image(?:\s+as\s+(\w+))?\s*;/m', $code, $match) === 1) {
            $names[] = $match[1] ?? 'Image';
        }
        if (preg_match_all('/^\s*use\s+\\\\?Folklore\\\\Entities\\\\\{([^}]*)\}\s*;/m', $code, $groups) > 0) {
            foreach ($groups[1] as $group) {
                foreach (explode(',', $group) as $entry) {
                    if (preg_match('/^\s*Image(?:\s+as\s+(\w+))?\s*$/', $entry, $item) === 1) {
                        $names[] = $item[1] ?? 'Image';
                    }
                }
            }
        }
        if (count($names) === 0 && ! $site->fileReferences($file, 'Folklore\\Entities\\Image')) {
            return null;
        }

        return implode('|', ['\\\\?Folklore\\\\Entities\\\\Image', ...array_map(fn (string $name) => preg_quote($name, '/'), $names)]);
    }

    /**
     * The 1.x image routes named `image`, wherever the site registers them (its routes, a
     * provider, `bootstrap/app.php`): `'as' => 'image'` or `->name('image')` in the statement
     * of an `imageLegacy()` call.
     *
     * @return list<string>
     */
    protected function legacyRoutesNamedImage(Site $site): array
    {
        $locations = [];
        foreach ($site->files() as $file) {
            $code = $file->code();
            if (preg_match_all('/\bimageLegacy\s*\(|\$router->image\s*\(|\bImage::routes\s*\(/', $code, $calls, PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }
            foreach ($calls[0] as [$call, $offset]) {
                $before = substr($code, 0, $offset);
                $start = max((int) strrpos($before, ';'), (int) strrpos($before, '{'), (int) strrpos($before, '}'));
                $statement = substr($code, $start, $this->statementEnd($code, $offset + strlen($call) - 1) - $start);
                if (preg_match('/[\'"]as[\'"]\s*=>\s*[\'"]image[\'"]|->name\s*\(\s*[\'"]image[\'"]\s*\)/', $statement, $name, PREG_OFFSET_CAPTURE) === 1) {
                    $locations[] = $file->path.':'.(substr_count($code, "\n", 0, $start + $name[0][1]) + 1);
                } elseif (str_starts_with($call, 'Image::routes') && preg_match('/[\'"]as[\'"]\s*=>|->name\s*\(/', $statement) !== 1) {
                    // Image::routes() names its route `image` by default
                    $locations[] = $file->path.':'.(substr_count($code, "\n", 0, $offset) + 1);
                }
            }
        }

        return $locations;
    }

    /**
     * Where the statement of a call ends: after the parenthesis that closes the one at
     * `$open`, and its chained calls, at the next `;`. Strings are skipped, so that a `;`
     * or a parenthesis in them, or in a closure's body, doesn't end it early.
     */
    protected function statementEnd(string $code, int $open): int
    {
        $depth = 0;
        $length = strlen($code);
        for ($index = $open; $index < $length; $index++) {
            $char = $code[$index];
            if ($char === '\'' || $char === '"') {
                $index = $this->stringEnd($code, $index);
            } elseif ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
            } elseif ($char === ')' || $char === ']' || $char === '}') {
                $depth--;
            } elseif ($char === ';' && $depth <= 0) {
                return $index;
            }
        }

        return $length;
    }

    /**
     * The offset of the quote that closes the string opened at `$open`.
     */
    private function stringEnd(string $code, int $open): int
    {
        $quote = $code[$open];
        $length = strlen($code);
        for ($index = $open + 1; $index < $length; $index++) {
            if ($code[$index] === '\\') {
                $index++;
            } elseif ($code[$index] === $quote) {
                return $index;
            }
        }

        return $length;
    }

    /**
     * The sizes of `image.sizes` that no preset of `image.presets` has the name of, but
     * `original`, by their line in `config/image.php`. Without `image.presets`, laravel-image
     * reads `image.sizes` as presets: the line of `sizes` then.
     *
     * @return list<string>
     */
    protected function sizesWithoutPreset(Site $site): array
    {
        $sizes = $site->config('image.sizes');
        $ids = [];
        foreach (is_array($sizes) ? $sizes : [] as $key => $size) {
            $id = is_string($key) ? $key : (is_array($size) ? ($size['id'] ?? null) : null);
            if (is_string($id) && $id !== 'original') {
                $ids[] = $id;
            }
        }
        if (count($ids) === 0) {
            return [];
        }

        $presets = $site->config('image.presets');
        if (! is_array($presets) || count($presets) === 0) {
            $line = $site->matches('/^\s*[\'"]sizes[\'"]\s*=>/', ['config/image.php'])[0] ?? null;

            return [($line?->location() ?? 'config/image.php').' (no `image.presets`: laravel-image reads `image.sizes` as presets)'];
        }

        $locations = [];
        foreach (array_diff($ids, array_map('strval', array_keys($presets))) as $id) {
            $name = preg_quote($id, '/');
            // The size's line under `sizes`, not a filter of the same name above it
            $sizesLine = $site->matches('/^\s*[\'"]sizes[\'"]\s*=>/', ['config/image.php'])[0]->line ?? 0;
            $line = array_values(array_filter(
                $site->matches('/[\'"]id[\'"]\s*=>\s*[\'"]'.$name.'[\'"]|^\s*[\'"]'.$name.'[\'"]\s*=>\s*\[/', ['config/image.php']),
                fn (Occurrence $occurrence) => $occurrence->line > $sizesLine,
            ))[0] ?? null;
            $locations[] = ($line?->location() ?? 'config/image.php')." (the size `{$id}`, without a preset)";
        }

        return $locations;
    }

    /**
     * The lines that read or set the 1.x `image.sizes`.
     *
     * @return list<Occurrence>
     */
    protected function imageSizes(Site $site): array
    {
        return [
            ...$site->matches('/[\'"]image\.sizes[\'"]/'),
            ...$site->matches('/^\s*[\'"]sizes[\'"]\s*=>/', ['config/image.php']),
        ];
    }

    /**
     * `MediaResource` extends the mediatheque's resource in 2.0: its shape is set by
     * `site.medias.resource`, and its subclasses get the model as `$this->resource`.
     *
     * @return iterable<Finding>
     */
    protected function checkMediaResource(Site $site): iterable
    {
        $resource = 'Folklore\\Http\\Resources\\MediaResource';
        $uses = $this->locations([
            ...$site->references($resource),
            ...$site->references('Folklore\\Http\\Resources\\MediasCollection'),
        ]);
        if (count($uses) > 0 && $site->config('site.medias.resource', 'legacy') === 'canonical') {
            yield Finding::todo(
                '`site.medias.resource` is `canonical`, so `MediaResource` gives the mediatheque\'s shape, not the one of 1.1 that front ends written for it read: `id` is the uid, `files` an object by handle.',
                'Set `site.medias.resource` to `legacy` until the front ends read the canonical shape.',
                $uses,
            );
        }

        $untyped = [];
        $throughResource = [];
        $withoutRequest = [];
        foreach ($site->files() as $file) {
            if (! $site->fileReferences($file, $resource)) {
                continue;
            }
            $code = $file->code();
            $alias = preg_match('/^\s*use\s+\\\\?Folklore\\\\Http\\\\Resources\\\\MediaResource\s+as\s+(\w+)\s*;/m', $code, $match) === 1 ? $match[1] : 'MediaResource';
            if (preg_match('/\bextends\s+(?:\\\\?Folklore\\\\Http\\\\Resources\\\\)?'.preg_quote($alias, '/').'\b/', $code) !== 1) {
                continue;
            }
            preg_match_all('/function\s+(\w+)\s*\(/', $code, $declared);
            $known = array_map('strtolower', [...self::RESOURCE_METHODS, ...$this->jsonResourceMethods(), ...$declared[1]]);
            $request = preg_match('/function\s+toArray\s*\(\s*(?:[?\w\\\\|]+\s+)?(\$\w+)/', $code, $match) === 1 ? $match[1] : null;
            foreach ($file->lines as $number => $line) {
                if (preg_match('/function\s+toArray\s*\(\s*\$\w+\s*\)(?!\s*:)/', $line) === 1) {
                    $untyped[] = "{$file->path}:{$number}";
                }
                preg_match_all('/\$this->(\w+)\s*\(/', $line, $calls);
                $entityCalls = array_filter($calls[1], fn (string $method) => ! in_array(strtolower($method), $known, true));
                if (count($entityCalls) > 0 || preg_match('/\$this->resource->\w+\s*\(/', $line) === 1) {
                    $throughResource[] = "{$file->path}:{$number}";
                }
                if (! is_null($request) && preg_match('/\bparent::toArray\s*\(\s*([^)]*?)\s*\)/', $line, $argument) === 1 && $argument[1] !== $request) {
                    $withoutRequest[] = "{$file->path}:{$number}";
                }
            }
        }
        if (count($untyped) > 0) {
            yield Finding::breaking(
                'A subclass of `MediaResource` overrides `toArray($request)` without types: the mediatheque\'s `toArray(Request $request): array` makes it a fatal error in 2.0.',
                'Declare it `toArray(Request $request): array`.',
                $untyped,
            );
        }
        if (count($withoutRequest) > 0) {
            yield Finding::breaking(
                'A subclass of `MediaResource` calls `parent::toArray()` with something else than the request (`parent::toArray($this)`): the parent is the mediatheque\'s `toArray(Request $request): array` in 2.0, so it is a `TypeError` when the resource is serialized.',
                'Pass the request: `parent::toArray($request)`.',
                $withoutRequest,
            );
        }
        if (count($throughResource) > 0) {
            yield Finding::breaking(
                'A subclass of `MediaResource` calls the entity through the resource (`$this->files()`, `$this->resource->sizes()`): in 2.0, `$this->resource` is the mediatheque\'s model, and `files()` and `thumbnailUrl()` are the parent\'s, with other parameters.',
                'Call the entity: `$this->entity()->files()`.',
                $throughResource,
            );
        }
    }

    /**
     * Whether the second argument of `new ImageSize()` reads the name of a size, which is
     * what 2.0 takes: `$size['id']`, `$size->name`, `$size->id()`.
     */
    protected function readsAName(string $argument): bool
    {
        return preg_match('/(?:\[\s*[\'"](?:id|name)[\'"]\s*\]|->(?:id|name)(?:\s*\()?)\s*$/', $argument) === 1;
    }

    /**
     * Whether a file may call the methods of Folklore's images: it names one of their
     * classes, or it is a view.
     */
    protected function mayHoldImages(Site $site, SourceFile $file): bool
    {
        if (str_ends_with($file->path, '.blade.php')) {
            return true;
        }
        foreach (self::IMAGE_CLASSES as $class) {
            if ($site->fileReferences($file, $class)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the installed mediatheque keeps the 1.x name of `HasMedias`. laravel-folklore 2
     * conflicts with its 1.x, so the trait is the alias of its 2.x.
     */
    private function keepsLegacyHasMedias(): bool
    {
        return $this->keepsLegacyHasMedias ?? trait_exists(Upgrade::LEGACY_HAS_MEDIAS);
    }

    /**
     * The methods of Laravel's `JsonResource`, which a subclass of `MediaResource` calls on
     * itself: `when()`, `mergeWhen()`, `additional()`…
     *
     * @return list<string>
     */
    protected function jsonResourceMethods(): array
    {
        $class = 'Illuminate\\Http\\Resources\\Json\\JsonResource';

        if (! class_exists($class)) {
            return [];
        }

        return array_map(fn (ReflectionMethod $method) => $method->getName(), (new ReflectionClass($class))->getMethods());
    }

    /**
     * @param  list<Occurrence>  $occurrences
     * @return list<string>
     */
    protected function locations(array $occurrences): array
    {
        return array_map(fn (Occurrence $occurrence) => $occurrence->location(), $occurrences);
    }
}
