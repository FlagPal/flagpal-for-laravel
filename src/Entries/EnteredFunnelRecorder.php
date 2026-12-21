<?php

namespace FlagPal\FlagPal\Entries;

use FlagPal\FlagPal\EnteredFunnel;
use FlagPal\FlagPal\Enums\FunnelKind;
use FlagPal\FlagPal\Events\ExperimentsEntered;
use FlagPal\FlagPal\FlagPal;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Holds the funnels entered during a unit of work (request, job, command)
 * with each scope's latest features, and dispatches ExperimentsEntered
 * when flushed.
 *
 * Bound scoped, so it starts empty for every request and queued job.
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

    /**
     * The scope's latest known feature values in the given project.
     *
     * @return array<string, mixed>
     */
    public function features(string $project, string $scope): array
    {
        return $this->features["{$project}|{$scope}"] ?? [];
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

    public function discard(): void
    {
        $this->entries = [];
        $this->features = [];
    }

    /**
     * Dispatch ExperimentsEntered for the Experiments entered so far, with
     * each scope's current features, then clear. The SDK calls this at the
     * end of every request, job and command; call it at your own boundaries too.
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
