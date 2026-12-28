<?php

namespace App\Models;

use App\Constants\PaymentConstants;

use App\Traits\Discountable;
use App\Traits\Localizable;
use App\Traits\Priceable;
use Eloquent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * App\Models\Order
 *
 * @property int $id
 * @property string|null $note
 * @property string|null $scheduled_at
 * @property int $user_id
 * @property string $orderable_type
 * @property int $orderable_id
 * @property string|null $status
 * @property bool $paid
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property int|null $device_id
 * @property array|null $delivery_address
 * @property float $total_price
 * @property float $subtotal_price
 * @property-read \App\Models\Device|null $device
 * @property-read Collection<int, \App\Models\Discount> $discounts
 * @property-read int|null $discounts_count
 * @property-read Collection<int, \App\Models\Invoice> $invoices
 * @property-read int|null $invoices_count
 * @property-read Collection<int, \App\Models\Locales> $locales
 * @property-read int|null $locales_count
 * @property-read Collection<int, \App\Models\OrderLine> $orderLines
 * @property-read int|null $order_lines_count
 * @property-read Model|\Eloquent $orderable
 * @property-read Collection<int, \App\Models\Price> $prices
 * @property-read int|null $prices_count
 * @property-read \App\Models\User $user
 * @method static Builder|Order newModelQuery()
 * @method static Builder|Order newQuery()
 * @method static Builder|Order query()
 * @method static Builder|Order whereCreatedAt($value)
 * @method static Builder|Order whereDeliveryAddress($value)
 * @method static Builder|Order whereDeviceId($value)
 * @method static Builder|Order whereId($value)
 * @method static Builder|Order whereNote($value)
 * @method static Builder|Order whereOrderableId($value)
 * @method static Builder|Order whereOrderableType($value)
 * @method static Builder|Order wherePaid($value)
 * @method static Builder|Order whereScheduledAt($value)
 * @method static Builder|Order whereStatus($value)
 * @method static Builder|Order whereSubtotalPrice($value)
 * @method static Builder|Order whereTotalPrice($value)
 * @method static Builder|Order whereUpdatedAt($value)
 * @method static Builder|Order whereUserId($value)
 * @mixin Eloquent
 */
class Order extends Model
{
    use \App\Tenancy\BelongsToTenant;
    use HasFactory, Localizable, Priceable, Discountable;

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        // business_id follows the orderable: a branch's business, or the business itself.
        // While a tenant is set, the branch lookup is scoped, so an order can't be placed
        // on another business's branch. Package (subscription) orders stay platform level.
        static::saving(function (Order $order) {
            if ($order->business_id !== null && !$order->isDirty(['orderable_type', 'orderable_id'])) {
                return;
            }
            if ($order->orderable_type === Branch::class && $order->orderable_id) {
                $branch = Branch::find($order->orderable_id);
                if (!$branch) {
                    if (\App\Tenancy\TenantContext::active())
                        abort(404, 'Branch not found');
                    return;
                }
                $order->business_id = $branch->business_id;
            } elseif ($order->orderable_type === Business::class && $order->orderable_id) {
                $order->business_id = (int) $order->orderable_id;
            }
        });

        // Covers every way an order becomes paid: Hesabe redirect, Hesabe webhook, staff update.
        static::updated(function (Order $order) {
            if ($order->coupon_code_id && $order->wasChanged('paid') && $order->paid) {
                app(\App\Repository\CouponRepositoryInterface::class)->confirmRedemption($order->id);
            }
            if ($order->wasChanged('paid') && $order->paid
                && $order->orderable?->business?->type === \App\Constants\BusinessTypes::HOTEL) {
                app(\App\Services\HotelBookingService::class)->completeReservations($order->id);
            }
        });
    }
    protected $casts = [
        'paid'             => 'boolean',
        'delivery_address' => 'json',
        'coupon_data'      => 'array',
        'discount_amount'  => 'float',
        'refund_amount'    => 'float',
        'refunded_amount'  => 'float',
    ];

    /**
     * @return HasMany
     */
    public function orderLines(): HasMany
    {
        return $this->hasMany(OrderLine::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function orderable()
    {
        return $this->morphTo();
    }

    public function device()
    {
        return $this->belongsTo(Device::class);
    }

    public function invoices()
    {
        return $this->hasMany(Invoice::class);
    }

    public function coupon()
    {
        return $this->belongsTo(\App\Models\Coupon::class);
    }

    /**
     * Refund fields mirror the order's debit invoices (money to return, e.g. chalet insurance):
     *  refund_amount   = all debits (what should be returned)
     *  refunded_amount = paid debits (what was actually returned)
     *  refund_status   = none (nothing paid) | partial (some paid) | full (all paid)
     */
    public function syncRefundFromInvoices(): void
    {
        $debits = $this->invoices()
            ->where('type', PaymentConstants::INVOICE_DEBIT)
            ->where('status', '!=', PaymentConstants::INVOICE_CANCELED)
            ->get();
        $paid = $debits->where('status', PaymentConstants::INVOICE_PAID);

        $status = PaymentConstants::REFUND_NONE;
        if ($paid->isNotEmpty())
            $status = $paid->count() === $debits->count()
                ? PaymentConstants::REFUND_FULL
                : PaymentConstants::REFUND_PARTIAL;

        $this->update([
            'refund_amount'   => round($debits->sum('amount'), 3),
            'refunded_amount' => round($paid->sum('amount'), 3),
            'refund_status'   => $status,
        ]);
    }

    public function couponCode()
    {
        return $this->belongsTo(\App\Models\CouponCode::class);
    }
}
