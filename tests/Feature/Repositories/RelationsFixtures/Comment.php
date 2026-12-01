<?php

namespace Folklore\Tests\Feature\Repositories\RelationsFixtures;

use Folklore\Contracts\Entities\ToEntity;
use Folklore\Tests\Feature\Repositories\Fixtures\NoteWithUid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A comment on a note, whose `note_id` holds the note's key.
 *
 * @implements ToEntity<CommentEntity>
 */
class Comment extends Model implements ToEntity
{
    protected $table = 'comments';

    protected $fillable = ['note_id', 'body'];

    /**
     * @return BelongsTo<NoteWithUid, $this>
     */
    public function note(): BelongsTo
    {
        return $this->belongsTo(NoteWithUid::class, 'note_id');
    }

    public function toEntity(): CommentEntity
    {
        return new CommentEntity($this);
    }
}
