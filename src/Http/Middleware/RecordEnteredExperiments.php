<?php

declare(strict_types=1);

namespace FlagPal\FlagPal\Http\Middleware;

use Closure;
use FlagPal\FlagPal\Enums\FunnelKind;
use FlagPal\FlagPal\Events\ExperimentsEntered;
use FlagPal\FlagPal\FlagPalProjectRegistry;
use FlagPal\FlagPal\Jobs\RecordMetricForEnteredFunnelJob;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Symfony\Component\HttpFoundation\Response;

/**
 * Opt-in middleware that records the `flagpal.entry_metric` metric, once
 * per request, for every Experiment funnel a scope was resolved into —
 * across every FlagPal project touched during the request, whether via
 * Pennant or FlagPal::asProject() used directly.
 *
 * Runs in terminate(), after the response has already been sent, so it
 * adds no perceived latency. Register it explicitly where you want entry
 * tracking; it isn't added to the app's middleware stack automatically.
 *
 * @deprecated Listen to ExperimentsEntered with RecordEntryMetrics instead:
 *             it also covers queued jobs and console commands and sends each
 *             scope's features. This middleware does nothing while anything
 *             listens to ExperimentsEntered.
 */
class RecordEnteredExperiments
{
    public function __construct(
        private readonly FlagPalProjectRegistry $registry,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $metric = config('flagpal.entry_metric');

        // Apps listening to ExperimentsEntered record entries that way instead.
        if (! $metric || Event::hasListeners(ExperimentsEntered::class)) {
            return;
        }

        foreach ($this->registry->all() as $flagPal) {
            foreach ($flagPal->getEnteredFunnels() as $entry) {
                if ($entry->funnel->kind !== FunnelKind::EXPERIMENT->value) {
                    continue;
                }

                RecordMetricForEnteredFunnelJob::dispatch($entry, $metric, 1);
            }
        }
    }
}
