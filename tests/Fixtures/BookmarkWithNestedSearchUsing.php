<?php

namespace Laravel\Scout\Tests\Fixtures;

use Laravel\Scout\Attributes\SearchUsing;

#[SearchUsing(['label', 'chirp.bookmarks.label'])]
class BookmarkWithNestedSearchUsing extends BookmarkWithSearchUsing
{
    //
}
