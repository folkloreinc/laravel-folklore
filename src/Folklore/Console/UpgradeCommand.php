<?php

namespace Folklore\Console;

use Folklore\Pages\InvalidBlockSchema;
use Folklore\Upgrade\ConfigChange;
use Folklore\Upgrade\Finding;
use Folklore\Upgrade\IsolatedLoader;
use Folklore\Upgrade\JsonSchemaConversion;
use Folklore\Upgrade\JsonSchemaConverter;
use Folklore\Upgrade\MediaPivotRows;
use Folklore\Upgrade\Severity;
use Folklore\Upgrade\SharedBlocks;
use Folklore\Upgrade\Site;
use Folklore\Upgrade\Upgrade;
use Folklore\Upgrade\UpgradeCheck;
use Folklore\Upgrade\UpgradePlan;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * Upgrades a site from 1.1 (docs/upgrade.md). `--check` reports what the site uses that
 * changes in 2.0, without writing anything. Without it, the command sets the site's
 * modules and media reference key in `config/site.php`, and replaces the rows of
 * `medias_pivot` that 1.x wrote without a handle for JSON data with rows under the
 * `json` handle, and converts the blocks of `blocks` into the JSON of the models that hold
 * them; `--dry-run` says what it would do, and `--data-only` leaves `config/site.php`, for
 * the databases of the site's environments. `--schemas` converts the 1.x JSON
 * declarations of the site's models to `jsonDataSchema()`, instead.
 *
 * @internal
 */
final class UpgradeCommand extends Command
{
    use ConfirmableTrait;

    /**
     * How many locations of a finding the report lists; `--json` lists them all.
     */
    public const LOCATIONS = 10;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'folklore:upgrade
        {--check : Report what changes in 2.0, without writing anything}
        {--dry-run : Say what the upgrade would change, without writing anything}
        {--data-only : Upgrade the data only (medias_pivot and blocks), without writing config/site.php}
        {--schemas : Convert the 1.x JSON declarations of the models to jsonDataSchema(), instead of the upgrade}
        {--force : Upgrade in production without asking}
        {--copy-shared-blocks : Convert the blocks referenced more than once, copying them into each record}
        {--path=* : A directory or file of the site to read, from its base path; by default app, config, routes, resources/views and bootstrap}
        {--model=* : A model whose JSON data to read, besides those of the paths}
        {--limit=1000 : How many rows of each model to read; 0 reads them all}
        {--json : Print the report as JSON}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Upgrade a site from laravel-folklore 1.1: its config/site.php and medias_pivot; --check reports what changes';

    public function handle(UpgradeCheck $upgradeCheck, Upgrade $upgrade, Repository $config, ConnectionResolverInterface $db): int
    {
        if ($this->option('data-only') && ($this->option('check') || $this->option('schemas'))) {
            $this->components->error('--data-only upgrades the data: it can\'t be combined with '.($this->option('check') ? '--check' : '--schemas').'.');

            return self::FAILURE;
        }

        $site = $this->site($config, $db);

        if ($this->option('schemas') && ! $this->option('check')) {
            return $this->schemas(new JsonSchemaConverter, $site);
        }

        if (! $this->option('check')) {
            return $this->upgrade($upgrade, $site);
        }

        $report = $upgradeCheck->run($site);
        $findings = array_merge(...array_values($report));

        if ($this->option('json')) {
            $this->line((string) json_encode(
                array_map(fn (array $findings) => array_map(fn (Finding $finding) => $finding->toArray(), $findings), $report),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ));
        } else {
            $this->print($report);
        }

        return count(array_filter($findings, fn (Finding $finding) => $finding->severity->blocks())) > 0 ? self::FAILURE : self::SUCCESS;
    }

    protected function upgrade(Upgrade $upgrade, Site $site): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $dataOnly = (bool) $this->option('data-only');
        try {
            $plan = $upgrade->plan($site, ! $dataOnly);
        } catch (InvalidBlockSchema $e) {
            // The blocks of the model would be left out: nothing is written
            $this->components->error('Nothing was upgraded: '.$e->getMessage());

            return self::FAILURE;
        }
        $this->printPlan($plan, $dryRun, $dataOnly);

        if ($dryRun || $plan->isEmpty()) {
            $this->newLine();
            $this->line($plan->isEmpty() ? '<options=bold>Nothing to change.</>' : '<options=bold>Dry run: nothing was written.</> Run `folklore:upgrade'.($dataOnly ? ' --data-only' : '').'` to apply it.');

            return self::SUCCESS;
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $this->newLine();
        if (count($plan->config) > 0) {
            try {
                $path = $upgrade->writeConfig($site, $plan->config);
            } catch (RuntimeException $e) {
                $this->components->error('config/site.php was not written: '.$e->getMessage());

                return self::FAILURE;
            }
            $this->components->info('Wrote '.count($plan->config).' values in '.$site->relative($path).'.');
        }

        $removed = 0;
        foreach ($plan->mediaPivotRows as $rows) {
            if ($rows->count > 0) {
                $removed += $upgrade->removeMediaPivotRows($site, $rows);
            }
        }
        if ($removed > 0) {
            $this->components->info("Removed {$removed} rows of `medias_pivot` without a handle, whose media are synced under the `json` handle.");
        }
        $status = self::SUCCESS;
        if (! is_null($plan->blocks) && ! $plan->blocks->isEmpty()) {
            try {
                $converted = $upgrade->convertBlocks($site, true, (bool) $this->option('copy-shared-blocks'));
            } catch (SharedBlocks $e) {
                $this->components->error('The blocks were not converted: '.$e->getMessage());
                $converted = null;
                $status = self::FAILURE;
            }
            foreach ($converted->models ?? [] as $model) {
                if (! is_null($converted) && $model->records === 0 && $model->relations > 0) {
                    $this->components->info("Synced the relations of {$model->relations} records of `{$model->model}`.");
                }
                if (! is_null($converted) && $model->records > 0) {
                    $this->components->info(sprintf(
                        'Converted the data of %d %s of `%s`: %d blocks put into their record%s.',
                        $model->records,
                        $converted->model === $model->model && $converted->pages > 0 ? 'pages' : 'records',
                        $model->model,
                        $model->blocks(),
                        $model->parents > 0 ? ", {$model->parents} parents as `page://`" : '',
                    ));
                }
            }
        }
        if (count($plan->config) > 0 && $this->laravel->configurationIsCached()) {
            $this->components->warn('The configuration is cached: run `php artisan config:cache` again for config/site.php to apply.');
        }

        return $status;
    }

    /**
     * Converts the 1.x JSON declarations of the site's models to `jsonDataSchema()`, and
     * comments those it leaves with why.
     */
    protected function schemas(JsonSchemaConverter $converter, Site $site): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $conversions = array_values(array_filter($converter->conversions($site), fn (JsonSchemaConversion $conversion) => $conversion->changes()));

        $this->newLine();
        $this->line('<options=bold>JSON declarations</>');
        if (count($conversions) === 0) {
            $this->line('  Nothing to convert.');

            return self::SUCCESS;
        }
        foreach ($conversions as $conversion) {
            if ($conversion->empty) {
                $this->line(sprintf('  %s the empty declarations of <fg=green>%s</> (%s)', $dryRun ? 'Would remove' : 'Removes', $conversion->model, $conversion->location()));
            } elseif ($conversion->converts()) {
                $this->line(sprintf('  %s <fg=green>%s</> to `jsonDataSchema()` (%s)', $dryRun ? 'Would convert' : 'Converts', $conversion->model, $conversion->location()));
                foreach ($conversion->todos as $todo) {
                    $this->line('    <fg=yellow>TODO(folklore-3)</> '.$todo);
                }
            } else {
                $this->line(sprintf('  %s <fg=yellow>%s</> (%s): %s.', $dryRun ? 'Would leave' : 'Leaves', $conversion->model, $conversion->location(), implode('; ', $conversion->blockers)));
            }
        }

        if ($dryRun) {
            $this->newLine();
            $this->line('<options=bold>Dry run: nothing was written.</> Run `folklore:upgrade --schemas` to apply it.');

            return self::SUCCESS;
        }

        if (! $this->confirmToProceed()) {
            return self::FAILURE;
        }

        $this->newLine();
        foreach ($conversions as $conversion) {
            try {
                $converter->write($conversion);
            } catch (RuntimeException $e) {
                $this->components->error($e->getMessage());

                return self::FAILURE;
            }
        }
        $converted = count(array_filter($conversions, fn (JsonSchemaConversion $conversion) => $conversion->converts()));
        $this->components->info("Converted {$converted} models; wrote why in the ".(count($conversions) - $converted).' others. Read the schemas, then run the site\'s tests.');

        return self::SUCCESS;
    }

    protected function printPlan(UpgradePlan $plan, bool $dryRun, bool $dataOnly = false): void
    {
        $this->newLine();
        $this->line('<options=bold>config/site.php</>');
        if ($dataOnly) {
            $this->line('  Left as it is (--data-only).');
        } elseif (count($plan->config) === 0) {
            $this->line('  Nothing to set.');
        }
        foreach ($plan->config as $change) {
            $this->line(sprintf('  %s <fg=green>%s</> → %s', $dryRun ? 'Would set' : 'Sets', $change->key, $this->export($change)));
            $this->line('    '.$change->reason);
            $this->locations($change->locations);
        }

        $this->newLine();
        $this->line('<options=bold>medias_pivot</>');
        $rows = array_filter($plan->mediaPivotRows, fn (MediaPivotRows $rows) => $rows->count > 0);
        if (count($rows) === 0) {
            $this->line('  No rows without a handle to remove.');
        }
        foreach ($rows as $found) {
            $this->line(sprintf(
                '  %s %d rows without a handle of %d rows of `%s` (%s), which 1.x wrote for the media of their JSON data, after syncing these media under the `json` handle.',
                $dryRun ? 'Would remove' : 'Removes',
                $found->count,
                $found->models,
                $found->model,
                $found->morphClass,
            ));
        }

        if (! is_null($plan->blocks)) {
            $this->newLine();
            $this->line('<options=bold>Blocks</>');
            $blocks = $plan->blocks;
            if ($blocks->isEmpty()) {
                $this->line('  No blocks or parents to convert.');
            }
            foreach ($blocks->models as $model) {
                if ($model->relations > 0) {
                    $this->line(sprintf(
                        '  %s the relations of %d records of `%s`: the media of their blocks, under the `json` handle.',
                        $dryRun ? 'Would sync' : 'Syncs',
                        $model->relations,
                        $model->model,
                    ));
                }
                if ($model->skipped > 0) {
                    $this->line("  Leaves {$model->skipped} records of `{$model->model}` as they are: a block they reference has data that can't be read.");
                }
                if ($model->records === 0) {
                    $this->line("  Nothing to convert in `{$model->model}`.");

                    continue;
                }
                $this->line(sprintf(
                    '  %s the data of %d %s of `%s`: %d blocks of `blocks` put into their record, at every level%s.',
                    $dryRun ? 'Would convert' : 'Converts',
                    $model->records,
                    $blocks->model === $model->model && $blocks->pages > 0 ? 'pages' : 'records',
                    $model->model,
                    $model->blocks(),
                    $model->parents > 0 ? ", and {$model->parents} `parent://` references as `page://`" : '',
                ));
                foreach ($model->paths as $path => $counts) {
                    $this->line(sprintf('    %s: %d blocks, %d missing', $path, $counts['blocks'], $counts['missing']).($counts['circular'] > 0 ? ", {$counts['circular']} to a parent" : ''));
                }
            }
            if ($blocks->missing > 0) {
                $this->line("  {$blocks->missing} `blocks://` references to blocks that don't exist are left out.");
            }
            if ($blocks->circular > 0) {
                $this->line("  {$blocks->circular} `blocks://` references of blocks to one of their own parents are left out.");
            }
            foreach ($blocks->leftByOwner as $type => $count) {
                $this->line("  {$count} rows of `blocks_pivot` of `{$type}` stay.");
            }
        }

        if (count($plan->notes) > 0) {
            $this->newLine();
            $this->line('<options=bold>Left to do</>');
            foreach ($plan->notes as $finding) {
                $this->line('  '.$this->tag($finding->severity).' '.$finding->message);
                if (! is_null($finding->fix)) {
                    $this->line('    → '.$finding->fix);
                }
                $this->locations($finding->locations);
            }
        }
    }

    protected function export(ConfigChange $change): string
    {
        return is_bool($change->value) ? ($change->value ? 'true' : 'false') : "'{$change->value}'";
    }

    /**
     * @param  list<string>  $locations
     */
    protected function locations(array $locations): void
    {
        foreach (array_slice($locations, 0, self::LOCATIONS) as $location) {
            $this->line("    <fg=gray>{$location}</>");
        }
        if (count($locations) > self::LOCATIONS) {
            $this->line('    <fg=gray>and '.(count($locations) - self::LOCATIONS).' more (--check --json lists them all)</>');
        }
    }

    protected function site(Repository $config, ConnectionResolverInterface $db): Site
    {
        $paths = $this->stringList('path');
        $loader = new IsolatedLoader;
        $models = [];
        foreach ($this->stringList('model') as $model) {
            $error = $loader->error($model);
            if (! is_null($error)) {
                $this->components->warn("[{$model}] doesn't load, and is skipped: {$error}");
            } elseif (! is_subclass_of($model, Model::class)) {
                $this->components->warn("[{$model}] is not an Eloquent model, and is skipped.");
            } else {
                $models[] = $model;
            }
        }

        return new Site(
            $this->laravel->basePath(),
            $config,
            $db,
            count($paths) > 0 ? $paths : Site::PATHS,
            $models,
            max(0, (int) $this->option('limit')),
            $loader,
        );
    }

    /**
     * @param  array<string, list<Finding>>  $report
     */
    protected function print(array $report): void
    {
        $counts = array_fill_keys(array_map(fn (Severity $severity) => $severity->value, Severity::cases()), 0);
        foreach ($report as $title => $findings) {
            $this->newLine();
            $this->line("<options=bold>{$title}</>");
            if (count($findings) === 0) {
                $this->line('  Nothing found.');
            }
            foreach ($findings as $finding) {
                $counts[$finding->severity->value]++;
                $this->line('  '.$this->tag($finding->severity).' '.$finding->message);
                if (! is_null($finding->fix)) {
                    $this->line('    → '.$finding->fix);
                }
                $this->locations($finding->locations);
            }
        }

        $this->newLine();
        $this->line(sprintf(
            '<options=bold>%d breaking, %d to do, %d deprecated.</> See docs/upgrade.md of folklore/laravel-folklore.',
            $counts[Severity::Breaking->value],
            $counts[Severity::Todo->value],
            $counts[Severity::Deprecated->value],
        ));
    }

    protected function tag(Severity $severity): string
    {
        return match ($severity) {
            Severity::Breaking => '<fg=red;options=bold>BREAKING</>',
            Severity::Todo => '<fg=yellow;options=bold>TO DO</>',
            Severity::Deprecated => '<fg=cyan>DEPRECATED</>',
            Severity::Info => '<fg=gray>INFO</>',
        };
    }

    /**
     * @return list<string>
     */
    protected function stringList(string $option): array
    {
        $value = $this->option($option);

        return array_values(array_filter(is_array($value) ? $value : [], fn (mixed $item) => is_string($item) && $item !== ''));
    }
}
