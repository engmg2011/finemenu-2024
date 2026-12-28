<?php

namespace App\Http\Controllers;

use App;
use App\Constants\AuditServices;
use App\Constants\MobileAppSettings;
use App\Constants\PaymentConstants;
use App\Http\Resources\DataResource;
use App\Models\Invoice;
use App\Models\Order;
use App\Repository\Eloquent\InvoiceRepository;
use App\Repository\Eloquent\ReservationRepository;
use App\Repository\Eloquent\SettingRepository;
use App\Repository\InvoiceRepositoryInterface;
use App\Services\AuditService;
use App\Services\HotelBookingService;
use Exception;
use Illuminate\Http\Request;

// Fixing arabic in pdf file
require_once base_path('app/ar-php/src/Arabic.php');
use ArPHP\I18N\Arabic;


class InvoicesController extends Controller
{

    public function __construct(protected InvoiceRepositoryInterface $repository)
    {
    }

    public function index()
    {
        $ordersList = $this->repository->list();
        return DataResource::collection($ordersList);
    }

    public function filter(Request $request)
    {
        if (request('export') == 'true')
            return $this->repository->exportInvoices($request);

        return DataResource::collection($this->repository->getInvoices($request));
    }

    public function userInvoices()
    {
        $conditions = [['invoice_for_id' => auth('sanctum')->id()]];
        return DataResource::collection($this->repository->list($conditions));
    }

    public function show()
    {
        // Route params are passed by position, so a `$id` argument received the businessId
        $id = request()->route('id');
        $this->branchInvoice($id);
        return \response()->json($this->repository->get($id));
    }

    /** The invoice, only if it belongs to the branch in the URL. */
    private function branchInvoice($id): Invoice
    {
        return Invoice::where(['business_id' => request()->route('businessId'), 'branch_id' => request()->route('branchId')])->findOrFail($id);
    }

    public function showForInvoiceOwner()
    {
        // Route params are passed by position, so a `$id` argument received the businessId
        $id = request()->route('id');
        Invoice::where('invoice_for_id', auth('sanctum')->id())->findOrFail($id);
        return \response()->json($this->repository->get($id));
    }

    public function create(Request $request)
    {
        return \response()->json($this->repository->create($request->all()));
    }


    public function branchList($businessId)
    {
        $branchId = \request()->route('branchId');
        return DataResource::collection($this->repository->list([["branch_id" =>$branchId]]));
    }


    public function update(Request $request)
    {
        $id = \request()->route('id');
        $this->branchInvoice($id);
        return \response()->json($this->repository->update($id, $request->all()));
    }


    public function destroy($businessId, $branchId, $id)
    {
        $invoice = $this->branchInvoice($id);
        $reservation_id = $invoice->reservation_id;
        $deleted = $this->repository->delete($id);
        AuditService::log(AuditServices::Invoices, $id,"Deleted invoice " . $invoice->id,
            $invoice->business_id, $invoice->branch_id);
        if ($invoice->type === PaymentConstants::INVOICE_DEBIT && $invoice->order_id)
            Order::find($invoice->order_id)?->syncRefundFromInvoices();
        if ($reservation_id)
            app(ReservationRepository::class)->setReservationInvoicesCashedData($reservation_id);
        return \response()->json($deleted);
    }

    public function showInvoice($referenceId)
    {
        return $this->invoiceView($referenceId);
    }

    public function download($referenceId){

        $html = $this->invoiceView($referenceId)->render();

        $Arabic = new Arabic();

        $p = $Arabic->arIdentify($html);

        for ($i = count($p)-1; $i >= 0; $i-=2) {
            $utf8ar = $Arabic->utf8Glyphs(substr($html, $p[$i-1], $p[$i] - $p[$i-1]));
            $html   = substr_replace($html, $utf8ar, $p[$i-1], $p[$i] - $p[$i-1]);
        }
        $pdf = \App::make('dompdf.wrapper');
        $pdf->loadHTML($html);
        return $pdf->setOptions(['isHtml5ParserEnabled' => true, 'auto_language_detection'  => true,])
            ->download('invoice.pdf',array('Attachment'=>0));
    }

    private function invoiceView($referenceId)
    {
        $data = $this->invoiceViewData($referenceId);
        return view($data['invoice']->reservation ? 'invoice' : 'order-invoice', $data);
    }

    private function invoiceViewData($referenceId): array
    {
        App::setLocale(request('lang', 'en'));

        $invoice = Invoice::with(InvoiceRepository::Relations)
            ->where('reference_id', $referenceId)->firstOrFail();

        $paymentHintSetting = app(SettingRepository::class)
            ->getMobileAppSettingByKey($invoice->branch_id, MobileAppSettings::PaymentHint);
        $paymentHint = $paymentHintSetting ? (___($paymentHintSetting, App::getLocale())["description"] ?? null) : null;
        if (!$invoice->description)
            $invoice->description = $paymentHint;

        if (!$invoice->reservation)
            return compact('invoice');

        $reservation = $invoice['reservation'];
        $reservable = $invoice['reservation']['data']['reservable'];
        $divStyle = "background-color:#f0f0f0;border-radius:5px;padding:5px;margin:5px 5px;font-size: 1rem";

        $invoicesList = $invoice->reservation->invoices
            ->reject(fn($inv) => $inv->status === PaymentConstants::INVOICE_CANCELED
                && $inv->description === HotelBookingService::DATES_CHANGED);
        $invoices = $invoicesList->reject(fn($inv) => $inv->id == $invoice->id)->prepend($invoice);

        $totalCredit = $invoicesList
            ->filter(fn($inv) => $inv->type == PaymentConstants::INVOICE_CREDIT)
            ->sum('amount');
        $totalDebit = $invoicesList
            ->filter(fn($inv) => $inv->type == PaymentConstants::INVOICE_DEBIT)
            ->sum('amount');
        $rentAmount = $totalCredit - $totalDebit;
        // Refunds for removed hotel nights aren't insurance
        $nightsRefund = $invoicesList
            ->filter(fn($inv) => $inv->type == PaymentConstants::INVOICE_DEBIT
                && $inv->description === HotelBookingService::DATES_CHANGED)
            ->sum('amount');
        $totalDebit -= $nightsRefund;

        return compact(
            'invoice',
            'reservation',
            'reservable',
            'divStyle',
            'rentAmount',
            'totalCredit',
            'totalDebit',
            'nightsRefund',
            'invoices'
        ) + ['imageData' => $this->invoiceLogoImageData($invoice)];
    }

    private function invoiceLogoImageData(Invoice $invoice): ?string
    {
        $logoSetting = isset($invoice->reservation->business->settings)
            ? collect($invoice->reservation->business->settings)->firstWhere('key', 'Logo')
            : [];

        if (empty($logoSetting['data'][0]['src']))
            return null;

        $avatarUrl = $logoSetting['data'][0]['src'];
        $storageUrl = str_replace("http://", "https://", url('/storage'));
        $avatarUrl = str_replace($storageUrl, "/app/public", $avatarUrl);
        $avatarUrl = storage_path($avatarUrl);
        $contextOptions = [
            "ssl" => [
                "verify_peer" => false,
                "verify_peer_name" => false,
            ],
        ];
        $type = pathinfo($avatarUrl, PATHINFO_EXTENSION);

        try {
            $avatarData = file_get_contents($avatarUrl, false, stream_context_create($contextOptions));
            return 'data:image/' . $type . ';base64,' . base64_encode($avatarData);
        } catch (Exception $e) {
            \Log::error("Can't get content for : " . $avatarUrl);
            return null;
        }
    }

}
