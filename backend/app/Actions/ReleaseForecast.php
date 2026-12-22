<?php

namespace App\Actions;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class ReleaseForecast
{
    public const VERSION = 'weekday-ridge-v1';

    private const ZONE = 'Asia/Manila';

    private const HORIZON = 7;

    private const MIN_DAYS = 84;

    private const MAX_DAYS = 365;

    private const BASELINE_DAYS = 28;

    private const RIDGE_WEIGHT = 4;

    private function dailyReleases(array $scope, CarbonImmutable $start, CarbonImmutable $end): array
    {
        $counts = [];
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $counts[$day->toDateString()] = 0;
        }

        $events = DB::table('inventory_events as events')
            ->join('blood_units as units', 'units.id', '=', 'events.blood_unit_id')
            ->where('events.action', 'release')
            ->where('units.blood_type', $scope['blood_type'])
            ->where('units.component', $scope['component'])
            ->where('units.location', $scope['location'])
            ->where('events.created_at', '>=', $start->utc()->toDateTimeString())
            ->where('events.created_at', '<', $end->addDay()->utc()->toDateTimeString())
            ->select('events.created_at', 'units.component', 'units.location')
            ->cursor();

        foreach ($events as $event) {
            // Match scope labels exactly even when the database collation is case insensitive.
            if ($event->component !== $scope['component'] || $event->location !== $scope['location']) {
                continue;
            }
            $date = CarbonImmutable::parse($event->created_at, 'UTC')->setTimezone(self::ZONE)->toDateString();
            $counts[$date]++;
        }

        return $counts;
    }

    public function generate(): array
    {
        $coverage = $this->coverage();
        if ($coverage === null) {
            return $this->missing();
        }
        [$scope, $start, $end] = $coverage;
        $today = CarbonImmutable::today(self::ZONE);
        if ($end->lt($today->subDay())) {
            return $this->state('stale', 'Verify recording coverage through the most recent completed Philippine day.');
        }

        $counts = $this->dailyReleases($scope, $start, $end);
        if (count(array_filter($counts)) < 7) {
            $this->save([
                'status' => 'insufficient_data',
                'scope' => $scope,
                'coverage_start' => $start->toDateString(),
                'cutoff_date' => $end->toDateString(),
            ]);

            return $this->missing();
        }

        $history = [];
        foreach ($counts as $date => $units) {
            $history[] = ['date' => $date, 'units' => $units];
        }

        $evaluation = $this->evaluate($history);
        $forecast = $this->predict($history, $today, $evaluation['selected_method']);
        $artifact = [
            'status' => 'ready',
            'scope' => $scope,
            'generated_at' => now()->toISOString(),
            'coverage_start' => $start->toDateString(),
            'cutoff_date' => $end->toDateString(),
            'model' => ['name' => 'Weekday ridge regression', 'version' => self::VERSION],
            'evaluation' => $evaluation,
            'history' => array_slice($history, -28),
            'forecast' => $forecast,
        ];
        $this->save($artifact);

        return $artifact;
    }

    public function current(): array
    {
        $coverage = $this->coverage();
        if ($coverage === null) {
            return $this->missing();
        }
        [$scope, $start, $end] = $coverage;
        $today = CarbonImmutable::today(self::ZONE);
        if ($end->lt($today->subDay())) {
            return $this->state('stale', 'Update the verified coverage and regenerate the forecast.');
        }

        $path = $this->path();
        if (! File::isFile($path)) {
            return $this->state('unavailable', 'No forecast has been generated for the configured coverage.');
        }
        try {
            if (File::size($path) > 32768) {
                return $this->state('unavailable', 'The saved forecast could not be verified.');
            }
            $artifact = json_decode(File::get($path), true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException|FileNotFoundException) {
            return $this->state('unavailable', 'The saved forecast could not be read.');
        }
        if (is_array($artifact) && ($artifact['status'] ?? null) === 'insufficient_data'
            && ($artifact['scope'] ?? null) === $scope
            && ($artifact['coverage_start'] ?? null) === $start->toDateString()
            && ($artifact['cutoff_date'] ?? null) === $end->toDateString()) {
            return $this->missing();
        }
        $data = $this->validatedArtifact($artifact);
        if ($data === null) {
            return $this->state('unavailable', 'The saved forecast could not be verified.');
        }
        if ($data['scope'] != $scope || $data['coverage_start'] !== $start->toDateString() || $data['cutoff_date'] !== $end->toDateString()
            || $data['evaluation']['validation_from'] !== $end->subDays(20)->toDateString()
            || $data['evaluation']['validation_to'] !== $end->toDateString()) {
            return $this->state('stale', 'The saved forecast does not match the current verified coverage.');
        }
        foreach ($data['history'] as $index => $row) {
            if (! is_int($row['units']) || $row['date'] !== $end->subDays(27 - $index)->toDateString()) {
                return $this->state('unavailable', 'The saved release history could not be verified.');
            }
        }
        $metrics = $data['evaluation'];
        $selected = $metrics['selected_method'];
        if (! is_numeric($metrics['model_mae']) || ! is_numeric($metrics['baseline_mae'])
            || ($selected === 'ridge' && $metrics['model_mae'] > $metrics['baseline_mae'])
            || ($selected === 'baseline' && $metrics['baseline_mae'] > $metrics['model_mae'])) {
            return $this->state('unavailable', 'The forecast comparison could not be verified.');
        }
        foreach (array_values($data['forecast']) as $index => $row) {
            if (! is_int($row['units']) && ! is_float($row['units'])) {
                return $this->state('unavailable', 'The saved forecast could not be verified.');
            }
            if ($row['date'] !== $today->addDays($index)->toDateString()) {
                return $this->state('stale', 'Regenerate the forecast for the current seven-day period.');
            }
        }

        return $data;
    }

    private function coverage(): ?array
    {
        $scope = [
            'blood_type' => config('forecast.blood_type'),
            'component' => config('forecast.component'),
            'location' => config('forecast.location'),
        ];
        $inputs = [
            ...$scope,
            'from' => config('forecast.complete_from'),
            'through' => config('forecast.complete_through'),
        ];
        $validator = Validator::make($inputs, [
            'blood_type' => ['required', Rule::in(['O+', 'O-', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-'])],
            'component' => ['required', 'string', 'min:2', 'max:80'],
            'location' => ['required', 'string', 'min:2', 'max:100'],
            'from' => ['required', 'date_format:Y-m-d'],
            'through' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        if ($validator->fails()) {
            return null;
        }
        $start = CarbonImmutable::parse($inputs['from'], self::ZONE);
        $end = CarbonImmutable::parse($inputs['through'], self::ZONE);
        $days = $start->diffInDays($end) + 1;
        if ($days < self::MIN_DAYS || $days > self::MAX_DAYS || $end->gte(CarbonImmutable::today(self::ZONE))) {
            return null;
        }

        return [$scope, $start, $end];
    }

    private function evaluate(array $history): array
    {
        $end = count($history);
        $start = $end - 3 * self::HORIZON;
        $errors = ['ridge' => 0.0, 'baseline' => 0.0];
        for ($origin = $start; $origin < $end; $origin += self::HORIZON) {
            $training = array_slice($history, 0, $origin);
            $firstDay = CarbonImmutable::parse($history[$origin]['date'], self::ZONE);
            foreach (array_keys($errors) as $method) {
                foreach ($this->predict($training, $firstDay, $method) as $offset => $row) {
                    $errors[$method] += abs($row['units'] - $history[$origin + $offset]['units']);
                }
            }
        }

        return [
            'model_mae' => round($errors['ridge'] / 21, 4),
            'baseline_mae' => round($errors['baseline'] / 21, 4),
            'validation_from' => $history[$start]['date'],
            'validation_to' => $history[$end - 1]['date'],
            'selected_method' => $errors['ridge'] < $errors['baseline'] ? 'ridge' : 'baseline',
        ];
    }

    private function predict(array $training, CarbonImmutable $firstDay, string $method): array
    {
        $recent = array_column(array_slice($training, -self::BASELINE_DAYS), 'units');
        $mean = array_sum($recent) / count($recent);
        $weekdayCounts = array_fill(0, 7, 0);
        $weekdayTotals = array_fill(0, 7, 0);
        if ($method === 'ridge') {
            foreach ($training as $row) {
                $weekday = CarbonImmutable::parse($row['date'], self::ZONE)->dayOfWeek;
                $weekdayCounts[$weekday]++;
                $weekdayTotals[$weekday] += $row['units'];
            }
        }

        // Fit a weekday coefficient to squared error with L2 shrinkage toward the recent mean.
        $predictions = [];
        for ($offset = 0; $offset < self::HORIZON; $offset++) {
            $day = $firstDay->addDays($offset);
            $weekday = $day->dayOfWeek;
            $units = $method === 'baseline'
                ? $mean
                : ($weekdayTotals[$weekday] + self::RIDGE_WEIGHT * $mean) / ($weekdayCounts[$weekday] + self::RIDGE_WEIGHT);
            $predictions[] = ['date' => $day->toDateString(), 'units' => round(max(0, $units), 2)];
        }

        return $predictions;
    }

    private function validatedArtifact(mixed $artifact): ?array
    {
        if (! is_array($artifact)) {
            return null;
        }
        $rules = [
            'status' => 'required|in:ready',
            'scope' => 'required|array:blood_type,component,location',
            'scope.blood_type' => 'required|string|max:3',
            'scope.component' => 'required|string|max:80',
            'scope.location' => 'required|string|max:100',
            'generated_at' => 'required|date',
            'coverage_start' => 'required|date_format:Y-m-d',
            'cutoff_date' => 'required|date_format:Y-m-d',
            'model' => 'required|array:name,version',
            'model.name' => 'required|in:Weekday ridge regression',
            'model.version' => ['required', Rule::in([self::VERSION])],
            'evaluation' => 'required|array:model_mae,baseline_mae,validation_from,validation_to,selected_method',
            'evaluation.model_mae' => 'required|numeric|min:0|max:1000000000',
            'evaluation.baseline_mae' => 'required|numeric|min:0|max:1000000000',
            'evaluation.validation_from' => 'required|date_format:Y-m-d',
            'evaluation.validation_to' => 'required|date_format:Y-m-d',
            'evaluation.selected_method' => 'required|in:ridge,baseline',
            'history' => 'required|array|list|size:28',
            'history.*' => 'required|array:date,units',
            'history.*.date' => 'required|date_format:Y-m-d',
            'history.*.units' => 'required|integer|min:0',
            'forecast' => 'required|array|list|size:7',
            'forecast.*' => 'required|array:date,units',
            'forecast.*.date' => 'required|date_format:Y-m-d',
            'forecast.*.units' => 'required|numeric|min:0|max:1000000000',
        ];
        $validator = Validator::make($artifact, $rules);

        return $validator->fails() ? null : $validator->validated();
    }

    private function save(array $artifact): void
    {
        $path = $this->path();
        File::ensureDirectoryExists(dirname($path));
        File::replace($path, json_encode($artifact, JSON_THROW_ON_ERROR), 0600);
    }

    private function path(): string
    {
        return storage_path('app/private/forecasts/releases.json');
    }

    private function missing(): array
    {
        $scope = array_intersect_key(config('forecast'), array_flip(['blood_type', 'component', 'location']));
        if (count(array_filter($scope, fn ($value) => is_string($value) && filled($value))) !== 3) {
            return $this->state('insufficient_data', 'Configure a blood type, component and storage location before reviewing recorded releases.');
        }

        $end = CarbonImmutable::today(self::ZONE)->subDay();
        $start = $end->subDays(self::MAX_DAYS - 1);
        $counts = $this->dailyReleases($scope, $start, $end);
        $state = $this->state('insufficient_data', 'Verify 84 to 365 consecutive completed Philippine days with releases on at least seven distinct days.');

        return [...$state, 'scope' => $scope, 'activity' => [
            'from' => $start->toDateString(), 'through' => $end->toDateString(),
            'units' => array_sum($counts), 'release_days' => count(array_filter($counts)),
            'last_seven_days' => array_sum(array_slice($counts, -7)),
        ]];
    }

    private function state(string $status, string $message): array
    {
        return ['status' => $status, 'message' => $message];
    }
}
