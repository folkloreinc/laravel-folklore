<?php

namespace Folklore\Pages;

use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Throwable;

/**
 * The JSON schema of a model could not be read to find its blocks (docs/decisions/0026):
 * `GivesBlockIds` and `folklore:upgrade` stop rather than leave its blocks out.
 */
final class InvalidBlockSchema extends RuntimeException
{
    public static function of(Model $model, string $attribute, Throwable $previous): self
    {
        return new self(sprintf('The JSON schema of %s::$%s can\'t be read to find its blocks: %s', $model::class, $attribute, $previous->getMessage()), 0, $previous);
    }
}
