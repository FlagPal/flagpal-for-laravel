<?php

namespace FlagPal\FlagPal\Events;

use FlagPal\FlagPal\EnteredFunnel;

/**
 * Dispatched on every Pennant resolution, before the features are saved
 * to the scope and handed back to Pennant.
 *
 * Listeners may change $features (e.g. to store an app feature alongside
 * the resolved ones); whatever remains is what gets saved and returned.
 */
class FeaturesResolved
{
    /**
     * @param  array<string, mixed>  $features
     * @param  array<EnteredFunnel>  $entered  funnels entered by this resolution only
     */
    public function __construct(
        public readonly mixed $scope,
        public readonly string $project,
        public array $features,
        public readonly array $entered,
    ) {}
}
