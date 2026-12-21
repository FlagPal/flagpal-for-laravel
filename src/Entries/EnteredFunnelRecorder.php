<?php

namespace FlagPal\FlagPal\Entries;

use FlagPal\FlagPal\EnteredFunnel;
use FlagPal\FlagPal\Enums\FunnelKind;
use FlagPal\FlagPal\Events\ExperimentsEntered;
use FlagPal\FlagPal\FlagPal;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Collects the funnels entered during a unit of work (HTTP request, queued
 * job, console command) together with each scope's latest feature values,
 * and dispatches ExperimentsEntered for them once the work is done.
 *
 * Bound scoped, so it starts empty for every request and every queued job.
 */
class EnteredFunnelRecorder
{
    /** @var array<string, array{project: string, scope: string, entry: EnteredFunnel}> */
    private array $entries = [];

    /** @var array<string, array<string, mixed>> keyed by "{project}|{scope}" */
    private array $features = [];

    public function __construct(
        private readonly Container $container,
        private readonly Dispatcher $events,
    ) {}

    /**
     * @param  array<EnteredFunnel>  $entered
     * @param  array<string, mixed>  $features
     */
    public function resolved(string $project, string $scope, array $entered, array $features): void
    {
        foreach ($entered as $entry) {
            $this->entries["{$project}|{$scope}|{$entry->funnel->getId()}"] = [
                'project' => $project,
                'scope' => $scope,
                'entry' => $entry,
            ];
        }

        $this->features["{$project}|{$scope}"] = $features;
    }

    public function updated(string $project, string $scope, string $feature, mixed $value): void
    {
        $this->features["{$project}|{$scope}"][$feature] = $value;
    }

    public function deleted(string $project, string $scope, string $feature): void
    {
        unset($this->features["{$project}|{$scope}"][$feature]);
    }

    /**
     * @return array<array{project: string, scope: string, entry: EnteredFunnel}>
     */
    public function pending(): array
    {
        return array_values($this->entries);
    }

    /**
     * Forget everything collected so far without recording it.
     */
    public function discard(): void
    {
        $this->entries = [];
        $this->features = [];
    }

    /**
     * Dispatch ExperimentsEntered for every Experiment funnel entered so far,
     * with each scope's feature values as they are now, then start over.
     * Called by the SDK at the end of every request, queued job and console
     * command; call it yourself if your runtime has other boundaries.
     */
    public function flush(): void
    {
        $entries = $this->entries;
        $features = $this->features;
        $this->discard();

        $experiments = [];

        foreach ($entries as $pending) {
            $kind = $pending['entry']->funnel->kind;

            if (($kind instanceof FunnelKind ? $kind->value : $kind) !== FunnelKind::EXPERIMENT->value) {
                continue;
            }

            $experiments[] = new ExperimentEntry(
                $pending['entry'],
                $pending['scope'],
                $this->definedOnly($pending['project'], $features["{$pending['project']}|{$pending['scope']}"] ?? []),
            );
        }

        if ($experiments) {
            $this->events->dispatch(new ExperimentsEntered($experiments));
        }
    }

    /**
     * @param  array<string, mixed>  $features
     * @return array<string, mixed>
     */
    private function definedOnly(string $project, array $features): array
    {
        $defined = collect($this->container->make(FlagPal::class)->asProject($project)->definedFeatures())
            ->pluck('name')
            ->all();

        return array_intersect_key($features, array_flip($defined));
    }
}
