<?php

namespace App\Console\Commands;

use App\Models\ObjectOfTheMonth;
use App\Services\ObjectsOfTheMonth\AstroforumFeed;
use App\Services\ObjectsOfTheMonth\ObjectsInText;
use Carbon\Carbon;
use Illuminate\Console\Command;

/**
 * Adds the objects of the month of Astroforum from before the feed was read
 * (2007–2024), from database/astroforum_objects_of_the_month.csv: per
 * thread its id, title and link on the forum, its months and the objects
 * (from the overview of Astroforum, names separated by ";").
 *
 * The threads are added confirmed, with the objects DeepskyLog knows; a
 * thread of which DeepskyLog knows none (an asteroid not added yet) is added
 * unconfirmed, so an administrator can add the object later on
 * /admin/objects-of-the-month. Threads already stored are left alone, so a
 * second run changes nothing.
 */
class ImportObjectsOfTheMonthArchive extends Command
{
    protected $signature = 'astroforum:import-archive
        {--apply : Store the threads}
        {--file= : Another CSV file in the same format}';

    protected $description = 'Add the older objects of the month of Astroforum';

    public function handle(ObjectsInText $finder): int
    {
        $file = (string) ($this->option('file') ?: database_path('astroforum_objects_of_the_month.csv'));
        if (! is_readable($file)) {
            $this->error('Cannot read '.$file);

            return self::FAILURE;
        }
        $apply = (bool) $this->option('apply');
        if (! $apply) {
            $this->info('Running in dry-run mode. Use --apply to store the threads.');
        }

        $handle = fopen($file, 'r');
        $header = fgetcsv($handle, escape: '\\');
        $threads = [];
        while (($line = fgetcsv($handle, escape: '\\')) !== false) {
            if ($line === [null]) {
                continue;
            }
            $thread = array_combine($header, $line);
            // The link is shown on the pages: only a thread of the forum
            if (! AstroforumFeed::isThreadUrl((string) $thread['url'])) {
                $this->warn('Skipped thread '.$thread['thread_id'].': not a link to a thread of the forum.');

                continue;
            }
            $threads[] = $thread;
        }
        fclose($handle);

        $known = ObjectOfTheMonth::whereIn('thread_id', array_column($threads, 'thread_id'))->pluck('thread_id')->flip();
        $names = [];
        foreach ($threads as $i => $thread) {
            $threads[$i]['names'] = array_values(array_filter(array_map('trim', explode(';', $thread['objects']))));
            array_push($names, ...$threads[$i]['names']);
        }
        $resolved = $finder->resolve(array_values(array_unique($names)));

        $rows = [];
        $added = 0;
        $unconfirmed = 0;
        foreach ($threads as $thread) {
            if ($known->has((int) $thread['thread_id'])) {
                continue;
            }
            $objects = [];
            $unresolved = [];
            foreach ($thread['names'] as $name) {
                $object = $resolved[$name] ?? null;
                if ($object === null) {
                    $unresolved[] = $name;
                } else {
                    $objects[ObjectOfTheMonth::key($object)] = $object;
                }
            }
            $objects = array_values($objects);
            $start = Carbon::createFromFormat('Y-m-d', $thread['from_month'].'-01')->startOfDay();
            $end = Carbon::createFromFormat('Y-m-d', $thread['until_month'].'-01')->endOfMonth()->startOfDay();

            $rows[] = [
                $thread['thread_id'],
                $start->format('Y-m').($start->isSameMonth($end) ? '' : ' – '.$end->format('Y-m')),
                $thread['title'],
                implode(', ', array_column($objects, 'name')),
                implode(', ', $unresolved),
            ];
            $added++;
            if ($objects === []) {
                $unconfirmed++;
            }
            if (! $apply) {
                continue;
            }
            ObjectOfTheMonth::create([
                'thread_id' => (int) $thread['thread_id'],
                'url' => $thread['url'],
                'title' => $thread['title'],
                'starts_on' => $start,
                'ends_on' => $end,
                'candidates' => array_map(fn (array $object) => $object + ['mentions' => 1, 'in_title' => true], $objects),
                'unresolved' => $unresolved,
                'objects' => $objects,
                'confirmed_at' => $objects === [] ? null : now(),
            ]);
        }

        if ($rows !== [] && $this->output->isVerbose()) {
            $this->table(['Thread', 'Months', 'Title', 'Objects', 'Not in DeepskyLog'], $rows);
        }
        $this->info(($apply ? 'Threads added: ' : 'Threads to add: ').$added.' ('.$unconfirmed.' without objects DeepskyLog knows, left unconfirmed)');
        $skipped = count($threads) - $added;
        if ($skipped > 0) {
            $this->line('Threads already stored: '.$skipped);
        }

        return self::SUCCESS;
    }
}
