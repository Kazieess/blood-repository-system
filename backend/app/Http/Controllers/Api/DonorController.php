<?php

namespace App\Http\Controllers\Api;

use App\Actions\DonorWriter;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDonorRequest;
use App\Http\Requests\UpdateDonorRequest;
use App\Http\Resources\DonorResource;
use App\Models\Donor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class DonorController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection|JsonResponse
    {
        Gate::authorize('viewAny', Donor::class);
        $input = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'blood_type' => ['nullable', Rule::in(['O+', 'O-', 'A+', 'A-', 'B+', 'B-', 'AB+', 'AB-'])],
            'per_page' => ['nullable', 'integer', 'between:1,50'],
            'overview' => ['sometimes', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        $query = Donor::visibleTo($request->user());

        if (isset($input['q'])) {
            $term = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $input['q']);
            $query->where(function ($query) use ($term): void {
                $query->whereRaw("name LIKE ? ESCAPE '!'", ['%'.$term.'%'])
                    ->orWhereRaw("municipality LIKE ? ESCAPE '!'", ['%'.$term.'%'])
                    ->orWhere('id', $term);
            });
        }

        if (! empty($input['blood_type'])) {
            $query->where('blood_type', $input['blood_type']);
        }

        $query->orderByDesc('created_at')->orderBy('id');
        $completed = fn ($q) => $q->where('status', 'completed');
        if ($request->boolean('overview')) {
            $page = $query->select(['id', 'name', 'municipality', 'blood_type', 'record_status', 'created_at'])
                ->withCount(['donations as donation_count' => $completed])->paginate(5);

            return response()->json(['data' => $page->items(), 'meta' => ['total' => $page->total()]]);
        }

        $query->withCount(['donations as completed_donation_count' => $completed])
            ->with(['assignments' => fn ($q) => $q->select(['donor_id', 'user_id', 'active', 'clinical_permissions'])
                ->where('user_id', $request->user()->id)->where('active', true)]);

        return DonorResource::collection($query->paginate($input['per_page'] ?? 10)->withQueryString());
    }

    public function show(Request $request, string $donor): DonorResource
    {
        Gate::authorize('viewAny', Donor::class);
        $record = Donor::visibleTo($request->user())
            ->withCount(['donations as completed_donation_count' => fn ($query) => $query->where('status', 'completed')])
            ->with(['assignments' => fn ($query) => $query->where('user_id', $request->user()->id)->where('active', true)])
            ->findOrFail($donor);
        Gate::authorize('view', $record);

        return new DonorResource($record);
    }

    public function matchRegistration(Request $request): JsonResponse
    {
        Gate::authorize('create', Donor::class);
        Gate::authorize('viewAny', Donor::class);
        $fields = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'municipality' => ['required', 'string', 'min:2', 'max:100'],
        ]);
        $possibleMatch = Donor::visibleTo($request->user())
            ->whereRaw('LOWER(name) = LOWER(?)', [$fields['name']])
            ->whereRaw('LOWER(municipality) = LOWER(?)', [$fields['municipality']])
            ->exists();

        return response()->json(['possible_match' => $possibleMatch])->header('Cache-Control', 'no-store');
    }

    public function store(StoreDonorRequest $request, DonorWriter $writer): JsonResponse
    {
        Gate::authorize('create', Donor::class);
        [$donor, $created] = $writer->create($request->user(), $request->validated(), $request->header('Idempotency-Key'), $request->attributes->get('request_id'));

        return (new DonorResource($donor))->response()->setStatusCode($created ? 201 : 200);
    }

    public function update(UpdateDonorRequest $request, string $donor, DonorWriter $writer): DonorResource
    {
        $record = Donor::visibleTo($request->user())->findOrFail($donor);
        Gate::authorize('update', $record);

        return new DonorResource($writer->update($request->user(), $record, $request->validated(), $request->attributes->get('request_id')));
    }
}
