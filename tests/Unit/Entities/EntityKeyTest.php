<?php

namespace Folklore\Tests\Unit\Entities;

use Folklore\Contracts\Entities\HasEntityKey;
use Folklore\Entities\Page;
use Folklore\Entities\User;
use Folklore\Models\Page as PageModel;
use Folklore\Models\User as UserModel;
use Folklore\Tests\TestCase;

/**
 * The 1.x entities are identified by their model's entity key when the model implements
 * `HasEntityKey`, as `ModelEntity` is, and by its key otherwise (docs/decisions/0015).
 */
class EntityKeyTest extends TestCase
{
    public function test_a_page_is_identified_by_its_models_entity_key(): void
    {
        $model = new class extends PageModel implements HasEntityKey
        {
            public function getEntityKeyName(): string
            {
                return 'uid';
            }

            public function getEntityKey(): mixed
            {
                return $this->getAttribute('uid');
            }
        };
        $model->forceFill(['id' => 12, 'uid' => 'pag_1']);

        $page = new Page($model);
        $this->assertSame('pag_1', $page->id());
        $this->assertSame(12, to_id($page));
    }

    public function test_a_page_is_identified_by_its_models_key_without_the_contract(): void
    {
        $model = (new PageModel)->forceFill(['id' => 12]);

        $page = new Page($model);
        $this->assertSame('12', $page->id());
        $this->assertSame('12', to_id($page));
    }

    public function test_a_user_is_identified_by_its_models_entity_key(): void
    {
        $model = new class extends UserModel implements HasEntityKey
        {
            public function getEntityKeyName(): string
            {
                return 'uid';
            }

            public function getEntityKey(): mixed
            {
                return $this->getAttribute('uid');
            }
        };
        $model->forceFill(['id' => 7, 'uid' => 'usr_1']);

        $user = new User($model);
        $this->assertSame('usr_1', $user->id());
        $this->assertSame(7, to_id($user));
        $this->assertSame(7, $user->getKey());
    }
}
