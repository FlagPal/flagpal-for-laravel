<?php

namespace FlagPal\FlagPal\Events;

use FlagPal\FlagPal\EnteredFunnel;

/**
 * Dispatched on every Pennant resolution, after the resolved features are
 * saved to the scope and before they are handed back to Pennant.
 *
 * Read-only. To store app features when funnels are entered, activate them
 * through Pennant as usual, e.g. Feature::for($event->scope)->activate(...).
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
        public readonly array $features,
        public readonly array $entered,
    ) {}
}
