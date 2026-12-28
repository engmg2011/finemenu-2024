<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Business;
use App\Models\Item;
use App\Models\Items\Hotel\HotelRoom;
use App\Services\HotelBookingService;
use Illuminate\Http\Request;

class HotelRoomsController extends Controller
{
    public function __construct(private readonly HotelBookingService $hotelBookingService)
    {
    }

    /** The rooms of the branch that are free for the whole stay, with their prices. */
    public function available(Request $request, $businessId, $branchId)
    {
        [$from, $to, $business] = $this->stay($request, $businessId);
        $rooms = $this->branchRooms($businessId, $branchId)->with('locales', 'media', 'itemable', 'prices', 'holidays')
            ->orderBy('sort')->get()
            ->map(fn($item) => ['item' => $item->only(['id', 'locales', 'media', 'itemable']),
                'quote' => $this->hotelBookingService->quote($item, $from, $to, $business, $branchId)])
            ->filter(fn($room) => $room['quote']['available'])->values();
        return response()->json(['data' => $rooms]);
    }

    /** The price of each night and the free units of one room. */
    public function quote(Request $request, $businessId, $branchId, $itemId)
    {
        [$from, $to, $business] = $this->stay($request, $businessId);
        $item = $this->branchRooms($businessId, $branchId)->with('itemable')->findOrFail($itemId);
        return response()->json($this->hotelBookingService->quote($item, $from, $to, $business, $branchId));
    }

    private function stay(Request $request, $businessId): array
    {
        $request->validate(['from' => 'required|date', 'to' => 'required|date|after:from']);
        $business = Business::findOrFail($businessId);
        return [businessToUtcConverter($request->input('from'), $business),
            businessToUtcConverter($request->input('to'), $business), $business];
    }

    private function branchRooms($businessId, $branchId)
    {
        $branch = Branch::where('business_id', $businessId)->findOrFail($branchId);
        return Item::where(['itemable_type' => HotelRoom::class, 'hide' => false, 'disable_ordering' => false])
            ->whereRelation('category', 'menu_id', $branch->menu_id);
    }
}
