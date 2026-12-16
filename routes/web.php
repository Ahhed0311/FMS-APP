<?php

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Session;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AlertController;
use App\Http\Controllers\IssueController;
use App\Http\Controllers\SalaryController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\JobCartController;
use App\Http\Controllers\Admin\IbcController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Admin\CityController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\BrandController;
use App\Http\Controllers\Admin\DriverController;
use App\Http\Controllers\Admin\ExpiredDriversDataTableController;
use App\Http\Controllers\Admin\ExpiredVehiclesDataTableController;
use App\Http\Controllers\Admin\VendorController;
use App\Http\Controllers\MileageAlertController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\TrackingController;
use App\Http\Controllers\WhatsAppAttendanceController;
use App\Http\Controllers\WhatsAppWebhookController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\StationController;
use App\Http\Controllers\Admin\VehicleController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\LocationController;
use App\Http\Controllers\Admin\PurchaseController;
use App\Http\Controllers\Admin\SupplierController;
use App\Http\Controllers\RolePermissionController;
use App\Http\Controllers\UserPermissionController;
use App\Http\Controllers\Admin\CountriesController;
use App\Http\Controllers\Admin\DailyFuelController;
use App\Http\Controllers\Admin\WarehouseController;
use App\Http\Controllers\EmployeeAdvanceController;
use App\Http\Controllers\MasterwarehouseController;
use App\Http\Controllers\Admin\MaintainerController;
use App\Http\Controllers\Admin\WarehousesController;
use App\Http\Controllers\Auth\CustomLoginController;
use App\Http\Controllers\InventoryRequestController;
use App\Http\Controllers\Admin\BankPaymentController;
use App\Http\Controllers\Admin\CashPaymentController;
use App\Http\Controllers\Admin\LedderMakerController;
use App\Http\Controllers\Admin\ProductListController;
use App\Http\Controllers\Admin\DailyMileageController;
use App\Http\Controllers\Admin\ClientInvoiceController;
use App\Http\Controllers\Admin\AccidentDetailController;
use App\Http\Controllers\Admin\AccidentReportController;
use App\Http\Controllers\Admin\TrackerMileageController;
use App\Http\Controllers\Admin\DailyFuelReportController;
use App\Http\Controllers\Admin\InventoryDemandController;
use App\Http\Controllers\Admin\DailyFuelMileageController;
use App\Http\Controllers\Admin\InsuranceCompanyController;
use App\Http\Controllers\Admin\DriversAttendanceController;
use App\Http\Controllers\Admin\InventoryDispatchController;
use App\Http\Controllers\Admin\DailyMileageReportController;
use App\Http\Controllers\Admin\InventoryWarehouseController;
use App\Http\Controllers\Admin\VehicleMaintenanceController;
use App\Http\Controllers\Admin\VehicleMaintenanceConfigurationController;
use App\Http\Controllers\Admin\VehiclesAttendanceController;
use App\Http\Controllers\Admin\InventoryLargerReportController;
use App\Http\Controllers\Admin\MasterWarehouseInventoryController;
use App\Http\Controllers\Admin\VehicleMaintenanceReportController;

Route::get('/', function () {

    if (Auth::check()) {
        return redirect()->route('admin.index');
    }
    return redirect()->route('login');
});


Route::get('/run-migration/{name}', function ($name) {
    // Execute the migration command
    $output = Artisan::call("migrate --path=database/migrations/$name.php");

    return response()->json([
        'message' => "Migration $name executed successfully!",
        'output' => Artisan::output()
    ]);
});

Route::middleware('guest')->group(function () {
    Route::get('/login', function () {
        if (Auth::check()) {
            return redirect()->route('admin.index');
        }
        return app(CustomLoginController::class)->showLoginForm();
    })->name('login');

    Route::post('/login', [CustomLoginController::class, 'login']);
});

Route::post('/logout', function () {
    Auth::logout();
    return redirect()->route('login');
})->name('logout');

/*
 * The WhatsApp Cloud API webhook. No login, because Meta has none to give:
 * the GET is verified against WHATSAPP_VERIFY_TOKEN and every POST against the
 * X-Hub-Signature-256 HMAC, and both are refused outright while the matching
 * .env values are missing. It is also exempt from CSRF in bootstrap/app.php.
 *
 * Nothing it receives becomes attendance; it only queues lines for review.
 */
Route::get('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'verify'])
    ->name('whatsapp.webhook.verify');
Route::post('/webhooks/whatsapp', [WhatsAppWebhookController::class, 'receive'])
    ->name('whatsapp.webhook.receive');

Route::get('/admin/dashboard', [AdminController::class, 'index'])
    ->middleware(['auth', 'can:access-admin-dashboard'])
    ->name('admin.index');

Route::get('users/getmanagers', [UserController::class, 'getManagers'])
    ->name('users.getmanagers');

Route::middleware(['auth'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard.index');
    Route::get('/dashboard/expired-drivers', [ExpiredDriversDataTableController::class, 'index'])->name('dashboard.expiredDrivers');
    Route::get('/dashboard/expired-drivers/export', [ExpiredDriversDataTableController::class, 'export'])->name('dashboard.expiredDrivers.export');
    Route::get('/dashboard/expired-vehicles', [ExpiredVehiclesDataTableController::class, 'index'])->name('dashboard.expiredVehicles');
    Route::get('/dashboard/expired-vehicles/export', [ExpiredVehiclesDataTableController::class, 'export'])->name('dashboard.expiredVehicles.export');


    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/maintenance-alerts', [NotificationController::class, 'maintenanceAlerts']);
    Route::get('/notifications/master-data-alerts', [NotificationController::class, 'masterDataAlerts']);
    Route::post('/notifications/{id}/done', [NotificationController::class, 'markAsDone']);
    Route::get('/notifications/driver-alerts', [NotificationController::class, 'driverAlerts']);

    // Drafts Management
    Route::get('/drafts', [App\Http\Controllers\Admin\DraftController::class, 'index'])->name('drafts.index');
    Route::get('/drafts/{draft}/edit', [App\Http\Controllers\Admin\DraftController::class, 'edit'])->name('drafts.edit');
    Route::delete('/drafts/{draft}', [App\Http\Controllers\Admin\DraftController::class, 'destroy'])->name('drafts.destroy');
    Route::get('/drafts/download/{path}', [App\Http\Controllers\Admin\DraftController::class, 'downloadFile'])->name('drafts.download');
    Route::get('/drafts/view/{path}', [App\Http\Controllers\Admin\DraftController::class, 'viewFile'])->name('drafts.view');
    Route::post('/drafts/{draft}/remove-file', [App\Http\Controllers\Admin\DraftController::class, 'removeFile'])->name('drafts.removeFile');


    // Users are deactivated, never deleted.
    Route::patch('users/{user}/toggle-status', [UserController::class, 'toggleStatus'])
        ->name('users.toggle-status');
    Route::resource('users', UserController::class)->except('destroy');
    Route::resource('cities', CityController::class);
    Route::resource('stations', StationController::class);
    Route::resource('ibcCenters', IbcController::class);





    Route::resource('vehicles', VehicleController::class);
    Route::post('vehicles/destroyMultiple', [VehicleController::class, 'destroyMultiple'])->name('vehicles.destroyMultiple');
    Route::resource('drivers', DriverController::class);
    Route::post('drivers/destroyMultiple', [DriverController::class, 'destroyMultiple'])->name('drivers.destroyMultiple');
    Route::resource('vendors', VendorController::class);
    Route::resource('insurance-companies', InsuranceCompanyController::class);

    Route::resource('brands', BrandController::class);
    Route::resource('categories', CategoryController::class);
    // Fleet Transactions
    Route::post('dailyMileages/destroyMultiple', [DailyMileageController::class, 'destroyMultiple'])->name('dailyMileages.destroyMultiple');
    Route::get('dailyMileages-export/excel', [DailyMileageController::class, 'exportExcel'])->name('dailyMileages.exportExcel');
    Route::resource('dailyMileages', DailyMileageController::class);
    Route::get('/daily-mileage', [TrackingController::class, 'index'])->name('daily-mileage.index');
    Route::get('trackingData', [TrackingController::class, 'index'])->name('trackingData.index');
    Route::get('trackingData/monthly/export', [TrackingController::class, 'monthlyExport'])->name('trackingData.monthly.export');
    Route::get('trackingData/monthly/dates', [TrackingController::class, 'monthlyDates'])->name('trackingData.monthly.dates');
    Route::post('trackingData/monthly/sync-date', [TrackingController::class, 'syncMonthlyDate'])->name('trackingData.monthly.syncDate');
    Route::get('fetchDailyMilages', [DailyMileageController::class, 'fetchDailyMilages'])->name('fetchDailyMilages');
    Route::get('dailyMileages/fetch-previous-mileage', [DailyMileageController::class, 'fetchPreviousMileageByVehicleAndDate'])->name('dailyMileages.fetchPreviousMileage');

    Route::resource('dailyMileageReports', DailyMileageReportController::class);
    Route::resource('dailyFuels', DailyFuelController::class);
    Route::resource('dailyFuelReports', DailyFuelReportController::class);
Route::get('daily-fuels/fetch-previous-km-by-date', [DailyFuelController::class, 'fetchPreviousKmByDate'])
    ->name('dailyFuels.fetchPreviousKmByDate');


    Route::resource('productList', ProductListController::class);


    Route::get('/warehouses/assign', [WarehousesController::class, 'assignWarehouse'])->name('warehouses.assign');
    Route::post('/warehouses/create', [WarehousesController::class, 'createWarehouse'])->name('warehouses.create');
    Route::post('/warehouses/request-inventory', [WarehousesController::class, 'requestInventory'])->name('warehouses.request_inventory');
    Route::post('/warehouses/issue-inventory', [WarehousesController::class, 'issueInventory'])->name('warehouses.issue_inventory');
    Route::post('/warehouses/{warehouse}/set-master', [WarehouseController::class, 'setMaster'])->name('warehouses.setMaster');
    Route::resource('warehouses', WarehouseController::class);


    Route::get('/assigned-inventory', [MasterWarehouseInventoryController::class, 'assigned'])
        ->name('assigned_inventory.index');
    Route::post('/assigned-inventory/low-stock-limit', [MasterWarehouseInventoryController::class, 'updateLowStockLimit'])
        ->name('assigned_inventory.lowStockLimit');
    Route::get('/current-stock-levels', [MasterWarehouseInventoryController::class, 'stockLevels'])
        ->name('assigned_inventory.stockLevels');


    Route::get('/master-warehouse-inventory', [MasterWarehouseInventoryController::class, 'index'])->name('master_warehouse_inventory.index');
    Route::get('/master-warehouse-inventory/create', [MasterWarehouseInventoryController::class, 'create'])->name('master_warehouse_inventory.create');
    Route::post('/master-warehouse-inventory', [MasterWarehouseInventoryController::class, 'store'])->name('master_warehouse_inventory.store');
    Route::post('/master-inventory/assign', [MasterWarehouseInventoryController::class, 'assignStock'])
        ->name('master_warehouse_inventory.assign');

    // Route::get(
    //     'inventory-requests',
    //     [InventoryRequestController::class, 'index']
    // )->name('inventory-requests.index');


    Route::resource(
        'inventory-requests',
        InventoryRequestController::class
    )->only(['index', 'store']);

    Route::post('inventory-requests/{inventoryRequest}/approve', [InventoryRequestController::class, 'approve'])
        ->name('inventory-requests.approve');

    Route::post('inventory-requests/{inventoryRequest}/reject', [InventoryRequestController::class, 'reject'])
        ->name('inventory-requests.reject');



    Route::get('/purchases', [PurchaseController::class, 'index'])->name('purchases.index');
    Route::get('/purchases/create', [PurchaseController::class, 'create'])->name('purchases.create');
    Route::post('/purchases', [PurchaseController::class, 'store'])->name('purchases.store');

    Route::resource('suppliers', SupplierController::class);
    Route::resource('issues', IssueController::class);


    // Accidents
    Route::resource('accidentDetails', AccidentDetailController::class);
    Route::get('accidentDetails/get-vehicle-info/{vehicleNo}', [AccidentDetailController::class, 'getVehicleInfo'])->name('accidentDetails.getVehicleInfo');
    Route::get('accidentDetails-export/excel', [AccidentDetailController::class, 'exportExcel'])->name('accidentDetails.exportExcel');
    Route::delete('accidentDetails/delete-file/{fileId}', [AccidentDetailController::class, 'deleteFile'])->name('accidentDetails.deleteFile');
    Route::resource('accidentReports', AccidentReportController::class);

    Route::resource('clientInvoices', ClientInvoiceController::class);
    Route::resource('cashPayments', CashPaymentController::class);
    Route::resource('bankPayments', BankPaymentController::class);


    // Vehicle Maintenance
    Route::get('vehicleMaintenances/vehicle/{vehicle}/details', [VehicleMaintenanceController::class, 'vehicleDetails'])
        ->name('vehicleMaintenances.vehicleDetails');
    Route::get('vehicleMaintenances/vehicle/{vehicle}/daily-mileage', [VehicleMaintenanceController::class, 'dailyMileage'])
        ->name('vehicleMaintenances.dailyMileage');
    Route::get('vehicleMaintenances/vehicle/{vehicle}/config-intervals', [VehicleMaintenanceController::class, 'configIntervals'])
        ->name('vehicleMaintenances.configIntervals');
    Route::get('vehicleMaintenances/warehouse/{warehouse}/products', [VehicleMaintenanceController::class, 'warehouseProducts'])
        ->name('vehicleMaintenances.warehouseProducts');
    Route::get('vehicleMaintenances/predictive-alerts', [VehicleMaintenanceController::class, 'predictiveAlerts'])
        ->name('vehicleMaintenances.predictiveAlerts');
    Route::get('vehicleMaintenances/predictive-alert-titles', [VehicleMaintenanceController::class, 'predictiveAlertTitles'])
        ->name('vehicleMaintenances.predictiveAlertTitles');
    Route::delete('vehicleMaintenances/work-dones/{workDone}', [VehicleMaintenanceController::class, 'destroyWorkDone'])
        ->name('vehicleMaintenances.workDones.destroy');
    Route::get('vehicleMaintenances-export/excel', [VehicleMaintenanceController::class, 'exportExcel'])->name('vehicleMaintenances.exportExcel');
    Route::resource('vehicleMaintenances', VehicleMaintenanceController::class);
    Route::resource('vehicleMaintenanceConfigurations', VehicleMaintenanceConfigurationController::class);
    Route::resource('vehicleMaintenanceReports', VehicleMaintenanceReportController::class);


    // Attendance
    // Filter (POST) route to reuse create() for filtering
    Route::get('driverAttendances/monthly', [DriversAttendanceController::class, 'monthlyIndex'])->name('driverAttendances.monthly.index');
    Route::get('driverAttendances/monthly-export-all', [DriversAttendanceController::class, 'monthlyExportAll'])->name('driverAttendances.monthly.exportAll');
    Route::get('driverAttendances/monthly/{driver}', [DriversAttendanceController::class, 'monthlyShow'])->name('driverAttendances.monthly.show');
    Route::get('driverAttendances/monthly/{driver}/export', [DriversAttendanceController::class, 'monthlyExport'])->name('driverAttendances.monthly.export');
    Route::post('driverAttendances/create', [DriversAttendanceController::class, 'create'])->name('driverAttendances.filter');
    Route::post('driverAttendances/destroyMultiple', [DriversAttendanceController::class, 'destroyMultiple'])->name('driverAttendances.destroyMultiple');
    Route::resource('driverAttendances', DriversAttendanceController::class);

    Route::post('vehicleAttendances/create', [VehiclesAttendanceController::class, 'create'])->name('vehicleAttendances.filter');
    Route::post('vehicleAttendances/destroyMultiple', [VehiclesAttendanceController::class, 'destroyMultiple'])->name('vehicleAttendances.destroyMultiple');
    Route::get('vehicleAttendances/monthly', [VehiclesAttendanceController::class, 'monthlyIndex'])->name('vehicleAttendances.monthly.index');
    Route::get('vehicleAttendances/monthly/{vehicle}', [VehiclesAttendanceController::class, 'monthlyShow'])->name('vehicleAttendances.monthly.show');
    Route::get('vehicleAttendances/monthly/{vehicle}/export', [VehiclesAttendanceController::class, 'monthlyExport'])->name('vehicleAttendances.monthly.export');
    Route::get('vehicleAttendances/export-monthly-register', [VehiclesAttendanceController::class, 'exportMonthlyRegister'])->name('vehicleAttendances.exportMonthlyRegister');
    Route::resource('vehicleAttendances', VehiclesAttendanceController::class);



    Route::get('/salaries/by-month/{month}', [SalaryController::class, 'getByMonth'])
        ->name('salaries.byMonth');
    Route::get('/salaries/{month}/export', [SalaryController::class, 'export'])
        ->name('salaries.export');
    Route::resource('salaries', SalaryController::class);


    //   Route::post('salaries/store', [SalaryController::class, 'store'])
    //     ->name('salaries.store');

    // 🔥 AJAX per-row save
    Route::post('salaries/save-single', [SalaryController::class, 'saveSingle'])
        ->name('salaries.save-single');

    Route::resource('employee-advances', EmployeeAdvanceController::class);



    Route::get('advances/', [EmployeeAdvanceController::class, 'index'])->name('advance.index');
    Route::get('advances/create', [EmployeeAdvanceController::class, 'create'])->name('advance.create');
    Route::post('advances/store', [EmployeeAdvanceController::class, 'store'])->name('advance.store');


    Route::get('invoices/{invoice}/print', [InvoiceController::class, 'printInvoice'])->name('invoices.print');
    Route::resource('invoices', InvoiceController::class);
    Route::post('invoices/bulk-delete', [InvoiceController::class, 'bulkDelete'])
    ->name('invoices.bulkDelete');

    // Roles live only under /admin (admin.roles.*), behind role:admin.


    // Attendance that arrived over WhatsApp, waiting to be reviewed.
    Route::get('whatsapp-attendance', [WhatsAppAttendanceController::class, 'index'])
        ->name('whatsappAttendance.index');
    Route::post('whatsapp-attendance/confirm', [WhatsAppAttendanceController::class, 'confirm'])
        ->name('whatsappAttendance.confirm');
    Route::post('whatsapp-attendance/reject', [WhatsAppAttendanceController::class, 'reject'])
        ->name('whatsappAttendance.reject');

    Route::get('alerts/settings', [AlertController::class, 'settings'])->name('alerts.settings');
    Route::get('alerts/export', [AlertController::class, 'export'])->name('alerts.export');
    Route::post('alerts/mark-done', [AlertController::class, 'markDone'])->name('alerts.markDone');
    Route::resource('alerts', AlertController::class);
});

/*
 * User Management: roles and role permissions. Opened by permission rather
 * than by the Admin role, so another role can be given them on the Role
 * Permissions screen. The Admin role always keeps both (see
 * RolePermissionController::lockedIds).
 */
Route::prefix('admin')->name('admin.')->middleware('auth')->group(function () {
    Route::resource('roles', RoleController::class)->middleware('permission:roles');

    Route::middleware('permission:role_permissions')->group(function () {
        Route::get('role-permissions/{role}/edit', [RolePermissionController::class, 'edit'])
            ->name('role-permissions.edit');
        Route::put('role-permissions/{role}', [RolePermissionController::class, 'update'])
            ->name('role-permissions.update');
    });
});

Route::prefix('admin')->name('admin.')->middleware('auth', 'role:admin')->group(function () {

    //General
    // Route::get('users/getmanagers', [UserController::class, 'getManagers'])
    //     ->name('users.getmanagers');


    // Route::resource('user-permissions', UserPermissionController::class)->only(['edit', 'update']);
    // Roles and role permissions: in the group below, opened by permission.

    Route::resource('cities', CityController::class);
    Route::resource('stations', StationController::class);
    Route::resource('ibcCenters', IbcController::class);
    Route::resource('warehouses', WarehouseController::class);
    Route::resource('suppliers', SupplierController::class);
    Route::resource('issues', IssueController::class);



    // Master Data
    Route::resource('vehicles', VehicleController::class);
    Route::post('vehicles/destroyMultiple', [VehicleController::class, 'destroyMultiple'])->name('vehicles.destroyMultiple');
    Route::resource('drivers', DriverController::class);
    Route::post('drivers/destroyMultiple', [DriverController::class, 'destroyMultiple'])->name('drivers.destroyMultiple');
    Route::resource('vendors', VendorController::class);

    // Insurance Companies
    Route::resource('insurance-companies', InsuranceCompanyController::class);

    // Product Management
    Route::resource('brands', BrandController::class);
    Route::resource('categories', CategoryController::class);
    Route::resource('productList', ProductListController::class);

    // Fleet Transactions
    Route::post('dailyMileages/destroyMultiple', [DailyMileageController::class, 'destroyMultiple'])->name('dailyMileages.destroyMultiple');
    Route::get('dailyMileages-export/excel', [DailyMileageController::class, 'exportExcel'])->name('dailyMileages.exportExcel');
    Route::resource('dailyMileages', DailyMileageController::class);
    Route::get('dailyMileages/fetch-previous-mileage', [DailyMileageController::class, 'fetchPreviousMileageByVehicleAndDate'])->name('dailyMileages.fetchPreviousMileage');
    Route::resource('dailyMileageReports', DailyMileageReportController::class);
    Route::resource('dailyFuels', DailyFuelController::class);
    Route::resource('dailyFuelReports', DailyFuelReportController::class);

    // Attendance
    // Filter (POST) route to reuse create() for filtering
    Route::get('driverAttendances/monthly', [DriversAttendanceController::class, 'monthlyIndex'])->name('driverAttendances.monthly.index');
    Route::get('driverAttendances/monthly-export-all', [DriversAttendanceController::class, 'monthlyExportAll'])->name('driverAttendances.monthly.exportAll');
    Route::get('driverAttendances/monthly/{driver}', [DriversAttendanceController::class, 'monthlyShow'])->name('driverAttendances.monthly.show');
    Route::get('driverAttendances/monthly/{driver}/export', [DriversAttendanceController::class, 'monthlyExport'])->name('driverAttendances.monthly.export');
    Route::post('driverAttendances/create', [DriversAttendanceController::class, 'create'])->name('driverAttendances.filter');
    Route::post('driverAttendances/destroyMultiple', [DriversAttendanceController::class, 'destroyMultiple'])->name('driverAttendances.destroyMultiple');
    Route::resource('driverAttendances', DriversAttendanceController::class);

    Route::post('vehicleAttendances/create', [VehiclesAttendanceController::class, 'create'])->name('vehicleAttendances.filter');
    Route::post('vehicleAttendances/destroyMultiple', [VehiclesAttendanceController::class, 'destroyMultiple'])->name('vehicleAttendances.destroyMultiple');
    Route::get('vehicleAttendances/monthly', [VehiclesAttendanceController::class, 'monthlyIndex'])->name('vehicleAttendances.monthly.index');
    Route::get('vehicleAttendances/monthly/{vehicle}', [VehiclesAttendanceController::class, 'monthlyShow'])->name('vehicleAttendances.monthly.show');
    Route::get('vehicleAttendances/monthly/{vehicle}/export', [VehiclesAttendanceController::class, 'monthlyExport'])->name('vehicleAttendances.monthly.export');
    Route::get('vehicleAttendances/export-monthly-register', [VehiclesAttendanceController::class, 'exportMonthlyRegister'])->name('vehicleAttendances.exportMonthlyRegister');
    Route::resource('vehicleAttendances', VehiclesAttendanceController::class);



    // Inventory
    Route::resource('products', ProductController::class);
    Route::get('/get-product-details', [ProductController::class, 'getProductDetails'])->name('get-product-details');




    Route::resource('inventoryWarehouses', InventoryWarehouseController::class);



    // Inventory Issuance
    Route::resource('inventoryDemands', InventoryDemandController::class);
    Route::resource('inventoryDispatchs', InventoryDispatchController::class);
    Route::resource('inventoryLargerReports', InventoryLargerReportController::class);

    // Accidents
    Route::resource('accidentDetails', AccidentDetailController::class);
    Route::get('accidentDetails/get-vehicle-info/{vehicleNo}', [AccidentDetailController::class, 'getVehicleInfo'])->name('accidentDetails.getVehicleInfo');
    Route::get('accidentDetails-export/excel', [AccidentDetailController::class, 'exportExcel'])->name('accidentDetails.exportExcel');
    Route::resource('accidentReports', AccidentReportController::class);

    // Accounts
    Route::resource('clientInvoices', ClientInvoiceController::class);
    Route::resource('cashPayments', CashPaymentController::class);
    Route::resource('bankPayments', BankPaymentController::class);

    // Vehicle Maintenance
    Route::get('vehicleMaintenances/vehicle/{vehicle}/details', [VehicleMaintenanceController::class, 'vehicleDetails'])
        ->name('vehicleMaintenances.vehicleDetails');
    Route::get('vehicleMaintenances/vehicle/{vehicle}/daily-mileage', [VehicleMaintenanceController::class, 'dailyMileage'])
        ->name('vehicleMaintenances.dailyMileage');
    Route::get('vehicleMaintenances/vehicle/{vehicle}/config-intervals', [VehicleMaintenanceController::class, 'configIntervals'])
        ->name('vehicleMaintenances.configIntervals');
    Route::get('vehicleMaintenances/warehouse/{warehouse}/products', [VehicleMaintenanceController::class, 'warehouseProducts'])
        ->name('vehicleMaintenances.warehouseProducts');
    Route::get('vehicleMaintenances/predictive-alerts', [VehicleMaintenanceController::class, 'predictiveAlerts'])
        ->name('vehicleMaintenances.predictiveAlerts');
    Route::get('vehicleMaintenances/predictive-alert-titles', [VehicleMaintenanceController::class, 'predictiveAlertTitles'])
        ->name('vehicleMaintenances.predictiveAlertTitles');
    Route::delete('vehicleMaintenances/work-dones/{workDone}', [VehicleMaintenanceController::class, 'destroyWorkDone'])
        ->name('vehicleMaintenances.workDones.destroy');
    Route::get('vehicleMaintenances-export/excel', [VehicleMaintenanceController::class, 'exportExcel'])->name('vehicleMaintenances.exportExcel');
    Route::resource('vehicleMaintenances', VehicleMaintenanceController::class);
    Route::resource('vehicleMaintenanceConfigurations', VehicleMaintenanceConfigurationController::class);
    Route::resource('vehicleMaintenanceReports', VehicleMaintenanceReportController::class);

    // Attendance
    Route::resource('driverAttendances', DriversAttendanceController::class);
    Route::resource('vehicleAttendances', VehiclesAttendanceController::class);






    // Warehouses & Locations
    Route::resource('locations', LocationController::class);
    Route::resource('ledder_makers', LedderMakerController::class);

    // Drafts Management
    Route::get('/drafts', [App\Http\Controllers\Admin\DraftController::class, 'index'])->name('drafts.index');
    Route::get('/drafts/{draft}/edit', [App\Http\Controllers\Admin\DraftController::class, 'edit'])->name('drafts.edit');
    Route::delete('/drafts/{draft}', [App\Http\Controllers\Admin\DraftController::class, 'destroy'])->name('drafts.destroy');
    Route::get('/drafts/download/{path}', [App\Http\Controllers\Admin\DraftController::class, 'downloadFile'])->name('drafts.download');
    Route::get('/drafts/view/{path}', [App\Http\Controllers\Admin\DraftController::class, 'viewFile'])->name('drafts.view');
    Route::post('/drafts/{draft}/remove-file', [App\Http\Controllers\Admin\DraftController::class, 'removeFile'])->name('drafts.removeFile');

    Route::get('/master-warehouse-inventory', [MasterWarehouseInventoryController::class, 'index'])->name('master_warehouse_inventory.index');
    Route::get('/master-warehouse-inventory/create', [MasterWarehouseInventoryController::class, 'create'])->name('master_warehouse_inventory.create');
    Route::post('/master-warehouse-inventory', [MasterWarehouseInventoryController::class, 'store'])->name('master_warehouse_inventory.store');
    Route::post('/master-inventory/assign', [MasterWarehouseInventoryController::class, 'assignStock'])
        ->name('master_warehouse_inventory.assign');

    // Add this line with your other admin routes
    Route::get('/assigned-inventory', [MasterWarehouseInventoryController::class, 'assigned'])
        ->name('assigned_inventory.index');
    Route::post('/assigned-inventory/low-stock-limit', [MasterWarehouseInventoryController::class, 'updateLowStockLimit'])
        ->name('assigned_inventory.lowStockLimit');
    Route::get('/current-stock-levels', [MasterWarehouseInventoryController::class, 'stockLevels'])
        ->name('assigned_inventory.stockLevels');

    Route::get('/purchases', [PurchaseController::class, 'index'])->name('purchases.index');
    Route::get('/purchases/create', [PurchaseController::class, 'create'])->name('purchases.create');
    Route::post('/purchases', [PurchaseController::class, 'store'])->name('purchases.store');

    Route::get('/warehouses/assign', [WarehousesController::class, 'assignWarehouse'])->name('warehouses.assign');
    Route::post('/warehouses/create', [WarehousesController::class, 'createWarehouse'])->name('warehouses.create');
    Route::post('/warehouses/request-inventory', [WarehousesController::class, 'requestInventory'])->name('warehouses.request_inventory');
    Route::post('/warehouses/issue-inventory', [WarehousesController::class, 'issueInventory'])->name('warehouses.issue_inventory');
});

Route::prefix('master-warehouse')->name('master-warehouse.')->middleware('auth', 'role:master-warehouse')->group(function () {

    Route::get('dashboard', [MasterwarehouseController::class, 'index'])->name('index');

    Route::resource('warehouses', WarehouseController::class);
    Route::resource('productList', ProductListController::class);
    Route::resource('suppliers', SupplierController::class);

    Route::get('/assigned-inventory', [MasterWarehouseInventoryController::class, 'assigned'])
        ->name('assigned_inventory.index');
    Route::post('/assigned-inventory/low-stock-limit', [MasterWarehouseInventoryController::class, 'updateLowStockLimit'])
        ->name('assigned_inventory.lowStockLimit');
    Route::get('/current-stock-levels', [MasterWarehouseInventoryController::class, 'stockLevels'])
        ->name('assigned_inventory.stockLevels');

    //masterwarehouse route
    Route::get('/master-warehouse-inventory', [MasterWarehouseInventoryController::class, 'index'])->name('master_warehouse_inventory.index');
    Route::get('/master-warehouse-inventory/create', [MasterWarehouseInventoryController::class, 'create'])->name('master_warehouse_inventory.create');
    Route::post('/master-warehouse-inventory', [MasterWarehouseInventoryController::class, 'store'])->name('master_warehouse_inventory.store');
    Route::post('/master-inventory/assign', [MasterWarehouseInventoryController::class, 'assignStock'])
        ->name('master_warehouse_inventory.assign');

    //purchase routes
    Route::get('/purchases', [PurchaseController::class, 'index'])->name('purchases.index');
    Route::get('/purchases/create', [PurchaseController::class, 'create'])->name('purchases.create');
    Route::post('/purchases', [PurchaseController::class, 'store'])->name('purchases.store');

    Route::get(
        'inventory-requests',
        [InventoryRequestController::class, 'index']
    )->name('inventory-requests.index');


    Route::post('inventory-requests/{inventoryRequest}/approve', [InventoryRequestController::class, 'approve'])
        ->name('inventory-requests.approve');

    Route::post('inventory-requests/{inventoryRequest}/reject', [InventoryRequestController::class, 'reject'])
        ->name('inventory-requests.reject');

    Route::resource('jobcarts', JobCartController::class);
    Route::post('/inventory/assign', [MasterWarehouseInventoryController::class, 'assign'])
        ->name('inventory.assign');

    Route::post('jobcarts/update-status', [JobCartController::class, 'updateStatus'])
        ->name('jobcarts.updateStatus');
});

Route::prefix('sub-warehouse')->name('sub-warehouse.')->middleware('auth', 'role:sub-warehouse')->group(function () {
    Route::get('dashboard', [MasterwarehouseController::class, 'index'])->name('index');
    Route::get('/assigned-inventory', [MasterWarehouseInventoryController::class, 'assigned'])
        ->name('assigned_inventory.index');
    Route::post('/assigned-inventory/low-stock-limit', [MasterWarehouseInventoryController::class, 'updateLowStockLimit'])
        ->name('assigned_inventory.lowStockLimit');
    Route::get('/current-stock-levels', [MasterWarehouseInventoryController::class, 'stockLevels'])
        ->name('assigned_inventory.stockLevels');
    Route::get('/master_warehouse_inventory/request_inventory', [MasterWarehouseInventoryController::class, 'requestInventory'])->name('master_warehouse_inventory.request_inventory');

    // Route::post(
    //     '/subwarehouse/inventory/request',
    //     [MasterWarehouseInventoryController::class, 'request']
    // )->name('inventory.request');


    Route::resource(
        'inventory-requests',
        InventoryRequestController::class
    )->only(['index', 'store']); // ✅ FIX HERE

    Route::get('requested-inventory-history', [InventoryRequestController::class, 'requestedInventoryHistory'])->name('master_warehouse_inventory.requested_inventory_history');
});

Route::prefix('sub-warehouse')->name('sub-warehouse.')->middleware('auth', 'role:sub-warehouse')->group(function () {
    Route::get('dashboard', [MasterwarehouseController::class, 'index'])->name('index');

    Route::resource('warehouses', WarehouseController::class);
    Route::resource('productList', ProductListController::class);
    Route::resource('suppliers', SupplierController::class);

    Route::get('/assigned-inventory', [MasterWarehouseInventoryController::class, 'assigned'])
        ->name('assigned_inventory.index');
    Route::post('/assigned-inventory/low-stock-limit', [MasterWarehouseInventoryController::class, 'updateLowStockLimit'])
        ->name('assigned_inventory.lowStockLimit');
    Route::get('/current-stock-levels', [MasterWarehouseInventoryController::class, 'stockLevels'])
        ->name('assigned_inventory.stockLevels');

    //masterwarehouse route
    Route::get('/master-warehouse-inventory', [MasterWarehouseInventoryController::class, 'index'])->name('master_warehouse_inventory.index');
    Route::get('/master-warehouse-inventory/create', [MasterWarehouseInventoryController::class, 'create'])->name('master_warehouse_inventory.create');
    Route::post('/master-warehouse-inventory', [MasterWarehouseInventoryController::class, 'store'])->name('master_warehouse_inventory.store');
    Route::post('/master-inventory/assign', [MasterWarehouseInventoryController::class, 'assignStock'])
        ->name('master_warehouse_inventory.assign');

    //purchase routes
    Route::get('/purchases', [PurchaseController::class, 'index'])->name('purchases.index');
    Route::get('/purchases/create', [PurchaseController::class, 'create'])->name('purchases.create');
    Route::post('/purchases', [PurchaseController::class, 'store'])->name('purchases.store');
});


Route::prefix('maintainer')->name('maintainer.')->middleware('auth', 'role:maintainer')->group(function () {
    Route::get('dashboard', [MaintainerController::class, 'index'])->name('index');
    Route::get('issues', [MaintainerController::class, 'issues'])->name('issues');
    // Route::get('jobcart', [MaintainerController::class, 'jobcart'])->name('jobcart');
    // Route::post('jobcart', [MaintainerController::class, 'createJobCart'])->name('createjobcart');
    Route::resource('jobcarts', JobCartController::class);
});

Route::get('/clear', function () {
    Auth::logout();
    Session::flush();
    Artisan::call('config:clear');
    Artisan::call('route:clear');
    Artisan::call('cache:clear');
    Artisan::call('view:clear');
    return '✅ Config, route, cache & view cleared.';
});
