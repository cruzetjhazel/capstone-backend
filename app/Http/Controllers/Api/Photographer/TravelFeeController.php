<?php

namespace App\Http\Controllers\Api\Photographer;

use App\Http\Controllers\Controller;
use App\Models\PhotographerApplication;
use App\Models\PhotographerTravelFee;
use App\Support\TravelZone;
use App\Traits\ApiResponses;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TravelFeeController extends Controller
{
    use ApiResponses;

    public function index(Request $request)
    {
        return $this->success($this->payload($request->user()->id));
    }

    public function update(Request $request)
    {
        $userId = $request->user()->id;
        $data = $request->validate([
            'fees' => ['required', 'array'],
            'fees.*' => ['nullable', 'numeric', 'min:0', 'max:99999.99'],
        ]);

        $coverage = PhotographerApplication::where('user_id', $userId)->value('coverage_area');
        $allowed = TravelZone::forCoverage($coverage);

        foreach ($data['fees'] as $zone => $amount) {
            if (! in_array($zone, $allowed, true)) {
                throw ValidationException::withMessages(["fees.$zone" => ['This area is not part of your coverage.']]);
            }
            PhotographerTravelFee::updateOrCreate(
                ['user_id' => $userId, 'zone' => $zone],
                ['amount' => $amount ?? 0],
            );
        }

        return $this->success($this->payload($userId), 'Travel fees saved.');
    }

    private function payload(int $userId): array
    {
        $coverage = PhotographerApplication::where('user_id', $userId)->value('coverage_area');
        $saved = PhotographerTravelFee::where('user_id', $userId)->pluck('amount', 'zone');

        return collect(TravelZone::forCoverage($coverage))->map(fn ($zone) => [
            'zone' => $zone,
            'label' => TravelZone::LABELS[$zone],
            'amount' => (float) ($saved[$zone] ?? 0),
        ])->values()->all();
    }
}