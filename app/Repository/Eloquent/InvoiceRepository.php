<?php

namespace App\Repository\Eloquent;

use App\Constants\AuditServices;
use App\Constants\BusinessTypes;
use App\Constants\PaymentConstants;
use App\Models\Business;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\User;
use App\Repository\InvoiceRepositoryInterface;
use App\Services\AuditService;
use App\Services\Export\ExcelExportService;
use App\Services\Export\Reports\InvoicesExport;
use App\Services\HotelBookingService;
use App\Services\PaymentProviders\Hesabe;
use App\Services\PaymentProviders\PaymentService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use function Psy\debug;


class InvoiceRepository extends BaseRepository implements InvoiceRepositoryInterface
{

    public const Relations = ['reservation', 'order.discounts', 'forUser.contacts',
        'byUser.contacts'];

    public function __construct(Invoice $model)
    {
        parent::__construct($model);
    }

    public function process(array $data): array
    {
        if (isset($data['payment_type']) && $data['payment_type'] === PaymentConstants::TYPE_ONLINE)
            $data['external_link'] = route('payment.hesabe-checkout', ['referenceId' => $data['reference_id']]);

        return array_only($data, [
            'amount', 'data', 'external_link', 'reference_id',
            'note', 'type', 'status', 'status_changed_at', 'payment_type',
            'reservation_id', 'order_id', 'order_line_id', 'invoice_by_id', 'invoice_for_id',
            'business_id', 'branch_id', 'paid_at', 'due_at', 'description'
        ]);
    }

    public function get($id)
    {
        return $this->model->with(InvoiceRepository::Relations)->find($id);
    }

    public function list($conditions = null)
    {
        $branchId = request()->route('branchId');
        $businessId = request()->route('businessId');
        return Invoice::where(['branch_id' => $branchId, 'business_id' => $businessId])
            ->where(fn($q) => $conditions ? $q->where(...$conditions) : $q)
            ->orderByDesc('id')
            ->paginate(request('per-page', 15));
    }

    /**
     * Public invoice pages and payment links are addressed by this id, so it must not be
     * guessable (it used to be uniqid(), i.e. the creation time in hex).
     */
    public static function newReferenceId(): string
    {
        $alphabet = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        do {
            $id = '';
            for ($i = 0; $i < 16; $i++) {
                $id .= $alphabet[random_int(0, 35)];
            }
        } while (Invoice::where('reference_id', $id)->exists());
        return $id;
    }

    public function create(array $data): Model
    {
        $data['branch_id'] = request()->route('branchId');
        $data['business_id'] = request()->route('businessId');
        $data['reference_id'] = self::newReferenceId();
        $data['invoice_by_id'] = auth('sanctum')->user()->id;
        $data['invoice_for_id'] = $data['invoice_for_id'] ?? auth('sanctum')->user()->id;
        $data['data'] = [];

        if (isset($data['status']) && $data['status'] === PaymentConstants::INVOICE_PAID)
            $data['paid_at'] = now();

        $model = $this->model->create($this->process($data));

        AuditService::log(AuditServices::Invoices, $model->id, "Created invoice " . $model->id,
            $model->business_id, $model->branch_id);

        if ($model->type === PaymentConstants::INVOICE_DEBIT && $model->order_id)
            Order::find($model->order_id)?->syncRefundFromInvoices();

        return $this->get($model->id);
    }

    /**
     * @throws \Exception
     */
    public function update($id, array $data): Model
    {
        $userId = auth('sanctum')->user()->id;
        $user = User::find($userId);
        $invoice = $this->model->findOrFail($id);

        // An invoice stays in its business and branch, and keeps its reference
        unset($data['business_id'], $data['branch_id']);
        $data['reference_id'] = $invoice->reference_id;

        if (isset($data['status']) && $data['status'] === PaymentConstants::INVOICE_PAID && $invoice->status !== PaymentConstants::INVOICE_PAID)
            $data['paid_at'] = now();

        if (isset($data['status']) && $data['status'] !== PaymentConstants::INVOICE_PAID)
            $data['paid_at'] = null;

//        if (!$user->hasAnyPermission([PermissionsConstants::Branch . '.' . $invoice->branch_id,
//            PermissionsConstants::Business . '.' . $invoice->business_id]))
//            return abort(403,'You Don\'t have permission');
        if (isset($data['status']) && $data['status'] != $invoice->status) {
            $data['status_changed_at'] = now();
            if ($data['status'] === PaymentConstants::INVOICE_PAID) {
                Reservation::find($invoice->reservation_id)?->update(['status' => PaymentConstants::RESERVATION_COMPLETED]);
                if ($invoice->order_id && $invoice->type === PaymentConstants::INVOICE_CREDIT
                    && $invoice->business?->type === BusinessTypes::HOTEL)
                    app(HotelBookingService::class)->completeReservations($invoice->order_id);
            }
        }
//        app('App\Repository\Eloquent\ReservationRepository')->setReservationCashedData($invoice->reservation_id);
//        event(new UpdateReservation($invoice->reservation_id));
        $this->model->findOrFail($id)->update($this->process($data));

        AuditService::log(AuditServices::Invoices, $id, "Updated invoice " . $invoice->id,
            $invoice->business_id, $invoice->branch_id);

        $updated = Invoice::find($id);
        if ($updated->order_id && ($invoice->type === PaymentConstants::INVOICE_DEBIT
                || $updated->type === PaymentConstants::INVOICE_DEBIT))
            Order::find($updated->order_id)?->syncRefundFromInvoices();

        return $updated;
    }


    public function setForReservation(Reservation $reservation, array &$invoices)
    {
        // TODO :: Validate if total invoices amount == orderline price
        // TODO :: if auth user not admin -> remove status
        foreach ($invoices as &$invoice) {
            $invoiceData = $invoice + [
                    'reservation_id' => $reservation->id,
                    'order_id' => $reservation->order_id,
                    'order_line_id' => $reservation->order_line_id,
                ];

            $invoiceData['invoice_for_id'] = $reservation->reserved_for_id;

            if (isset($invoice['id']) && $invoice['id']) {
                // Only invoices of this reservation: the id comes from the request, and an
                // unscoped update let a reservation edit any invoice of any business
                if (!Invoice::where('reservation_id', $reservation->id)->whereKey($invoice['id'])->exists())
                    abort(404, 'Invoice not found');
                unset($invoiceData['business_id'], $invoiceData['branch_id'], $invoiceData['reference_id']);
                $this->update($invoice['id'], $invoiceData);
            }
            else
                $this->create($invoiceData);
        }
    }

    public function setForOrder(Order $order, array &$orderInvoice)
    {
        /**
         * assume
         *  - one acceptable reservation
         *  - reservation on orderline[0]
         */
        $invoices = [];
        $invoiceData = [
            'payment_type' => $orderInvoice['payment_type'],
            'note' => $orderInvoice['payment_type'],
            'order_id' => $order->id,
            'status' => PaymentConstants::INVOICE_PENDING,
        ];
        $reservation = $order->orderLines[0]->reservation;
        if ($reservation) {
            $invoiceData = $invoiceData + ['reservation_id' => $reservation->id];
        }
        $invoices[0] = $invoiceData + [
                'type' => PaymentConstants::INVOICE_CREDIT,
                'amount' => $order->total_price,
                'order_line_id' => $order->orderLines[0]->order_line_id,
            ];
        $i = 1;
        foreach ($order->orderlines as &$orderLine) {
            if ($orderLine->item->itemable?->insurance) {
                $invoices[$i] = $invoiceData;
                $invoices[$i]['type'] = PaymentConstants::INVOICE_DEBIT;
                $invoices[$i]['amount'] = $orderLine->item->itemable->insurance;
                $invoices[$i]['orderline_id'] = $orderLine->id;
                $i++;
            }
        }
        foreach ($invoices as &$invoice) {
            if (isset($invoice['id']) && $invoice['id'])
                $this->update($invoice['id'], $invoice);
            else {
                $inv = $this->create($invoice);
                $invoice['reference_id'] = $inv->reference_id;
                $invoice['id'] = $inv->id;
            }
        }
        // The reservation cache was built from the order line (before the coupon and
        // invoices existed), so rebuild invoices AND prices from the saved invoices.
        if ($reservation)
            app(ReservationRepository::class)->setReservationInvoicesCashedData($reservation->id);
    }

    public function pay($referenceNumber)
    {
        $invoice = $this->model->findOrFail(['reference_id' => $referenceNumber]);
        $invoice->update(["payment_type" => PaymentConstants::TYPE_ONLINE]);
        $paymentService = new PaymentService(new Hesabe());
        $paymentService->checkout($invoice->reference_id);
    }

    public function filter(Request $request)
    {
        $branchId = request()->route('branchId');
        $businessId = request()->route('businessId');
        $business = Business::find($businessId);
        $query = $this->model->query()->leftJoin('reservations', 'reservations.id', '=', 'invoices.reservation_id')
            ->with('forUser')
            ->select('invoices.*', 'reservations.status as reservation_status');
        if ($request->has('reference_id'))
            $query->where('reference_id', $request->reference_id);
        if ($request->has('amount'))
            $query->where('amount', $request->amount);
        if ($request->has('status'))
            $query->where('invoices.status', $request->status);
        if ($request->has('type'))
            $query->where('type', $request->type);
        if ($request->has('payment_type'))
            $query->where('payment_type', $request->payment_type);
        if ($request->has('reservable_id'))
            $query->where('reservable_id', $request->reservable_id);
        if ($request->has('invoice_by_id'))
            $query->where('invoice_by_id', $request->invoice_by_id);
        if ($request->has('invoice_for_id'))
            $query->where('invoice_for_id', $request->invoice_for_id);
        if ($request->has('reservation_status'))
            $query->where('reservation_status', $request->reservation_status );

        // carbon date end of day business to utc TZ
        if ($request->has('from') && $request->has('to')) {
            $from = businessToUtcConverter($request->from, $business);
            $toEOD = Carbon::parse($request->to)->endOfDay();
            $to = businessToUtcConverter($toEOD, $business);
            $query->whereBetween('invoices.created_at', [$from, $to]);
        }

        if ($request->has('paid_from') && $request->has('paid_to')) {
            $paidFrom = businessToUtcConverter($request->paid_from, $business);
            $paidToEOD = Carbon::parse($request->paid_to)->endOfDay();
            $paidTo = businessToUtcConverter($paidToEOD, $business);
            $query->whereBetween('paid_at', [$paidFrom, $paidTo]);
        }
        $sortBy = request('sortBy', 'id');
        $sortType = request('sortType', 'desc');
        $query = $query->where([
            'invoices.branch_id' => $branchId,
            'invoices.business_id' => $businessId
        ])->orderBy($sortBy, $sortType);
        return $query;
    }

    public function getInvoices(Request $request)
    {
        return $this->filter($request)->paginate(request('per-page', 15));
    }

    public function exportInvoices(Request $request)
    {
        $data = $this->filter($request)->get()->toArray();
        $report = new InvoicesExport();
        $timeNow = Carbon::now()->format('Y-m-d_H-i-s');
        return app(ExcelExportService::class)->download(
            'invoices_'.$timeNow.'.xlsx',
            $report->headers(),
            $report->rows($data)
        );
    }



}
