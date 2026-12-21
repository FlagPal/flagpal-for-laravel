<?php

use FlagPal\FlagPal\Contracts\Pennant\StoresFlagPalFeatures;
use FlagPal\FlagPal\Entries\EnteredFunnelRecorder;
use FlagPal\FlagPal\Entries\ExperimentEntry;
use FlagPal\FlagPal\Events\ExperimentsEntered;
use FlagPal\FlagPal\Events\FeaturesResolved;
use FlagPal\FlagPal\Http\Middleware\RecordEnteredExperiments;
use FlagPal\FlagPal\Jobs\RecordMetricForEnteredFunnelJob;
use FlagPal\FlagPal\Listeners\RecordEntryMetrics;
use FlagPal\FlagPal\Pennant\StatelessFeatures;
use FlagPal\FlagPal\Repositories\FeatureRepository;
use FlagPal\FlagPal\Repositories\FunnelRepository;
use FlagPal\FlagPal\Resources\Feature as FlagPalFeature;
use FlagPal\FlagPal\Resources\Funnel;
use FlagPal\FlagPal\Resources\Metric;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Laravel\Pennant\Contracts\FeatureScopeSerializeable;
use Laravel\Pennant\Feature;
use Swis\JsonApi\Client\Collection;
use Swis\JsonApi\Client\Document;
use Swis\JsonApi\Client\ItemHydrator;
use Symfony\Component\HttpFoundation\Response;

class EntryTestScope implements FeatureScopeSerializeable, StoresFlagPalFeatures
{
    public function __construct(public string $key = 'guest', public array $stored = []) {}

    public function getFlagPalFeatures(): StatelessFeatures
    {
        return new StatelessFeatures($this->stored);
    }

    public function saveFlagPalFeatures(array $features): self
    {
        $this->stored = $features;

        return $this;
    }

    public function featureScopeSerialize(): string
    {
        return $this->key;
    }
}

function entryHydrate(string $class, array $attributes): object
{
    $id = $attributes['id'] ?? null;
    unset($attributes['id']);

    return app(ItemHydrator::class)->hydrate(new $class, $attributes, $id === null ? null : (string) $id);
}

function entryDocument(array $items): Document
{
    $document = new Document;
    $document->setData(new Collection($items));

    return $document;
}

function entryFunnel(string $id, array $sets, string $kind = 'experiment', array $rules = []): Funnel
{
    return entryHydrate(Funnel::class, [
        'id' => $id,
        'kind' => $kind,
        'active' => true,
        'percent' => 100,
        'rules' => $rules,
        'featureSets' => $sets,
        'metrics' => [['id' => "m-$id", Metric::NAME => 'experiment:started']],
    ]);
}

/**
 * Projects A (default) and B, Pennant stores `a` and `b`, entry recording on.
 */
function bootEntryRecording(array $funnelsByProject, bool $enabled = true): void
{
    config()->set('flagpal.default_project', 'A');
    config()->set('flagpal.projects', [
        'A' => ['name' => 'A', 'bearer_token' => 'token-A'],
        'B' => ['name' => 'B', 'bearer_token' => 'token-B'],
    ]);
    config()->set('flagpal.cache.driver', 'array');
    config()->set('flagpal.entry_metric', 'experiment:started');
    config()->set('pennant.stores.a', ['driver' => 'flagpal', 'project' => 'A']);
    config()->set('pennant.stores.b', ['driver' => 'flagpal', 'project' => 'B']);

    $projectByToken = ['Bearer token-A' => 'A', 'Bearer token-B' => 'B'];

    $funnels = test()->createStub(FunnelRepository::class);
    $funnels->method('all')->willReturnCallback(
        fn ($parameters, $headers) => entryDocument($funnelsByProject[$projectByToken[$headers['Authorization']]] ?? [])
    );

    $features = test()->createStub(FeatureRepository::class);
    $features->method('all')->willReturnCallback(fn ($parameters, $headers) => entryDocument(array_map(
        fn ($name) => entryHydrate(FlagPalFeature::class, ['name' => $name, 'kind' => 'string', 'rules' => []]),
        $projectByToken[$headers['Authorization']] === 'A'
            ? ['country', 'variant', 'running']
            : ['country', 'variant_b'],
    )));

    app()->instance(FunnelRepository::class, $funnels);
    app()->instance(FeatureRepository::class, $features);

    Queue::fake();

    if ($enabled) {
        Event::listen(ExperimentsEntered::class, RecordEntryMetrics::class);
    }
}

it('records nothing unless the app listens', function () {
    bootEntryRecording(['A' => [entryFunnel('f1', [['id' => 's1', 'features' => ['variant' => 'x']]])]], enabled: false);

    Feature::store('a')->for(new EntryTestScope)->value('variant');
    app()->terminate();

    Queue::assertNothingPushed();
});

it('records every entered experiment at the end of the request with the final feature values', function () {
    bootEntryRecording(['A' => [entryFunnel('f1', [['id' => 's1', 'features' => ['variant' => 'x']]])]]);
    $scope = new EntryTestScope;

    expect(Feature::store('a')->for($scope)->value('variant'))->toBe('x');

    // The app keeps changing features after the funnel was entered.
    Feature::store('a')->for($scope)->activate('country', 'LT');
    Feature::store('a')->for($scope)->activate('not_in_flagpal', 'dropped');

    Queue::assertNothingPushed();

    app()->terminate();

    Queue::assertPushed(RecordMetricForEnteredFunnelJob::class, 1);
    Queue::assertPushed(RecordMetricForEnteredFunnelJob::class, fn ($job) => $job->entry->funnel->getId() === 'f1'
        && $job->entry->set->getId() === 's1'
        && $job->entry->project === 'A'
        && $job->metric === 'experiment:started'
        && $job->features === ['variant' => 'x', 'country' => 'LT']);
});

it('does not record entered experiences', function () {
    bootEntryRecording(['A' => [entryFunnel('f1', [['id' => 's1', 'features' => ['variant' => 'x']]], kind: 'experience')]]);

    Feature::store('a')->for(new EntryTestScope)->value('variant');
    app()->terminate();

    Queue::assertNothingPushed();
});

it('records each project entry with that project and its own features', function () {
    bootEntryRecording([
        'A' => [entryFunnel('fa', [['id' => 'sa', 'features' => ['variant' => 'a']]])],
        'B' => [entryFunnel('fb', [['id' => 'sb', 'features' => ['variant_b' => 'b']]])],
    ]);
    $scope = new EntryTestScope;

    Feature::store('a')->for($scope)->value('variant');
    Feature::store('b')->for($scope)->value('variant_b');
    app()->terminate();

    Queue::assertPushed(RecordMetricForEnteredFunnelJob::class, 2);
    Queue::assertPushed(RecordMetricForEnteredFunnelJob::class, fn ($job) => $job->entry->project === 'A' && $job->features === ['variant' => 'a']);
    Queue::assertPushed(RecordMetricForEnteredFunnelJob::class, fn ($job) => $job->entry->project === 'B' && $job->features === ['variant_b' => 'b']);
});

it('records an entry per scope that entered the funnel', function () {
    bootEntryRecording(['A' => [entryFunnel('f1', [['id' => 's1', 'features' => ['variant' => 'x']]])]]);

    Feature::store('a')->for(new EntryTestScope('guest'))->value('variant');
    Feature::store('a')->for(new EntryTestScope('user:1'))->value('variant');
    app()->terminate();

    Queue::assertPushed(RecordMetricForEnteredFunnelJob::class, 2);
});

it('records a funnel entered again in a later request again', function () {
    bootEntryRecording(['A' => [entryFunnel('f1', [['id' => 's1', 'features' => ['variant' => 'x']]])]]);

    Feature::store('a')->for(new EntryTestScope)->value('variant');
    app()->terminate();

    Feature::flushCache();
    Feature::store('a')->for(new EntryTestScope)->value('variant');
    app(EnteredFunnelRecorder::class)->flush();

    Queue::assertPushed(RecordMetricForEnteredFunnelJob::class, 2);
});

it('does not record a funnel the scope did not enter again', function () {
    bootEntryRecording(['A' => [entryFunnel('f1', [['id' => 's1', 'features' => ['variant' => 'x']]], rules: [
        ['rule' => 'equal', 'feature' => 'variant', 'value' => null],
    ])]]);
    $scope = new EntryTestScope(stored: ['variant' => 'x']);

    Feature::store('a')->for($scope)->value('variant');
    app()->terminate();

    Queue::assertNothingPushed();
});

it('lets the app activate its own features through Pennant when funnels are entered', function () {
    bootEntryRecording(['A' => [entryFunnel('f1', [['id' => 's1', 'features' => ['variant' => 'x']]])]]);
    Event::listen(function (FeaturesResolved $event) {
        if ($event->entered) {
            Feature::store('a')->for($event->scope)->activate('running', $event->entered['f1']->set->getId());
        }
    });
    $scope = new EntryTestScope(stored: ['running' => 'old']);

    // all() caches every value the driver returns, so a stale return would win over the activation.
    Feature::store('a')->for($scope)->all();

    expect(Feature::store('a')->for($scope)->value('running'))->toBe('s1')
        ->and($scope->stored['running'])->toBe('s1');

    app()->terminate();

    Queue::assertPushed(RecordMetricForEnteredFunnelJob::class, fn ($job) => $job->features == ['variant' => 'x', 'running' => 's1']);
});

class SkipCountryEntries extends RecordEntryMetrics
{
    protected function shouldRecord(ExperimentEntry $entry): bool
    {
        return $entry->entry->funnel->getId() !== 'skip';
    }

    protected function features(ExperimentEntry $entry): array
    {
        return ['variant' => $entry->features['variant']];
    }
}

it('lets the app extend the listener to change the features sent or skip an entry', function () {
    bootEntryRecording([
        'A' => [
            entryFunnel('keep', [['id' => 's1', 'features' => ['variant' => 'x']]]),
            entryFunnel('skip', [['id' => 's2', 'features' => ['country' => 'LT']]]),
        ],
    ], enabled: false);
    Event::listen(ExperimentsEntered::class, SkipCountryEntries::class);

    Feature::store('a')->for(new EntryTestScope)->value('variant');
    app()->terminate();

    Queue::assertPushed(RecordMetricForEnteredFunnelJob::class, 1);
    Queue::assertPushed(RecordMetricForEnteredFunnelJob::class, fn ($job) => $job->entry->funnel->getId() === 'keep' && $job->features === ['variant' => 'x']);
});

it('dispatches one ExperimentsEntered event per unit of work, with experiments only', function () {
    bootEntryRecording([
        'A' => [
            entryFunnel('exp', [['id' => 's1', 'features' => ['variant' => 'x']]]),
            entryFunnel('xp', [['id' => 's2', 'features' => ['country' => 'LT']]], kind: 'experience'),
        ],
    ], enabled: false);
    $events = [];
    Event::listen(function (ExperimentsEntered $event) use (&$events) {
        $events[] = $event;
    });

    Feature::store('a')->for(new EntryTestScope('guest'))->value('variant');
    app()->terminate();

    expect($events)->toHaveCount(1)
        ->and($events[0]->entries)->toHaveCount(1)
        ->and($events[0]->entries[0]->entry->funnel->getId())->toBe('exp')
        ->and($events[0]->entries[0]->scope)->toBe('guest')
        ->and($events[0]->entries[0]->features)->toBe(['variant' => 'x', 'country' => 'LT']);
});

it('dispatches nothing when no experiment was entered', function () {
    bootEntryRecording(['A' => []], enabled: false);
    $dispatched = false;
    Event::listen(function (ExperimentsEntered $event) use (&$dispatched) {
        $dispatched = true;
    });

    Feature::store('a')->for(new EntryTestScope)->value('variant');
    app()->terminate();

    expect($dispatched)->toBeFalse();
});

it('lets the app discard what was entered so far', function () {
    bootEntryRecording(['A' => [entryFunnel('f1', [['id' => 's1', 'features' => ['variant' => 'x']]])]]);

    Feature::store('a')->for(new EntryTestScope)->value('variant');
    app(EnteredFunnelRecorder::class)->discard();
    app()->terminate();

    Queue::assertNothingPushed();
});

it('records after every queued job, but leaves sync jobs to their parent', function () {
    bootEntryRecording(['A' => [entryFunnel('f1', [['id' => 's1', 'features' => ['variant' => 'x']]])]]);

    Feature::store('a')->for(new EntryTestScope)->value('variant');
    event(new JobProcessed('sync', test()->createStub(Job::class)));

    Queue::assertNothingPushed();

    event(new JobProcessed('redis', test()->createStub(Job::class)));

    Queue::assertPushed(RecordMetricForEnteredFunnelJob::class, 1);
});

it('records after a failed queued job, but leaves failed sync jobs to their parent', function () {
    bootEntryRecording(['A' => [entryFunnel('f1', [['id' => 's1', 'features' => ['variant' => 'x']]])]]);

    Feature::store('a')->for(new EntryTestScope)->value('variant');
    event(new JobFailed('sync', test()->createStub(Job::class), new Exception('sync job failed')));

    Queue::assertNothingPushed();

    event(new JobFailed('redis', test()->createStub(Job::class), new Exception('redis job failed')));

    Queue::assertPushed(RecordMetricForEnteredFunnelJob::class, 1);
});

it('lists the collected entries before they are flushed', function () {
    bootEntryRecording(['A' => [entryFunnel('f1', [['id' => 's1', 'features' => ['variant' => 'x']]])]]);

    $scope = new EntryTestScope;
    Feature::store('a')->for($scope)->value('variant');

    $pending = app(EnteredFunnelRecorder::class)->pending();

    expect($pending)->toHaveCount(1)
        ->and($pending[0]['project'])->toBe('A')
        ->and($pending[0]['scope'])->toBe('guest')
        ->and($pending[0]['entry']->funnel->getId())->toBe('f1')
        ->and($pending[0]['entry']->set->getId())->toBe('s1');

    Queue::assertNothingPushed();
});

it('records nothing when no entry metric is configured', function () {
    bootEntryRecording(['A' => [entryFunnel('f1', [['id' => 's1', 'features' => ['variant' => 'x']]])]]);
    config()->set('flagpal.entry_metric', null);

    Feature::store('a')->for(new EntryTestScope)->value('variant');
    app()->terminate();

    Queue::assertNothingPushed();
});

it('leaves the deprecated middleware idle while the app listens to ExperimentsEntered', function () {
    bootEntryRecording(['A' => [entryFunnel('f1', [['id' => 's1', 'features' => ['variant' => 'x']]])]]);

    Feature::store('a')->for(new EntryTestScope)->value('variant');
    app(RecordEnteredExperiments::class)->terminate(Request::create('/'), new Response);

    Queue::assertNothingPushed();

    app()->terminate();

    Queue::assertPushed(RecordMetricForEnteredFunnelJob::class, 1);
});

it('does not attribute a guest entry to a scope resolved later that did not enter', function () {
    bootEntryRecording(['A' => [entryFunnel('f1', [['id' => 's1', 'features' => ['variant' => 'x']]], rules: [
        ['rule' => 'equal', 'feature' => 'variant', 'value' => null],
    ])]]);

    Feature::store('a')->for(new EntryTestScope('guest'))->value('variant');
    Feature::store('a')->for(new EntryTestScope('user:1', ['variant' => 'y']))->value('variant');
    app()->terminate();

    Queue::assertPushed(RecordMetricForEnteredFunnelJob::class, 1);
    Queue::assertPushed(RecordMetricForEnteredFunnelJob::class, fn ($job) => $job->features === ['variant' => 'x']);
});
