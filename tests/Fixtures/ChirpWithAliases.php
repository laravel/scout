<?php

namespace Laravel\Scout\Tests\Fixtures;

use Laravel\Scout\Attributes\SearchUsing;

#[SearchUsing(['content', 'labels' => 'bookmarks.label'])]
class ChirpWithAliases extends ChirpWithSearchUsing
{
    //
}
