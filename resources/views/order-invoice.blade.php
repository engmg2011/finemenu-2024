<?php

use App\Constants\PaymentConstants;

/** Invoice of an order without a reservation, e.g. restaurant meals */
$isArabic = App::currentLocale() === 'ar';
$name = function ($locales) {
    $locales = collect($locales);
    return ($locales->firstWhere('locale', App::currentLocale()) ?? $locales->first())['name'] ?? '';
};

?><!doctype html>
<html lang="{{ App::currentLocale() }}">
<head>
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8"/>
    <title>{{ __("invoices.Invoice") }} - {{ $invoice->reference_id }}</title>
    <style>
        html { font-size: 12px; text-transform: uppercase; }
        body { font-family: DejaVu Sans, serif; /* To Accept Arabic */ background-color: #fff; color: #000; }
        h2 { background: #ccc; padding: 8px; font-size: 1.2rem; margin-top: 0; }
        p { padding: 0 8px; }
    </style>
</head>
<body style="{{ $isArabic ? 'direction:rtl; text-align:right' : 'direction:ltr; text-align:left' }}">
<div style="background-color:#f0f0f0;border-radius:5px;padding:5px;margin:5px;">
    <h2>
        {{ $name($invoice->branch?->locales) }} - {{ __("invoices.Invoice") }} #{{ $invoice->id }}
        <a style="float: {{ $isArabic ? 'left' : 'right' }}"
           href="{{ url()->current() }}?lang={{ $isArabic ? 'en' : 'ar' }}">{{ $isArabic ? 'English' : 'عربي' }}</a>
    </h2>
    @foreach($invoice->order?->orderLines ?? [] as $line)
        <p>{{ $name($line->data['item']['locales'] ?? []) }} × {{ $line->count ?? 1 }}:
            <b>{{ $line->total_price }} {{ __("invoices.KWD") }}</b></p>
    @endforeach
    <hr/>
    <p>{{ __("invoices.Amount") }}: <b>{{ $invoice->amount }} {{ __("invoices.KWD") }}</b></p>
    <p>{{ __("invoices.Status") }}:
        <b>{{ $invoice->status === PaymentConstants::INVOICE_PAID ? __("invoices.Paid") : __("invoices.Unpaid") }}</b></p>
    @if($invoice->paid_at)
        <p>{{ __("invoices.Paid AT") }}: <b>{{ utcToBusinessConverter($invoice->paid_at, $invoice->business_id) }}</b></p>
    @endif
    <p>{{ __("invoices.REFERENCE ID") }}: <b>### {{ $invoice->reference_id }} ###</b></p>
    <p>{{ __("invoices.Customer Name") }}: <b>{{ $invoice->forUser?->name }}</b></p>
    <p>{{ __("invoices.Customer Email") }}: <b>{{ $invoice->forUser?->email }}</b></p>
    @if($invoice->description)
        <p>{{ __("invoices.Payment note") }}: <b>{{ $invoice->description }}</b></p>
    @endif
</div>
</body>
</html>
