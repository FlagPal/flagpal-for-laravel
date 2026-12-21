<?php

namespace FlagPal\FlagPal\Events;

use FlagPal\FlagPal\EnteredFunnel;

/**
 * Dispatched by the Pennant driver every time FlagPal resolves features for
 * a scope, before they are saved to the scope and handed back to Pennant.
 *
 * Listeners may change $features (e.g. to store an app-specific feature
 * alongside the resolved ones). Whatever they leave in $features is what
 * gets saved to the scope and returned to Pennant for this request.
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
