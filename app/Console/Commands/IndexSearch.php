<?php

namespace App\Console\Commands;

use App\Services\Search\SearchIndex;
use Illuminate\Console\Command;

class IndexSearch extends Command
{
    protected $signature = 'cms:search-index';

    protected $description = 'Rebuild the public site search index from live content';

    public function handle(SearchIndex $index): int
    {
        $count = $index->rebuild();

        $this->info("Indexed {$count} pages, posts and entries.");

        return self::SUCCESS;
    }
}
