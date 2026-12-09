<?php

use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Api\Internal\AmoAccountApiController;
use App\Http\Controllers\Api\Internal\DashboardApiController;
use App\Http\Controllers\Web\AmoAccountController;
use App\Http\Controllers\Web\AmoAccountIntegrationsController;
use App\Http\Controllers\Web\AmoAccountWidgetsController;
use App\Http\Controllers\Web\AmoAnalyticsCenterController;
use App\Http\Controllers\Web\AmoAutomationCenterController;
use App\Http\Controllers\Web\AmoCatalogsController;
use App\Http\Controllers\Web\AmoCrmStructureCenterController;
use App\Http\Controllers\Web\AmoDataCenterController;
use App\Http\Controllers\Web\AmoExternalOAuthController;
use App\Http\Controllers\Web\AmoLeadTransferController;
use App\Http\Controllers\Web\AmoContactsController;
use App\Http\Controllers\Web\AmoLeadsController;
use App\Http\Controllers\Web\AmoPipelinesController;
use App\Http\Controllers\Web\AmoResponsibilityRedistributionController;
use App\Http\Controllers\Web\AmoRolesController;
use App\Http\Controllers\Web\AmoSyncCenterController;
use App\Http\Controllers\Web\AmoTaskStatisticsController;
use App\Http\Controllers\Web\AmoUsersController;
use App\Http\Controllers\Web\ApiLogController;
use App\Http\Controllers\Web\AmoAccountWebhooksController;
use App\Http\Controllers\Web\CrmAuditController;
use App\Http\Controllers\Web\DashboardController;
use App\Http\Controllers\Web\LeadSyncScheduleController;
use App\Http\Controllers\Webhook\AmoWebhookController;
use App\Http\Controllers\Widget\Clients\Eurohome\AmoBudgetSegmentController;
use App\Http\Controllers\Widget\Clients\Eurohome\AmoClientDashboardController;
use App\Http\Controllers\Widget\Clients\Eurohome\AmoDesignerCategoryController;
use App\Http\Controllers\Widget\Clients\Eurohome\AmoManagerTopupController;
use App\Http\Controllers\Widget\Clients\Eurohome\AmoProductGroupController;
use App\Http\Controllers\Widget\Clients\Eurohome\AmoSupplierController;
use App\Http\Controllers\Widget\AmoManagerPipelineDashboardController;
use App\Http\Controllers\Widget\AmoTaskOverdueDashboardController;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');

Route::middleware('guest')->group(function (): void {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    Route::post('/login', [AuthenticatedSessionController::class, 'store']);
    Route::get('/register', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('/register', [RegisteredUserController::class, 'store']);
});

Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->middleware('auth')->name('logout');

Route::post('/amo-oauth/external/secrets', [AmoExternalOAuthController::class, 'secrets'])
    ->withoutMiddleware([VerifyCsrfToken::class])
    ->name('amo-oauth.external.secrets');
Route::get('/amo-oauth/callback', [AmoExternalOAuthController::class, 'callback'])->name('amo-oauth.callback');
Route::get('/install', [AmoExternalOAuthController::class, 'install'])->name('amo-oauth.install');
Route::get('/widgets/amo/{publicKey}/task-overdue-dashboard', [AmoTaskOverdueDashboardController::class, 'show'])
    ->middleware('amo-widget-frame-policy')
    ->name('widgets.amo.task-overdue-dashboard.show');
Route::get('/widgets/amo/{publicKey}/task-overdue-dashboard-v2', [AmoTaskOverdueDashboardController::class, 'showV2'])
    ->middleware('amo-widget-frame-policy')
    ->name('widgets.amo.task-overdue-dashboard-v2.show');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard', [AmoTaskOverdueDashboardController::class, 'json'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard.show');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2/user-overdue-tasks', [AmoTaskOverdueDashboardController::class, 'userOverdueTasks'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2.user-overdue-tasks');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2/recruiter-leads', [AmoTaskOverdueDashboardController::class, 'recruiterLeads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2.recruiter-leads');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2/recruiter-team-city-breakdown', [AmoTaskOverdueDashboardController::class, 'recruiterTeamCityBreakdown'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2.recruiter-team-city-breakdown');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2/task-statistics', [AmoTaskOverdueDashboardController::class, 'taskStatistics'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2.task-statistics');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2/project-city-vacancy', [AmoTaskOverdueDashboardController::class, 'projectCityVacancyBreakdown'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2.project-city-vacancy');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2/project-city-vacancy-leads', [AmoTaskOverdueDashboardController::class, 'projectCityVacancyLeads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2.project-city-vacancy-leads');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2/recruiter-schedule', [AmoTaskOverdueDashboardController::class, 'recruiterScheduleBreakdown'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2.recruiter-schedule');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2/manager-leads', [AmoTaskOverdueDashboardController::class, 'managerLeads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2.manager-leads');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2/manager-leads-list', [AmoTaskOverdueDashboardController::class, 'managerLeadsList'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2.manager-leads-list');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2/avito-cabinet-breakdown', [AmoTaskOverdueDashboardController::class, 'avitoCabinetBreakdown'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2.avito-cabinet-breakdown');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2/avito-cabinet-leads', [AmoTaskOverdueDashboardController::class, 'avitoCabinetLeads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2.avito-cabinet-leads');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2/shift-date-leads', [AmoTaskOverdueDashboardController::class, 'shiftDateLeads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2.shift-date-leads');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2/mass-recruitment-funnel', [AmoTaskOverdueDashboardController::class, 'massRecruitmentFunnel'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2.mass-recruitment-funnel');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2/mass-recruitment-funnel-leads', [AmoTaskOverdueDashboardController::class, 'massRecruitmentFunnelLeads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2.mass-recruitment-funnel-leads');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2/mass-recruitment-loss-reasons', [AmoTaskOverdueDashboardController::class, 'massRecruitmentLossReasons'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2.mass-recruitment-loss-reasons');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2/mass-recruitment-loss-reason-leads', [AmoTaskOverdueDashboardController::class, 'massRecruitmentLossReasonLeads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2.mass-recruitment-loss-reason-leads');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2/export', [AmoTaskOverdueDashboardController::class, 'exportV2'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2.export');

// Task Overdue Dashboard V2 Dev
Route::get('/widgets/amo/{publicKey}/task-overdue-dashboard-v2-dev', [AmoTaskOverdueDashboardController::class, 'showV2Dev'])
    ->middleware('amo-widget-frame-policy')
    ->name('widgets.amo.task-overdue-dashboard-v2-dev.show');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2-dev/user-overdue-tasks', [AmoTaskOverdueDashboardController::class, 'userOverdueTasksDev'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2-dev.user-overdue-tasks');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2-dev/recruiter-leads', [AmoTaskOverdueDashboardController::class, 'recruiterLeadsDev'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2-dev.recruiter-leads');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2-dev/recruiter-team-city-breakdown', [AmoTaskOverdueDashboardController::class, 'recruiterTeamCityBreakdownDev'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2-dev.recruiter-team-city-breakdown');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2-dev/task-statistics', [AmoTaskOverdueDashboardController::class, 'taskStatisticsDev'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2-dev.task-statistics');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2-dev/project-city-vacancy', [AmoTaskOverdueDashboardController::class, 'projectCityVacancyBreakdownDev'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2-dev.project-city-vacancy');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2-dev/project-city-vacancy-leads', [AmoTaskOverdueDashboardController::class, 'projectCityVacancyLeadsDev'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2-dev.project-city-vacancy-leads');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2-dev/recruiter-schedule', [AmoTaskOverdueDashboardController::class, 'recruiterScheduleBreakdownDev'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2-dev.recruiter-schedule');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2-dev/manager-leads', [AmoTaskOverdueDashboardController::class, 'managerLeadsDev'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2-dev.manager-leads');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2-dev/manager-leads-list', [AmoTaskOverdueDashboardController::class, 'managerLeadsListDev'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2-dev.manager-leads-list');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2-dev/avito-cabinet-breakdown', [AmoTaskOverdueDashboardController::class, 'avitoCabinetBreakdownDev'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2-dev.avito-cabinet-breakdown');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2-dev/avito-cabinet-leads', [AmoTaskOverdueDashboardController::class, 'avitoCabinetLeadsDev'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2-dev.avito-cabinet-leads');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2-dev/shift-date-leads', [AmoTaskOverdueDashboardController::class, 'shiftDateLeadsDev'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2-dev.shift-date-leads');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2-dev/mass-recruitment-funnel', [AmoTaskOverdueDashboardController::class, 'massRecruitmentFunnelDev'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2-dev.mass-recruitment-funnel');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2-dev/mass-recruitment-funnel-leads', [AmoTaskOverdueDashboardController::class, 'massRecruitmentFunnelLeadsDev'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2-dev.mass-recruitment-funnel-leads');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2-dev/mass-recruitment-loss-reasons', [AmoTaskOverdueDashboardController::class, 'massRecruitmentLossReasonsDev'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2-dev.mass-recruitment-loss-reasons');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2-dev/mass-recruitment-loss-reason-leads', [AmoTaskOverdueDashboardController::class, 'massRecruitmentLossReasonLeadsDev'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2-dev.mass-recruitment-loss-reason-leads');
Route::get('/api/widgets/amo/{publicKey}/task-overdue-dashboard-v2-dev/export', [AmoTaskOverdueDashboardController::class, 'exportV2Dev'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.task-overdue-dashboard-v2-dev.export');

// Manager Pipeline Dashboard (anyservice — воронка "Менеджеры подбор")
Route::get('/widgets/amo/{publicKey}/manager-pipeline-dashboard', [AmoManagerPipelineDashboardController::class, 'show'])
    ->middleware('amo-widget-frame-policy')
    ->name('widgets.amo.manager-pipeline-dashboard.show');
Route::get('/api/widgets/amo/{publicKey}/manager-pipeline-dashboard/overview', [AmoManagerPipelineDashboardController::class, 'overview'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-pipeline-dashboard.overview');
Route::get('/api/widgets/amo/{publicKey}/manager-pipeline-dashboard/overview-leads', [AmoManagerPipelineDashboardController::class, 'overviewLeads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-pipeline-dashboard.overview-leads');
Route::get('/api/widgets/amo/{publicKey}/manager-pipeline-dashboard/shift-breakdown', [AmoManagerPipelineDashboardController::class, 'shiftBreakdown'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-pipeline-dashboard.shift-breakdown');
Route::get('/api/widgets/amo/{publicKey}/manager-pipeline-dashboard/shift-leads', [AmoManagerPipelineDashboardController::class, 'shiftLeads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-pipeline-dashboard.shift-leads');
Route::get('/api/widgets/amo/{publicKey}/manager-pipeline-dashboard/avito-cabinet-breakdown', [AmoManagerPipelineDashboardController::class, 'avitoCabinetBreakdown'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-pipeline-dashboard.avito-cabinet-breakdown');
Route::get('/api/widgets/amo/{publicKey}/manager-pipeline-dashboard/avito-cabinet-leads', [AmoManagerPipelineDashboardController::class, 'avitoCabinetLeads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-pipeline-dashboard.avito-cabinet-leads');
Route::get('/api/widgets/amo/{publicKey}/manager-pipeline-dashboard/funnel', [AmoManagerPipelineDashboardController::class, 'funnel'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-pipeline-dashboard.funnel');
Route::get('/api/widgets/amo/{publicKey}/manager-pipeline-dashboard/funnel-leads', [AmoManagerPipelineDashboardController::class, 'funnelLeads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-pipeline-dashboard.funnel-leads');
Route::get('/api/widgets/amo/{publicKey}/manager-pipeline-dashboard/loss-reasons', [AmoManagerPipelineDashboardController::class, 'lossReasons'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-pipeline-dashboard.loss-reasons');
Route::get('/api/widgets/amo/{publicKey}/manager-pipeline-dashboard/loss-reason-leads', [AmoManagerPipelineDashboardController::class, 'lossReasonLeads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-pipeline-dashboard.loss-reason-leads');
Route::get('/api/widgets/amo/{publicKey}/manager-pipeline-dashboard/export', [AmoManagerPipelineDashboardController::class, 'export'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-pipeline-dashboard.export');
Route::get('/api/widgets/amo/{publicKey}/manager-pipeline-dashboard/task-statistics', [AmoManagerPipelineDashboardController::class, 'taskStatistics'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-pipeline-dashboard.task-statistics');
Route::get('/api/widgets/amo/{publicKey}/manager-pipeline-dashboard/user-overdue-tasks', [AmoManagerPipelineDashboardController::class, 'userOverdueTasks'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-pipeline-dashboard.user-overdue-tasks');

// Manager Topup Dashboard
Route::get('/api/widgets/amo/{publicKey}/manager-topup/data', [AmoManagerTopupController::class, 'data'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-topup.data');
Route::get('/api/widgets/amo/{publicKey}/manager-topup/leads', [AmoManagerTopupController::class, 'leads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-topup.leads');
Route::get('/api/widgets/amo/{publicKey}/manager-topup/designers', [AmoManagerTopupController::class, 'designers'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-topup.designers');
Route::get('/api/widgets/amo/{publicKey}/manager-topup/designers/leads', [AmoManagerTopupController::class, 'designerLeads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-topup.designers-leads');
Route::get('/api/widgets/amo/{publicKey}/manager-topup/prepayments', [AmoManagerTopupController::class, 'prepayments'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-topup.prepayments');
Route::get('/api/widgets/amo/{publicKey}/manager-topup/prepayments/leads', [AmoManagerTopupController::class, 'prepaymentLeads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.manager-topup.prepayments-leads');

// Product Group Dashboard
Route::get('/api/widgets/amo/{publicKey}/product-group/data', [AmoProductGroupController::class, 'data'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.product-group.data');
Route::get('/api/widgets/amo/{publicKey}/product-group/leads', [AmoProductGroupController::class, 'leads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.product-group.leads');

// Supplier Dashboard
Route::get('/api/widgets/amo/{publicKey}/supplier/data', [AmoSupplierController::class, 'data'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.supplier.data');
Route::get('/api/widgets/amo/{publicKey}/supplier/leads', [AmoSupplierController::class, 'leads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.supplier.leads');

// Designer Category Dashboard
Route::get('/api/widgets/amo/{publicKey}/designer-category/data', [AmoDesignerCategoryController::class, 'data'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.designer-category.data');
Route::get('/api/widgets/amo/{publicKey}/designer-category/leads', [AmoDesignerCategoryController::class, 'leads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.designer-category.leads');

// Budget Segment Dashboard
Route::get('/api/widgets/amo/{publicKey}/budget-segment/data', [AmoBudgetSegmentController::class, 'data'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.budget-segment.data');
Route::get('/api/widgets/amo/{publicKey}/budget-segment/leads', [AmoBudgetSegmentController::class, 'leads'])
    ->middleware('amo-widget-frame-policy')
    ->name('api.widgets.amo.budget-segment.leads');

// Eurohome — combined dashboard (manager-topup + product-group + supplier + designer-category + budget-segment on one page)
Route::get('/widgets/amo/{publicKey}/eurohome-dashboard', [AmoClientDashboardController::class, 'show'])
    ->middleware('amo-widget-frame-policy')
    ->name('widgets.amo.eurohome-dashboard.show');

Route::post('/webhooks/amo/{webhookKey}', AmoWebhookController::class)
    ->withoutMiddleware([VerifyCsrfToken::class])
    ->middleware('throttle.retry:webhook')
    ->name('webhooks.amo');

Route::middleware('auth')->group(function (): void {
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::get('/amo-oauth/external', [AmoExternalOAuthController::class, 'index'])->name('amo-oauth.external.index');
    Route::get('/amo-oauth/external/{connection}', [AmoExternalOAuthController::class, 'show'])->name('amo-oauth.external.show');
    Route::resource('amo-accounts', AmoAccountController::class)->except(['create', 'store']);
    Route::get('/amo-accounts-export', [AmoAccountController::class, 'export'])->name('amo-accounts.export');
    Route::post('/amo-accounts/{amo_account}/test', [AmoAccountController::class, 'test'])->middleware('throttle:amo-test-connection')->name('amo-accounts.test');
    Route::post('/amo-accounts/{amo_account}/sync', [AmoAccountController::class, 'sync'])->middleware('throttle:amo-sync')->name('amo-accounts.sync');
    Route::post('/amo-accounts/{amo_account}/deactivate', [AmoAccountController::class, 'deactivate'])->name('amo-accounts.deactivate');
    Route::get('/amo-accounts/{amo_account}/dashboard', DashboardController::class)->name('amo-accounts.dashboard');
    Route::get('/amo-accounts/{amo_account}/integrations', AmoAccountIntegrationsController::class)->name('amo-accounts.integrations');
    Route::get('/amo-accounts/{amo_account}/widgets', AmoAccountWidgetsController::class)->name('amo-accounts.widgets');
    Route::get('/amo-accounts/{amo_account}/webhooks', [AmoAccountWebhooksController::class, 'index'])->name('amo-accounts.webhooks.index');
    Route::post('/amo-accounts/{amo_account}/webhooks', [AmoAccountWebhooksController::class, 'store'])->middleware('throttle:amo-write')->name('amo-accounts.webhooks.store');
    Route::patch('/amo-accounts/{amo_account}/webhooks', [AmoAccountWebhooksController::class, 'update'])->middleware('throttle:amo-write')->name('amo-accounts.webhooks.update');
    Route::delete('/amo-accounts/{amo_account}/webhooks', [AmoAccountWebhooksController::class, 'destroy'])->middleware('throttle:amo-write')->name('amo-accounts.webhooks.destroy');
    Route::get('/amo-accounts/{amo_account}/widgets/{dashboard_widget}/settings', [AmoAccountWidgetsController::class, 'settings'])->name('amo-accounts.widgets.settings');
    Route::post('/amo-accounts/{amo_account}/widgets/{dashboard_widget}/settings', [AmoAccountWidgetsController::class, 'updateSettings'])->name('amo-accounts.widgets.settings.update');
    Route::get('/amo-accounts/{amo_account}/catalogs', [AmoCatalogsController::class, 'index'])->name('amo-accounts.catalogs.index');
    Route::post('/amo-accounts/{amo_account}/catalogs', [AmoCatalogsController::class, 'storeCatalog'])->name('amo-accounts.catalogs.store');
    Route::post('/amo-accounts/{amo_account}/catalogs/elements', [AmoCatalogsController::class, 'storeElements'])->name('amo-accounts.catalogs.elements.store');
    Route::post('/amo-accounts/{amo_account}/catalogs/elements/compose-preview', [AmoCatalogsController::class, 'previewComposedElements'])->name('amo-accounts.catalogs.elements.compose-preview');
    Route::post('/amo-accounts/{amo_account}/catalogs/elements/compose-apply', [AmoCatalogsController::class, 'applyComposedElements'])->name('amo-accounts.catalogs.elements.compose-apply');
    Route::post('/amo-accounts/{amo_account}/catalogs/chained-list-fields', [AmoCatalogsController::class, 'storeChainedListField'])->name('amo-accounts.catalogs.chained-list-fields.store');
    Route::post('/amo-accounts/{amo_account}/catalogs/enum-fields', [AmoCatalogsController::class, 'updateEnumField'])->name('amo-accounts.catalogs.enum-fields.update');
    Route::get('/amo-accounts/{amo_account}/data', AmoDataCenterController::class)->name('amo-accounts.data.index');
    Route::get('/amo-accounts/{amo_account}/crm-structure', AmoCrmStructureCenterController::class)->name('amo-accounts.crm-structure.index');
    Route::get('/amo-accounts/{amo_account}/pipelines', [AmoPipelinesController::class, 'index'])->name('amo-accounts.pipelines.index');
    Route::get('/amo-accounts/{amo_account}/pipelines-export', [AmoPipelinesController::class, 'export'])->name('amo-accounts.pipelines.export');
    Route::get('/amo-accounts/{amo_account}/pipelines/create', [AmoPipelinesController::class, 'create'])->name('amo-accounts.pipelines.create');
    Route::get('/amo-accounts/{amo_account}/pipelines/transfer-leads', [AmoLeadTransferController::class, 'index'])->name('amo-accounts.pipelines.transfer-leads');
    Route::post('/amo-accounts/{amo_account}/pipelines/transfer-leads', [AmoLeadTransferController::class, 'store'])->name('amo-accounts.pipelines.transfer-leads.store');
    Route::get('/amo-accounts/{amo_account}/pipelines/{pipelineId}/clone', [AmoPipelinesController::class, 'cloneForm'])->whereNumber('pipelineId')->name('amo-accounts.pipelines.clone-form');
    Route::post('/amo-accounts/{amo_account}/pipelines/{pipelineId}/clone', [AmoPipelinesController::class, 'clone'])->whereNumber('pipelineId')->name('amo-accounts.pipelines.clone');
    Route::get('/amo-accounts/{amo_account}/pipelines/{pipelineId}', [AmoPipelinesController::class, 'show'])->whereNumber('pipelineId')->name('amo-accounts.pipelines.show');
    Route::post('/amo-accounts/{amo_account}/pipelines', [AmoPipelinesController::class, 'store'])->name('amo-accounts.pipelines.store');
    Route::get('/amo-accounts/{amo_account}/automation', AmoAutomationCenterController::class)->name('amo-accounts.automation.index');
    Route::get('/amo-accounts/{amo_account}/responsibility-redistribution', [AmoResponsibilityRedistributionController::class, 'index'])->name('amo-accounts.responsibility-redistribution.index');
    Route::post('/amo-accounts/{amo_account}/responsibility-redistribution/preview', [AmoResponsibilityRedistributionController::class, 'preview'])->name('amo-accounts.responsibility-redistribution.preview');
    Route::post('/amo-accounts/{amo_account}/responsibility-redistribution', [AmoResponsibilityRedistributionController::class, 'store'])->middleware('throttle:amo-write')->name('amo-accounts.responsibility-redistribution.store');
    Route::get('/amo-accounts/{amo_account}/analytics', AmoAnalyticsCenterController::class)->name('amo-accounts.analytics.index');
    Route::get('/amo-accounts/{amo_account}/task-statistics', [AmoTaskStatisticsController::class, 'index'])->name('amo-accounts.task-statistics.index');
    Route::post('/amo-accounts/{amo_account}/task-statistics/sync', [AmoTaskStatisticsController::class, 'sync'])->middleware('throttle:amo-sync')->name('amo-accounts.task-statistics.sync');
    Route::get('/amo-accounts/{amo_account}/task-statistics-export', [AmoTaskStatisticsController::class, 'export'])->name('amo-accounts.task-statistics.export');
    Route::get('/amo-accounts/{amo_account}/events-sync', [AmoTaskStatisticsController::class, 'events'])->name('amo-accounts.events-sync.index');
    Route::post('/amo-accounts/{amo_account}/events-sync', [AmoTaskStatisticsController::class, 'syncEvents'])->name('amo-accounts.events-sync.sync');
    Route::post('/amo-accounts/{amo_account}/events-sync/settings', [AmoTaskStatisticsController::class, 'updateEventSettings'])->name('amo-accounts.events-sync.settings');
    Route::get('/amo-accounts/{amo_account}/sync', AmoSyncCenterController::class)->name('amo-accounts.sync.index');
    Route::post('/amo-accounts/{amo_account}/sync/webhooks/retry-failed', [AmoSyncCenterController::class, 'retryFailedWebhooks'])->name('amo-accounts.sync.webhooks.retry-failed');
    Route::get('/amo-accounts/{amo_account}/crm-audit', [CrmAuditController::class, 'index'])->name('amo-accounts.crm-audit.index');
    Route::get('/amo-accounts/{amo_account}/crm-audit/fields', [CrmAuditController::class, 'fields'])->name('amo-accounts.crm-audit.fields');
    Route::post('/amo-accounts/{amo_account}/crm-audit/sync', [CrmAuditController::class, 'sync'])->middleware('throttle:amo-sync')->name('amo-accounts.crm-audit.sync');
    Route::get('/amo-accounts/{amo_account}/lead-sync-schedules', [LeadSyncScheduleController::class, 'index'])->name('amo-accounts.lead-sync-schedules.index');
    Route::post('/amo-accounts/{amo_account}/lead-sync-schedules', [LeadSyncScheduleController::class, 'store'])->name('amo-accounts.lead-sync-schedules.store');
    Route::put('/amo-accounts/{amo_account}/lead-sync-schedules/{lead_sync_schedule}', [LeadSyncScheduleController::class, 'update'])->name('amo-accounts.lead-sync-schedules.update');
    Route::post('/amo-accounts/{amo_account}/lead-sync-schedules/{lead_sync_schedule}/run', [LeadSyncScheduleController::class, 'run'])->name('amo-accounts.lead-sync-schedules.run');
    Route::delete('/amo-accounts/{amo_account}/lead-sync-schedules/{lead_sync_schedule}', [LeadSyncScheduleController::class, 'destroy'])->name('amo-accounts.lead-sync-schedules.destroy');
    Route::get('/amo-accounts/{amo_account}/users', AmoUsersController::class)->name('amo-accounts.users');
    Route::post('/amo-accounts/{amo_account}/users/sync', [AmoUsersController::class, 'sync'])->middleware('throttle:amo-sync')->name('amo-accounts.users.sync');
    Route::get('/amo-accounts/{amo_account}/users-export', [AmoUsersController::class, 'export'])->name('amo-accounts.users.export');
    Route::get('/amo-accounts/{amo_account}/leads', AmoLeadsController::class)->name('amo-accounts.leads');
    Route::get('/amo-accounts/{amo_account}/leads-export', [AmoLeadsController::class, 'export'])->name('amo-accounts.leads.export');
    Route::get('/amo-accounts/{amo_account}/contacts', AmoContactsController::class)->name('amo-accounts.contacts');
    Route::get('/amo-accounts/{amo_account}/contacts-export', [AmoContactsController::class, 'export'])->name('amo-accounts.contacts.export');
    Route::get('/amo-accounts/{amo_account}/roles', AmoRolesController::class)->name('amo-accounts.roles');
    Route::get('/amo-accounts/{amo_account}/roles-export', [AmoRolesController::class, 'export'])->name('amo-accounts.roles.export');
    Route::get('/logs/api', ApiLogController::class)->name('logs.api');
    Route::get('/logs/api-export', [ApiLogController::class, 'export'])->name('logs.api.export');

    Route::prefix('/api/internal')->group(function (): void {
        Route::get('/amo-accounts', [AmoAccountApiController::class, 'index']);
        Route::get('/amo-accounts/{amo_account}/users', [AmoAccountApiController::class, 'users']);
        Route::get('/amo-accounts/{amo_account}/roles', [AmoAccountApiController::class, 'roles']);
        Route::post('/amo-accounts/{amo_account}/sync-users', [AmoAccountApiController::class, 'syncUsers']);
        Route::post('/amo-accounts/{amo_account}/test-connection', [AmoAccountApiController::class, 'testConnection']);
        Route::get('/dashboard/summary', [DashboardApiController::class, 'summary']);
    });
});
