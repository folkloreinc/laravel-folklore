<?php

namespace Folklore\Tests\Feature\Repositories;

use Folklore\Repositories\Query\EntitiesQuery;
use Folklore\Tests\Feature\Repositories\Fixtures\JoinedNotes;
use Folklore\Tests\Feature\Repositories\Fixtures\NoteEntity;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * The base repository qualifies the entity key, so a repository whose query joins a table
 * with the same column finds, updates and destroys its entities.
 */
#[Group('core')]
class EntitiesJoinTest extends NotesTestCase
{
    protected function modules(): array
    {
        return [];
    }

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('workspaces')->insert([
            ['uid' => 'wsp_a', 'name' => 'a'],
            ['uid' => 'wsp_b', 'name' => 'b'],
        ]);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function keys(): array
    {
        return ['by id' => [false], 'by uid' => [true]];
    }

    private function repository(bool $byUid): JoinedNotes
    {
        JoinedNotes::$byUid = $byUid;

        return new JoinedNotes;
    }

    private function create(JoinedNotes $repository, string $title, string $workspace): NoteEntity
    {
        $note = $repository->create(['title' => $title, 'workspace' => $workspace]);
        $this->assertInstanceOf(NoteEntity::class, $note);

        return $note;
    }

    #[Test]
    #[DataProvider('keys')]
    public function it_finds_updates_and_destroys_through_a_join(bool $byUid): void
    {
        $repository = $this->repository($byUid);
        $this->create($repository, 'First', 'b');
        $note = $this->create($repository, 'Second', 'a');
        $id = (string) $note->id();

        $this->assertSame('Second', $repository->findById($id)?->title());
        $this->assertSame('Second', $repository->valueById($id, 'notes.title'));

        $updated = $repository->update($id, ['title' => 'Updated']);
        $this->assertInstanceOf(NoteEntity::class, $updated);
        $this->assertSame('Updated', $updated->title());

        $this->assertTrue($repository->destroy($id));
        $this->assertNull($repository->findById($id));
    }

    #[Test]
    #[DataProvider('keys')]
    public function it_queries_ids_and_except_through_a_join(bool $byUid): void
    {
        $repository = $this->repository($byUid);
        $first = $this->create($repository, 'First', 'b');
        $second = $this->create($repository, 'Second', 'a');

        $byIds = $repository->queryEntities(new EntitiesQuery(ids: [(string) $second->id()]));
        $this->assertSame(['Second'], $this->titles($byIds->items()));

        $except = $repository->queryEntities(new EntitiesQuery(except: [(string) $first->id()]));
        $this->assertSame(['Second'], $this->titles($except->items()));
    }

    /**
     * @param  array<mixed>  $notes
     * @return list<string|null>
     */
    private function titles(array $notes): array
    {
        return array_values(array_map(fn ($note) => $note instanceof NoteEntity ? $note->title() : null, $notes));
    }
}
