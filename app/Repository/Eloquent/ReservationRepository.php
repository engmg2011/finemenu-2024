<?php

namespace App\Repository\Eloquent;

use App\Constants\AuditServices;
use App\Constants\BusinessTypes;
use App\Constants\ConfigurationConstants;
use App\Constants\PaymentConstants;
use App\Constants\PermissionActions;
use App\Constants\PermissionsConstants;
use App\Constants\PermissionServices;
use App\Constants\RolesConstants;
use App\Events\NewReservation;
use App\Events\UpdateReservation;
use App\Jobs\SendNewReservationNotification;
use App\Jobs\SendUpdateReservationNotification;
use App\Models\Business;
use App\Models\Item;
use App\Models\OrderLine;
use App\Models\Reservation;
use App\Models\User;
use App\Repository\ReservationRepositoryInterface;
use App\Services\AuditService;
use App\Services\HotelBookingService;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Spatie\Period\Period;
use Spatie\Period\PeriodCollection;
use function PHPUnit\Framework\isEmpty;


class ReservationRepository extends BaseRepository implements ReservationRepositoryInterface
{

    public const Relations = ['reservable.locales', 'order', 'reservedBy.contacts',
        'reservedFor.contacts', 'invoices', 'branch.settings', 'business.settings', 'follower', 'seat.locales'];

    public function __construct(Reservation $model, private InvoiceRepository $invoiceRepository)
    {
        parent::__construct($model);
    }

    public function process(array $data): array
    {
        if (empty($data['unit'])) {
            $data['unit'] = 1;
            \Log::debug("empty or null unit id");
        }
        return array_only($data, [
            "from", "to", "reservable_id", "reservable_type", "status",
            "data", "order_id", "order_line_id", "reserved_by_id", "reserved_for_id",
            "business_id", "branch_id", "created_at", "updated_at", 'notes', 'follower_id',
            "unit", "seat_id", 'color'
        ]);
    }

    public function setModelRelations($model, $data)
    {
        $currentUser = auth('sanctum')->user();
        $branchId = \request()->route("branchId") ?? $data['branch_id'] ?? null;
        if (isset($data['invoices'])) {
            $isAdmin = $currentUser->hasAnyRole([RolesConstants::ADMIN, RolesConstants::BUSINESS_OWNER,
                RolesConstants::BRANCH_MANAGER, RolesConstants::CASHIER]);
            $isBranchAdmin = $branchId && $currentUser->checkPermissionTo(
                    PermissionsConstants::Branch . '.' . $branchId . '.' . PermissionServices::Invoices . '.' . PermissionActions::Create);
            if ($isAdmin || $isBranchAdmin) {
                $this->invoiceRepository->setForReservation($model, $data['invoices']);
            }
        }
    }

    public function get($id)
    {
        return $this->model->with(ReservationRepository::Relations)->find($id);
    }

    public function filter(Request $request)
    {
        $request->validate([
            'from' => 'required|date',
            'to' => 'required|date',
        ]);

        $data = $request->all();
        // Convert to Carbon instances to compare
        if (str_contains($data['from'], "T")) {
            if (strlen($data['from']) === 16) {
                $from = Carbon::createFromFormat('Y-m-d\\TH:i', $data['from']);
                $to = Carbon::createFromFormat('Y-m-d\\TH:i', $data['to']);
            } else {
                $from = Carbon::createFromFormat('Y-m-d\\TH:i:s', $data['from']);
                $to = Carbon::createFromFormat('Y-m-d\\TH:i:s', $data['to']);
            }
        } else {
            $from = Carbon::parse($data['from']);
            $to = Carbon::parse($data['to']);
        }

        // Swap if from > to
        if ($from->gt($to)) {
            [$data['from'], $data['to']] = [$data['to'], $data['from']];
        }
        $branchId = request()->route('branchId');
        $businessId = request()->route('businessId');
        $itemId = $request->input('item_id');
        $status = $request->input('status');
        $reservedForId = $request->input('reserved_for_id');
        $reservedById = $request->input('reserved_by_id');
        $followerId = $request->input('follower_id');

        $business = Business::find($businessId);
        $startDate = businessToUtcConverter($data['from'], $business, 'Y-m-d H:i:s');
        $endDate = businessToUtcConverter($data['to'], $business, 'Y-m-d H:i:s');

        // TODO :: agree on default
        $reservations = Reservation::with('order:id,coupon_id,coupon_data,discount_amount,refund_amount,refunded_amount,refund_status,total_price,subtotal_price')
            ->where(['branch_id' => $branchId, 'business_id' => $businessId])
            ->whereHas('reservable')
            ->where(function ($query) use ($itemId, $status, $reservedForId, $reservedById, $followerId) {
                if (isset($itemId)) $query->where('reservable_id', $itemId);
                if (isset($reservedForId)) $query->where('reserved_for_id', $reservedForId);
                if (isset($reservedById)) $query->where('reserved_by_id', $reservedById);
                if (isset($followerId)) $query->where('follower_id', $followerId);
                if (isset($status)) $query->where('status', $status);
                else $query->where('status', '!=', PaymentConstants::RESERVATION_CANCELED);
            })
            ->where(function ($query) use ($startDate, $endDate) {
                $query->whereBetween('from', [$startDate, $endDate])
                    ->orWhereBetween('to', [$startDate, $endDate])
                    ->orWhere(function ($query) use ($startDate, $endDate) {
                        $query->where('from', '<=', $startDate)
                            ->where('to', '>=', $endDate);
                    });
            })
            ->paginate(request('per-page', 1200));
        if(count($reservations)){
            $user = auth('sanctum')->user();
            if(
                !$user ||
                !$user->hasPermissionTo(PermissionsConstants::Branch . '.' . $branchId.'.'.PermissionServices::Reservations.'.'.PermissionActions::Read)
            ){
                foreach ($reservations as &$reservation) {
                    $reservation['data'] = null;
                }
            }
        }
        return $reservations;
    }

    public function listModel($businessId, $branchId, $conditions = null)
    {
        return Reservation::with([
                'reservable.featuredImage',
                'order:id,coupon_id,coupon_data,discount_amount,refund_amount,refunded_amount,refund_status,total_price,subtotal_price',
            ])
            ->where(['branch_id' => $branchId, 'business_id' => $businessId])
            ->where(fn($q) => $conditions ? $q->where(...$conditions) : $q)
            ->orderByDesc('id')
            ->paginate(request('per-page', 15));
    }

    public function create(array $data): Model
    {
        $branchId = request()->route('branchId');
        $businessId = request()->route('businessId');

        if (Business::find($businessId)->type === BusinessTypes::CHALET) {
            $this->checkAllowedReservationUnits($data, $businessId, $branchId);
        }

        $data['reserved_by_id'] = auth('sanctum')->user()->id;
        $data['reserved_for_id'] = $data['reserved_for_id'] ?? request()->get('reserved_for_id') ?? auth('sanctum')->user()->id;

        $business = Business::find($businessId);
        $save = fn($data) => $this->model->create($this->process($data));
        $model = $business->type === BusinessTypes::HOTEL
            ? app(HotelBookingService::class)->book($data, $business, $branchId, $save)
            : $save($data);
        $this->fillUserCivilId($model->reserved_for_id, $data);
        $this->setModelRelations($model, $data);

        if (!$model->data)
            $this->setReservationCashedData($model->id, $data['civil_id'] ?? null);

        AuditService::log(AuditServices::Reservations, $model->id, "Created booking " . $model->id, $businessId, $branchId);

        event(new NewReservation($model->id));
        dispatch(new SendNewReservationNotification($model->id));

        return $this->get($model->id);
    }

    /**
     * @throws \Exception
     */
    public function updateModel($id, array $data): Model
    {
        // Check the user has the authority to make this order paid (admin | owner | user )
        $userId = auth('sanctum')->user()->id;
        $user = User::find($userId);
        $reservation = $this->model->findOrFail($id);

        if (!$user->hasAnyPermission([
            PermissionsConstants::Branch . '.' . $reservation->branch_id,
            PermissionsConstants::Business . '.' . $reservation->business_id,
            PermissionsConstants::Branch . '.' . $reservation->branch_id . '.' . PermissionServices::Reservations . '.' . PermissionActions::Update
        ]))
            abort(403, 'You Don\'t have permission');

        if (!isset($data['reservable_id']))
            $data['reservable_id'] = $reservation->reservable_id;

        $businessId = request()->route('businessId');
        if (Business::find($businessId)->type === BusinessTypes::CHALET) {
            $isCurrentlyCancelled = $reservation->status === PaymentConstants::RESERVATION_CANCELED;
            $isReactivating = isset($data['status']) && in_array($data['status'], [
                PaymentConstants::RESERVATION_PENDING,
                PaymentConstants::RESERVATION_COMPLETED,
            ]);
            if (isset($data['from']) && isset($data['to']) && (!$isCurrentlyCancelled || $isReactivating)) {
                $this->checkAllowedReservationUnits($data, $reservation->business_id, $reservation->branch_id, $id);
            }
        }
        if (Business::find($businessId)->type === BusinessTypes::SALON) {
            if (isset($data['from']) && isset($data['to'])) {
                $this->isFollowerAvailable($data, $reservation->business_id, $reservation->branch_id, $id);
            }
        }

        // TODO:: check if data['paid']
        $save = function ($data) use ($reservation) {
            $reservation->update($this->process($data));
            $this->setModelRelations($reservation, $data);
            return $reservation;
        };
        $model = $reservation->business?->type === BusinessTypes::HOTEL
            ? app(HotelBookingService::class)->book($data, $reservation->business, $reservation->branch_id, $save, $reservation)
            : $save($data);

        $this->fillUserCivilId($model->reserved_for_id, $data);

        $this->setReservationCashedData($model->id, $data['civil_id'] ?? null);

        event(new UpdateReservation($model->id));
        dispatch(new SendUpdateReservationNotification($model->id));

        AuditService::log(AuditServices::Reservations, $model->id, "Updated booking " . $model->id,
            $reservation->business_id, $reservation->branch_id);
        return $this->get($model->id);
    }

    /**
     * If the reservation payload carries a civil id and the user has none yet, store it on the user.
     */
    private function fillUserCivilId($userId, array $data): void
    {
        $civilId = $data['civil_id'] ?? $data['data']['reserved_for']['civil_id'] ?? null;
        if (!$userId || !is_string($civilId) || trim($civilId) === '')
            return;

        User::where('id', $userId)
            ->where(fn($q) => $q->whereNull('civil_id')->orWhere('civil_id', ''))
            ->update(['civil_id' => $civilId]);
    }

    private function nonEmptyString($value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    public function orderLineToReservationData($olData)
    {
        $resData = [];
        $resData['reservable'] = $olData['item'] ?? [];
        $resData['reserved_for'] = $olData['user'] ?? [];
        if (isset($olData['civil_id']) && is_string($olData['civil_id'])) {
            $resData['reserved_for']['civil_id'] = $olData['civil_id'];
        }
        $resData['reserved_by'] = $olData['user'] ?? [];
        $resData['follower'] = $olData['follower'] ?? [];
        $resData += array_only($olData, ['addons', 'invoices', 'discounts', 'subtotal_price', 'total_price']);
        return $resData;
    }


    /** What a customer's order may say about its reservation; everything else is set by the server. */
    private const ORDER_RESERVATION_FIELDS = ['from', 'to', 'notes', 'unit', 'civil_id', 'seat_id', 'follower_id'];

    /**
     * The reservation of a new order line. Orders only create reservations (staff edit them through
     * the reservations API), so a reservation id is refused, and the item, order, owner, status,
     * business and branch never come from the request.
     */
    public function set(Item $item, OrderLine $orderLine, array $reservation)
    {
        if (!empty($reservation['id']))
            abort(422, "A reservation can't be changed through an order");

        $reservationData = [
                'reservable_id' => $item->id,
                'reservable_type' => Item::class,
                'order_line_id' => $orderLine->id,
                'order_id' => $orderLine->order_id,
                'item_id' => $orderLine->item_id,
                'reserved_for_id' => $orderLine->user_id,
                'data' => $this->orderLineToReservationData($orderLine->data),
                'business_id' => request()->route('businessId'),
                'branch_id' => request()->route('branchId'),
            ] + array_only($reservation, self::ORDER_RESERVATION_FIELDS);
        \Log::debug("reservation data", $reservationData);
        if (isset($reservation['civil_id']) && is_string($reservation['civil_id']) && trim($reservation['civil_id']) !== '') {
            $reservationData['data']['reserved_for']['civil_id'] = $reservation['civil_id'];
        }
        $reservationData['data']['follower'] = isset($reservation['follower_id']) ? User::find($reservation['follower_id']) : null;
        $this->create($reservationData);
    }

    /**
     * subtotal   = order line price before discounts & coupon (insurance included).
     *              Invoices are created after discounts/coupon so they can't give it;
     *              reservations without an order line (dashboard) fall back to credits.
     * total      = sum of credit invoices (what the customer pays, insurance included)
     * rent_total = credits - debits (rent only; insurance = sum of debit invoices)
     * @return array{0: float, 1: float, 2: float} [subtotal, total, rentTotal]
     */
    private function calculatePrices(Reservation $reservation): array
    {
        $credit = 0;
        $debit = 0;
        foreach ($reservation->invoices as $invoice) {
            if ($invoice->type === PaymentConstants::INVOICE_CREDIT)
                $credit += $invoice->amount;
            elseif ($invoice->type === PaymentConstants::INVOICE_DEBIT)
                $debit += $invoice->amount;
        }
        $subtotal = $reservation->orderline?->subtotal_price ?? $credit;
        return [$subtotal, $credit, $credit - $debit];
    }

    /**
     * @param string|null $civilId a civil id sent with this request (dashboard create / update), if any
     */
    public function setReservationCashedData($reservationId, $civilId = null)
    {
        /**
         * note: prices & discounts on orders table
         * as they are coming from mobiles not dashboard
         */
        $reservation = Reservation::with('invoices',
            'orderline',
            'reservable.locales',
            'reservable.itemable',
            'reservedFor',
            'reservedBy'
        )->find($reservationId);

        [$subtotal, $total, $rentTotal] = $this->calculatePrices($reservation);

        // Remove not wanted data in caching
        $clone_reservable = json_decode(json_encode($reservation->reservable), true);
        $clone_reservable['itemable']['featuresData'] = null;
        if(is_array($clone_reservable['locales']) && count($clone_reservable['locales'])){
            foreach ($clone_reservable['locales'] as $key => $locale) {
                $clone_reservable['locales'][$key]['description'] = null;
            }
        }

        $reservedForData = json_decode(json_encode($reservation->reservedFor), true);
        $reservedForData['business_control'] = null;
        // Civil ID link (string, nullable): the one sent with this request, else the one already on
        // this reservation, else the one on the customer's profile.
        $reservedForData['civil_id'] = $this->nonEmptyString($civilId)
            ?? $this->nonEmptyString($reservation->data['reserved_for']['civil_id'] ?? null)
            ?? $this->nonEmptyString($reservation->reservedFor?->civil_id);

        $reservedByData = json_decode(json_encode($reservation->reservedBy), true);
        $reservedByData['business_control'] = null;

        $followerData = json_decode(json_encode($reservation->follower), true);
        $followerData['business_control'] = null;

        // Preserve keys that this method does not recompute (e.g. discounts
        // set from mobile/order-line data) so they are not wiped out on
        // every reservation update.
        $existingData = $reservation->data ?? [];

        $cachedData = $existingData;
        $cachedData = array_merge($cachedData, [
            "reservable" => $clone_reservable,
            "reserved_for" => $reservedForData,
            "reserved_by" => $reservedByData,
            "follower" => $followerData,
            "invoices" => $reservation->invoices,
            "subtotal_price" => $subtotal,
            "total_price" => $total,
            "rent_total" => $rentTotal
        ]);
        $reservation->update(['data' => $cachedData]);

    }

    public function setReservationInvoicesCashedData($reservationId)
    {
        /**
         * note: prices & discounts on orders table
         * as they are coming from mobiles not dashboard
         */
        $reservation = Reservation::with('invoices', 'orderline')->find($reservationId);

        [$subtotal, $total, $rentTotal] = $this->calculatePrices($reservation);

        $cachedData = $reservation->data;
        unset($cachedData['invoices']);
        unset($cachedData['subtotal_price']);
        unset($cachedData['total_price']);
        unset($cachedData['rent_total']);
        $cachedData += [
            "invoices" => $reservation->invoices,
            "subtotal_price" => $subtotal,
            "total_price" => $total,
            "rent_total" => $rentTotal
        ];
        $reservation->update(['data' => $cachedData]);
    }

    // checking if there is current reservation
    public function getSameReservation($reservationData, $reservable_id, $businessId, $branchId)
    {
        $res = Reservation::where('reserved_for_id', auth()->user()->id)
            ->where('reservable_id', $reservable_id)
            ->where('from', $reservationData['from'])
            ->where('to', $reservationData['to'])
            ->where('business_id', $businessId)
            ->where('branch_id', $branchId)
            ->where('status', PaymentConstants::RESERVATION_PENDING)
            ->where(function ($query) use ($reservationData) {
                if (isset($reservationData['unit']))
                    $query->where('unit', $reservationData['unit']);
            })
            ->first();
        \Log::debug("same reservation", [$res]);
        return $res;

    }

    // get current intersected reservations with the required period
    public function currentReservations($data, $businessId, $branchId, $updateId = null, $checkSameItem = true)
    {
        $business = Business::find($businessId);

        // todo:: make it configurable
        $enableMarginCheck = true;
        if ($enableMarginCheck) {
            // Reservation Margin Before and after any reservation
            $reservationMargin = $business->getConfig(ConfigurationConstants::RESERVATIONS_MARGIN, 0);
            // UTC dates as it's an inner function
            $startDate = (clone $data['from'])->subSeconds($reservationMargin);
            $endDate = (clone $data['to'])->addSeconds($reservationMargin);
        } else {
            $startDate = (clone $data['from']);
            $endDate = (clone $data['to']);
        }

        $reservable_id = $data['reservable_id'];
        // todo :: test for same id
        return Reservation::
        select(['from', 'to', 'unit'])
            ->where(['branch_id' => $branchId, 'business_id' => $businessId])
            ->where('status', '!=', PaymentConstants::RESERVATION_CANCELED)
            ->where(function ($query) use ($checkSameItem, $reservable_id) {
                if ($checkSameItem)
                    $query->where('reservable_id', $reservable_id);
            })
            ->where(function ($query) use ($updateId) {
                if ($updateId)
                    $query->where('id', '!=', $updateId);
            })
            ->where(function ($query) use ($startDate, $endDate) {
                $query->whereBetween('from', [$startDate, $endDate])
                    ->orWhereBetween('to', [$startDate, $endDate])
                    ->orWhere(function ($query) use ($startDate, $endDate) {
                        $query->where('from', '<=', $startDate)
                            ->where('to', '>=', $endDate);
                    });
            })->get();
    }

    public function isUnitAllowed($item, $reservations, $requiredUnit = 1)
    {
        if ($item->itemable->units < $requiredUnit)
            return false;
        foreach ($reservations as $reservation) {
            if ($reservation['unit'] === $requiredUnit)
                return false;
        }
        return true;
    }

    public function checkAllowedReservationUnits($data, $businessId, $branchId, $updateId = null)
    {
        $currentReservations = $this->currentReservations($data, $businessId, $branchId, $updateId)->toArray();

        $item = Item::with('itemable')->find($data['reservable_id']);
        if (!isset($data['unit']))
            $data['unit'] = 1;

        if (isset($data['unit']['value'])) {
            $data['unit'] = intval($data['unit']['value']);
        }

        $allowed = $this->isUnitAllowed($item, $currentReservations, $data['unit']);
        if (!$allowed)
            abort(400, "Unit isn't available, please choose different dates or try again later");

        $periodMap = array_map(function ($period) {
            return Period::make($period['from'], $period['to']);
        }, $currentReservations);
        // Add the requested period to the map
        $periodMap[] = Period::make(Carbon::parse($data['from']), Carbon::parse($data['to']));
        $collection = new PeriodCollection(...$periodMap);

        // Carbon period for the will created / updated reservation
        $period = CarbonPeriod::create($data['from'], $data['to']);
        // every day in the period
        foreach ($period as $date) {
            $day = $date->format('Y-m-d');
            // Convert the day to a single-day Period
            $dayPeriod = Period::make(
                Carbon::parse($day)->startOfDay(),
                Carbon::parse($day)->endOfDay()
            );

            // Count intersections
            $intersectionCount = $collection
                ->filter(fn(Period $period) => $period->overlapsWith($dayPeriod))
                ->count();

            if ($intersectionCount > $item->itemable->units)
                abort(400, "Not available, please choose different dates or try again later");
        }
    }

    // If the employee (the service provider)not available in the same time
    public function isFollowerAvailable($data, $businessId, $branchId, $updateId = null)
    {
        if (isEmpty($data['follower_id'])) {
            \Log::error("follower_id is empty");
            return true;
        }
        $reservations = $this->currentReservations($data, $businessId, $branchId, $updateId, false);
        $followerReservations = $reservations->filter(fn($reservation) => $reservation['follower_id'] === $data['follower_id']);
        if ($followerReservations->count() > 0)
            abort(400, "Follower isn't available, please choose different dates or try again later");
        return true;
    }

    public function filterReservables($data)
    {
        $from = $data['from'];
        $to = $data['to'];

        $chalets = Item::whereHas('itemable')
            ->with('itemable', 'locales')
            ->withCount(['reservations as reserved_units' => function ($q) use ($from, $to) {
                $q->where('status', '!=', PaymentConstants::RESERVATION_CANCELED)
                    ->where('from', '<', $to)
                    ->where('to', '>', $from);
            }])
            ->havingRaw('reserved_units < (
                SELECT units
                FROM chalets
                WHERE chalets.id = items.itemable_id
            )')
            ->get();
        return $chalets;
    }
}
