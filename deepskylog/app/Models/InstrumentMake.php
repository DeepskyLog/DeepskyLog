<?php

namespace App\Models;

use App\Traits\ClearsResponseCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InstrumentMake extends Model
{
    use ClearsResponseCache;

    protected $fillable = [
        'name',
    ];

    public function instruments(): HasMany
    {
        return $this->hasMany(Instrument::class, 'make_id');
    }
}
