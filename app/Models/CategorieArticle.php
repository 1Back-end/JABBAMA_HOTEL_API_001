<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class CategorieArticle extends Model
{
    use HasFactory, SoftDeletes,HasUuids;

    protected $table = 'categories_articles';
    protected $primaryKey = 'uuid';
    public $incrementing = false;
    protected $keyType = 'string';
    protected static bool $loggingActivity = false;

    protected $fillable = [
        'name',
        'description',
        'parent_uuid',
        'created_by',
        'updated_by',
    ];

    protected static function booted()
    {
        static::creating(function ($model) {
            if (!$model->uuid) {
                $model->uuid = (string) Str::uuid();
            }
        });
        static::created(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $model->categoryLabel();
            $actorId = $model->created_by ?? auth()->id();

            $model->recordActivity("Création de la catégorie « {$label} »", $actorId);
        });

        static::updated(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $changes = $model->getChanges();
            unset($changes['updated_at'], $changes['updated_by']);

            if (empty($changes)) {
                return;
            }

            $label = $model->categoryLabel();
            $actorId = $model->updated_by ?? auth()->id();

            $model->recordActivity("Modification de la catégorie d'articles « {$label} »", $actorId);
        });

        static::deleted(function (self $model): void {
            if (static::$loggingActivity) {
                return;
            }

            $label = $model->categoryLabel();
            $actorId = $model->updated_by ?? auth()->id();

            $description = $model->isForceDeleting()
                ? "Suppression définitive de la catégorie d'articles « {$label} »"
                : "Suppression de la catégorie d'articles « {$label} »";

            $model->recordActivity($description, $actorId);
        });
    }

    public function parent()
    {
        return $this->belongsTo(CategorieArticle::class, 'parent_uuid', 'uuid');
    }

    public function children()
    {
        return $this->hasMany(CategorieArticle::class, 'parent_uuid', 'uuid');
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
