<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\IndexController;
use App\Http\Controllers\Api\TestController;
use App\Http\Controllers\Api\FileController;
use App\Http\Controllers\Api\UsersController;
use App\Http\Controllers\Api\AdminModeController;
use App\Http\Controllers\Api\DialogController;
use App\Http\Controllers\Api\PublicController;
use App\Http\Controllers\Api\WalletAuthController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SystemController;
use App\Http\Controllers\Api\LicenseController;
use App\Http\Controllers\Api\AssistantController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ProjectTemplateController;
use App\Http\Controllers\Api\TaskDeliveryGateController;
use App\Http\Controllers\Api\TaskProposalController;
use App\Http\Controllers\Api\ProjectAutomationController;
use App\Http\Controllers\Api\TaskAutomationController;
use App\Http\Controllers\Api\ProjectIntegrationController;
use App\Http\Controllers\Api\ComplaintController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\AppsController;
use App\Http\Controllers\Api\AppStoreController;
use App\Http\Controllers\Api\PassportController;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\Api\AutomationTokenController;
use App\Http\Controllers\StorageObjectController;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/


// 钱包身份接口必须先于通用 public 路由匹配。
Route::any('api/public/auth/identity/{method}/{action}', WalletAuthController::class)->middleware(['webapi']);
Route::any('api/public/auth/{method}', WalletAuthController::class)->where('method', 'info')->middleware(['webapi']);

/**
 * 接口
 */
Route::prefix('api')->middleware(['webapi'])->group(function () {
    // 访问令牌管理（网页登录态）
    Route::any('token/{method}', AutomationTokenController::class);
    Route::any('token/{method}/{action}', AutomationTokenController::class);
    // 会员
    Route::post('adminmode/{method}', AdminModeController::class)->where('method', 'switch');
    Route::any('users/{method}',                        UsersController::class);
    Route::any('users/{method}/{action}',               UsersController::class);
    // 项目
    Route::post('project/integration/{method}', ProjectIntegrationController::class)->where('method', 'receive|github');
    Route::get('project/automation/one', ProjectAutomationController::class)->defaults('method', 'one');
    Route::get('project/automation/failures', ProjectAutomationController::class)->defaults('method', 'failures');
    Route::post('project/automation/{method}', ProjectAutomationController::class)->where('method', 'create|propose|decide');
    Route::get('project/execution/{method}', TaskAutomationController::class)->where('method', 'one|queue|workbench');
    Route::post('project/execution/{method}', TaskAutomationController::class)->where('method', 'plan|target|transition|request|claim|report|observe|pause|sync|followup');
    Route::get('project/templates/{method}', ProjectTemplateController::class);
    Route::get('project/gates/lists', TaskDeliveryGateController::class)->defaults('method', 'lists');
    Route::get('project/gates/history', TaskDeliveryGateController::class)->defaults('method', 'history');
    Route::get('project/gates/preview', TaskDeliveryGateController::class)->defaults('method', 'preview');
    Route::post('project/gates/submit', TaskProposalController::class)->defaults('method', 'submit');
    Route::get('project/gates/proposal', TaskProposalController::class)->defaults('method', 'proposal');
    Route::get('project/gates/alerts', TaskProposalController::class)->defaults('method', 'alerts');
    Route::post('project/gates/save', TaskDeliveryGateController::class)->defaults('method', 'save');
    Route::post('project/gates/decide', TaskDeliveryGateController::class)->defaults('method', 'decide');
    Route::any('project/{method}',                      ProjectController::class);
    Route::any('project/{method}/{action}',             ProjectController::class);
    // 系统
    Route::any('system/{method}',                       SystemController::class);
    Route::any('system/{method}/{action}',              SystemController::class);
    // 在线授权
    Route::any('license/{method}',                      LicenseController::class);
    Route::any('license/{method}/{action}',             LicenseController::class);
    // 对话
    Route::any('dialog/{method}',                       DialogController::class);
    Route::any('dialog/{method}/{action}',              DialogController::class);
    // 文件
    Route::any('file/{method}',                         FileController::class);
    Route::any('file/{method}/{action}',                FileController::class);
    // 分片上传
    Route::any('upload/{method}',                       UploadController::class);
    Route::any('upload/{method}/{action}',              UploadController::class);
    // 报告
    Route::any('report/{method}',                       ReportController::class);
    Route::any('report/{method}/{action}',              ReportController::class);
    // 公开接口
    Route::any('public/{method}',                       PublicController::class);
    Route::any('public/{method}/{action}',              PublicController::class);
    // 助手
    Route::any('assistant/{method}',                    AssistantController::class);
    Route::any('assistant/{method}/{action}',           AssistantController::class);
    // 投诉
    Route::any('complaint/{method}',                    ComplaintController::class);
    Route::any('complaint/{method}/{action}',           ComplaintController::class);
    // 智能搜索
    Route::any('search/{method}',                       SearchController::class);
    Route::any('search/{method}/{action}',              SearchController::class);
    // 应用相关
    Route::any('apps/{method}',                         AppsController::class);
    Route::any('apps/{method}/{action}',                AppsController::class);
    // 应用市场
    Route::any('appstore/{method}',                     AppStoreController::class);
    Route::any('appstore/{method}/{action}',            AppStoreController::class);
    // 通行证登录
    Route::any('passport/{method}',                     PassportController::class);
    Route::any('passport/{method}/{action}',            PassportController::class);
    // 测试
    Route::any('test/{method}',                         TestController::class);
    Route::any('test/{method}/{action}',                TestController::class);
});

/**
 * 页面
 */
Route::get('/uploads/{path}', StorageObjectController::class)->where('path', '.*');

Route::middleware(['webapi'])->group(function () {
    Route::any('/',                                     IndexController::class);
    Route::any('/{method}',                             IndexController::class);
    Route::any('/{method}/{action}',                    IndexController::class);
    Route::any('/{method}/{action}/{child}',            IndexController::class);
    Route::any('/{method}/{action}/{child}/{n}',        IndexController::class)->where('method', '^(?!(uploads|images)).*');
    Route::any('/{method}/{action}/{child}/{n}/{c}',    IndexController::class)->where('method', '^(?!(uploads|images)).*');
});
