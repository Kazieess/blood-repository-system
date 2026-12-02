<?php

namespace App\Console\Commands;

use App\Actions\ReleaseForecast;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;

class GenerateReleaseForecast extends Command implements Isolatable
{
    protected $signature = 'forecast:releases';

    protected $description = 'Evaluate and save the advisory seven-day recorded blood-unit release forecast';

    public function handle(ReleaseForecast $forecast): int
    {
        $result = $forecast->generate();
        if ($result['status'] !== 'ready') {
            $this->warn($result['message']);

            return self::FAILURE;
        }

        $this->info('Release forecast saved. Selected method: '.$result['evaluation']['selected_method']);

        return self::SUCCESS;
    }
}
