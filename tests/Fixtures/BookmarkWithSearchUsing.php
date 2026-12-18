<?php

namespace Laravel\Scout\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Scout\Attributes\SearchUsing;
use Laravel\Scout\Searchable;

#[SearchUsing(['label', 'chirp.content'])]
class BookmarkWithSearchUsing extends Model
{
    use Searchable;

    protected $table = 'bookmarks';

    public function chirp(): BelongsTo
    {
        return $this->belongsTo(ChirpWithSearchUsing::class, 'chirp_id');
    }
}
