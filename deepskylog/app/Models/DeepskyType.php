<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeepskyType extends Model
{
    // Table name follows Laravel convention: deepskytypes
    public $timestamps = false;
    public $table = 'deepskytypes';
    
    protected $fillable = [
        'code',
        'name',
        'description',
    ];

    protected $primaryKey = 'code';
    public $incrementing = false;
    protected $keyType = 'string';

    /**
     * The name of an object type in the reader's language: a name of this
     * table, or a type of the search index such as "comet" or "lunar_feature".
     */
    public static function label(?string $type): string
    {
        $type = trim((string) $type);

        return $type === '' ? '' : (string) __(ucfirst(str_replace('_', ' ', $type)));
    }
}
