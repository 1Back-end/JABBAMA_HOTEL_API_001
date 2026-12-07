<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class ProductPoint extends Pivot
{
    use HasFactory, SoftDeletes;

    protected $table = 'produit_point';

    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'uuid',
        'produit_uuid',
        'point_uuid',
        'quantity',
        'is_active',
        'created_by',
        'updated_by',
        'stocks_minimal'
    ];

    public function product()
    {
        return $this->belongsTo(Product::class, 'produit_uuid', 'uuid');
    }

    public function point()
    {
        return $this->belongsTo(Warehouse::class, 'point_uuid', 'uuid');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by', 'id');
    }
    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by', 'id');
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });

        static::saving(function (self $model) {
            $model->preventNegativeStock();
        });
    }

    public function preventNegativeStock(): void
    {
        if ($this->quantity !== null && (float) $this->quantity < 0) {
            throw new DomainException(
                "Stock négatif interdit pour le produit ({$this->produit_uuid}) sur le point ({$this->point_uuid})."
            );
        }
    }

}
