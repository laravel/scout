<?php

namespace Laravel\Scout\Tests\Fixtures;

use Laravel\Scout\Attributes\SearchUsing;

#[SearchUsing(['title' => 'meta->title'])]
class NoteWithAliases extends NoteWithSearchUsing
{
    //
}
