<?php

namespace App\Repository\Eloquent;


use App\Constants\BusinessTypes;
use App\Constants\OrderStatus;
use App\Constants\PaymentConstants;
use App\Constants\PermissionActions;
use App\Constants\PermissionsConstants;
use App\Constants\PermissionServices;
use App\Events\NewOrder;
use App\Events\UpdateOrder;
use App\Models\Branch;
use App\Models\Business;
use App\Models\Category;
use App\Models\Item;
use App\Models\Items\SalonProduct;
use App\Models\Order;
use App\Models\User;
use App\Repository\CouponRepositoryInterface;
use App\Repository\DiscountRepositoryInteface;
use App\Repository\InvoiceRepositoryInterface;
use App\Repository\OrderRepositoryInterface;
use App\Repository\ReservationRepositoryInterface;
use App\Services\HotelBookingService;
use Exception;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use function PHPUnit\Framework\isEmpty;

class OrderRepository extends BaseRepository implements OrderRepositoryInterface
{

    public const Relations = ['discounts.locales', 'orderlines.reservation', 'device', 'invoices'];

    public function __construct(Order                                           $model,
                                private readonly LocaleRepository               $localeRepository,
                                private readonly OrderLineRepository            $orderLineRepository,
                                private readonly PriceRepository                $priceAction,
                                private readonly DiscountRepositoryInteface     $discountRepository,
                                private readonly InvoiceRepositoryInterface     $invoiceRepository,
                                private readonly ReservationRepositoryInterface $reservationRepository,
                                private readonly CouponRepositoryInterface      $couponRepository,
    )
    {
        parent::__construct($model);
    }

    public function process(array $data): array
    {
        return array_only($data, ['user_id', 'note', 'orderable_id', 'total_price', 'subtotal_price',
            'orderable_type', 'scheduled_at', 'status', 'paid', 'device_id', 'delivery_address']);
    }

    public function get($id)
    {
        return $this->model->with(OrderRepository::Relations)->find($id);
    }

    public function branchOrders($branchId)
    {
        return $this->model->where([
            'orderable_type' => Branch::class,
            'orderable_id' => $branchId
        ])->with(OrderRepository::Relations)
            ->with('orderable.business.locales', 'orderable.locales')
            ->orderByDesc('id')->paginate(request('per-page', 10));
    }

    public function userOrders()
    {
        $branchId = request('branch_id');
        return $this->model->where(
            ['user_id' => auth()->id()]
            + ($branchId ? [
                "orderable_type" => Branch::class,
                "orderable_id" => $branchId] : [])
        )->with(OrderRepository::Relations)
            ->with('orderable.business.locales', 'orderable.locales')
            ->orderByDesc('id')->paginate(request('per-page', 5));
    }

    /**
     * @param $orderLines
     * @return false|void
     */
    public function validateCategoriesInBranch(&$orderLines)
    {
        $categoryIds = [];
        foreach ($orderLines as &$orderLine) {
            $item = Item::select('category_id')->find($orderLine['item_id']);
            if ($item && $item->category_id)
                $categoryIds[] = $item->category_id;
        }

        if (!count($categoryIds)) return false;

        $branchId = request()->route('branchId');
        $menuId = Branch::findOrFail($branchId)->menu_id;
        $menuIds = Category::whereIn('id', $categoryIds)->pluck('menu_id')->unique()->toArray();
        if (count($menuIds) > 1 || $menuId !== $menuIds[0])
            abort(400, "Wrong Data");
    }

    public function checkAllowedReservationsOrDie(&$data, $business, $branchId)
    {
        if (isset($data['order_lines']) && is_array($data['order_lines'])) {
            for ($i = 0; $i <= count($data['order_lines']); $i++) {

                if (isset($data['order_lines'][$i]['reservation'])) {

                    $reservationData = $data['order_lines'][$i]['reservation'];
                    $reservable_id = $data['order_lines'][$i]['item_id'];

                    // check if user created same reservation before and not paid
                    $sameUserReservation = $this->reservationRepository->getSameReservation($reservationData, $reservable_id, $business->id, $branchId);
                    if ($sameUserReservation)
                        return $this->get($sameUserReservation->order_id);

                    // check if item exceeds the allowed amount
                    $reservationData['reservable_id'] = $reservable_id;
                    if ($business->type === BusinessTypes::CHALET) {
                        $this->reservationRepository->checkAllowedReservationUnits($reservationData, $business->id, $branchId);
                    }

                    if($business->type === BusinessTypes::SALON) {
                        $this->reservationRepository->isFollowerAvailable($reservationData, $business->id, $branchId);
                    }

                }

            }
        }
    }

    public function validateProductsData(&$orderLines)
    {
        if (isset($orderLines) && is_array($orderLines)) {

            $itemIds = array_unique(array_column($orderLines, 'item_id'));
            $items = Item::with('itemable')
                ->where('hide', false)
                ->where('disable_ordering', false)
                ->whereIn('id', $itemIds)->get();

            if (count($items) !== count($itemIds))
                abort(400, "Wrong Data");

            foreach ($items as &$item) {
                // Check if the item is a salon product and if the amount is less than the order line count
                if ($item->itemable instanceof SalonProduct) {
                    $orderLine = collect($orderLines)->first(function ($line) use ($item) {
                        return $line['item_id'] == $item->id;
                    });
                    $orderLine['count'] = (int) $orderLine['count'] ?? 1;
                    if ($item->itemable->amount < $orderLine['count']) {
                        abort(400, "Sorry, this amount is out of stock");
                    }
                }
            }
        }
    }

    /**
     * @throws Exception
     */
    public function create(array $data, $business = null): Model
    {
        if (!$business)
            $business = Business::find($data['business_id']);

        $data['orderable_id'] = $data['branch_id'];
        $data['orderable_type'] = get_class(new Branch());
        if (!isset($data['order_lines']) || !count($data['order_lines']))
            abort(400, "Please add order content");

        // Prices are always set by the server, never taken from the request
        foreach ($data['order_lines'] as &$line) {
            unset($line['subtotal_price'], $line['total_price']);
            if (isset($line['count']) && filter_var($line['count'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false)
                abort(422, "The count must be a whole number of 1 or more");
        }
        unset($line);

        // A new order has no saved prices, discounts or texts, so an id here would overwrite another record
        foreach (['prices', 'discounts', 'addons'] as $field) {
            foreach ($data[$field] ?? [] as $i => $row) {
                unset($data[$field][$i]['id']);
                foreach ($row['locales'] ?? [] as $j => $locale)
                    unset($data[$field][$i]['locales'][$j]['id']);
            }
        }
        foreach ($data['locales'] ?? [] as $i => $locale)
            unset($data['locales'][$i]['id']);

        $this->validateCategoriesInBranch($data['order_lines']);

        // checking if exists reservation
        $this->checkAllowedReservationsOrDie($data, $business, $data['branch_id']);

        // checking if items are available
        $this->validateProductsData($data['order_lines']);

        $data['user_id'] = auth('sanctum')->user()->id;
        $data['status'] = $data['status'] ?? OrderStatus::Pending;

        // Validate coupon BEFORE any DB writes so an invalid coupon aborts cleanly
        $couponData     = null;
        $couponId       = null;
        $couponDiscount = 0;
        if (!empty($data['coupon_code'])) {
            $userId     = (int) auth('sanctum')->user()->id;
            $businessId = (int) $data['business_id'];
            $branchId   = isset($data['branch_id']) ? (int) $data['branch_id'] : null;

            // Extract reservation window from order lines if present
            $reservationStart = null;
            $reservationEnd   = null;
            if (!empty($data['order_lines']) && is_array($data['order_lines'])) {
                foreach ($data['order_lines'] as $line) {
                    if (!empty($line['reservation'])) {
                        $from = $line['reservation']['from'] ?? null;
                        $to   = $line['reservation']['to']   ?? null;
                        // Track the earliest start and latest end across all reservation lines
                        if ($from !== null) {
                            $fromDate = substr($from, 0, 10); // Y-m-d
                            if ($reservationStart === null || $fromDate < $reservationStart) {
                                $reservationStart = $fromDate;
                            }
                        }
                        if ($to !== null) {
                            $toDate = substr($to, 0, 10); // Y-m-d
                            if ($reservationEnd === null || $toDate > $reservationEnd) {
                                $reservationEnd = $toDate;
                            }
                        }
                    }
                }
            }

            // applyCoupon calls abort() on failure — no DB writes have happened yet
            $couponData = $this->couponRepository->applyCoupon(
                $data['coupon_code'],
                0, // subtotal not yet known; discount recalculated after order lines are summed
                $userId,
                $businessId,
                $branchId,
                $reservationStart,
                $reservationEnd
            );
            $couponId = $couponData['coupon_id'];
        }

        // Order rows and the coupon hold succeed or fail together: if the code was
        // taken by someone else in the meantime, no half-created order is left behind.
        $model = DB::transaction(function () use (&$data, &$couponData, $couponId, $business) {
            if ($business?->type === BusinessTypes::HOTEL)
                app(HotelBookingService::class)->priceOrderLines($data['order_lines'], $business);

            $couponDiscount = 0;
            $model = $this->model->create($this->process($data));

            $orderLines = $this->orderLineRepository->createManyOLs($model->id, $data['order_lines']);
            $totalPrice = 0;
            $subtotalPrice = 0;
            foreach ($orderLines as &$orderLine) {
                $totalPrice += $orderLine->total_price;
                $subtotalPrice += $orderLine->subtotal_price;
            }
            $data['total_price'] = $totalPrice;
            $data['subtotal_price'] = $subtotalPrice;

            // Persist locales, prices, addons, discounts onto the order FIRST
            // so we know the exact discount total before calculating the coupon.
            $this->setOrderData($model, $data);

            // Sum all stored discount records (fixed amounts) after they are persisted
            $model->load('discounts');
            $discountsTotal = $model->discounts->sum('amount');

            // Insurance is a refundable deposit, not rent, so coupons never apply to it.
            $insuranceTotal = 0;
            foreach ($orderLines as $line) {
                $insuranceTotal += $line->item?->itemable?->insurance ?? 0;
            }

            // Coupon is applied on the rent AFTER item & order-level discounts, without insurance.
            // e.g. rent 500 + insurance 100, coupon 10% → base 500, coupon 50, total = 550.
            if ($couponData !== null) {
                $coupon = \App\Models\Coupon::find($couponId);
                $afterDiscountBase = max(0, $data['total_price'] - $insuranceTotal - $discountsTotal);
                $couponDiscount = $coupon ? $coupon->calculateDiscount($afterDiscountBase) : 0;
                $couponData['discount_amount'] = $couponDiscount;
            }

            // Combined discount = order-level discounts + coupon discount
            $totalDiscountAmount = round($discountsTotal + $couponDiscount, 3);

            $finalTotal = max(0, round($data['total_price'] - $totalDiscountAmount, 3));

            $model->update([
                'total_price'     => $finalTotal,
                'subtotal_price'  => $data['subtotal_price'],
                'coupon_data'     => $couponData,
                'coupon_id'       => $couponId,
                'coupon_code_id'  => $couponData['coupon_code_id'] ?? null,
                'discount_amount' => $totalDiscountAmount,
                // Chalets & hotel rooms: insurance is returned to the customer later (debit invoice)
                'refund_amount'   => in_array($business?->type, [BusinessTypes::CHALET, BusinessTypes::HOTEL]) ? $insuranceTotal : 0,
            ]);
            // Reserve the code for this unpaid order; it is counted as used only once paid.
            if ($couponData !== null) {
                $this->couponRepository->holdCode((int) $couponData['coupon_code_id'], (int) $data['user_id'], $model->id);

                // Orders created already paid (e.g. by staff) are confirmed right away.
                if ($model->paid) {
                    $this->couponRepository->confirmRedemption($model->id);
                }
            }

            return $model;
        });

        if (isset($data['invoice']) && $data['invoice'] && $data['total_price'] > 0) {
            $this->invoiceRepository->setForOrder($model, $data['invoice']);
        }

        // Todo :: remove[0] and search for any
        // Don't send if there is a reservation as it will be sent from NewReservation Event
        if (!isset($data['order_lines'][0]['reservation']) || ($business?->type === BusinessTypes::HOTEL
                && app(HotelBookingService::class)->hasItemsWithoutReservation($data['order_lines']))) {
            event(new NewOrder($model->id));
        }
        return $this->get($model->id);
    }

    /**
     * Dashboard refund update from the order (chalets & hotels only, single debit invoice).
     * The debit invoice is the source of truth:
     *  - refund_amount → debit invoice amount
     *  - refund_status → "full" marks it paid, "none" marks it pending
     *    (paid_at + Audit handled by InvoiceRepository, which re-syncs the order).
     * Orders with several debit invoices are managed per invoice from the invoices screen.
     */
    private function applyRefundUpdate(Order $order, array $data): void
    {
        if (!array_key_exists('refund_amount', $data) && !array_key_exists('refund_status', $data))
            return;
        if (!in_array($order->orderable?->business?->type, [BusinessTypes::CHALET, BusinessTypes::HOTEL]))
            return;

        $debits = $order->invoices()
            ->where('type', PaymentConstants::INVOICE_DEBIT)
            ->where('status', '!=', PaymentConstants::INVOICE_CANCELED)
            ->get();
        if ($debits->count() !== 1)
            abort(422, "This order has " . $debits->count() . " refund (debit) invoices, update them from the invoices instead");
        $debit = $debits->first();

        $changes = [];
        if (array_key_exists('refund_amount', $data)) {
            $amount = (float)$data['refund_amount'];
            if ($amount < 0 || $amount > $order->total_price)
                abort(422, "refund_amount must be between 0 and the order total");
            $changes['amount'] = $amount;
        }
        if (array_key_exists('refund_status', $data)) {
            $changes['status'] = match ($data['refund_status']) {
                PaymentConstants::REFUND_FULL => PaymentConstants::INVOICE_PAID,
                PaymentConstants::REFUND_NONE => PaymentConstants::INVOICE_PENDING,
                default => abort(422, "refund_status must be 'full' or 'none' for a single refund invoice"),
            };
        }

        $this->invoiceRepository->update($debit->id, $changes);

        if ($debit->reservation_id)
            app(ReservationRepository::class)->setReservationInvoicesCashedData($debit->reservation_id);
    }

    public function setOrderData(&$model, &$data)
    {
        if (isset($data['locales']))
            $this->localeRepository->setLocales($model, $data['locales']);
        if (isset($data['prices']))
            $this->priceAction->setPrices($model, $data['prices']);
        if (isset($data['addons']))
            $this->discountRepository->set($model, $data['addons']);
        if (isset($data['discounts']))
            $this->discountRepository->set($model, $data['discounts']);
    }

    public function update($id, array $data): Model
    {
        // Check the user has the authority to make this order paid (admin | owner | user )
        $userId = auth('sanctum')->user()->id;
        $user = User::find($userId);
        $order = Order::findOrFail($id);
        if (!$user->hasAnyPermission([$this->getOrderRequiredPermission($order),
            "branch." . $order->orderable_id . "." . PermissionServices::Orders . "." . PermissionActions::Update
        ]))
            abort(403, 'You Don\'t have permission');

        $this->applyRefundUpdate($order, $data);

        // TODO:: check if data['paid']
        $model = tap($this->model->findOrFail($id))
            ->update($this->process($data));
        $this->setOrderData($model, $data);

        if (isset($data['order_lines']))
            $this->orderLineRepository->updateMany($data['order_lines']);

        // Todo :: remove[0] and search for any
        // Don't send if there is a reservation as it will be sent from NewReservation Event
        if (!isset($data['order_lines'][0]['reservation'])) {
            event(new UpdateOrder($model->id));
        }
        return $this->get($model->id);
    }

    /**
     * @return mixed
     */
    public function list($conditions = null)
    {
        $branchId = request()->route('branchId');
        return Order::with(OrderRepository::Relations)
            ->where(fn($q) => $conditions ? $q->where(...$conditions) : $q)
            ->where(fn($q) => $branchId ?
                $q->where(['orderable_id' => $branchId, 'orderable_type' => Branch::class]) : $q)
            ->orderByDesc('id')
            ->paginate(request('per-page', 15));
    }

    public function kitchenOrders($businessId = null)
    {
        // The business id used to fall back to a client-sent `business-id` header, and with
        // no id at all every business's orders were returned. Callers must pass it.
        if (!$businessId)
            abort(400, 'Business is required');
        return Order::with(OrderRepository::Relations)
            ->where(['orderable_id' => $businessId, 'orderable_type' => Business::class])
            ->where('status', '!=', OrderStatus::Delivered)
            ->orderByDesc('id')
            ->paginate(10);
    }

    public function cashierOrders()
    {
        return $this->list(['paid', false]);
    }

    public function driverOrders()
    {
        return $this->list(['status', '!=', OrderStatus::Delivered]);
    }

    public function getOrderRequiredPermission(&$order): array
    {
        $or = explode('\\', get_class($order->orderable));
        $orderableType = strtolower(end($or));
        if ($orderableType === 'Branch') {
            $businessId = request()->route('businessId');
            return [$orderableType . '.' . $order->orderable->id, PermissionsConstants::Business . '.' . $businessId];
        }
        return [$orderableType . '.' . $order->orderable->id];
    }
}
