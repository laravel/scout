<?php

namespace Laravel\Scout\Tests\Fixtures;

use Laravel\Scout\Attributes\SearchUsing;

#[SearchUsing(['label', 'chirp' => 'chirp.content'])]
class BookmarkWithAliases extends BookmarkWithSearchUsing
{
    //
}
