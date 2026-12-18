<?php

namespace Laravel\Scout\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Laravel\Scout\Attributes\SearchUsing;
use Laravel\Scout\Searchable;

#[SearchUsing(['content', 'bookmarks.label'])]
class ChirpWithSearchUsing extends Model
{
    use Searchable;

    protected $table = 'chirps';

    public function bookmarks(): HasMany
    {
        return $this->hasMany(BookmarkWithSearchUsing::class, 'chirp_id');
    }
}
