<?php

namespace Folklore\Tests\Feature\Upgrade\Fixtures;

use Folklore\Models\Block;

/**
 * A site's own block model of 1.1, which extends the package's: Laravel writes its class as
 * the morph type of the rows linked to its blocks.
 */
class SiteBlock extends Block {}
