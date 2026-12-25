<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Invoice extends Model
{
    use HasFactory;

    protected $fillable = ['user_id', 'training_id', 'order_number', 'status', 'amount', 'is_canceled', 'user_type', 'is_refunded', 'net_amount',
        'paid_amount', 'payment_method', 'payment_status', 'payment_order_id'];
}
