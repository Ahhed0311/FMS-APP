<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Role extends Model
{
    /** @use HasFactory<\Database\Factories\RoleFactory> */
    use HasFactory;
    protected $table = 'roles';

    // Mass assignable fields
    protected $fillable = [
        'name',
        'slug',
        'description',
    ];

    /**
     * Roles the code looks up by slug (role:... routes, dashboards, warehouse
     * and maintainer screens). They must not be deleted.
     */
    public const SYSTEM_SLUGS = ['admin', 'master-warehouse', 'sub-warehouse', 'maintainer'];

    public function isSystem(): bool
    {
        return in_array($this->slug, self::SYSTEM_SLUGS, true);
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }


    public function permissions()
    {
        return $this->belongsToMany(
            Permission::class,
            'role_permissions',
            'role_id',
            'permission_id'
        );
    }
}
