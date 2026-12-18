<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class PruneReleaseZipsCommand extends Command
{
    protected $signature = 'kinetik:prune-release-zips {--keep=2 : Newest zips to keep} {--path= : Folder to prune (the app folder by default)}';

    protected $description = 'Delete old matriks-kinerja_*.zip release files the deploy leaves in the app folder (hosting disk quota).';

    public function handle(): int
    {
        $zips = glob(rtrim($this->option('path') ?: base_path(), '/').'/matriks-kinerja_*.zip') ?: [];
        sort($zips); // the name holds the timestamp, so name order is age order
        $old = array_slice($zips, 0, max(0, count($zips) - (int) $this->option('keep')));

        $freed = 0;
        foreach ($old as $zip) {
            $freed += (int) filesize($zip);
            unlink($zip);
        }
        $this->info('Deleted '.count($old).' release zips, '.round($freed / 1048576).' MB.');

        return self::SUCCESS;
    }
}
