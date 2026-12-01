<?php

use Folklore\Contracts\Entities\Entity;
use Folklore\Contracts\Entities\HasEntityKey;
use Folklore\Contracts\Entities\HasModel;
use Folklore\Contracts\Entities\ToEntity;
use Illuminate\Database\Eloquent\Model;

if (! function_exists('array_is_list')) {
    function array_is_list(array $arr)
    {
        if ($arr === []) {
            return true;
        }

        return array_keys($arr) === range(0, count($arr) - 1);
    }
}

if (! function_exists('to_entity')) {
    function to_entity($entity)
    {
        if ($entity instanceof ToEntity) {
            return $entity->toEntity();
        }

        return $entity;
    }
}

if (! function_exists('to_id')) {
    /**
     * The value a foreign key to the item holds: a model's key (`getKey()`), also for an
     * entity whose model implements `HasEntityKey`, whose `id()` is the entity key. Other
     * entities give their `id()`. Strings, numbers and the `id` of an array are returned as
     * they are (docs/decisions/0015).
     */
    function to_id($item)
    {
        if (is_numeric($item) || is_string($item)) {
            return $item;
        } elseif (is_array($item) && isset($item['id'])) {
            return $item['id'];
        } elseif ($item instanceof Model) {
            return $item->getKey();
        } elseif ($item instanceof HasModel && $item->getModel() instanceof HasEntityKey) {
            return $item->getModel()->getKey();
        } elseif ($item instanceof Entity) {
            return $item->id();
        } elseif ($item instanceof ToEntity) {
            return to_id($item->toEntity());
        }

        return null;
    }
}
