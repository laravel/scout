<?php

namespace Laravel\Scout\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Scout\Attributes\SearchUsing;
use Laravel\Scout\Searchable;

#[SearchUsing(['meta->title', 'chirp.content'])]
class NoteWithSearchUsing extends Model
{
    use Searchable;

    public $timestamps = false;

    protected $table = 'notes';

    protected $guarded = [];

    protected $casts = ['meta' => 'array'];

    public function chirp(): BelongsTo
    {
        return $this->belongsTo(ChirpWithSearchUsing::class, 'chirp_id');
    }
}
