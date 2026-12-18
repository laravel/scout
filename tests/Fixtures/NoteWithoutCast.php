<?php

namespace Laravel\Scout\Tests\Fixtures;

class NoteWithoutCast extends NoteWithSearchUsing
{
    protected $casts = [];
}
