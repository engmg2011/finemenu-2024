<?php

namespace App\Models;

use App\Traits\Localizable;
use App\Traits\Mediable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/** A branch page. Owned by one business (business_id): see BelongsToTenant. */
class Page extends Model
{
    use HasFactory, Localizable, Mediable, \App\Tenancy\BelongsToTenant;
    protected $guarded = ['id', 'created_at', 'updated_at'];
}
