<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PhotographerTravelFee extends Model
{
    protected $fillable = ['user_id', 'zone', 'amount'];

    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }
}