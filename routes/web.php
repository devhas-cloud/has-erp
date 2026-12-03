<?php

use App\Http\Controllers\AccountManagementController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BranchTransferController;
use App\Http\Controllers\ItemLoanController;
use App\Http\Controllers\MaterialHandoverController;
use App\Http\Controllers\MaterialRequestController;
use App\Http\Controllers\MaterialRequestTemplateController;
use App\Http\Controllers\MaterialReturnController;
use App\Http\Controllers\PackingListController;
use App\Http\Controllers\ProductionController;
use App\Http\Controllers\ProjectTrackingController;
use App\Http\Controllers\ConfigurationController;
use App\Http\Controllers\ContactManagementController;
use App\Http\Controllers\CurrencyController;
use App\Http\Controllers\CustomerReceiptController;
use App\Http\Controllers\DashboardAchievementController;
use App\Http\Controllers\DashboardVisitPlannerController;
use App\Http\Controllers\DashboardVisitTargetController;
use App\Http\Controllers\DeliveryOrderController;
use App\Http\Controllers\DirectPurchaseController;
use App\Http\Controllers\EmployeeManagementController;
use App\Http\Controllers\EnviroConfigurationController;
use App\Http\Controllers\FinanceNotificationController;
use App\Http\Controllers\GasConfigurationController;
use App\Http\Controllers\GoodsReceiptController;
use App\Http\Controllers\GoodsRequestController;
use App\Http\Controllers\IhConfigurationController;
use App\Http\Controllers\ImsConfigurationController;
use App\Http\Controllers\ImsProjectController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\LeadsManagementController;
use App\Http\Controllers\LeaveRequestController;
use App\Http\Controllers\LoanController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OpportunityManagementController;
use App\Http\Controllers\OvertimeRequestController;
use App\Http\Controllers\PayableReportController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\PoSupplierApprovalController;
use App\Http\Controllers\PosController;
use App\Http\Controllers\ProductManagementController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProfitEstimateController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\QuotationController;
use App\Http\Controllers\SalesTargetController;
use App\Http\Controllers\ReceivableReportController;
use App\Http\Controllers\StockDetailController;
use App\Http\Controllers\StockEntryController;
use App\Http\Controllers\StockOpnameController;
use App\Http\Controllers\StockOutController;
use App\Http\Controllers\StockReportController;
use App\Http\Controllers\StockTransferController;
use App\Http\Controllers\SupplierBillController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\SupplierPaymentController;
use App\Http\Controllers\SupplierRefundController;
use App\Http\Controllers\SupplierReturnController;
use App\Http\Controllers\TaskPlannerController;
use App\Http\Controllers\UserManagementController;
use App\Http\Controllers\WhatsAppOutboxController;
use App\Http\Controllers\WaterConfigurationController;
use App\Models\Module;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
});

Route::middleware(['auth', 'access.control'])->group(function () {
    // Universal: arahkan ke modul pertama yang boleh dibaca akun ini (bukan
    // hardcode ke satu modul), karena tiap akun bisa punya modul berbeda.
    Route::get('/', function () {
        $module = Module::firstAccessibleFor(auth()->user());

        return redirect($module ? route($module->route_name.'.index') : route('no-access'));
    });

    Route::get('/no-access', [AuthController::class, 'noAccess'])->name('no-access');

    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    // Profil akun sendiri — bukan modul (tidak ada di tabel modules), jadi
    // access.control meloloskannya untuk semua user yang login.
    Route::get('profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password');
    Route::delete('profile/photo', [ProfileController::class, 'destroyPhoto'])->name('profile.photo.destroy');

    Route::get('user-management/data', [UserManagementController::class, 'data'])->name('user-management.data');
    Route::get('user-management/export', [UserManagementController::class, 'export'])->name('user-management.export');
    Route::get('user-management/import-template', [UserManagementController::class, 'importTemplate'])->name('user-management.import-template');
    Route::post('user-management/import', [UserManagementController::class, 'import'])->name('user-management.import');
    Route::resource('user-management', UserManagementController::class);

    Route::get('/configuration', [ConfigurationController::class, 'index'])->name('configuration.index');
    Route::get('/configuration/{table}', [ConfigurationController::class, 'list'])->name('configuration.list');
    Route::post('/configuration/{table}', [ConfigurationController::class, 'store'])->name('configuration.store');
    Route::put('/configuration/{table}/{id}', [ConfigurationController::class, 'update'])->name('configuration.update');
    Route::delete('/configuration/{table}/{id}', [ConfigurationController::class, 'destroy'])->name('configuration.destroy');

    Route::get('leads-management/data', [LeadsManagementController::class, 'data'])->name('leads-management.data');
    Route::get('leads-management/template', [LeadsManagementController::class, 'downloadTemplate'])->name('leads-management.template');
    Route::post('leads-management/import', [LeadsManagementController::class, 'import'])->name('leads-management.import');
    Route::get('leads-management/search-companies', [LeadsManagementController::class, 'searchCompanies'])->name('leads-management.search-companies');
    Route::get('leads-management/{lead}/fetch', [LeadsManagementController::class, 'fetch'])->name('leads-management.fetch');
    Route::get('leads-management/{lead}/activities', [LeadsManagementController::class, 'fetchActivities'])->name('leads-management.activities.fetch');
    Route::post('leads-management/{lead}/activities', [LeadsManagementController::class, 'storeActivity'])->name('leads-management.activities.store');
    Route::post('leads-management/activities/{activity}/upload', [LeadsManagementController::class, 'uploadActivityAttachment'])->name('leads-management.activities.upload');
    Route::delete('leads-management/activities/{activity}', [LeadsManagementController::class, 'destroyActivity'])->name('leads-management.activities.destroy');
    Route::get('leads-management/{lead}/tasks', [LeadsManagementController::class, 'fetchLeadTasks'])->name('leads-management.tasks.fetch');
    Route::post('leads-management/{lead}/tasks', [LeadsManagementController::class, 'storeLeadTask'])->name('leads-management.tasks.store');
    Route::post('leads-management/{lead}/unqualified', [LeadsManagementController::class, 'markUnqualified'])->name('leads-management.unqualified');
    Route::post('leads-management/{lead}/qualified', [LeadsManagementController::class, 'markQualified'])->name('leads-management.qualified');
    Route::post('leads-management/{lead}/converted', [LeadsManagementController::class, 'markConverted'])->name('leads-management.converted');
    Route::resource('leads-management', LeadsManagementController::class)->except(['edit']);
    // Route::get('leads-management/{lead}/edit', ...)->name('leads-management.edit'); // dikomentari

    Route::get('contact-management/data', [ContactManagementController::class, 'data'])->name('contact-management.data');
    Route::get('contact-management/template', [ContactManagementController::class, 'downloadTemplate'])->name('contact-management.template');
    Route::post('contact-management/import', [ContactManagementController::class, 'import'])->name('contact-management.import');
    Route::get('contact-management/export', [ContactManagementController::class, 'export'])->name('contact-management.export');
    Route::post('contact-management/{contact_management}/leads', [ContactManagementController::class, 'storeLead'])->name('contact-management.leads.store');
    Route::post('contact-management/{contact_management}/tasks', [ContactManagementController::class, 'storeTask'])->name('contact-management.tasks.store');
    Route::delete('contact-management/{contact_management}/tasks/{task}', [ContactManagementController::class, 'destroyTask'])->name('contact-management.tasks.destroy');
    Route::resource('contact-management', ContactManagementController::class);

    Route::get('accounts-management/data', [AccountManagementController::class, 'data'])->name('accounts-management.data');
    Route::get('accounts-management/template', [AccountManagementController::class, 'downloadTemplate'])->name('accounts-management.template');
    Route::post('accounts-management/import', [AccountManagementController::class, 'import'])->name('accounts-management.import');
    Route::get('accounts-management/export', [AccountManagementController::class, 'export'])->name('accounts-management.export');
    Route::resource('accounts-management', AccountManagementController::class);

    Route::get('task-planner/data', [TaskPlannerController::class, 'data'])->name('task-planner.data');
    Route::get('task-planner/kanban', [TaskPlannerController::class, 'kanban'])->name('task-planner.kanban');
    Route::get('users/search', [LeadsManagementController::class, 'searchUsers'])->name('users.search');
    Route::get('task-planner/export', [TaskPlannerController::class, 'export'])->name('task-planner.export');
    Route::get('task-planner/import-template', [TaskPlannerController::class, 'downloadTemplate'])->name('task-planner.template');
    Route::post('task-planner/import', [TaskPlannerController::class, 'import'])->name('task-planner.import');
    Route::get('task-planner/fetch-assignees', [TaskPlannerController::class, 'fetchAssignees'])->name('task-planner.fetch-assignees');
    Route::get('task-planner/fetch-handling-group-users', [TaskPlannerController::class, 'fetchHandlingGroupUsers'])->name('task-planner.fetch-handling-group-users');
    Route::get('task-planner/fetch-whatsapp-groups', [TaskPlannerController::class, 'fetchWhatsAppGroups'])->name('task-planner.fetch-whatsapp-groups');
    Route::get('task-planner/fetch-projects', [TaskPlannerController::class, 'fetchProjects'])->name('task-planner.fetch-projects');
    Route::get('task-planner/fetch-account-contacts', [TaskPlannerController::class, 'fetchAccountContacts'])->name('task-planner.fetch-account-contacts');
    Route::post('task-planner/{id}/approve', [TaskPlannerController::class, 'approve'])->name('task-planner.approve');
    Route::post('task-planner/{id}/reject', [TaskPlannerController::class, 'reject'])->name('task-planner.reject');
    Route::post('task-planner/{id}/transition', [TaskPlannerController::class, 'transition'])->name('task-planner.transition');
    Route::post('task-planner/{id}/cancel', [TaskPlannerController::class, 'cancel'])->name('task-planner.cancel');
    Route::post('task-planner/{id}/open', [TaskPlannerController::class, 'open'])->name('task-planner.open');
    Route::get('task-planner/{id}/activities', [TaskPlannerController::class, 'activities'])->name('task-planner.activities');
    Route::post('task-planner/{id}/activities', [TaskPlannerController::class, 'storeActivity'])->name('task-planner.store-activity');
    Route::post('task-planner/{id}/visit', [TaskPlannerController::class, 'storeVisit'])->name('task-planner.visit');
    Route::get('task-planner/{id}/visits', [TaskPlannerController::class, 'visits'])->name('task-planner.visits');
    Route::get('task-planner/{id}/proposals', [TaskPlannerController::class, 'fetchProposals'])->name('task-planner.proposals');
    Route::post('task-planner/{id}/proposals', [TaskPlannerController::class, 'storeProposal'])->name('task-planner.store-proposal');
    Route::get('task-planner/{id}/proposals/{proposal}/view', [TaskPlannerController::class, 'viewProposal'])->name('task-planner.proposal-view');
    Route::resource('task-planner', TaskPlannerController::class);

    Route::get('opportunity-management/data', [OpportunityManagementController::class, 'data'])->name('opportunity-management.data');
    Route::get('opportunity-management/search-users', [OpportunityManagementController::class, 'searchUsers'])->name('opportunity-management.search-users');
    Route::get('opportunity-management/search-leads', [OpportunityManagementController::class, 'searchLeads'])->name('opportunity-management.search-leads');
    Route::get('opportunity-management/search-companies', [OpportunityManagementController::class, 'searchCompanies'])->name('opportunity-management.search-companies');
    Route::get('opportunity-management/search-contacts', [OpportunityManagementController::class, 'searchContacts'])->name('opportunity-management.search-contacts');
    Route::get('opportunity-management/{opportunity}/fetch', [OpportunityManagementController::class, 'fetch'])->name('opportunity-management.fetch');
    Route::get('opportunity-management/{opportunity}/activities', [OpportunityManagementController::class, 'fetchActivities'])->name('opportunity-management.activities.fetch');
    Route::post('opportunity-management/{opportunity}/activities', [OpportunityManagementController::class, 'storeActivity'])->name('opportunity-management.activities.store');
    Route::post('opportunity-management/activities/{activity}/upload', [OpportunityManagementController::class, 'uploadActivityAttachment'])->name('opportunity-management.activities.upload');
    Route::delete('opportunity-management/activities/{activity}', [OpportunityManagementController::class, 'destroyActivity'])->name('opportunity-management.activities.destroy');
    Route::get('opportunity-management/{opportunity}/tasks', [OpportunityManagementController::class, 'fetchTasks'])->name('opportunity-management.tasks.fetch');
    Route::post('opportunity-management/{opportunity}/tasks', [OpportunityManagementController::class, 'storeTask'])->name('opportunity-management.tasks.store');
    Route::post('opportunity-management/{opportunity}/stage/in-review', [OpportunityManagementController::class, 'moveToInReview'])->name('opportunity-management.in-review');
    Route::post('opportunity-management/{opportunity}/negotiation', [OpportunityManagementController::class, 'requestNegotiation'])->name('opportunity-management.negotiation');
    Route::post('opportunity-management/{opportunity}/negotiation/approve', [OpportunityManagementController::class, 'approveNegotiation'])->name('opportunity-management.negotiation.approve');
    Route::post('opportunity-management/{opportunity}/close-loss', [OpportunityManagementController::class, 'requestCloseLoss'])->name('opportunity-management.close-loss');
    Route::put('opportunity-management/{opportunity}/next-step', [OpportunityManagementController::class, 'updateNextStep'])->name('opportunity-management.next-step');
    Route::post('opportunity-management/{opportunity}/approve', [OpportunityManagementController::class, 'approveCloseLoss'])->name('opportunity-management.approve');
    Route::resource('opportunity-management', OpportunityManagementController::class)->except(['edit'])->parameters(['opportunity-management' => 'opportunity']);

    Route::get('product-management/data', [ProductManagementController::class, 'data'])->name('product-management.data');
    Route::get('product-management/export', [ProductManagementController::class, 'export'])->name('product-management.export');
    Route::get('product-management/template', [ProductManagementController::class, 'downloadTemplate'])->name('product-management.template');
    Route::post('product-management/import', [ProductManagementController::class, 'import'])->name('product-management.import');
    Route::resource('product-management', ProductManagementController::class);

    Route::get('currency/data', [CurrencyController::class, 'data'])->name('currency.data');
    Route::resource('currency', CurrencyController::class)->except(['create', 'show']);

    Route::get('water-configuration/data', [WaterConfigurationController::class, 'data'])->name('water-configuration.data');
    Route::post('water-configuration/{id}/submit', [WaterConfigurationController::class, 'submit'])->name('water-configuration.submit');
    Route::post('water-configuration/{id}/approve', [WaterConfigurationController::class, 'approve'])->name('water-configuration.approve');
    Route::post('water-configuration/{id}/reject', [WaterConfigurationController::class, 'reject'])->name('water-configuration.reject');
    Route::post('water-configuration/{id}/unlock', [WaterConfigurationController::class, 'unlock'])->name('water-configuration.unlock');
    Route::post('water-configuration/{id}/revise', [WaterConfigurationController::class, 'revise'])->name('water-configuration.revise');
    Route::get('water-configuration/{id}/versions', [WaterConfigurationController::class, 'versions'])->name('water-configuration.versions');
    Route::get('water-configuration/{id}/pdf', [WaterConfigurationController::class, 'pdf'])->name('water-configuration.pdf');
    Route::get('water-configuration/search-products', [WaterConfigurationController::class, 'searchProducts'])->name('water-configuration.search-products');
    Route::get('water-configuration/fetch-task', [WaterConfigurationController::class, 'fetchTask'])->name('water-configuration.fetch-task');
    Route::get('water-configuration/{id}/template', [WaterConfigurationController::class, 'fetchTemplate'])->name('water-configuration.fetch-template');
    Route::get('water-configuration/template/data', [WaterConfigurationController::class, 'templateData'])->name('water-configuration.template-data');
    Route::get('water-configuration/template/create', [WaterConfigurationController::class, 'templateCreate'])->name('water-configuration.template-create');
    Route::get('water-configuration/template/{id}/edit', [WaterConfigurationController::class, 'templateEdit'])->name('water-configuration.template-edit');
    Route::get('water-configuration/template/{id}', [WaterConfigurationController::class, 'templateShow'])->name('water-configuration.template-show');
    Route::get('water-configuration/template/{id}/pdf', [WaterConfigurationController::class, 'templatePdf'])->name('water-configuration.template-pdf');
    Route::post('water-configuration/template/{id}/duplicate', [WaterConfigurationController::class, 'templateDuplicate'])->name('water-configuration.template-duplicate');
    Route::post('water-configuration/template', [WaterConfigurationController::class, 'templateStore'])->name('water-configuration.template-store');
    Route::put('water-configuration/template/{id}', [WaterConfigurationController::class, 'templateUpdate'])->name('water-configuration.template-update');
    Route::delete('water-configuration/template/{id}', [WaterConfigurationController::class, 'templateDestroy'])->name('water-configuration.template-destroy');
    Route::resource('water-configuration', WaterConfigurationController::class);

    Route::get('enviro-configuration/data', [EnviroConfigurationController::class, 'data'])->name('enviro-configuration.data');
    Route::post('enviro-configuration/{id}/submit', [EnviroConfigurationController::class, 'submit'])->name('enviro-configuration.submit');
    Route::post('enviro-configuration/{id}/approve', [EnviroConfigurationController::class, 'approve'])->name('enviro-configuration.approve');
    Route::post('enviro-configuration/{id}/reject', [EnviroConfigurationController::class, 'reject'])->name('enviro-configuration.reject');
    Route::post('enviro-configuration/{id}/unlock', [EnviroConfigurationController::class, 'unlock'])->name('enviro-configuration.unlock');
    Route::post('enviro-configuration/{id}/revise', [EnviroConfigurationController::class, 'revise'])->name('enviro-configuration.revise');
    Route::get('enviro-configuration/{id}/versions', [EnviroConfigurationController::class, 'versions'])->name('enviro-configuration.versions');
    Route::get('enviro-configuration/{id}/pdf', [EnviroConfigurationController::class, 'pdf'])->name('enviro-configuration.pdf');
    Route::get('enviro-configuration/search-products', [EnviroConfigurationController::class, 'searchProducts'])->name('enviro-configuration.search-products');
    Route::get('enviro-configuration/fetch-task', [EnviroConfigurationController::class, 'fetchTask'])->name('enviro-configuration.fetch-task');
    Route::get('enviro-configuration/{id}/template', [EnviroConfigurationController::class, 'fetchTemplate'])->name('enviro-configuration.fetch-template');
    Route::get('enviro-configuration/template/data', [EnviroConfigurationController::class, 'templateData'])->name('enviro-configuration.template-data');
    Route::get('enviro-configuration/template/create', [EnviroConfigurationController::class, 'templateCreate'])->name('enviro-configuration.template-create');
    Route::get('enviro-configuration/template/{id}/edit', [EnviroConfigurationController::class, 'templateEdit'])->name('enviro-configuration.template-edit');
    Route::get('enviro-configuration/template/{id}', [EnviroConfigurationController::class, 'templateShow'])->name('enviro-configuration.template-show');
    Route::get('enviro-configuration/template/{id}/pdf', [EnviroConfigurationController::class, 'templatePdf'])->name('enviro-configuration.template-pdf');
    Route::post('enviro-configuration/template/{id}/duplicate', [EnviroConfigurationController::class, 'templateDuplicate'])->name('enviro-configuration.template-duplicate');
    Route::post('enviro-configuration/template', [EnviroConfigurationController::class, 'templateStore'])->name('enviro-configuration.template-store');
    Route::put('enviro-configuration/template/{id}', [EnviroConfigurationController::class, 'templateUpdate'])->name('enviro-configuration.template-update');
    Route::delete('enviro-configuration/template/{id}', [EnviroConfigurationController::class, 'templateDestroy'])->name('enviro-configuration.template-destroy');
    Route::resource('enviro-configuration', EnviroConfigurationController::class);

    Route::get('ih-configuration/data', [IhConfigurationController::class, 'data'])->name('ih-configuration.data');
    Route::post('ih-configuration/{id}/submit', [IhConfigurationController::class, 'submit'])->name('ih-configuration.submit');
    Route::post('ih-configuration/{id}/approve', [IhConfigurationController::class, 'approve'])->name('ih-configuration.approve');
    Route::post('ih-configuration/{id}/reject', [IhConfigurationController::class, 'reject'])->name('ih-configuration.reject');
    Route::post('ih-configuration/{id}/unlock', [IhConfigurationController::class, 'unlock'])->name('ih-configuration.unlock');
    Route::post('ih-configuration/{id}/revise', [IhConfigurationController::class, 'revise'])->name('ih-configuration.revise');
    Route::get('ih-configuration/{id}/versions', [IhConfigurationController::class, 'versions'])->name('ih-configuration.versions');
    Route::get('ih-configuration/{id}/pdf', [IhConfigurationController::class, 'pdf'])->name('ih-configuration.pdf');
    Route::get('ih-configuration/search-products', [IhConfigurationController::class, 'searchProducts'])->name('ih-configuration.search-products');
    Route::get('ih-configuration/fetch-task', [IhConfigurationController::class, 'fetchTask'])->name('ih-configuration.fetch-task');
    Route::get('ih-configuration/{id}/template', [IhConfigurationController::class, 'fetchTemplate'])->name('ih-configuration.fetch-template');
    Route::get('ih-configuration/template/data', [IhConfigurationController::class, 'templateData'])->name('ih-configuration.template-data');
    Route::get('ih-configuration/template/create', [IhConfigurationController::class, 'templateCreate'])->name('ih-configuration.template-create');
    Route::get('ih-configuration/template/{id}/edit', [IhConfigurationController::class, 'templateEdit'])->name('ih-configuration.template-edit');
    Route::get('ih-configuration/template/{id}', [IhConfigurationController::class, 'templateShow'])->name('ih-configuration.template-show');
    Route::get('ih-configuration/template/{id}/pdf', [IhConfigurationController::class, 'templatePdf'])->name('ih-configuration.template-pdf');
    Route::post('ih-configuration/template/{id}/duplicate', [IhConfigurationController::class, 'templateDuplicate'])->name('ih-configuration.template-duplicate');
    Route::post('ih-configuration/template', [IhConfigurationController::class, 'templateStore'])->name('ih-configuration.template-store');
    Route::put('ih-configuration/template/{id}', [IhConfigurationController::class, 'templateUpdate'])->name('ih-configuration.template-update');
    Route::delete('ih-configuration/template/{id}', [IhConfigurationController::class, 'templateDestroy'])->name('ih-configuration.template-destroy');
    Route::resource('ih-configuration', IhConfigurationController::class);

    Route::get('gas-configuration/data', [GasConfigurationController::class, 'data'])->name('gas-configuration.data');
    Route::post('gas-configuration/{id}/submit', [GasConfigurationController::class, 'submit'])->name('gas-configuration.submit');
    Route::post('gas-configuration/{id}/approve', [GasConfigurationController::class, 'approve'])->name('gas-configuration.approve');
    Route::post('gas-configuration/{id}/reject', [GasConfigurationController::class, 'reject'])->name('gas-configuration.reject');
    Route::post('gas-configuration/{id}/unlock', [GasConfigurationController::class, 'unlock'])->name('gas-configuration.unlock');
    Route::post('gas-configuration/{id}/revise', [GasConfigurationController::class, 'revise'])->name('gas-configuration.revise');
    Route::get('gas-configuration/{id}/versions', [GasConfigurationController::class, 'versions'])->name('gas-configuration.versions');
    Route::get('gas-configuration/{id}/pdf', [GasConfigurationController::class, 'pdf'])->name('gas-configuration.pdf');
    Route::get('gas-configuration/search-products', [GasConfigurationController::class, 'searchProducts'])->name('gas-configuration.search-products');
    Route::get('gas-configuration/fetch-task', [GasConfigurationController::class, 'fetchTask'])->name('gas-configuration.fetch-task');
    Route::get('gas-configuration/{id}/template', [GasConfigurationController::class, 'fetchTemplate'])->name('gas-configuration.fetch-template');
    Route::get('gas-configuration/template/data', [GasConfigurationController::class, 'templateData'])->name('gas-configuration.template-data');
    Route::get('gas-configuration/template/create', [GasConfigurationController::class, 'templateCreate'])->name('gas-configuration.template-create');
    Route::get('gas-configuration/template/{id}/edit', [GasConfigurationController::class, 'templateEdit'])->name('gas-configuration.template-edit');
    Route::get('gas-configuration/template/{id}', [GasConfigurationController::class, 'templateShow'])->name('gas-configuration.template-show');
    Route::get('gas-configuration/template/{id}/pdf', [GasConfigurationController::class, 'templatePdf'])->name('gas-configuration.template-pdf');
    Route::post('gas-configuration/template/{id}/duplicate', [GasConfigurationController::class, 'templateDuplicate'])->name('gas-configuration.template-duplicate');
    Route::post('gas-configuration/template', [GasConfigurationController::class, 'templateStore'])->name('gas-configuration.template-store');
    Route::put('gas-configuration/template/{id}', [GasConfigurationController::class, 'templateUpdate'])->name('gas-configuration.template-update');
    Route::delete('gas-configuration/template/{id}', [GasConfigurationController::class, 'templateDestroy'])->name('gas-configuration.template-destroy');
    Route::resource('gas-configuration', GasConfigurationController::class);

    Route::get('ims-configuration/data', [ImsConfigurationController::class, 'data'])->name('ims-configuration.data');
    Route::post('ims-configuration/{id}/submit', [ImsConfigurationController::class, 'submit'])->name('ims-configuration.submit');
    Route::post('ims-configuration/{id}/approve', [ImsConfigurationController::class, 'approve'])->name('ims-configuration.approve');
    Route::post('ims-configuration/{id}/reject', [ImsConfigurationController::class, 'reject'])->name('ims-configuration.reject');
    Route::post('ims-configuration/{id}/unlock', [ImsConfigurationController::class, 'unlock'])->name('ims-configuration.unlock');
    Route::post('ims-configuration/{id}/revise', [ImsConfigurationController::class, 'revise'])->name('ims-configuration.revise');
    Route::get('ims-configuration/{id}/versions', [ImsConfigurationController::class, 'versions'])->name('ims-configuration.versions');
    Route::get('ims-configuration/{id}/pdf', [ImsConfigurationController::class, 'pdf'])->name('ims-configuration.pdf');
    Route::get('ims-configuration/search-products', [ImsConfigurationController::class, 'searchProducts'])->name('ims-configuration.search-products');
    Route::get('ims-configuration/fetch-task', [ImsConfigurationController::class, 'fetchTask'])->name('ims-configuration.fetch-task');
    Route::get('ims-configuration/{id}/template', [ImsConfigurationController::class, 'fetchTemplate'])->name('ims-configuration.fetch-template');
    Route::get('ims-configuration/template/data', [ImsConfigurationController::class, 'templateData'])->name('ims-configuration.template-data');
    Route::get('ims-configuration/template/create', [ImsConfigurationController::class, 'templateCreate'])->name('ims-configuration.template-create');
    Route::get('ims-configuration/template/{id}/edit', [ImsConfigurationController::class, 'templateEdit'])->name('ims-configuration.template-edit');
    Route::get('ims-configuration/template/{id}', [ImsConfigurationController::class, 'templateShow'])->name('ims-configuration.template-show');
    Route::get('ims-configuration/template/{id}/pdf', [ImsConfigurationController::class, 'templatePdf'])->name('ims-configuration.template-pdf');
    Route::post('ims-configuration/template/{id}/duplicate', [ImsConfigurationController::class, 'templateDuplicate'])->name('ims-configuration.template-duplicate');
    Route::post('ims-configuration/template', [ImsConfigurationController::class, 'templateStore'])->name('ims-configuration.template-store');
    Route::put('ims-configuration/template/{id}', [ImsConfigurationController::class, 'templateUpdate'])->name('ims-configuration.template-update');
    Route::delete('ims-configuration/template/{id}', [ImsConfigurationController::class, 'templateDestroy'])->name('ims-configuration.template-destroy');
    Route::resource('ims-configuration', ImsConfigurationController::class);

    // Modul sementara IMS Project: input project hybrid (PO, dokumen, garansi).
    Route::get('ims-project/data', [ImsProjectController::class, 'data'])->name('ims-project.data');
    Route::get('ims-project/search-companies', [ImsProjectController::class, 'searchCompanies'])->name('ims-project.search-companies');
    Route::get('ims-project/{id}/po', [ImsProjectController::class, 'viewPo'])->name('ims-project.po');
    Route::get('ims-project/{id}/documents/{document}', [ImsProjectController::class, 'viewDocument'])->name('ims-project.documents.show');
    Route::delete('ims-project/{id}/documents/{document}', [ImsProjectController::class, 'deleteDocument'])->name('ims-project.documents.destroy');
    Route::resource('ims-project', ImsProjectController::class);

    Route::get('quotation/data', [QuotationController::class, 'data'])->name('quotation.data');
    Route::get('quotation/fetch-task', [QuotationController::class, 'fetchTask'])->name('quotation.fetch-task');
    Route::get('quotation/next-number', [QuotationController::class, 'nextNumber'])->name('quotation.next-number');
    Route::get('quotation/search-products', [QuotationController::class, 'searchProducts'])->name('quotation.search-products');
    Route::get('quotation/fetch-template', [QuotationController::class, 'fetchTemplate'])->name('quotation.fetch-template');
    Route::get('quotation/fetch-cost-template', [QuotationController::class, 'fetchCostTemplate'])->name('quotation.fetch-cost-template');
    Route::post('quotation/{id}/submit', [QuotationController::class, 'submit'])->name('quotation.submit');
    Route::post('quotation/{id}/approve', [QuotationController::class, 'approve'])->name('quotation.approve');
    Route::post('quotation/{id}/reject', [QuotationController::class, 'reject'])->name('quotation.reject');
    Route::post('quotation/{id}/unlock', [QuotationController::class, 'unlock'])->name('quotation.unlock');
    Route::post('quotation/{id}/revise', [QuotationController::class, 'revise'])->name('quotation.revise');
    Route::get('quotation/{id}/versions', [QuotationController::class, 'versions'])->name('quotation.versions');
    Route::get('quotation/{id}/pdf', [QuotationController::class, 'pdf'])->name('quotation.pdf');
    Route::get('quotation/{id}/pdf-cost', [QuotationController::class, 'pdfCost'])->name('quotation.pdf-cost');
    Route::put('quotation/{id}/update-notes', [QuotationController::class, 'updateNotes'])->name('quotation.update-notes');
    Route::get('quotation/{id}/view-po', [QuotationController::class, 'viewPo'])->name('quotation.view-po');
    Route::resource('quotation', QuotationController::class);

    Route::get('project/data', [ProjectController::class, 'data'])->name('project.data');
    Route::get('project/fetch-quotation', [ProjectController::class, 'fetchQuotation'])->name('project.fetch-quotation');
    Route::get('project/search-companies', [ProjectController::class, 'searchCompanies'])->name('project.search-companies');
    Route::get('project/search-sales', [ProjectController::class, 'searchSales'])->name('project.search-sales');
    Route::get('project/achievements-data', [ProjectController::class, 'achievementsData'])->name('project.achievements-data');
    Route::get('project/{id}/achievements', [ProjectController::class, 'achievementForm'])->name('project.achievements');
    Route::put('project/{id}/achievements', [ProjectController::class, 'saveAchievements'])->name('project.achievements.update');
    Route::get('project/{id}/po', [ProjectController::class, 'viewPo'])->name('project.po');
    Route::patch('project/{id}/billing-terms/{term}/access', [ProjectController::class, 'updateTermAccess'])->name('project.billing-terms.access');
    Route::post('project/{id}/documents', [ProjectController::class, 'uploadDocument'])->name('project.documents.store');
    Route::get('project/{id}/documents/{document}', [ProjectController::class, 'viewDocument'])->name('project.documents.show');
    Route::delete('project/{id}/documents/{document}', [ProjectController::class, 'deleteDocument'])->name('project.documents.destroy');
    Route::resource('project', ProjectController::class);

    Route::get('project-tracking', [ProjectTrackingController::class, 'index'])->name('project-tracking.index');
    Route::get('project-tracking/data', [ProjectTrackingController::class, 'data'])->name('project-tracking.data');
    Route::get('project-tracking/{id}', [ProjectTrackingController::class, 'show'])->whereNumber('id')->name('project-tracking.show');

    Route::get('invoice/data', [InvoiceController::class, 'data'])->name('invoice.data');
    Route::get('invoice/search-projects', [InvoiceController::class, 'searchProjects'])->name('invoice.search-projects');
    Route::get('invoice/search-products', [InvoiceController::class, 'searchProducts'])->name('invoice.search-products');
    Route::get('invoice/{id}/pdf', [InvoiceController::class, 'pdf'])->name('invoice.pdf');
    Route::post('invoice/{id}/documents', [InvoiceController::class, 'uploadDocument'])->name('invoice.documents.store');
    Route::get('invoice/{id}/documents/{document}', [InvoiceController::class, 'viewDocument'])->name('invoice.documents.show');
    Route::delete('invoice/{id}/documents/{document}', [InvoiceController::class, 'deleteDocument'])->name('invoice.documents.destroy');
    Route::get('invoice/{id}/fetch-project', [InvoiceController::class, 'fetchProject'])->name('invoice.fetch-project');
    Route::post('invoice/{id}/submit', [InvoiceController::class, 'submit'])->name('invoice.submit');
    Route::post('invoice/{id}/approve', [InvoiceController::class, 'approve'])->name('invoice.approve');
    Route::post('invoice/{id}/reject', [InvoiceController::class, 'reject'])->name('invoice.reject');
    Route::post('invoice/{id}/cancel', [InvoiceController::class, 'cancel'])->name('invoice.cancel');
    Route::patch('invoice/{id}/tax-invoice', [InvoiceController::class, 'updateTaxInvoice'])->name('invoice.tax-invoice');
    Route::resource('invoice', InvoiceController::class);

    // Finance — Penerimaan Customer (piutang)
    Route::get('customer-receipt/data', [CustomerReceiptController::class, 'data'])->name('customer-receipt.data');
    Route::get('customer-receipt/open-invoices', [CustomerReceiptController::class, 'openInvoices'])->name('customer-receipt.open-invoices');
    Route::post('customer-receipt/{id}/approve', [CustomerReceiptController::class, 'approve'])->name('customer-receipt.approve');
    Route::post('customer-receipt/{id}/void', [CustomerReceiptController::class, 'void'])->name('customer-receipt.void');
    Route::post('customer-receipt/{id}/documents', [CustomerReceiptController::class, 'uploadDocument'])->name('customer-receipt.documents.store');
    Route::get('customer-receipt/{id}/documents/{document}', [CustomerReceiptController::class, 'viewDocument'])->name('customer-receipt.documents.show');
    Route::delete('customer-receipt/{id}/documents/{document}', [CustomerReceiptController::class, 'deleteDocument'])->name('customer-receipt.documents.destroy');
    Route::resource('customer-receipt', CustomerReceiptController::class);

    // Finance — Laporan Piutang
    Route::get('receivable-report', [ReceivableReportController::class, 'index'])->name('receivable-report.index');
    Route::get('receivable-report/data', [ReceivableReportController::class, 'data'])->name('receivable-report.data');
    Route::get('receivable-report/forecast', [ReceivableReportController::class, 'forecast'])->name('receivable-report.forecast');
    Route::get('receivable-report/export', [ReceivableReportController::class, 'export'])->name('receivable-report.export');

    // Master Data — Notifikasi Finance (pengingat WhatsApp hutang & piutang)
    Route::get('finance-notification', [FinanceNotificationController::class, 'index'])->name('finance-notification.index');
    Route::patch('finance-notification/{type}', [FinanceNotificationController::class, 'update'])->whereIn('type', ['payable', 'receivable'])->name('finance-notification.update');
    Route::post('finance-notification/{type}/send', [FinanceNotificationController::class, 'send'])->whereIn('type', ['payable', 'receivable'])->name('finance-notification.send');

    // WhatsApp Outbox (riwayat & kendali antrian WA)
    Route::get('whatsapp-outbox', [WhatsAppOutboxController::class, 'index'])->name('whatsapp-outbox.index');
    Route::get('whatsapp-outbox/data', [WhatsAppOutboxController::class, 'data'])->name('whatsapp-outbox.data');
    Route::get('whatsapp-outbox/status', [WhatsAppOutboxController::class, 'status'])->name('whatsapp-outbox.status');
    Route::post('whatsapp-outbox/pause', [WhatsAppOutboxController::class, 'pause'])->name('whatsapp-outbox.pause');
    Route::post('whatsapp-outbox/resume', [WhatsAppOutboxController::class, 'resume'])->name('whatsapp-outbox.resume');
    Route::post('whatsapp-outbox/test', [WhatsAppOutboxController::class, 'test'])->name('whatsapp-outbox.test');
    Route::get('whatsapp-outbox/{message}', [WhatsAppOutboxController::class, 'show'])->whereNumber('message')->name('whatsapp-outbox.show');
    Route::post('whatsapp-outbox/{message}/resend', [WhatsAppOutboxController::class, 'resend'])->whereNumber('message')->name('whatsapp-outbox.resend');
    Route::post('whatsapp-outbox/{message}/cancel', [WhatsAppOutboxController::class, 'cancel'])->whereNumber('message')->name('whatsapp-outbox.cancel');

    Route::get('po-supplier-approval/data', [PoSupplierApprovalController::class, 'data'])->name('po-supplier-approval.data');
    Route::post('po-supplier-approval/{id}/approve', [PoSupplierApprovalController::class, 'approve'])->name('po-supplier-approval.approve');
    Route::get('po-supplier-approval', [PoSupplierApprovalController::class, 'index'])->name('po-supplier-approval.index');

    Route::get('goods-request/data', [GoodsRequestController::class, 'data'])->name('goods-request.data');
    Route::get('goods-request/fetch-config-items', [GoodsRequestController::class, 'fetchConfigItems'])->name('goods-request.fetch-config-items');
    Route::get('goods-request/search-products', [GoodsRequestController::class, 'searchProducts'])->name('goods-request.search-products');
    Route::post('goods-request/{id}/submit', [GoodsRequestController::class, 'submit'])->name('goods-request.submit');
    Route::post('goods-request/{id}/approve', [GoodsRequestController::class, 'approve'])->name('goods-request.approve');
    Route::post('goods-request/{id}/reject', [GoodsRequestController::class, 'reject'])->name('goods-request.reject');
    Route::patch('goods-request/{id}/close-remaining', [GoodsRequestController::class, 'closeRemaining'])->name('goods-request.close-remaining');
    Route::patch('goods-request/{id}/items/{item}/product', [GoodsRequestController::class, 'mapProduct'])->name('goods-request.items.product');
    Route::resource('goods-request', GoodsRequestController::class);

    Route::get('purchase-order/data', [PurchaseOrderController::class, 'data'])->name('purchase-order.data');
    Route::get('purchase-order/fetch-available-items', [PurchaseOrderController::class, 'fetchAvailableItems'])->name('purchase-order.fetch-available-items');
    Route::post('purchase-order/{id}/submit', [PurchaseOrderController::class, 'submit'])->name('purchase-order.submit');
    Route::post('purchase-order/{id}/approve', [PurchaseOrderController::class, 'approve'])->name('purchase-order.approve');
    Route::post('purchase-order/{id}/reject', [PurchaseOrderController::class, 'reject'])->name('purchase-order.reject');
    Route::post('purchase-order/{id}/revise', [PurchaseOrderController::class, 'revise'])->name('purchase-order.revise');
    Route::post('purchase-order/{id}/documents', [PurchaseOrderController::class, 'uploadDocument'])->name('purchase-order.documents.store');
    Route::get('purchase-order/{id}/documents/{document}', [PurchaseOrderController::class, 'viewDocument'])->name('purchase-order.documents.show');
    Route::delete('purchase-order/{id}/documents/{document}', [PurchaseOrderController::class, 'deleteDocument'])->name('purchase-order.documents.destroy');
    Route::post('purchase-order/{id}/cancel', [PurchaseOrderController::class, 'cancel'])->name('purchase-order.void');
    Route::get('purchase-order/{id}/pdf', [PurchaseOrderController::class, 'pdf'])->name('purchase-order.pdf');
    Route::resource('purchase-order', PurchaseOrderController::class);

    Route::get('direct-purchase/data', [DirectPurchaseController::class, 'data'])->name('direct-purchase.data');
    Route::get('direct-purchase/search-products', [DirectPurchaseController::class, 'searchProducts'])->name('direct-purchase.search-products');
    Route::get('direct-purchase/material-requests', [DirectPurchaseController::class, 'materialRequests'])->name('direct-purchase.material-requests');
    Route::get('direct-purchase/material-requests/pdf', [DirectPurchaseController::class, 'materialRequestsPdf'])->name('direct-purchase.material-requests.pdf');
    Route::get('direct-purchase/material-requests/{id}/pdf', [DirectPurchaseController::class, 'materialRequestPdf'])->whereNumber('id')->name('direct-purchase.material-request-pdf');
    Route::post('direct-purchase/{id}/submit', [DirectPurchaseController::class, 'submit'])->name('direct-purchase.submit');
    Route::post('direct-purchase/{id}/approve', [DirectPurchaseController::class, 'approve'])->name('direct-purchase.approve');
    Route::post('direct-purchase/{id}/reject', [DirectPurchaseController::class, 'reject'])->name('direct-purchase.reject');
    Route::get('direct-purchase/{id}/pdf', [DirectPurchaseController::class, 'pdf'])->name('direct-purchase.pdf');
    Route::get('direct-purchase/{id}/finance-form', [DirectPurchaseController::class, 'financeForm'])->name('direct-purchase.finance-form');
    Route::post('direct-purchase/{id}/documents', [DirectPurchaseController::class, 'uploadDocument'])->name('direct-purchase.documents.store');
    Route::get('direct-purchase/{id}/documents/{document}', [DirectPurchaseController::class, 'viewDocument'])->name('direct-purchase.documents.show');
    Route::delete('direct-purchase/{id}/documents/{document}', [DirectPurchaseController::class, 'deleteDocument'])->name('direct-purchase.documents.destroy');
    Route::resource('direct-purchase', DirectPurchaseController::class);

    Route::get('goods-receipt/data', [GoodsReceiptController::class, 'data'])->name('goods-receipt.data');
    Route::get('goods-receipt/fetch-source-items', [GoodsReceiptController::class, 'fetchSourceItems'])->name('goods-receipt.fetch-source-items');
    Route::post('goods-receipt/{id}/documents', [GoodsReceiptController::class, 'uploadDocument'])->name('goods-receipt.documents.store');
    Route::get('goods-receipt/{id}/documents/{document}', [GoodsReceiptController::class, 'viewDocument'])->name('goods-receipt.documents.show');
    Route::delete('goods-receipt/{id}/documents/{document}', [GoodsReceiptController::class, 'deleteDocument'])->name('goods-receipt.documents.destroy');
    Route::post('goods-receipt/{id}/items/{item}/photos', [GoodsReceiptController::class, 'uploadItemPhotos'])->whereNumber(['id', 'item'])->name('goods-receipt.photos.store');
    Route::get('goods-receipt/{id}/items/{item}/photos/{document}', [GoodsReceiptController::class, 'viewItemPhoto'])->whereNumber(['id', 'item', 'document'])->name('goods-receipt.photos.show');
    Route::delete('goods-receipt/{id}/items/{item}/photos/{document}', [GoodsReceiptController::class, 'deleteItemPhoto'])->whereNumber(['id', 'item', 'document'])->name('goods-receipt.photos.destroy');
    Route::resource('goods-receipt', GoodsReceiptController::class)->only(['index', 'create', 'store', 'show', 'destroy']);

    Route::get('stock-out', [StockOutController::class, 'index'])->name('stock-out.index');
    Route::post('stock-out', [StockOutController::class, 'store'])->name('stock-out.store');
    Route::get('stock-out/stock-options', [StockOutController::class, 'stockOptions'])->name('stock-out.stock-options');

    Route::get('stock-transfer/data', [StockTransferController::class, 'data'])->name('stock-transfer.data');
    Route::get('stock-transfer/available-stock', [StockTransferController::class, 'availableStock'])->name('stock-transfer.available-stock');
    Route::resource('stock-transfer', StockTransferController::class)->only(['index', 'create', 'store', 'show']);

    Route::get('branch-transfer/data', [BranchTransferController::class, 'data'])->name('branch-transfer.data');
    Route::get('branch-transfer/stock-options', [BranchTransferController::class, 'stockOptions'])->name('branch-transfer.stock-options');
    Route::post('branch-transfer/{id}/ship', [BranchTransferController::class, 'ship'])->whereNumber('id')->name('branch-transfer.ship');
    Route::get('branch-transfer/{id}/pdf', [BranchTransferController::class, 'pdf'])->whereNumber('id')->name('branch-transfer.pdf');
    Route::post('branch-transfer/{id}/inspect', [BranchTransferController::class, 'inspect'])->whereNumber('id')->name('branch-transfer.inspect');
    Route::post('branch-transfer/{id}/receive', [BranchTransferController::class, 'receive'])->whereNumber('id')->name('branch-transfer.receive');
    Route::post('branch-transfer/{id}/items/{item}/photos', [BranchTransferController::class, 'uploadPhotos'])->whereNumber('id')->name('branch-transfer.photos.store');
    Route::get('branch-transfer/{id}/items/{item}/photos/{document}', [BranchTransferController::class, 'viewPhoto'])->whereNumber('id')->name('branch-transfer.photos.show');
    Route::delete('branch-transfer/{id}/items/{item}/photos/{document}', [BranchTransferController::class, 'deletePhoto'])->whereNumber('id')->name('branch-transfer.photos.destroy');
    Route::resource('branch-transfer', BranchTransferController::class);
    Route::get('item-loan/data', [ItemLoanController::class, 'data'])->name('item-loan.data');
    Route::get('item-loan/stock-options', [ItemLoanController::class, 'stockOptions'])->name('item-loan.stock-options');
    Route::post('item-loan/reminder', [ItemLoanController::class, 'saveReminder'])->name('item-loan.reminder');
    Route::get('item-loan/{id}/pdf', [ItemLoanController::class, 'pdf'])->whereNumber('id')->name('item-loan.pdf');
    Route::post('item-loan/{id}/return', [ItemLoanController::class, 'recordReturn'])->whereNumber('id')->name('item-loan.return');
    Route::post('item-loan/{id}/extend', [ItemLoanController::class, 'extend'])->whereNumber('id')->name('item-loan.extend');
    Route::post('item-loan/{id}/cancel', [ItemLoanController::class, 'cancel'])->whereNumber('id')->name('item-loan.cancel');
    Route::post('item-loan/{id}/items/{item}/photos', [ItemLoanController::class, 'uploadPhotos'])->whereNumber(['id', 'item'])->name('item-loan.photos.store');
    Route::get('item-loan/{id}/items/{item}/photos/{document}', [ItemLoanController::class, 'viewPhoto'])->whereNumber(['id', 'item', 'document'])->name('item-loan.photos.show');
    Route::delete('item-loan/{id}/items/{item}/photos/{document}', [ItemLoanController::class, 'deletePhoto'])->whereNumber(['id', 'item', 'document'])->name('item-loan.photos.destroy');
    Route::resource('item-loan', ItemLoanController::class)->only(['index', 'create', 'store', 'show']);

    // Produksi: Material Request -> Serah Terima -> Produksi
    // Template Material Request (tab di daftar MR; hak mengikuti modul Material Request).
    Route::get('material-request/templates/data', [MaterialRequestTemplateController::class, 'data'])->name('material-request.template-data');
    Route::get('material-request/templates/options', [MaterialRequestTemplateController::class, 'options'])->name('material-request.template-options');
    Route::get('material-request/templates/create', [MaterialRequestTemplateController::class, 'create'])->name('material-request.template-create');
    Route::post('material-request/templates', [MaterialRequestTemplateController::class, 'store'])->name('material-request.template-store');
    Route::get('material-request/templates/{id}/items', [MaterialRequestTemplateController::class, 'items'])->whereNumber('id')->name('material-request.template-items');
    Route::get('material-request/templates/{id}/edit', [MaterialRequestTemplateController::class, 'edit'])->whereNumber('id')->name('material-request.template-edit');
    Route::put('material-request/templates/{id}', [MaterialRequestTemplateController::class, 'update'])->whereNumber('id')->name('material-request.template-update');
    Route::post('material-request/templates/{id}/duplicate', [MaterialRequestTemplateController::class, 'duplicate'])->whereNumber('id')->name('material-request.template-duplicate');
    Route::delete('material-request/templates/{id}', [MaterialRequestTemplateController::class, 'destroy'])->whereNumber('id')->name('material-request.template-destroy');
    Route::get('material-request/data', [MaterialRequestController::class, 'data'])->name('material-request.data');
    Route::get('material-request/search-products', [MaterialRequestController::class, 'searchProducts'])->name('material-request.search-products');
    Route::post('material-request/{id}/approve', [MaterialRequestController::class, 'approve'])->whereNumber('id')->name('material-request.approve');
    Route::post('material-request/{id}/reject', [MaterialRequestController::class, 'reject'])->whereNumber('id')->name('material-request.reject');
    Route::patch('material-request/{id}/close', [MaterialRequestController::class, 'close'])->whereNumber('id')->name('material-request.close');
    Route::get('material-request/{id}/pdf', [MaterialRequestController::class, 'pdf'])->whereNumber('id')->name('material-request.pdf');
    Route::resource('material-request', MaterialRequestController::class);

    Route::get('material-handover/data', [MaterialHandoverController::class, 'data'])->name('material-handover.data');
    Route::get('material-handover/{id}/pdf', [MaterialHandoverController::class, 'pdf'])->whereNumber('id')->name('material-handover.pdf');
    Route::resource('material-handover', MaterialHandoverController::class)->only(['index', 'create', 'store', 'show']);

    Route::get('production/data', [ProductionController::class, 'data'])->name('production.data');
    Route::get('production/pool', [ProductionController::class, 'pool'])->name('production.pool');
    Route::get('production/search-products', [ProductionController::class, 'searchProducts'])->name('production.search-products');
    Route::post('production/{id}/void', [ProductionController::class, 'void'])->whereNumber('id')->name('production.void');
    Route::resource('production', ProductionController::class)->only(['index', 'create', 'store', 'show']);

    Route::get('material-return/data', [MaterialReturnController::class, 'data'])->name('material-return.data');
    Route::get('material-return/pool', [MaterialReturnController::class, 'pool'])->name('material-return.pool');
    Route::post('material-return/{id}/approve', [MaterialReturnController::class, 'approve'])->whereNumber('id')->name('material-return.approve');
    Route::post('material-return/{id}/reject', [MaterialReturnController::class, 'reject'])->whereNumber('id')->name('material-return.reject');
    Route::resource('material-return', MaterialReturnController::class)->only(['index', 'create', 'store', 'show']);

    Route::get('pos/data', [PosController::class, 'data'])->name('pos.data');
    Route::get('pos/quotation-items/{id}', [PosController::class, 'quotationItems'])->whereNumber('id')->name('pos.quotation-items');
    Route::post('pos/{id}/submit', [PosController::class, 'submit'])->whereNumber('id')->name('pos.submit');
    Route::post('pos/{id}/approve', [PosController::class, 'approve'])->whereNumber('id')->name('pos.approve');
    Route::post('pos/{id}/reject', [PosController::class, 'reject'])->whereNumber('id')->name('pos.reject');
    Route::resource('pos', PosController::class)->only(['index', 'create', 'store', 'show', 'edit', 'update', 'destroy']);


    Route::get('stock-entry/data', [StockEntryController::class, 'data'])->name('stock-entry.data');
    Route::get('stock-entry/search-products', [StockEntryController::class, 'searchProducts'])->name('stock-entry.search-products');
    Route::get('stock-entry/balances', [StockEntryController::class, 'balances'])->name('stock-entry.balances');
    Route::resource('stock-entry', StockEntryController::class)->only(['index', 'create', 'store', 'show']);

    Route::get('stock-detail', [StockDetailController::class, 'index'])->name('stock-detail.index');
    Route::get('stock-detail/data', [StockDetailController::class, 'data'])->name('stock-detail.data');
    Route::post('stock-detail/save', [StockDetailController::class, 'save'])->name('stock-detail.save');
    Route::get('stock-detail/{id}', [StockDetailController::class, 'show'])->whereNumber('id')->name('stock-detail.show');

    Route::get('stock-report', [StockReportController::class, 'index'])->name('stock-report.index');
    Route::get('stock-report/data', [StockReportController::class, 'data'])->name('stock-report.data');
    Route::get('stock-report/card/{productId}', [StockReportController::class, 'card'])->name('stock-report.card');

    Route::get('packing-list/data', [PackingListController::class, 'data'])->name('packing-list.data');
    Route::get('packing-list/project-data', [PackingListController::class, 'projectData'])->name('packing-list.project-data');
    Route::get('packing-list/stock-options', [PackingListController::class, 'stockOptions'])->name('packing-list.stock-options');
    Route::post('packing-list/{id}/ready', [PackingListController::class, 'ready'])->whereNumber('id')->name('packing-list.ready');
    Route::post('packing-list/{id}/reopen', [PackingListController::class, 'reopen'])->whereNumber('id')->name('packing-list.reopen');
    Route::get('packing-list/{id}/pdf', [PackingListController::class, 'pdf'])->whereNumber('id')->name('packing-list.pdf');
    Route::resource('packing-list', PackingListController::class);

    Route::get('delivery-order/data', [DeliveryOrderController::class, 'data'])->name('delivery-order.data');
    Route::get('delivery-order/packing-lists', [DeliveryOrderController::class, 'packingLists'])->name('delivery-order.packing-lists');
    Route::get('delivery-order/project-stock', [DeliveryOrderController::class, 'projectStock'])->name('delivery-order.project-stock');
    Route::get('delivery-order/stock-options', [DeliveryOrderController::class, 'stockOptions'])->name('delivery-order.stock-options');
    Route::post('delivery-order/{id}/post', [DeliveryOrderController::class, 'post'])->name('delivery-order.post');
    Route::get('delivery-order/{id}/pdf', [DeliveryOrderController::class, 'pdf'])->name('delivery-order.pdf');
    Route::resource('delivery-order', DeliveryOrderController::class);

    Route::get('stock-opname/data', [StockOpnameController::class, 'data'])->name('stock-opname.data');
    Route::get('stock-opname/system-stock', [StockOpnameController::class, 'systemStock'])->name('stock-opname.system-stock');
    Route::get('stock-opname/search-products', [StockOpnameController::class, 'searchProducts'])->name('stock-opname.search-products');
    Route::post('stock-opname/{id}/approve', [StockOpnameController::class, 'approve'])->name('stock-opname.approve');
    Route::resource('stock-opname', StockOpnameController::class);

    Route::get('supplier/data', [SupplierController::class, 'data'])->name('supplier.data');
    Route::get('supplier/search', [SupplierController::class, 'search'])->name('supplier.search');
    Route::get('supplier-bill/data', [SupplierBillController::class, 'data'])->name('supplier-bill.data');
    Route::get('supplier-bill/billable-lines', [SupplierBillController::class, 'billableLines'])->name('supplier-bill.billable-lines');
    Route::post('supplier-bill/{id}/approve', [SupplierBillController::class, 'approve'])->name('supplier-bill.approve');
    Route::post('supplier-bill/{id}/void', [SupplierBillController::class, 'void'])->name('supplier-bill.void');
    Route::post('supplier-bill/{id}/documents', [SupplierBillController::class, 'uploadDocument'])->name('supplier-bill.documents.store');
    Route::get('supplier-bill/{id}/documents/{document}', [SupplierBillController::class, 'viewDocument'])->name('supplier-bill.documents.show');
    Route::delete('supplier-bill/{id}/documents/{document}', [SupplierBillController::class, 'deleteDocument'])->name('supplier-bill.documents.destroy');
    Route::resource('supplier-bill', SupplierBillController::class);

    Route::get('supplier-payment/data', [SupplierPaymentController::class, 'data'])->name('supplier-payment.data');
    Route::get('supplier-payment/open-bills', [SupplierPaymentController::class, 'openBills'])->name('supplier-payment.open-bills');
    Route::post('supplier-payment/{id}/approve', [SupplierPaymentController::class, 'approve'])->name('supplier-payment.approve');
    Route::post('supplier-payment/{id}/void', [SupplierPaymentController::class, 'void'])->name('supplier-payment.void');
    Route::post('supplier-payment/{id}/documents', [SupplierPaymentController::class, 'uploadDocument'])->name('supplier-payment.documents.store');
    Route::get('supplier-payment/{id}/documents/{document}', [SupplierPaymentController::class, 'viewDocument'])->name('supplier-payment.documents.show');
    Route::delete('supplier-payment/{id}/documents/{document}', [SupplierPaymentController::class, 'deleteDocument'])->name('supplier-payment.documents.destroy');
    Route::resource('supplier-payment', SupplierPaymentController::class);

    Route::get('supplier-refund/data', [SupplierRefundController::class, 'data'])->name('supplier-refund.data');
    Route::post('supplier-refund/{id}/approve', [SupplierRefundController::class, 'approve'])->name('supplier-refund.approve');
    Route::post('supplier-refund/{id}/void', [SupplierRefundController::class, 'void'])->name('supplier-refund.void');
    Route::post('supplier-refund/{id}/documents', [SupplierRefundController::class, 'uploadDocument'])->name('supplier-refund.documents.store');
    Route::get('supplier-refund/{id}/documents/{document}', [SupplierRefundController::class, 'viewDocument'])->name('supplier-refund.documents.show');
    Route::delete('supplier-refund/{id}/documents/{document}', [SupplierRefundController::class, 'deleteDocument'])->name('supplier-refund.documents.destroy');
    Route::resource('supplier-refund', SupplierRefundController::class)->only(['index', 'create', 'store', 'show', 'edit', 'update', 'destroy']);

    Route::get('supplier-return/data', [SupplierReturnController::class, 'data'])->name('supplier-return.data');
    Route::get('supplier-return/returnable-lines', [SupplierReturnController::class, 'returnableLines'])->name('supplier-return.returnable-lines');
    Route::get('supplier-return/stock-options', [SupplierReturnController::class, 'stockOptions'])->name('supplier-return.stock-options');
    Route::resource('supplier-return', SupplierReturnController::class)->only(['index', 'create', 'store', 'show']);
    Route::patch('supplier-bill/{id}/pph-slip', [SupplierBillController::class, 'updatePphSlip'])->name('supplier-bill.pph-slip');
    Route::patch('supplier-bill/{id}/exchange-rate', [SupplierBillController::class, 'updateExchangeRate'])->name('supplier-bill.exchange-rate');

    Route::get('payable-report', [PayableReportController::class, 'index'])->name('payable-report.index');
    Route::get('payable-report/data', [PayableReportController::class, 'data'])->name('payable-report.data');
    Route::get('payable-report/export', [PayableReportController::class, 'export'])->name('payable-report.export');

    Route::post('supplier/{id}/advance-limit', [SupplierController::class, 'updateAdvanceLimit'])->name('supplier.advance.approve');
    Route::resource('supplier', SupplierController::class)->except(['create', 'show']);

    Route::get('profit-estimate/data', [ProfitEstimateController::class, 'data'])->name('profit-estimate.data');
    Route::get('profit-estimate/{id}/sync', [ProfitEstimateController::class, 'sync'])->name('profit-estimate.sync');
    Route::get('profit-estimate/{id}/pdf', [ProfitEstimateController::class, 'pdf'])->name('profit-estimate.pdf');
    Route::resource('profit-estimate', ProfitEstimateController::class);

    // ============================================================
    // Employee Relations (ER)
    // Implementasi penuh mengikuti employee-management.md
    // ============================================================

    Route::get('employee-management/data', [EmployeeManagementController::class, 'data'])->name('employee-management.data');
    Route::get('employee-management/search-managers', [EmployeeManagementController::class, 'searchManagers'])->name('employee-management.search-managers');
    Route::get('employee-management/{employee}/families', [EmployeeManagementController::class, 'families'])->name('employee-management.families');
    Route::post('employee-management/{employee}/families', [EmployeeManagementController::class, 'storeFamily'])->name('employee-management.families.store');
    Route::put('employee-management/{employee}/families/{familyId}', [EmployeeManagementController::class, 'updateFamily'])->name('employee-management.families.update');
    Route::delete('employee-management/{employee}/families/{familyId}', [EmployeeManagementController::class, 'destroyFamily'])->name('employee-management.families.destroy');
    Route::put('employee-management/{employee}/terminate', [EmployeeManagementController::class, 'terminate'])->name('employee-management.terminate');
    Route::put('employee-management/{employee}/reactivate', [EmployeeManagementController::class, 'reactivate'])->name('employee-management.reactivate');
    Route::resource('employee-management', EmployeeManagementController::class)->except(['create']);

    Route::get('attendance/data', [AttendanceController::class, 'data'])->name('attendance.data');
    Route::get('attendance/office', [AttendanceController::class, 'office'])->name('attendance.office');
    Route::post('attendance/office', [AttendanceController::class, 'storeOffice'])->name('attendance.office.store');
    Route::put('attendance/office/{officeId}', [AttendanceController::class, 'updateOffice'])->name('attendance.office.update');
    Route::delete('attendance/office/{officeId}', [AttendanceController::class, 'destroyOffice'])->name('attendance.office.destroy');
    Route::post('attendance/shift', [AttendanceController::class, 'storeShift'])->name('attendance.shift.store');
    Route::put('attendance/shift/{shiftId}', [AttendanceController::class, 'updateShift'])->name('attendance.shift.update');
    Route::delete('attendance/shift/{shiftId}', [AttendanceController::class, 'destroyShift'])->name('attendance.shift.destroy');
    Route::post('attendance/manual', [AttendanceController::class, 'manual'])->name('attendance.manual');
    Route::post('attendance/import-device', [AttendanceController::class, 'importDevice'])->name('attendance.import-device');
    Route::get('attendance/corrections/data', [AttendanceController::class, 'correctionsData'])->name('attendance.corrections.data');
    Route::post('attendance/corrections', [AttendanceController::class, 'storeCorrection'])->name('attendance.corrections.store');
    Route::post('attendance/corrections/{correctionId}/approve', [AttendanceController::class, 'approveCorrection'])->name('attendance.corrections.approve');
    Route::post('attendance/corrections/{correctionId}/reject', [AttendanceController::class, 'rejectCorrection'])->name('attendance.corrections.reject');
    Route::post('attendance/{attendance}/approve', [AttendanceController::class, 'approve'])->name('attendance.approve');
    Route::post('attendance/{attendance}/reject', [AttendanceController::class, 'reject'])->name('attendance.reject');
    Route::resource('attendance', AttendanceController::class)->except(['create', 'edit', 'store', 'update', 'destroy']);

    Route::get('leave-request/data', [LeaveRequestController::class, 'data'])->name('leave-request.data');
    Route::get('leave-request/balances', [LeaveRequestController::class, 'balances'])->name('leave-request.balances');
    Route::post('leave-request/{leave}/approve', [LeaveRequestController::class, 'approve'])->name('leave-request.approve');
    Route::post('leave-request/{leave}/reject', [LeaveRequestController::class, 'reject'])->name('leave-request.reject');
    Route::post('leave-request/{leave}/revise', [LeaveRequestController::class, 'revise'])->name('leave-request.revise');
    Route::post('leave-request/{leave}/cancel', [LeaveRequestController::class, 'cancel'])->name('leave-request.cancel');
    Route::resource('leave-request', LeaveRequestController::class)->except(['create', 'edit']);

    Route::get('overtime-request/data', [OvertimeRequestController::class, 'data'])->name('overtime-request.data');
    Route::get('overtime-request/fetch-attendance', [OvertimeRequestController::class, 'fetchAttendance'])->name('overtime-request.fetch-attendance');
    Route::post('overtime-request/{overtime}/approve', [OvertimeRequestController::class, 'approve'])->name('overtime-request.approve');
    Route::post('overtime-request/{overtime}/reject', [OvertimeRequestController::class, 'reject'])->name('overtime-request.reject');
    Route::post('overtime-request/{overtime}/cancel', [OvertimeRequestController::class, 'cancel'])->name('overtime-request.cancel');
    Route::resource('overtime-request', OvertimeRequestController::class)->except(['create', 'edit']);

    Route::get('loan/data', [LoanController::class, 'data'])->name('loan.data');
    Route::post('loan/{loan}/approve', [LoanController::class, 'approve'])->name('loan.approve');
    Route::post('loan/{loan}/reject', [LoanController::class, 'reject'])->name('loan.reject');
    Route::post('loan/{loan}/settle', [LoanController::class, 'settle'])->name('loan.settle');
    Route::post('loan/installments/{installmentId}/pay', [LoanController::class, 'pay'])->name('loan.installments.pay');
    Route::resource('loan', LoanController::class)->except(['create', 'edit']);

    Route::get('payroll/data', [PayrollController::class, 'data'])->name('payroll.data');
    Route::post('payroll/{payroll}/generate-draft', [PayrollController::class, 'generateDraft'])->name('payroll.generate-draft');
    Route::post('payroll/{payroll}/finalize', [PayrollController::class, 'finalize'])->name('payroll.finalize');
    Route::post('payroll/{payroll}/components', [PayrollController::class, 'updateComponent'])->name('payroll.components.store');
    Route::put('payroll/{payroll}/components/{componentId}', [PayrollController::class, 'updateComponent'])->name('payroll.components.update');
    Route::delete('payroll/{payroll}/components/{componentId}', [PayrollController::class, 'destroyComponent'])->name('payroll.components.destroy');
    Route::get('payroll/{payroll}/payslip/{payslipId}/pdf', [PayrollController::class, 'payslipPdf'])->name('payroll.payslip.pdf');
    Route::get('payroll/{payroll}/excel', [PayrollController::class, 'excel'])->name('payroll.excel');
    Route::resource('payroll', PayrollController::class)->except(['create', 'update', 'destroy']);

    // Employee salary components (Tab Komponen Gaji)
    Route::get('employee-management/{employee}/salary-components', [EmployeeManagementController::class, 'salaryComponents'])->name('employee-management.salary-components');
    Route::post('employee-management/{employee}/salary-components', [EmployeeManagementController::class, 'storeSalaryComponent'])->name('employee-management.salary-components.store');
    Route::put('employee-management/{employee}/salary-components/{employeeSalaryComponentId}', [EmployeeManagementController::class, 'updateSalaryComponent'])->name('employee-management.salary-components.update');
    Route::delete('employee-management/{employee}/salary-components/{employeeSalaryComponentId}', [EmployeeManagementController::class, 'destroySalaryComponent'])->name('employee-management.salary-components.destroy');

    Route::resource('sales-target', SalesTargetController::class)->except(['show']);
    Route::get('dashboard-visit-planner', [DashboardVisitPlannerController::class, 'index'])
        ->name('dashboard-visit-planner.index');
    Route::get('dashboard-visit-target', [DashboardVisitTargetController::class, 'index'])->name('dashboard-visit-target.index');
    Route::get('dashboard-visit-target/detail', [DashboardVisitTargetController::class, 'detail'])->name('dashboard-visit-target.detail');
    Route::get('dashboard-visit-planner/schedule-pdf', [DashboardVisitPlannerController::class, 'schedulePdf'])
        ->name('dashboard-visit-planner.schedule-pdf');
    Route::get('dashboard-visit-planner/visit-detail', [DashboardVisitPlannerController::class, 'visitDetail'])
        ->name('dashboard-visit-planner.visit-detail');

    Route::get('dashboard-achievement', [DashboardAchievementController::class, 'index'])
        ->name('dashboard-achievement.index');

    Route::get('/notifications/count', [NotificationController::class, 'count'])->name('notifications.count');
    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/notifications/all', [NotificationController::class, 'all'])->name('notifications.all');
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead'])->name('notifications.mark-read');
    Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');

});
