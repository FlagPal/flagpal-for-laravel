<?php

namespace FlagPal\FlagPal\Pennant;

use Exception;
use FlagPal\FlagPal\Contracts\Pennant\StoresFlagPalFeatures;
use FlagPal\FlagPal\Entries\EnteredFunnelRecorder;
use FlagPal\FlagPal\Events\FeaturesResolved;
use FlagPal\FlagPal\FlagPal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Laravel\Pennant\Contracts\DefinesFeaturesExternally;
use Laravel\Pennant\Contracts\Driver;
use Laravel\Pennant\Feature;

// todo features are cached in Pennant by serialized scope. We need to clear it every time before resolving features (maybe?)
class FlagPalDriver implements DefinesFeaturesExternally, Driver
{
    public const NAME = 'flagpal';

    public function __construct(
        public readonly FlagPal $flagPal,
    ) {}

    public function getEnteredFunnels(): array
    {
        return $this->flagPal->getEnteredFunnels();
    }

    public function define(string $feature, callable $resolver): void
    {
        throw new Exception('FlagPal can only define features externally.');
    }

    public function defined(): array
    {
        return $this->definedFeaturesForScope([]);
    }

    public function getAll(array $features): array
    {
        $defined = $this->defined();

        $scopesByKey = [];

        foreach ($features as $scopes) {
            foreach ($scopes as $scope) {
                $scopesByKey[Feature::serializeScope($scope)] ??= $scope;
            }
        }

        $resolvedByKey = Collection::make($scopesByKey)
            ->map(fn ($scope) => $this->resolveFeaturesForScope($scope, $defined))
            ->all();

        return Collection::make($features)
            ->map(fn ($scopes, $feature) => Collection::make($scopes)
                ->map(fn ($scope) => in_array($feature, $defined)
                    ? $resolvedByKey[Feature::serializeScope($scope)][$feature] ?? null
                    : false)
                ->all())
            ->all();
    }

    public function get(string $feature, mixed $scope): mixed
    {
        $defined = $this->defined();
        if (! in_array($feature, $defined)) {
            return false;
        }

        $features = $this->resolveFeaturesForScope($scope, $defined);

        return $features[$feature] ?? null;
    }

    private function resolveFeaturesForScope(mixed $scope, array $defined): array
    {
        $features = [];

        if ($scope instanceof StatelessFeatures) {
            $features = $scope->features;
        }

        if ($scope instanceof StoresFlagPalFeatures) {
            $features = $scope->getFlagPalFeatures()->features;
        }

        // todo map values by type here?
        $features = array_intersect_key($features, array_flip($defined));

        $features = $this->flagPal->resolveFeatures($features);
        $project = $this->flagPal->getProject();

        if ($scope instanceof StoresFlagPalFeatures) {
            $scope->saveFlagPalFeatures($features);
        }

        $entered = $this->flagPal->getLastEnteredFunnels();
        $scopeKey = Feature::serializeScope($scope);
        $this->recorder()->resolved($project, $scopeKey, $entered, $features);

        Event::dispatch(new FeaturesResolved($scope, $project, $features, $entered));

        // Listeners may activate features through Pennant, which lands in set() and the
        // recorder. Return the scope's state after them, or Pennant would cache the
        // pre-listener values over the ones they just set.
        $features = array_intersect_key($this->recorder()->features($project, $scopeKey), array_flip($defined));

        return $features;
    }

    /**
     * Resolved on every call rather than held: the driver outlives a single
     * request or queued job, the scoped recorder does not.
     */
    private function recorder(): EnteredFunnelRecorder
    {
        return app(EnteredFunnelRecorder::class);
    }

    public function set(string $feature, mixed $scope, mixed $value): void
    {
        if ($scope instanceof StoresFlagPalFeatures) {
            $currentFeatures = $scope->getFlagPalFeatures()->features;
            $scope->saveFlagPalFeatures(array_merge($currentFeatures, [$feature => $value]));
        }

        $this->recorder()->updated($this->flagPal->getProject(), Feature::serializeScope($scope), $feature, $value);
    }

    public function setForAllScopes(string $feature, mixed $value): void
    {
        throw new Exception('You can set a feature for all scopes by creating an Experience in FlagPal');
    }

    public function delete(string $feature, mixed $scope): void
    {
        if ($scope instanceof StoresFlagPalFeatures) {
            $features = $scope->getFlagPalFeatures()->features;
            unset($features[$feature]);
            $scope->saveFlagPalFeatures($features);
        }

        $this->recorder()->deleted($this->flagPal->getProject(), Feature::serializeScope($scope), $feature);
    }

    public function purge(?array $features): void
    {
        throw new Exception('You can not purge FlagPal features! Remove them from FlagPal instead.');
    }

    public function definedFeaturesForScope(mixed $scope): array
    {
        return collect($this->flagPal->definedFeatures())->pluck('name')->toArray();
    }
}
