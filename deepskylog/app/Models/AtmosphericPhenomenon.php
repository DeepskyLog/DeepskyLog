<?php

namespace App\Models;

use App\Services\Atmosphere\AtmosphericPhenomena;
use Illuminate\Database\Eloquent\Model;

/**
 * An atmospheric phenomenon (a halo, a rainbow, noctilucent clouds, ...), a row
 * made by AtmosphericPhenomena::sync(). `name` is the English name; label() the
 * name in the language of the site.
 */
class AtmosphericPhenomenon extends Model
{
    protected $table = AtmosphericPhenomena::TABLE;

    protected $guarded = [];

    public function label(): string
    {
        return AtmosphericPhenomena::label($this->slug);
    }

    public function description(): string
    {
        return AtmosphericPhenomena::description($this->slug);
    }

    /** @return array{type: string, table: string, key: string} as ObjectFollow and the observations key it */
    public function target(): array
    {
        return ['type' => AtmosphericPhenomena::TARGET_TYPE, 'table' => AtmosphericPhenomena::TABLE, 'key' => $this->slug];
    }
}
