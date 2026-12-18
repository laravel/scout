<?php

namespace Laravel\Scout\Attributes;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
class SearchUsing
{
    /**
     * Create a new attribute instance.
     *
     * @param  array<int|string, string>  $fields
     */
    public function __construct(public array $fields)
    {
        //
    }
}
