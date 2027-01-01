<?php

namespace App\Services;

use App\Constants\ConfigurationConstants;
use App\Constants\DiscountTypes;
use App\Constants\PaymentConstants;
use App\Constants\PriceDayTypes;
use App\Events\UpdateReservation;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Coupon;
use App\Models\Invoice;
use App\Models\Item;
use App\Models\Items\Hotel\HotelRoom;
use App\Models\Items\Hotel\HotelService;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Reservation;
use App\Repository\InvoiceRepositoryInterface;
use Carbon\Carbon;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Prices and availability of hotel rooms. The shared code calls it when the business is a hotel;
 * items of a hotel that aren't rooms (services, restaurant meals, products) keep the normal pricing,
 * and can be ordered alone or together with a room.
 *
 * A stay is a list of nights in the business timezone: the checkout day is neither charged nor occupied.
 */
class HotelBookingService
{
    private const MAX_NIGHTS = 365;

    /** Thursday and Friday nights (0 = Sunday); a business can change it, e.g. "5,6" */
    private const DEFAULT_WEEKEND_NIGHTS = '4,5';

    /** Marks the invoices added when the dates of a paid booking change */
    public const DATES_CHANGED = 'Booking dates changed';

    /**
     * Sets the prices of the rooms in a new order; prices sent by the client are ignored.
     * Must be the first query of the order's transaction, see lockRooms().
     */
    public function priceOrderLines(array &$orderLines, Business $business): void
    {
        $rooms = $this->lockRooms(array_column($orderLines, 'item_id'));
        $services = $this->lockServices(array_column($orderLines, 'item_id'));
        foreach ($orderLines as $orderLine) {
            if (!$services->get($orderLine['item_id'] ?? null)?->hasBookingLimit()) continue;
            if (empty($orderLine['reservation']['from']))
                abort(422, "Please choose the time of the service");
            if (($orderLine['count'] ?? 1) > 1)
                abort(422, "Please add each booking of this service on its own line");
        }

        $isRoom = fn($line) => $rooms->has($line['item_id'] ?? null);

        $roomLines = array_filter($orderLines, $isRoom);
        if (!count($roomLines)) return;
        // An order's invoice pays for one reservation, a second room would stay unpaid
        if (count($roomLines) > 1)
            abort(422, "Please book each room in a separate order");

        // The invoice is linked to the reservation of the first line
        usort($orderLines, fn($a, $b) => $isRoom($b) <=> $isRoom($a));

        $line = &$orderLines[0];
        $nights = $this->newNights($line['reservation']['from'] ?? null, $line['reservation']['to'] ?? null, $business);
        $prices = $this->nightlyPrices(Item::find($line['item_id']), $nights, $business);
        if (!$this->isPriced($prices))
            abort(422, "This room has no price for the selected dates");

        unset($line['price_id'], $line['holiday_id']);
        $line['count'] = 1;
        $line['subtotal_price'] = $line['total_price'] = $this->total($prices);
    }

    /**
     * Saves a reservation after checking the room is free, one booking of a room at a time.
     * When the dates of an ordered room change, its order and invoices follow.
     *
     * @param Closure $save receives the checked data and saves it
     * @param Reservation|null $current the reservation being updated
     */
    public function book(array $data, Business $business, $branchId, Closure $save, Reservation $current = null)
    {
        return DB::transaction(function () use ($data, $business, $branchId, $save, $current) {
            $itemId = $data['reservable_id'] ?? $current?->reservable_id;
            $room = $this->lockRooms([$itemId])->first();
            if (!$room) {
                $service = $this->lockServices([$itemId])->first();
                return $save($service ? $this->bookServiceTime($service, $data, $business, $branchId, $current) : $data);
            }

            $unit = $this->unitNumber($data['unit'] ?? null) ?? $current?->unit;
            if ($unit) $data['unit'] = $unit;

            $status = $data['status'] ?? $current?->status;
            if ($status === PaymentConstants::RESERVATION_CANCELED) {
                if ($current && isset($data['data'])) $data['data']['nights'] = $current->data['nights'] ?? [];
                return $save($data);
            }

            $nights = $this->nights($data['from'] ?? $current?->from, $data['to'] ?? $current?->to, $business);
            $freeUnits = $this->freeUnits($room, $nights, $business, $branchId, $current?->id);
            $data['unit'] = $unit ?? $freeUnits[0] ?? null;
            if (!in_array($data['unit'], $freeUnits, true))
                abort(400, "Not available, please choose different dates or try again later");

            // Keep the price of each night with the reservation, later price changes don't affect it
            $booked = $current ? $this->bookedNights($current, $business) : [];
            $datesChanged = array_column($booked, 'date') !== $nights;
            $prices = $datesChanged ? $this->nightlyPrices(Item::find($itemId), $nights, $business) : $booked;
            if ($datesChanged && $current?->reservable_id == $itemId) {
                $agreed = array_column($booked, null, 'date');
                $prices = array_map(fn($night) => isset($agreed[$night['date']]['price'])
                    ? $agreed[$night['date']] : $night, $prices);
            }

            $cached = $data['data'] ?? $current?->data;
            if ($cached) $data['data'] = ['nights' => $prices] + $cached;

            // Bookings made in the dashboard have no order, staff set their invoices themselves
            if (!$datesChanged || !$current?->order_line_id) return $save($data);
            if (!$this->isPriced($prices))
                abort(422, "This room has no price for the selected dates");

            // Locked before saving, so an invoice can't be paid while its amount changes
            $credits = fn() => Invoice::where(['order_id' => $current->order_id, 'type' => PaymentConstants::INVOICE_CREDIT])
                ->where('status', '!=', PaymentConstants::INVOICE_CANCELED)->orderBy('id')->lockForUpdate()->pluck('amount', 'id')->all();
            $creditsBefore = $credits();
            $reservation = $save($data);
            $difference = $this->repriceOrder($reservation, $this->total($booked), $this->total($prices));
            // Amounts changed by staff in the same request are kept
            if ($creditsBefore && $credits() === $creditsBefore)
                $this->adjustInvoices($reservation, $difference);
            return $reservation;
        });
    }

    /** Checks a limited service has a place at the requested time, which ends after its duration. */
    private function bookServiceTime(HotelService $service, array $data, Business $business, $branchId, ?Reservation $current): array
    {
        if (!$service->hasBookingLimit() || ($data['status'] ?? $current?->status) === PaymentConstants::RESERVATION_CANCELED)
            return $data;

        $from = $data['from'] ?? $current?->from;
        if (!$from)
            abort(422, "Please choose the time of the service");
        $from = Carbon::parse($from, 'UTC');

        // A booking that already has its place keeps it, e.g. when staff change its notes or mark it paid
        $hasPlace = $current && $current->status !== PaymentConstants::RESERVATION_CANCELED
            && $current->reservable_id == $service->item_id && $from->eq(Carbon::parse($current->from, 'UTC'));
        if ($hasPlace) return $data;

        if (!$this->isServiceFree($service, $from, $business, $branchId, $current?->id))
            abort(400, "Not available, please choose different dates or try again later");
        return ['to' => $from->copy()->addMinutes($service->duration)->format('Y-m-d H:i:s')] + $data;
    }

    /** Whether one more booking fits at every moment between the start and the end of the service. */
    private function isServiceFree(HotelService $service, Carbon $from, Business $business, $branchId, $ignoredId = null): bool
    {
        $startsBefore = fn(Carbon $time) => $time->copy()->subMinutes($service->duration);
        $starts = Reservation::where(['reservable_id' => $service->item_id, 'business_id' => $business->id, 'branch_id' => $branchId])
            ->where('status', '!=', PaymentConstants::RESERVATION_CANCELED)
            ->where('from', '>', $startsBefore($from))
            ->where('from', '<', $from->copy()->addMinutes($service->duration))
            ->when($ignoredId, fn($query) => $query->where('id', '!=', $ignoredId))
            ->pluck('from')->map(fn($start) => Carbon::parse($start, 'UTC'));

        // The number of running bookings only grows when one starts
        $busiest = $starts->filter(fn($start) => $start->gte($from))->push($from)
            ->max(fn($moment) => $starts->filter(fn($start) => $start->lte($moment) && $start->gt($startsBefore($moment)))->count());
        return $busiest < $service->max_bookings;
    }

    /**
     * Whether an item of the branch can be booked from / to (business timezone). Rooms follow the rules of
     * a stay, limited services need a free place, everything else can always be booked.
     */
    public function isFree(array $data, Business $business, $branchId): bool
    {
        $branch = Branch::where('business_id', $business->id)->findOrFail($branchId);
        $item = Item::with('itemable')->where(['hide' => false, 'disable_ordering' => false])
            ->whereRelation('category', 'menu_id', $branch->menu_id)->findOrFail($data['reservable_id'] ?? null);
        $from = businessToUtcConverter($data['from'], $business);

        if ($item->itemable instanceof HotelRoom) {
            $quote = $this->quote($item, $from, businessToUtcConverter($data['to'], $business), $business, $branchId);
            $unit = $this->unitNumber($data['unit'] ?? null);
            return $quote['available'] && (!$unit || in_array($unit, $quote['free_units'], true));
        }
        if ($item->itemable instanceof HotelService && $item->itemable->hasBookingLimit())
            return $this->isServiceFree($item->itemable, $from, $business, $branchId);
        return true;
    }

    /** The nights saved with the reservation, with the prices agreed for them. */
    private function bookedNights(Reservation $reservation, Business $business): array
    {
        return ($reservation->data['nights'] ?? []) ?: $this->nightlyPrices($reservation->reservable,
            $this->nights($reservation->from, $reservation->to, $business), $business);
    }

    /** Applies a new room price to the order line and the order, returns how much the order total changed. */
    private function repriceOrder(Reservation $reservation, float $oldRent, float $newRent): float
    {
        $line = OrderLine::findOrFail($reservation->order_line_id);
        $order = Order::with('orderLines', 'discounts')->findOrFail($reservation->order_id);
        $before = $this->orderAmounts($order);

        $afterDiscount = fn($rent) => $rent - collect($line->data['discounts'] ?? [])->sum(fn($discount) =>
            $discount['type'] === DiscountTypes::VALUE ? $discount['amount'] : $rent * $discount['amount'] / 100);
        $prices = [
            'subtotal_price' => round($line->subtotal_price + $newRent - $oldRent, 3),
            'total_price' => round($line->total_price + $afterDiscount($newRent) - $afterDiscount($oldRent), 3),
        ];
        $line->update($prices + ['data' => $prices + ($line->data ?? [])]);

        $after = $this->orderAmounts($order->load('orderLines'));
        $difference = round($after['total'] - $before['total'], 3);
        $order->update([
            'subtotal_price' => round($order->subtotal_price + $newRent - $oldRent, 3),
            'total_price' => max(0, round($order->total_price + $difference, 3)),
            'discount_amount' => round($order->discount_amount + $after['coupon'] - $before['coupon'], 3),
            'coupon_data' => $order->coupon_data ? ['discount_amount' => $after['coupon']] + $order->coupon_data : null,
        ]);
        return $difference;
    }

    /** Same rules as a new order: the coupon applies to the rent after discounts, without insurance. */
    private function orderAmounts(Order $order): array
    {
        $total = $order->orderLines->sum('total_price') - $order->discounts->sum('amount');
        $insurance = $order->orderLines->sum(fn($line) => $line->data['item']['itemable']['insurance'] ?? 0);
        $coupon = $order->coupon_data ? (new Coupon)->forceFill([
            'discount_type' => $order->coupon_data['discount_type'],
            'discount_value' => $order->coupon_data['discount_value'],
        ])->calculateDiscount(max(0, $total - $insurance)) : 0;
        return ['coupon' => $coupon, 'total' => max(0, round($total - $coupon, 3))];
    }

    /**
     * Unpaid invoices get the new amount. Paid ones are never changed: a new unpaid invoice is added for
     * the extra nights, or a pending refund for the removed ones. The insurance isn't affected.
     */
    private function adjustInvoices(Reservation $reservation, float $difference): void
    {
        if (!$difference) return;
        $repository = app(InvoiceRepositoryInterface::class);
        $invoices = Invoice::where('order_id', $reservation->order_id)
            ->where('status', '!=', PaymentConstants::INVOICE_CANCELED)->orderByDesc('id')->get();
        $open = $invoices->where('status', PaymentConstants::INVOICE_PENDING);
        $due = $open->where('type', PaymentConstants::INVOICE_CREDIT);
        $refunds = $open->where('type', PaymentConstants::INVOICE_DEBIT)->where('description', self::DATES_CHANGED);
        $isExtra = $difference > 0;

        // First take it off what is still open the other way
        $left = abs($difference);
        foreach ($isExtra ? $refunds : $due as $invoice) {
            $cut = min($left, $invoice->amount);
            $left = round($left - $cut, 3);
            $amount = round($invoice->amount - $cut, 3);
            $repository->update($invoice->id, ['amount' => $amount]
                + (!$amount && $invoice->description === self::DATES_CHANGED ? ['status' => PaymentConstants::INVOICE_CANCELED] : []));
            if (!$left) return;
        }

        if ($invoice = ($isExtra ? $due : $refunds)->first()) {
            $repository->update($invoice->id, ['amount' => round($invoice->amount + $left, 3)]);
            return;
        }
        $repository->create([
            'type' => $isExtra ? PaymentConstants::INVOICE_CREDIT : PaymentConstants::INVOICE_DEBIT,
            'amount' => $left,
            'status' => PaymentConstants::INVOICE_PENDING,
            'payment_type' => $invoices->firstWhere('type', PaymentConstants::INVOICE_CREDIT)->payment_type,
            'description' => self::DATES_CHANGED,
            'order_id' => $reservation->order_id,
            'order_line_id' => $reservation->order_line_id,
            'reservation_id' => $reservation->id,
            'invoice_for_id' => $reservation->reserved_for_id,
        ]);
    }

    /** Whether staff must be told about the order itself: a reservation sends its own alert, meals and products don't. */
    public function hasItemsWithoutReservation(array $orderLines): bool
    {
        return collect($orderLines)->contains(fn($line) => !isset($line['reservation']));
    }

    /**
     * The order's invoice is linked to one reservation only, so once it is paid the others
     * (e.g. a cleaning visit booked with the room) are completed too, or they'd be canceled as unpaid.
     */
    public function completeReservations(int $orderId): void
    {
        $reservations = Reservation::where('order_id', $orderId)
            ->where('status', PaymentConstants::RESERVATION_PENDING)->get();
        foreach ($reservations as $reservation) {
            $reservation->update(['status' => PaymentConstants::RESERVATION_COMPLETED]);
            event(new UpdateReservation($reservation->id));
        }
    }

    /** What a stay costs and which units are free, before booking. */
    public function quote(Item $item, $from, $to, Business $business, $branchId): array
    {
        $nights = $this->newNights($from, $to, $business);
        $prices = $this->nightlyPrices($item, $nights, $business);
        $freeUnits = $this->freeUnits($item->itemable, $nights, $business, $branchId);
        $isPriced = $this->isPriced($prices);
        $insurance = $item->itemable->insurance ?? 0;
        $total = $isPriced ? $this->total($prices) : null;

        return [
            'item_id' => $item->id,
            'available' => $isPriced && count($freeUnits) > 0,
            'free_units' => $freeUnits,
            'nights' => $prices,
            'nights_total' => $total,
            'insurance' => $insurance,
            'total' => $isPriced ? round($total + $insurance, 3) : null,
        ];
    }

    /**
     * Locks the rooms until the transaction ends, so the same unit can't be booked twice at once.
     * It has to run before any other read of the transaction: MySQL reads the data as it was at the
     * first plain read, so an earlier one would hide a booking made while waiting for the lock.
     *
     * @return Collection<int, HotelRoom> by item id
     */
    private function lockRooms(array $itemIds): Collection
    {
        return HotelRoom::whereIn('item_id', array_filter($itemIds))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('item_id');
    }

    /** Same as lockRooms() for services; the last one is used if an item has old copies. */
    private function lockServices(array $itemIds): Collection
    {
        return HotelService::whereIn('item_id', array_filter($itemIds))
            ->orderBy('id')->lockForUpdate()->get()->keyBy('item_id');
    }

    /** The nights of a stay a guest asks for: it can start today but not earlier. Staff may still change a started stay. */
    private function newNights($from, $to, Business $business): array
    {
        $nights = $this->nights($from, $to, $business);
        if ($nights[0] < now($this->timezone($business))->format('Y-m-d'))
            abort(422, "The check-in date has passed");
        return $nights;
    }

    /** @return string[] the dates (Y-m-d) of the nights between two UTC times */
    private function nights($from, $to, Business $business): array
    {
        if (!$from || !$to)
            abort(422, "Please choose the check-in and check-out dates");

        $day = $this->toLocal($from, $business)->startOfDay();
        $checkout = $this->toLocal($to, $business)->startOfDay();
        if ($checkout->lte($day))
            abort(422, "The check-out must be at least one day after the check-in");
        if ($day->diffInDays($checkout) > self::MAX_NIGHTS)
            abort(422, "The stay is too long");

        $nights = [];
        for (; $day->lt($checkout); $day->addDay())
            $nights[] = $day->format('Y-m-d');
        return $nights;
    }

    /**
     * Holiday price if the night is in a holiday of the room, else the weekday / weekend price,
     * else the price without a day type.
     *
     * @return array<array{date: string, type: string, price: float|null}>
     */
    private function nightlyPrices(Item $item, array $nights, Business $business): array
    {
        $item->loadMissing('prices', 'holidays');
        $prices = $item->prices->sortBy('id');
        $weekendNights = array_map('intval', explode(',',
            $business->getConfig(ConfigurationConstants::HOTEL_WEEKEND_NIGHTS, self::DEFAULT_WEEKEND_NIGHTS)));

        return array_map(function ($night) use ($item, $prices, $weekendNights, $business) {
            $endOfDay = Carbon::parse($night . ' 23:59', $this->timezone($business));
            $holiday = $item->holidays->first(fn($holiday) => $endOfDay->betweenIncluded(
                $this->toLocal($holiday->from, $business), $this->toLocal($holiday->to, $business)));
            if ($holiday)
                return ['date' => $night, 'type' => 'holiday', 'price' => $holiday->price];

            $type = in_array($endOfDay->dayOfWeek, $weekendNights, true)
                ? PriceDayTypes::WEEKEND : PriceDayTypes::WEEKDAY;
            $price = $prices->firstWhere('day_type', $type) ?? $prices->first(fn($price) => !$price->day_type);
            return ['date' => $night, 'type' => $type, 'price' => $price?->price];
        }, $nights);
    }

    /** @return int[] units free for the whole stay */
    private function freeUnits(HotelRoom $room, array $nights, Business $business, $branchId, $ignoredId = null): array
    {
        $first = Carbon::parse($nights[0], $this->timezone($business))->utc();
        $checkout = Carbon::parse(end($nights), $this->timezone($business))->addDays(2)->utc();

        $taken = Reservation::select(['id', 'from', 'to', 'unit'])
            ->where(['reservable_id' => $room->item_id, 'business_id' => $business->id, 'branch_id' => $branchId])
            ->where('status', '!=', PaymentConstants::RESERVATION_CANCELED)
            ->where('from', '<', $checkout)
            ->where('to', '>=', $first)
            ->when($ignoredId, fn($query) => $query->where('id', '!=', $ignoredId))
            ->get()
            ->filter(function ($reservation) use ($nights, $business) {
                $from = $this->toLocal($reservation->from, $business)->format('Y-m-d');
                $to = $this->toLocal($reservation->to, $business)->format('Y-m-d');
                return $from <= end($nights) && $to > $nights[0];
            })
            ->pluck('unit')->all();

        return array_values(array_diff(range(1, $room->units), $taken));
    }

    /** The dashboard may send the unit as {"value": 2} */
    private function unitNumber($unit): ?int
    {
        return (int)(is_array($unit) ? ($unit['value'] ?? 0) : $unit) ?: null;
    }

    private function isPriced(array $prices): bool
    {
        return !in_array(null, array_column($prices, 'price'), true);
    }

    private function total(array $prices): float
    {
        return round(array_sum(array_column($prices, 'price')), 3);
    }

    private function toLocal($utcDate, Business $business): Carbon
    {
        return Carbon::parse($utcDate, 'UTC')->setTimezone($this->timezone($business));
    }

    private function timezone(Business $business): string
    {
        return $business->getConfig(ConfigurationConstants::TIMEZONE, config('app.timezone'));
    }
}
