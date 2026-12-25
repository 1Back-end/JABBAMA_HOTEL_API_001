<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class ComplementComposition extends Model
{
    use HasFactory, SoftDeletes,HasUuids;

    protected $table = 'complements_compositions';

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'uuid',
        'commplements_restaurant_uuid',
        'warehouse_uuid',
        'created_by',
        'updated_by',
    ];

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
        });
    }

    public function complement()
    {
        return $this->belongsTo(
            ConfigurationsComplement::class,
            'commplements_restaurant_uuid',
            'uuid'
        );
    }

    public function items()
    {
        return $this->hasMany(
            ComplementCompositionItem::class,
            'complement_uuid',
            'uuid'
        );
    }

    public function warehouse()
    {
        return $this->belongsTo(
            Warehouse::class,
            'warehouse_uuid',
            'uuid'
        );
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
