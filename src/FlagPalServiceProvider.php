<?php

namespace FlagPal\FlagPal;

use FlagPal\FlagPal\Contracts\Resources\Resource;
use FlagPal\FlagPal\Entries\EnteredFunnelRecorder;
use FlagPal\FlagPal\Pennant\FlagPalDriver;
use FlagPal\FlagPal\Resources\Actor;
use FlagPal\FlagPal\Resources\Feature;
use FlagPal\FlagPal\Resources\FeatureSet;
use FlagPal\FlagPal\Resources\Funnel;
use FlagPal\FlagPal\Resources\Metric;
use FlagPal\FlagPal\Resources\MetricTimeSeries;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Swis\JsonApi\Client\Client;
use Swis\JsonApi\Client\DocumentClient;
use Swis\JsonApi\Client\Interfaces\ClientInterface;
use Swis\JsonApi\Client\Interfaces\DocumentClientInterface;
use Swis\JsonApi\Client\Interfaces\DocumentParserInterface;
use Swis\JsonApi\Client\Interfaces\ResponseParserInterface;
use Swis\JsonApi\Client\Interfaces\TypeMapperInterface;
use Swis\JsonApi\Client\Parsers\DocumentParser;
use Swis\JsonApi\Client\Parsers\ResponseParser;
use Swis\JsonApi\Client\TypeMapper;

class FlagPalServiceProvider extends PackageServiceProvider
{
    protected array $items = [
        Feature::class,
        Funnel::class,
        FeatureSet::class,
        Metric::class,
        MetricTimeSeries::class,
        Actor::class,
    ];

    public function configurePackage(Package $package): void
    {
        $package
            ->name('flagpal-for-laravel')
            ->hasConfigFile('flagpal');
    }

    public function packageRegistered()
    {
        $this->registerSharedTypeMapper();
        $this->registerParsers();
        $this->registerClients();

        $this->app->scoped(FlagPalProjectRegistry::class);
        $this->app->scoped(FlagPal::class);
        $this->app->scoped(EnteredFunnelRecorder::class);
    }

    protected function registerSharedTypeMapper()
    {
        $this->app->bind(TypeMapperInterface::class, TypeMapper::class);
        $this->app->singleton(TypeMapper::class);
    }

    protected function registerParsers()
    {
        $this->app->bind(DocumentParserInterface::class, DocumentParser::class);
        $this->app->bind(ResponseParserInterface::class, ResponseParser::class);
    }

    protected function registerClients(): void
    {
        $this->app->extend(
            ClientInterface::class,
            static function (ClientInterface $client) {
                $client->setBaseUri(rtrim(config('flagpal.base_url'), '/').'/');

                return $client;
            }
        );

        $this->app->bind(ClientInterface::class, Client::class);
        $this->app->bind(DocumentClientInterface::class, DocumentClient::class);
    }

    protected function registerPennantDriver(): void
    {
        \Laravel\Pennant\Feature::extend(FlagPalDriver::NAME, function (Application $app, array $config) {
            $project = $config['project'] ?? $app['config']['flagpal']['default_project'];

            return new FlagPalDriver($app->make(FlagPal::class)->asProject($project));
        });
    }

    /**
     * Register a `flagpal` Pennant store out of the box, so apps don't have
     * to hand-edit config/pennant.php just to use the default project.
     * An app that has already defined its own `flagpal` store (e.g. to use
     * a non-default project, or multiple projects) keeps full control.
     */
    protected function registerPennantStore(): void
    {
        if ($this->app['config']->get('pennant.stores.flagpal') === null) {
            $this->app['config']->set('pennant.stores.flagpal', [
                'driver' => FlagPalDriver::NAME,
            ]);
        }
    }

    public function packageBooted()
    {
        $mapper = $this->app->make(TypeMapperInterface::class);

        /** @var class-string<resource> $class */
        foreach ($this->items as $class) {
            $mapper->setMapping($class::TYPE, $class);
        }

        $this->registerPennantStore();
        $this->registerPennantDriver();
        $this->registerEntryRecording();
    }

    /**
     * Record entered Experiment funnels once the unit of work is done: after
     * the HTTP response is sent or the console command finishes (terminating),
     * and after every queued job. Sync jobs run inside their parent's unit of
     * work, so they're left for the parent to flush. Flushing only dispatches
     * ExperimentsEntered; nothing is recorded unless the app listens to it.
     */
    protected function registerEntryRecording(): void
    {
        $flush = fn () => $this->app->make(EnteredFunnelRecorder::class)->flush();

        $this->app->terminating($flush);

        $this->app['events']->listen(JobProcessed::class, function (JobProcessed $event) use ($flush) {
            if ($event->connectionName !== 'sync') {
                $flush();
            }
        });

        $this->app['events']->listen(JobFailed::class, function (JobFailed $event) use ($flush) {
            if ($event->connectionName !== 'sync') {
                $flush();
            }
        });
    }
}
