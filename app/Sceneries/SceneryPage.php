<?php

namespace App\Sceneries;

final readonly class SceneryPage
{
    /**
     * @param  list<SceneryItem>  $items
     */
    public function __construct(public array $items, public int $pages = 1) {}
}
