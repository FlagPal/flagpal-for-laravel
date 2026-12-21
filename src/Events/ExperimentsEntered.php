<?php

namespace FlagPal\FlagPal\Events;

use FlagPal\FlagPal\Entries\ExperimentEntry;

/**
 * Dispatched once at the end of every request, queued job and console command
 * in which at least one scope entered an Experiment funnel.
 *
 * Register FlagPal\FlagPal\Listeners\RecordEntryMetrics to record the
 * configured `flagpal.entry_metric` for each entry, or your own listener.
 */
class ExperimentsEntered
{
    /**
     * @param  array<ExperimentEntry>  $entries
     */
    public function __construct(
        public readonly array $entries,
    ) {}
}
