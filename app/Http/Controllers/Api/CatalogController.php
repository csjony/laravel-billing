<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CouponResource;
use App\Http\Resources\EventResource;
use App\Models\Coupon;
use App\Models\SubscriptionEvent;
use Illuminate\Http\Request;

class CatalogController extends Controller
{
    public function coupons()
    {
        return CouponResource::collection(Coupon::orderBy('code')->get());
    }

    /** The history of every subscription, newest first. */
    public function events(Request $request)
    {
        $data = $request->validate(['type' => ['sometimes', 'nullable', 'string', 'max:40']]);
        $query = SubscriptionEvent::with('customer')->latest('occurred_at')->latest('id');
        if (! empty($data['type'])) {
            $query->where('type', $data['type']);
        }

        return EventResource::collection($query->paginate(40)->withQueryString());
    }
}
