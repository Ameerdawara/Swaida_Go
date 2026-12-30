<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SubscriptionChange extends Model
{
    protected $fillable = [
        'subscription_id', 'changed_by',
        'old_annual', 'new_annual', 'old_monthly', 'new_monthly',
        'effective_year', 'effective_month', 'affected_months',
    ];

    public function subscription()
    {
        return $this->belongsTo(Subscription::class);
    }
}
