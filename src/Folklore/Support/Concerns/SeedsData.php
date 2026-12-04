<?php

namespace Folklore\Support\Concerns;

use Closure;
use Folklore\Contracts\Repositories\Medias;
use Folklore\JsonData\PathPattern;
use Illuminate\Support\Arr;

trait SeedsData
{
    public function loadJson($path)
    {
        return file_exists($path) ? json_decode(file_get_contents($path), true) : null;
    }

    public function loadCsv($path, ?Closure $handler = null, $firstRowIsColumns = true)
    {
        $items = [];
        $columns = null;

        $handle = fopen($path, 'r');
        $rowIndex = 0;
        while (($data = fgetcsv($handle, 5000, ',')) !== false) {
            if (is_null($columns) && $firstRowIsColumns) {
                $columns = $data;

                continue;
            }

            $item = [];
            foreach ($data as $index => $value) {
                $key = isset($columns) && isset($columns[$index]) ? $columns[$index] : $index;
                $item[$key] = $value;
            }
            if (isset($handler)) {
                $handler($item, $rowIndex, $data);
            }
            if (! isset($handler)) {
                $items[] = $item;
            }
            $rowIndex++;
        }

        fclose($handle);

        return $items;
    }

    /**
     * Replaces the values at the paths of the data that the patterns match, as
     * laravel-json-data matches them (`PathPattern::matching()`): `$replace` gets the
     * value, its path and the data, and gives the new value.
     */
    public function replaceDataAtPaths($data, $paths, $replace)
    {
        foreach (PathPattern::matching(Arr::wrap($paths), $data) as $path) {
            $path = (string) $path;
            data_set($data, $path, $replace(data_get($data, $path), $path, $data));
        }

        return (array) $data;
    }

    protected function getMediaFromPath($path)
    {
        $dir = explode('/', dirname($path));
        $assetsIndex = array_search('assets', $dir);
        $filename =
            implode(
                '/',
                $assetsIndex !== false
                    ? array_splice($dir, $assetsIndex - 1)
                    : array_splice($dir, -2)
            ).
            '/'.
            basename($path);
        $media = resolve(Medias::class)->findByName($filename);
        if (isset($media)) {
            return $media;
        }

        return resolve(Medias::class)->createFromPath($path, [
            'name' => $filename,
        ]);
    }
}
