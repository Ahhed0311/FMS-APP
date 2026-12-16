<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modules and sub-modules for role permissions.
 *
 * A module (parent_id null) groups sub-modules, and each sub-module is tied to
 * exactly one permission through permissions.module_id. Roles still get access
 * through role_permissions, so nobody's access changes here.
 *
 * The tree is written out below rather than read from config/permissions.php,
 * so this migration does the same thing whenever it runs.
 */
return new class extends Migration
{
    /** Module name => [permission label => sub-module name], in display order. */
    private array $tree = [
        'Dashboard' => [
            'dashboard' => 'Dashboard',
        ],
        'Drafts' => [
            'drafts' => 'Drafts',
        ],
        'Alerts' => [
            'alerts' => 'Alerts',
        ],
        'General' => [
            'users'       => 'Users',
            'roles'       => 'Roles',
            'cities'      => 'Cities',
            'stations'    => 'Stations',
            'ibc_centers' => 'IBC Centers',
        ],
        'Master Data' => [
            'vehicles'            => 'Vehicles',
            'drivers'             => 'Drivers',
            'vendors'             => 'Vendors',
            'insurance_companies' => 'Insurance Companies',
        ],
        'Product Management' => [
            'brands'     => 'Brands',
            'categories' => 'Categories',
        ],
        'Fleet Transaction' => [
            'daily_mileages'        => 'Daily Mileages',
            'daily_mileage_reports' => 'Daily Mileage Reports',
            'daily_fuels'           => 'Daily Fuels',
            'daily_fuel_reports'    => 'Daily Fuel Reports',
        ],
        'Inventory Management' => [
            'warehouses'                 => 'Warehouses',
            'assigned_inventory'         => 'Assigned Inventory',
            'products'                   => 'Products',
            'master_warehouse_inventory' => 'Master Warehouse Inventory',
            'purchases'                  => 'Purchases',
            'suppliers'                  => 'Suppliers',
            'issues'                     => 'Issues',
        ],
        'Accidents' => [
            'accident_details' => 'Accident Details',
            'accident_reports' => 'Accident Reports',
        ],
        'Accounts' => [
            'salaries'        => 'Salaries',
            'advances'        => 'Advances',
            'invoices'        => 'Invoices',
            'client_invoices' => 'Client Invoices',
            'cash_payments'   => 'Cash Payments',
            'bank_payments'   => 'Bank Payments',
        ],
        'Vehicle Maintenance' => [
            'vehicle_maintenances'               => 'Vehicle Maintenances',
            'vehicle_maintenance_reports'        => 'Vehicle Maintenance Reports',
            'vehicle_maintenance_configurations' => 'Vehicle Maintenance Configurations',
        ],
        'Attendance' => [
            'driver_attendances'  => 'Driver Attendances',
            'vehicle_attendances' => 'Vehicle Attendances',
            'whatsapp_attendance' => 'WhatsApp Attendance',
        ],
    ];

    public function up(): void
    {
        Schema::create('modules', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->foreignId('parent_id')->nullable()->constrained('modules')->restrictOnDelete();
            $table->unsignedInteger('sort_order')->default(0);
            $table->string('icon')->nullable();
            $table->timestamps();
        });

        Schema::table('permissions', function (Blueprint $table) {
            $table->foreignId('module_id')->nullable()->after('label')
                ->constrained('modules')->nullOnDelete();
        });

        $now = now();
        $moduleOrder = 0;

        foreach ($this->tree as $moduleName => $subModules) {
            $moduleId = DB::table('modules')->insertGetId([
                'name'       => $moduleName,
                'parent_id'  => null,
                'sort_order' => ++$moduleOrder,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $subOrder = 0;
            foreach ($subModules as $label => $subName) {
                $subModuleId = DB::table('modules')->insertGetId([
                    'name'       => $subName,
                    'parent_id'  => $moduleId,
                    'sort_order' => ++$subOrder,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $permissionId = DB::table('permissions')->where('label', $label)->value('id');

                if ($permissionId) {
                    DB::table('permissions')->where('id', $permissionId)
                        ->update(['module_id' => $subModuleId, 'updated_at' => $now]);
                } else {
                    // Not granted to any role: an admin ticks it when wanted.
                    DB::table('permissions')->insert([
                        'name'       => str_replace('_', ' ', $label),
                        'label'      => $label,
                        'module_id'  => $subModuleId,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::table('permissions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('module_id');
        });

        // Sub-modules point at their parent with ON DELETE RESTRICT, which
        // SQLite applies while dropping the table, so lift the checks.
        Schema::withoutForeignKeyConstraints(fn () => Schema::dropIfExists('modules'));
    }
};
