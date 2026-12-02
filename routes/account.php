<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\NAC\AccountController;
use App\Http\Controllers\NAC\NewAccountUpload;
use App\Http\Controllers\BusinessLocation;
use App\Http\Controllers\NAC\UpdateAccountController;
/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

//Route::get('/syncto-msms/{id}', [UpdateAccountController::class, 'synctoMSMS']);
Route::post('/webhook/meter-installed', [UpdateAccountController::class, 'notifySetup']);


Route::group(['prefix' => 'V4IBEDC_new_account_setup_sync', 'middleware' => 'myAuth'], function () {  

      
     Route::prefix('initiate')->controller(AccountController::class)->group(function () {
        Route::post('register-customer', 'store')->name('register-customer');
        Route::post('track-application', 'index')->name('track-application');

        Route::post('nin-validation', 'providedata')->name('nin-validation');

        Route::post('continue-application', 'continue')->name('continue-application');
        
        Route::post('final-application', 'final')->name('final-application');
        Route::post('upload-lecan-form-application', 'lecanapplication')->name('upload-lecan-form-application');
        Route::post('process_account_dte', 'dtmprocess')->name('process_account');

        Route::post('get_trackingid', 'getTracker')->name('get_trackingid');


        ///////////////////// ALL CUSTOMER EDIT API INFORMATION ///////////////////////////////////
        Route::post('edit_landlord_information', 'processLandLordInfo')->name('edit_landlord_information');
        Route::post('update_uploaded_houses', 'edithouses')->name('update_uploaded_houses');



        Route::post('change_account_location', 'changedtmprocess')->name('change_account_location');

        Route::post('change_status', 'changeStatus')->name('change_status');

        Route::middleware('auth:sanctum')->group(function() {
            Route::post('process_account', 'dtmprocess')->name('process_account');
            Route::get('get_pending_account', 'getpendingaccounts')->name('process_account');
            Route::post('rejectform', 'reject')->name('rejectfrom');
            Route::post('approve_request', 'approveDTERequest')->name('approve_request');

            Route::post('search-customer', 'searchCustomer')->name('search-customer');
          
        });


        Route::middleware('auth:sanctum')->group(function() {
            Route::get('get_region_pending_account', 'getRegionPendingAccounts')->name('get_region_pending_account');
            Route::post('post_region_pending_account', 'posttRegionPendingAccounts')->name('post_region_pending_account');
          
        });

        
       // Route::post('upload-application', 'upload')->name('upload-application');
       // Route::post('complete-application', 'complete')->name('complete-application');

        ///////////////////// GET ALL REGIONS/BUSINESS HUBS/ SERVICE CENTER AND DSS. ///////////////////////////////////
        ///////////////////////This is the last point of the API /////////////////////////////////////////////////////
        Route::get('regions', 'region')->name('regions');
        Route::get('business_hub/{region_name}', 'businesshub')->name('business_hub');
        Route::get('all_business_hub', 'allBusinessHub')->name('all_business_hub');
        Route::get('get_dss', 'getDss')->name('get_dss');
        Route::get('service_centers/{business_hub_name}', 'getDssServiceCenter')->name('service_centers');
        Route::get('get_tarriff', 'getTarriff')->name('get_tarriff');
        Route::get('get_auth', 'NINService')->name('get_auth');


         ///////////////////////I WANT TO ADD ANOTHER PREFIX HERE /////////////////////////////////////////////////////
          Route::prefix('v5')->controller(UpdateAccountController::class)->group(function () {
            Route::post('customer_house_upload_latlong', 'customeruploadlatlong')->name('customer_house_upload_latlong');

             Route::middleware('auth:sanctum')->group(function() {
              Route::post('dtm_customer_validation', 'dtmprocess')->name('dtm_customer_validation');
             });
           
           });
        
        
    });

    //Route::post('start_process', [AccountController::class, 'store']);

    Route::prefix('initiate')->controller(BusinessLocation::class)->group(function () {
        Route::prefix('new')->group(function () {
        Route::get('regions', 'getRegion')->name('regions');
        Route::get('business_hub/{region_name}', 'getBusinessHubs')->name('business_hub');
        Route::get('service_centers/{business_hub_name}', 'getServiceCenter')->name('service_centers');
        // Changes another user's role and staff location: requires a signed-in super admin (checked in the controller).
        Route::post('change_location_profile', 'changeProfile')->name('change_location_profile')->middleware('auth:sanctum');


            //Meter Programming Decision Tree API
            Route::post('meter_programming_decision_tree', 'meterProgrammingDecisionTree');
            Route::post('meter_programming', 'programMeter');
        });
    });


       


});


////////////////////////////////////////// LINK FOR DTM ///////////////////////////////////////////////////////
Route::group(['prefix' => 'V4IBEDC_new_account_setup_sync'], function () {  
    Route::prefix('initiate')->controller(NewAccountUpload::class)->group(function () {
        
        Route::post('validate_user', 'validateUser')->name('validate_user');

        Route::post('get_pending_account_upload', 'pendingUpload')->name('get_pending_account_upload');

        // Disabled for security review: these were public with no authentication.
        // get_prepaid_customers / get_postpaid_customers returned the full ECMI / EMS
        // customer tables (PII) page by page, and sync_account let anyone trigger
        // account creation in the billing system. Do not re-enable as public routes.
        // Route::get('get_prepaid_customers', 'getprepaidcustomers')->name('get_prepaid_customers');

        // Route::get('get_postpaid_customers', 'getpostpaidcustomers')->name('get_postpaid_customers');

        // Route::post('sync_account', 'syncAccount')->name('sync_account');

    });
});


 Route::group(['prefix' => 'V4IBEDC_new_account_setup_sync'], function () { 
    Route::prefix('process')->controller(AccountController::class)->group(function () {
      Route::post('nin-validation', 'providedata')->name('nin-validation');
    });
 });
