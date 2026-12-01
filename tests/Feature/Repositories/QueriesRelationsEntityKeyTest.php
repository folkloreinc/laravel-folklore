<?php

namespace Folklore\Tests\Feature\Repositories;

use Folklore\Tests\Feature\Repositories\Fixtures\NoteEntity;
use Folklore\Tests\Feature\Repositories\Fixtures\Notes;
use Folklore\Tests\Feature\Repositories\RelationsFixtures\CommentEntity;
use Folklore\Tests\Feature\Repositories\RelationsFixtures\Comments;
use PHPUnit\Framework\Attributes\Group;

/**
 * `QueriesRelations` compares a foreign key with the key of the related entity's model, not
 * with its entity key (docs/decisions/0015).
 */
#[Group('core')]
class QueriesRelationsEntityKeyTest extends NotesTestCase
{
    protected function modules(): array
    {
        return [];
    }

    private function note(string $title): NoteEntity
    {
        Notes::$byUid = true;
        $note = (new Notes)->create(['title' => $title]);
        $this->assertInstanceOf(NoteEntity::class, $note);
        $this->assertStringStartsWith('nte_', $note->id());

        return $note;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return list<string|null>
     */
    private function bodies(array $params): array
    {
        return array_values(array_map(
            fn ($comment) => $comment instanceof CommentEntity ? $comment->body() : null,
            (new Comments)->get($params)->all(),
        ));
    }

    public function test_a_belongs_to_param_takes_an_entity_whose_model_has_an_entity_key(): void
    {
        $note = $this->note('First');
        $other = $this->note('Second');
        $comments = new Comments;
        $comments->create(['note_id' => $note->getModel()->getKey(), 'body' => 'On the first']);
        $comments->create(['note_id' => $other->getModel()->getKey(), 'body' => 'On the second']);

        $this->assertSame(['On the first'], $this->bodies(['note' => $note]));
        $this->assertSame(['On the first'], $this->bodies(['note_id' => [$note]]));
        $this->assertSame(['On the first'], $this->bodies(['note' => $note->getModel()]));
        $this->assertSame(['On the second'], $this->bodies(['exclude_note' => $note]));
    }

    public function test_a_relation_param_takes_an_entity_whose_model_has_an_entity_key(): void
    {
        $note = $this->note('First');
        $other = $this->note('Second');
        $comments = new Comments;
        $comments->create(['note_id' => $note->getModel()->getKey(), 'body' => 'On the first']);
        $comments->create(['note_id' => $other->getModel()->getKey(), 'body' => 'On the second']);

        $this->assertSame(['On the first'], $this->bodies(['in_note' => $note]));
        $this->assertSame(['On the second'], $this->bodies(['exclude_in_note' => $note]));
    }
}
