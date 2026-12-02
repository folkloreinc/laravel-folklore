<?php

namespace Folklore\Contracts\Eloquent;

/**
 * The 1.x declaration of the columns extracted from a model's JSON columns, read through the
 * adapter of the 1.x declarations (docs/decisions/0021).
 *
 * @deprecated Declare the JSON columns with `jsonDataSchema()` (docs/json-data.md). Removed in
 * 3.0.
 */
interface HasJsonDataColumnExtract
{
    public function getJsonDataColumnExtract($key, $value, $attributes = []);
}
