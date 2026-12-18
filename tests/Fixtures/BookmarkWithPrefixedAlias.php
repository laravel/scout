<?php

namespace Laravel\Scout\Tests\Fixtures;

use Laravel\Scout\Attributes\SearchUsing;
use Laravel\Scout\Attributes\SearchUsingPrefix;

#[SearchUsing(['label', 'chirp' => 'chirp.content'])]
#[SearchUsingPrefix(['chirp'])]
class BookmarkWithPrefixedAlias extends BookmarkWithSearchUsing
{
    //
}
