<?php

namespace FlagPal\FlagPal\Entries;

use FlagPal\FlagPal\EnteredFunnel;

/**
 * An Experiment funnel a scope entered, with that scope's feature values at
 * the end of the request, job or command (limited to the project's defined features).
 */
class ExperimentEntry
{
    /**
     * @param  array<string, mixed>  $features
     */
    public function __construct(
        public readonly EnteredFunnel $entry,
        public readonly string $scope,
        public readonly array $features,
    ) {}
}
