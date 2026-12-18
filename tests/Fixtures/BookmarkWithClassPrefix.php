<?php

namespace Laravel\Scout\Tests\Fixtures;

use Laravel\Scout\Attributes\SearchUsing;
use Laravel\Scout\Attributes\SearchUsingPrefix;

#[SearchUsing(['label', 'chirp.content'])]
#[SearchUsingPrefix(['label', 'chirp.content'])]
class BookmarkWithClassPrefix extends BookmarkWithSearchUsing
{
    //
}
