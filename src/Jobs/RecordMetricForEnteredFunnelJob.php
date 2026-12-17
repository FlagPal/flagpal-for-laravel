<?php

namespace FlagPal\FlagPal\Jobs;

use FlagPal\FlagPal\EnteredFunnel;
use FlagPal\FlagPal\FlagPal;
use FlagPal\FlagPal\Resources\Metric;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class RecordMetricForEnteredFunnelJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(
        public readonly EnteredFunnel $entry,
        public readonly string $metric,
        public readonly int $value,
        public readonly array $features = [],
        public readonly ?\DateTimeInterface $dateTime = null,
    ) {}

    public function handle(FlagPal $flagPal): void
    {
        /** @var Metric|null $metric */
        $metric = $this->entry->funnel->metrics->firstWhere(Metric::NAME, $this->metric);
        if (! $metric) {
            return;
        }

        // Record against the project the funnel was entered in, not the container's default.
        if ($this->entry->project !== null) {
            $flagPal = $flagPal->asProject($this->entry->project);
        }

        $success = $flagPal->recordMetric($metric, $this->entry->set, $this->value, $this->features, $this->dateTime);

        if (! $success) {
            $this->fail('FlagPal failed to record a metric');
        }
    }
}
