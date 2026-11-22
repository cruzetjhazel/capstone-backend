<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PhotographerTravelFee;
use App\Models\User;
use App\Support\TravelZone;
use App\Traits\ApiResponses;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class PublicPhotographerTravelFeeController extends Controller
{
    use ApiResponses;

    public function show(Request $request, User $user)
    {
        if (! $user->isPhotographer() || ! $user->isApprovedPhotographer()) {
            throw new NotFoundHttpException('Photographer not found.');
        }

        $data = $request->validate([
            'location_type' => ['required', 'string'],
            'province_id' => ['nullable', 'integer'],
            'city_municipality_id' => ['nullable', 'integer'],
        ]);

        $zone = TravelZone::resolve($data['location_type'], $data['province_id'] ?? null, $data['city_municipality_id'] ?? null);
        $fee = $zone ? (float) PhotographerTravelFee::where('user_id', $user->id)->where('zone', $zone)->value('amount') : 0.0;

        return $this->success([
            'zone' => $zone,
            'label' => $zone ? TravelZone::LABELS[$zone] : null,
            'fee' => $fee,
        ]);
    }
}