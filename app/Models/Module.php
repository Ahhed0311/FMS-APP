<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A module (no parent) groups sub-modules; each sub-module has one permission
 * that roles are given through role_permissions.
 */
class Module extends Model
{
    protected $fillable = [
        'name',
        'parent_id',
        'sort_order',
        'icon',
    ];

    public function parent()
    {
        return $this->belongsTo(Module::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(Module::class, 'parent_id')->orderBy('sort_order');
    }

    public function permission()
    {
        return $this->hasOne(Permission::class);
    }

    /** Top-level modules only. */
    public function scopeTopLevel(Builder $query): Builder
    {
        return $query->whereNull('parent_id')->orderBy('sort_order');
    }
}
