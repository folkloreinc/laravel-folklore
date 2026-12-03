<?php

namespace Folklore\Upgrade;

use RuntimeException;

/**
 * Blocks referenced more than once: converting them copies each one into every record that
 * references it, with the same id (docs/decisions/0026). `folklore:upgrade` refuses unless
 * `--copy-shared-blocks` is given.
 *
 * @internal
 */
final class SharedBlocks extends RuntimeException
{
    /**
     * @param  array<int, int>  $shared  How many times each block is referenced, by id.
     */
    public static function of(array $shared): self
    {
        $ids = array_slice(array_keys($shared), 0, 20);

        return new self(sprintf(
            '%d blocks are referenced more than once, and would be copied into each record that references them (%s%s). Give each record its own block, or run `folklore:upgrade --copy-shared-blocks` to copy them.',
            count($shared),
            implode(', ', array_map(fn (int $id) => 'block://'.$id, $ids)),
            count($shared) > count($ids) ? ', …' : '',
        ));
    }
}
