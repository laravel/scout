<?php

namespace Laravel\Scout\Tests\Fixtures;

use Illuminate\Database\Eloquent\Relations\HasOne;
use Laravel\Scout\Attributes\SearchUsing;

#[SearchUsing(['label', 'note.meta->author->name'])]
class BookmarkWithRelatedJson extends BookmarkWithSearchUsing
{
    public function note(): HasOne
    {
        return $this->hasOne(NoteWithSearchUsing::class, 'chirp_id', 'chirp_id');
    }
}
