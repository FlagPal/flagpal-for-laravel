<?php

namespace FlagPal\FlagPal\Listeners;

use FlagPal\FlagPal\Entries\ExperimentEntry;
use FlagPal\FlagPal\Events\ExperimentsEntered;
use FlagPal\FlagPal\Jobs\RecordMetricForEnteredFunnelJob;

/**
 * Records `flagpal.entry_metric` for every entered Experiment, against the
 * project it was entered in, with the scope's end-of-request features.
 *
 *   Event::listen(ExperimentsEntered::class, RecordEntryMetrics::class);
 *
 * Extend it and override shouldRecord() / features() to skip entries or
 * change what's sent.
 */
class RecordEntryMetrics
{
    public function handle(ExperimentsEntered $event): void
    {
        $metric = config('flagpal.entry_metric');

        if (! $metric) {
            return;
        }

        foreach ($event->entries as $entry) {
            if (! $this->shouldRecord($entry)) {
                continue;
            }

            RecordMetricForEnteredFunnelJob::dispatch($entry->entry, $metric, 1, $this->features($entry));
        }
    }

    protected function shouldRecord(ExperimentEntry $entry): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    protected function features(ExperimentEntry $entry): array
    {
        return $entry->features;
    }
}
