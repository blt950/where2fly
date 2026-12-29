<?php

namespace App\Console\Commands;

use App\Models\Scenery;
use App\Sceneries\SceneryProviders;
use App\Sceneries\SceneryStore;
use Illuminate\Console\Command;

class CleanupScenerySource extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'cleanup:scenery-source {source : The provider\'s source, e.g. flightsim.to} {--force : Skip the confirmation}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete every scenery of a provider we stop using, since we can no longer tell when one is pulled. Run by hand';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        // Only a configured provider: a typo, or "manual", must not delete what people entered
        $source = $this->argument('source');
        $provider = collect(SceneryProviders::all())->first(fn ($provider) => $provider->source() === $source);
        if (! $provider) {
            $this->error("Unknown provider $source, expected one of: " . implode(', ', SceneryProviders::sources()));

            return Command::FAILURE;
        }
        if ($provider->enabled()) {
            $this->error("$source is still in use and would be fetched again. Clear its API key first");

            return Command::FAILURE;
        }

        (new SceneryStore($provider))->linkRows();

        // Scenery bundled with the simulator (-1) can't be pulled from a store
        $sceneries = Scenery::where('source', $source)->where('payware', '!=', -1);
        $count = $sceneries->count();
        $suggested = $sceneries->clone()->whereNotNull('suggested_by_user_id')->count();
        if (! $this->option('force') && ! $this->confirm("Delete $count sceneries from $source, $suggested of them suggested by users?")) {
            return Command::FAILURE;
        }

        $sceneries->delete();
        $this->info("Deleted $count sceneries");

        return Command::SUCCESS;
    }
}
