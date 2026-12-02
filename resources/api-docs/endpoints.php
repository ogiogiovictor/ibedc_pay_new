<?php

/*
|--------------------------------------------------------------------------
| Developer API documentation: endpoint catalogue
|--------------------------------------------------------------------------
|
| Rendered by App\Http\Controllers\ApiDocsController at /api-docs.
| Covers routes/api.php and routes/account.php. Update this file whenever
| a route, its validation rules, or its auth requirements change.
|
| auth:
|   'app'  -> appsecret + apptoken headers (myAuth middleware)
|   'user' -> app headers + "Authorization: Bearer <token>" (auth:sanctum)
|   'none' -> no authentication
|
| params: [name, type, required, description]
|
*/

$V3 = '/V3_OUTRIBD_iOAUTH_markedxMONITOR';
$V4 = '/V4IBEDC_new_account_setup_sync';

$processAccountBody = [
                    ['id', 'string', true, 'Premises (upload_houses) ID.'],
                    ['tracking_id', 'string', true, 'Application tracking ID.'],
                    ['picture', 'file', true, 'Image, max 5 MB.'],
                    ['latitude', 'string', true, 'Latitude.'],
                    ['longitude', 'string', true, 'Longitude.'],
                    ['region', 'string', true, 'Region.'],
                    ['business_hub', 'string', true, 'Must match the staff member\'s hub.'],
                    ['service_center', 'string', true, 'Must match the staff member\'s service center.'],
                    ['dss', 'string', true, 'DSS asset ID.'],
                    ['tarrif', 'string', true, 'Tariff. (Field name is spelled "tarrif".)'],
                ];

return [

    // ======================================================================
    // routes/api.php
    // ======================================================================

    [
        'id'    => 'app',
        'title' => 'App',
        'file'  => 'routes/api.php',
        'intro' => 'Application metadata.',
        'endpoints' => [
            [
                'method' => 'GET', 'path' => "$V3/app/version", 'auth' => 'app',
                'summary' => 'Get the current mobile app version number.',
                'notes' => 'Use this on app start to prompt users to update. Returns 404 if no version is configured.',
            ],
        ],
    ],

    [
        'id'    => 'registration',
        'title' => 'Registration',
        'file'  => 'routes/api.php',
        'intro' => 'Customer sign-up. A PIN is emailed to the customer after registration and must be verified before login.',
        'endpoints' => [
            [
                'method' => 'POST', 'path' => "$V3/registration", 'auth' => 'app',
                'summary' => 'Register a new customer and send a verification PIN by email.',
                'body' => [
                    ['name', 'string', true, 'Full name.'],
                    ['email', 'email', true, 'Must be unique.'],
                    ['phone', 'string', true, 'Exactly 11 digits, must be unique (e.g. 08012345678).'],
                    ['password', 'string', true, 'Min 6 characters with upper and lower case letters, a number and a symbol.'],
                ],
                'notes' => 'Staff fields such as authority, region, business_hub and sc are ignored. Staff accounts are created in the admin portal.',
            ],
            [
                'method' => 'POST', 'path' => "$V3/start_registration", 'auth' => 'app',
                'summary' => 'Alternative registration entry point. Same fields and rules as POST /registration.',
                'body' => [
                    ['name', 'string', true, 'Full name.'],
                    ['email', 'email', true, 'Must be unique.'],
                    ['phone', 'string', true, 'Exactly 11 digits, must be unique.'],
                    ['password', 'string', true, 'Min 6 characters with upper and lower case letters, a number and a symbol.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V3/verify-pin", 'auth' => 'app',
                'summary' => 'Verify the PIN emailed during registration to activate the account.',
                'body' => [
                    ['email', 'string', true, 'Email used to register.'],
                    ['pin', 'string', true, 'PIN received by email.'],
                ],
                'notes' => 'Returns 401 if the PIN is wrong or expired. Use /retry-verification-code to get a new one.',
            ],
            [
                'method' => 'POST', 'path' => "$V3/retry-verification-code", 'auth' => 'app',
                'summary' => 'Resend the registration verification PIN.',
                'body' => [
                    ['email', 'string', true, 'Email used to register.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V3/add-meter", 'auth' => 'app',
                'summary' => 'Attach a meter or account number to a registered customer.',
                'body' => [
                    ['email', 'string', true, 'Customer email.'],
                    ['meter_no', 'string', true, 'Meter number (prepaid) or account number (postpaid).'],
                    ['account_type', 'string', true, 'Prepaid or Postpaid.'],
                ],
            ],
        ],
    ],

    [
        'id'    => 'auth',
        'title' => 'Authentication',
        'file'  => 'routes/api.php',
        'intro' => 'Login endpoints return a Sanctum token in payload.token. Send it as "Authorization: Bearer <token>" on endpoints marked User token.',
        'endpoints' => [
            [
                'method' => 'POST', 'path' => "$V3/authenticate", 'auth' => 'app',
                'summary' => 'Log in with email and password.',
                'body' => [
                    ['email', 'string', true, 'Registered email.'],
                    ['password', 'string', true, 'Account password.'],
                ],
                'response' => <<<'JSON'
{
  "success": true,
  "message": "LOGIN SUCCESSFUL",
  "payload": {
    "user":    { "...": "user profile" },
    "token":   "1|xxxxxxxxxxxxxxxxxxxx",
    "wallet":  { "...": "wallet, if any" },
    "account": { "...": "virtual account, if any" }
  }
}
JSON,
                'notes' => 'Returns 401 if the account has not been activated with its PIN yet, and 404 if the user does not exist.',
            ],
            [
                'method' => 'POST', 'path' => "$V3/meter_authenticate", 'auth' => 'app',
                'summary' => 'Log in with a meter or account number only (no password).',
                'body' => [
                    ['meter_no', 'string', true, 'Meter number or account number.'],
                    ['account_type', 'string', true, 'Prepaid or Postpaid.'],
                ],
                'notes' => 'Creates the customer record on first login if the meter/account exists in billing. Rate-limited: returns 429 on too many attempts. The response has the same shape as /authenticate.',
            ],
            [
                'method' => 'POST', 'path' => "$V3/meter_authenticate_test", 'auth' => 'app',
                'summary' => 'Same handler as /meter_authenticate. Kept for older app builds. New integrations should use /meter_authenticate.',
                'body' => [
                    ['meter_no', 'string', true, 'Meter number or account number.'],
                    ['account_type', 'string', true, 'Prepaid or Postpaid.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V3/logout", 'auth' => 'user',
                'summary' => 'Log out and revoke the current token.',
                'body' => [
                    ['email', 'string', true, 'Email of the logged-in user.'],
                ],
            ],
        ],
    ],

    [
        'id'    => 'password',
        'title' => 'Forgot password',
        'file'  => 'routes/api.php',
        'intro' => 'Three steps: request a PIN, verify it, then set a new password with the same PIN.',
        'endpoints' => [
            [
                'method' => 'POST', 'path' => "$V3/forgot-password", 'auth' => 'app',
                'summary' => 'Step 1: email a password-reset PIN to the user.',
                'body' => [
                    ['email', 'string', true, 'Registered email.'],
                ],
                'notes' => 'Rejected with 401 for placeholder emails (default…/noemail…). The user must update their email first.',
            ],
            [
                'method' => 'POST', 'path' => "$V3/verify-password", 'auth' => 'app',
                'summary' => 'Step 2: check that the reset PIN is valid.',
                'body' => [
                    ['email', 'string', true, 'Registered email.'],
                    ['pin', 'string', true, 'PIN received by email.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V3/change-password", 'auth' => 'app',
                'summary' => 'Step 3: set the new password.',
                'body' => [
                    ['email', 'string', true, 'Registered email.'],
                    ['pin', 'string', true, 'Same PIN used in step 2.'],
                    ['password', 'string', true, 'New password.'],
                    ['confirm_password', 'string', true, 'Must match password.'],
                ],
            ],
        ],
    ],

    [
        'id'    => 'dashboard',
        'title' => 'Dashboard & profile',
        'file'  => 'routes/api.php',
        'endpoints' => [
            [
                'method' => 'GET', 'path' => "$V3/dashboard/get-details", 'auth' => 'user',
                'summary' => 'Get the logged-in customer\'s dashboard details.',
            ],
            [
                'method' => 'POST', 'path' => "$V3/dashboard/update-profile", 'auth' => 'user',
                'summary' => 'Update the logged-in customer\'s profile. Send only the fields you want to change.',
                'body' => [
                    ['phone', 'string', false, 'New phone number.'],
                    ['email', 'string', false, 'Only applied if the current email is a placeholder (default…/noemail…).'],
                    ['meter_no_primary', 'string', false, 'Primary meter/account number.'],
                    ['account_type', 'string', false, 'Prepaid or Postpaid.'],
                    ['current_password', 'string', false, 'Required when changing password.'],
                    ['new_password', 'string', false, 'New password.'],
                ],
            ],
        ],
    ],

    [
        'id'    => 'transactions',
        'title' => 'Transactions & history',
        'file'  => 'routes/api.php',
        'intro' => 'All history endpoints use the logged-in customer\'s primary meter. They return an error if no primary meter is set.',
        'endpoints' => [
            [
                'method' => 'GET', 'path' => "$V3/middleware/self_transaction_meter_primary", 'auth' => 'user',
                'summary' => 'Transaction history for the customer\'s primary meter.',
            ],
            [
                'method' => 'GET', 'path' => "$V3/middleware/middleware_transaction", 'auth' => 'user',
                'summary' => 'Extended transaction history across the customer\'s meters.',
            ],
            [
                'method' => 'POST', 'path' => "$V3/middleware/get_any_transaction", 'auth' => 'user',
                'summary' => 'Transaction history for a given meter belonging to the customer.',
                'body' => [
                    ['meter_no', 'string', true, 'Meter or account number. Returns 401 if it does not belong to the user.'],
                ],
            ],
            [
                'method' => 'GET', 'path' => "$V3/ubvs/transactions", 'auth' => 'user',
                'summary' => 'Customer transaction history from UBVS.',
            ],
            [
                'method' => 'GET', 'path' => "$V3/ubvs/get_history", 'auth' => 'user',
                'summary' => 'Payment history from UBVS. Returns 502 if UBVS is unreachable.',
            ],
            [
                'method' => 'GET', 'path' => "$V3/history/get-history", 'auth' => 'user',
                'summary' => 'Payment history recorded in IBEDC Pay.',
            ],
            [
                'method' => 'GET', 'path' => "$V3/history/other-history", 'auth' => 'user',
                'summary' => 'Billing-system payment history (ECMI for prepaid, EMS for postpaid). Paginated, 10 per page.',
                'query' => [
                    ['page', 'integer', false, 'Page number.'],
                ],
                'notes' => 'Returns a Laravel paginator object (data, links, meta), not the standard success/payload envelope.',
            ],
            [
                'method' => 'GET', 'path' => "$V3/history/get-bill-history", 'auth' => 'user',
                'summary' => 'Postpaid bill history. Paginated, 10 per page.',
                'query' => [
                    ['page', 'integer', false, 'Page number.'],
                ],
                'notes' => 'Returns a Laravel paginator object, not the standard envelope.',
            ],
        ],
    ],

    [
        'id'    => 'tokens',
        'title' => 'Tokens & meters',
        'file'  => 'routes/api.php',
        'endpoints' => [
            [
                'method' => 'GET', 'path' => "$V3/token/notification", 'auth' => 'user',
                'summary' => 'Token notifications for the logged-in customer.',
            ],
            [
                'method' => 'GET', 'path' => "$V3/token/saved-meters", 'auth' => 'user',
                'summary' => 'Meters saved by the logged-in customer.',
            ],
        ],
    ],

    [
        'id'    => 'wallet',
        'title' => 'Virtual account',
        'file'  => 'routes/api.php',
        'endpoints' => [
            [
                'method' => 'POST', 'path' => "$V3/virtual/account", 'auth' => 'user',
                'summary' => 'Create a virtual (wallet) account for the customer.',
                'body' => [
                    ['email', 'string', true, 'Customer email, max 255. Must exist in the system.'],
                    ['bvn', 'string', true, 'Bank Verification Number, max 12.'],
                    ['phonenumber', 'string', true, 'Phone number.'],
                    ['firstname', 'string', true, 'First name.'],
                    ['lastname', 'string', true, 'Last name.'],
                ],
                'notes' => 'Only customers registered with email and password can create a wallet. Meter-only logins are rejected with 401.',
            ],
        ],
    ],

    [
        'id'    => 'support',
        'title' => 'Support & account',
        'file'  => 'routes/api.php',
        'endpoints' => [
            [
                'method' => 'POST', 'path' => "$V3/contact/help", 'auth' => 'user',
                'summary' => 'Send a support / contact-us message.',
                'body' => [
                    ['subject', 'string', true, 'Message subject.'],
                    ['message', 'string', true, 'Message body.'],
                    ['unique_code', 'string', true, 'Meter or account number the complaint is about.'],
                    ['account_type', 'string', true, 'Prepaid or Postpaid.'],
                    ['email', 'string', false, 'Contact email.'],
                    ['phone', 'string', false, 'Contact phone.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V3/delete/remove-account", 'auth' => 'user',
                'summary' => 'Delete the logged-in customer\'s account.',
                'body' => [
                    ['user_id', 'integer', true, 'Must be the logged-in user\'s ID, otherwise 401 "User mixmatch".'],
                ],
            ],
        ],
    ],

    // ======================================================================
    // routes/account.php: New Account Creation (NAC)
    // ======================================================================

    [
        'id'    => 'nac-locations',
        'title' => 'NAC: locations & lookups',
        'file'  => 'routes/account.php',
        'intro' => 'Reference data used to fill new-account forms.',
        'endpoints' => [
            [
                'method' => 'GET', 'path' => "$V4/initiate/regions", 'auth' => 'app',
                'summary' => 'List all regions.',
            ],
            [
                'method' => 'GET', 'path' => "$V4/initiate/business_hub/{region_name}", 'auth' => 'app',
                'summary' => 'List business hubs in a region.',
                'path_params' => [
                    ['region_name', 'string', true, 'Region name as returned by /regions.'],
                ],
            ],
            [
                'method' => 'GET', 'path' => "$V4/initiate/all_business_hub", 'auth' => 'app',
                'summary' => 'List all business hubs.',
            ],
            [
                'method' => 'GET', 'path' => "$V4/initiate/service_centers/{business_hub_name}", 'auth' => 'app',
                'summary' => 'List service centers under a business hub (from DSS data).',
                'path_params' => [
                    ['business_hub_name', 'string', true, 'Business hub name.'],
                ],
            ],
            [
                'method' => 'GET', 'path' => "$V4/initiate/get_dss", 'auth' => 'app',
                'summary' => 'List distribution substations (DSS) for a region, hub and service center.',
                'query' => [
                    ['region', 'string', true, 'Region name. IBADAN is mapped to OYO.'],
                    ['hub', 'string', true, 'Business hub name.'],
                    ['service_center', 'string', true, 'Service center name.'],
                ],
            ],
            [
                'method' => 'GET', 'path' => "$V4/initiate/get_tarriff", 'auth' => 'app',
                'summary' => 'List available tariffs.',
            ],
            [
                'method' => 'GET', 'path' => "$V4/initiate/new/regions", 'auth' => 'app',
                'summary' => 'List regions (new location source).',
                'notes' => 'Returns a raw JSON array, not the standard envelope.',
            ],
            [
                'method' => 'GET', 'path' => "$V4/initiate/new/business_hub/{region_name}", 'auth' => 'app',
                'summary' => 'List business hubs in a region (new location source).',
                'path_params' => [
                    ['region_name', 'string', true, 'Region name.'],
                ],
                'notes' => 'Returns a raw JSON array.',
            ],
            [
                'method' => 'GET', 'path' => "$V4/initiate/new/service_centers/{business_hub_name}", 'auth' => 'app',
                'summary' => 'List service centers under a business hub (new location source).',
                'path_params' => [
                    ['business_hub_name', 'string', true, 'Business hub name.'],
                ],
                'notes' => 'Returns a raw JSON array.',
            ],
        ],
    ],

    [
        'id'    => 'nac-customer',
        'title' => 'NAC: customer application',
        'file'  => 'routes/account.php',
        'intro' => 'Customer-facing flow: register, then continue with landlord details, then submit premises, then upload LECAN forms and house pictures. Every step after registration is keyed on tracking_id.',
        'endpoints' => [
            [
                'method' => 'POST', 'path' => "$V4/initiate/register-customer", 'auth' => 'app',
                'summary' => 'Step 1: start a new-account application. Returns the tracking_id.',
                'body' => [
                    ['surname', 'string', true, 'Min 3, UPPERCASE letters, spaces and hyphens only.'],
                    ['firstname', 'string', true, 'Min 3, UPPERCASE letters, spaces and hyphens only.'],
                    ['other_name', 'string', false, 'Other names.'],
                    ['email', 'email', true, 'Must be unique across applications.'],
                    ['phone', 'string', true, 'Must be unique across applications.'],
                ],
                'notes' => 'The surname + firstname + other_name combination must also be unique.',
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/nin-validation", 'auth' => 'app',
                'summary' => 'Validate a National Identification Number.',
                'body' => [
                    ['nin', 'string', true, '11-digit NIN.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V4/process/nin-validation", 'auth' => 'none',
                'summary' => 'Same as /initiate/nin-validation, without app headers.',
                'body' => [
                    ['nin', 'string', true, '11-digit NIN.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/continue-application", 'auth' => 'app', 'multipart' => true,
                'summary' => 'Step 2: submit landlord details and documents.',
                'body' => [
                    ['tracking_id', 'string', true, 'From step 1.'],
                    ['nin_number', 'string', true, 'Exactly 11 digits.'],
                    ['no_of_account_apply_for', 'integer', true, 'Number of accounts/premises requested.'],
                    ['landlord_surname', 'string', true, 'Min 3, letters, spaces and hyphens.'],
                    ['landlord_othernames', 'string', true, 'Min 3, letters, spaces and hyphens.'],
                    ['landloard_picture', 'file', true, 'jpg/jpeg/png, max 4 MB. (Field name is spelled "landloard".)'],
                    ['landlord_email', 'string', false, 'Landlord email.'],
                    ['landlord_telephone', 'string', false, 'Landlord phone.'],
                    ['nin_slip', 'file', false, 'NIN slip.'],
                    ['cac_slip', 'file', false, 'CAC certificate, for businesses.'],
                ],
                'notes' => 'Returns 401 if the tracking ID is invalid or landlord information already exists.',
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/final-application", 'auth' => 'app',
                'summary' => 'Step 3: submit the premises (houses) for the application.',
                'body' => [
                    ['tracking_id', 'string', true, 'Application tracking ID.'],
                    ['uploads', 'array', true, 'One object per premises.'],
                    ['uploads.*.house_no', 'string', true, 'House number.'],
                    ['uploads.*.full_address', 'string', true, '10–255 chars; letters, numbers, spaces and , . - / only.'],
                    ['uploads.*.landmark', 'string', true, 'Nearest landmark.'],
                    ['uploads.*.type_of_premise', 'string', true, 'Premises type.'],
                    ['uploads.*.business_hub', 'string', true, 'Business hub.'],
                    ['uploads.*.service_center', 'string', true, 'Service center.'],
                    ['uploads.*.lga', 'string', true, 'Local government area.'],
                    ['uploads.*.state', 'string', true, 'State.'],
                ],
                'notes' => 'Returns 409 if uploads already exist for this tracking ID.',
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/upload-lecan-form-application", 'auth' => 'app', 'multipart' => true,
                'summary' => 'Step 4: upload a LECAN form for each premises.',
                'body' => [
                    ['tracking_id', 'string', true, 'Application tracking ID.'],
                    ['uploads', 'array', true, 'One object per premises.'],
                    ['uploads.*.id', 'integer', true, 'Premises (upload_houses) ID.'],
                    ['uploads.*.lecan_link', 'file', true, 'jpeg/jpg/png/pdf/heic, max 10 MB.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/v5/customer_house_upload_latlong", 'auth' => 'app', 'multipart' => true,
                'summary' => 'Upload a picture and GPS coordinates for each premises.',
                'body' => [
                    ['tracking_id', 'string', true, 'Application tracking ID.'],
                    ['uploads', 'array', true, 'One object per premises.'],
                    ['uploads.*.id', 'integer', true, 'Existing premises (upload_houses) ID.'],
                    ['uploads.*.picture', 'file', true, 'jpeg/jpg/png/pdf/heic, max 10 MB.'],
                    ['uploads.*.latitude', 'string', true, 'Latitude.'],
                    ['uploads.*.longitude', 'string', true, 'Longitude.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/track-application", 'auth' => 'app',
                'summary' => 'Get the status and details of an application.',
                'body' => [
                    ['tracking_id', 'string', true, 'Application tracking ID.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/get_trackingid", 'auth' => 'app',
                'summary' => 'Recover a lost tracking ID.',
                'body' => [
                    ['tracker', 'string', true, 'Phone number or email used on the application.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/edit_landlord_information", 'auth' => 'app', 'multipart' => true,
                'summary' => 'Edit landlord details on an existing application. The number of edits is limited.',
                'body' => [
                    ['tracking_id', 'string', true, 'Application tracking ID.'],
                    ['…', '', false, 'Same landlord fields as /continue-application.'],
                ],
                'notes' => 'Returns 401 "Edit Count Completed" once the edit limit is reached.',
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/update_uploaded_houses", 'auth' => 'app',
                'summary' => 'Edit premises already submitted on an application.',
                'body' => [
                    ['tracking_id', 'string', true, 'Application tracking ID.'],
                    ['uploads', 'array', true, 'Premises to update.'],
                    ['uploads.*.house_no', 'string', true, 'House number.'],
                    ['uploads.*.full_address', 'string', true, '10–255 chars; letters, numbers, spaces and , . - / only.'],
                    ['uploads.*.landmark', 'string', true, 'Nearest landmark.'],
                    ['uploads.*.business_hub', 'string', true, 'Business hub.'],
                    ['uploads.*.service_center', 'string', true, 'Service center.'],
                    ['uploads.*.lga', 'string', true, 'Local government area.'],
                    ['uploads.*.state', 'string', true, 'State.'],
                ],
            ],
        ],
    ],

    [
        'id'    => 'nac-staff',
        'title' => 'NAC: staff processing',
        'file'  => 'routes/account.php',
        'intro' => 'Used by field staff (DTM/DTE, BHM, regional) to review and process applications. Endpoints marked User token need a staff login token, and results are scoped to the staff member\'s region, hub and service center.',
        'endpoints' => [
            [
                'method' => 'POST', 'path' => "$V4/initiate/validate_user", 'auth' => 'none',
                'summary' => 'Staff login step 1: email a one-time code to a staff email.',
                'body' => [
                    ['email', 'email', true, 'Must be an @ibedc.com or @ibedcoutsource.com address.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/get_pending_account_upload", 'auth' => 'none',
                'summary' => 'Staff login step 2: use the emailed code to fetch a pending application.',
                'body' => [
                    ['email', 'email', true, 'Staff email.'],
                    ['code', 'string', true, 'Code from /validate_user.'],
                    ['tracking_id', 'string', true, 'Application tracking ID.'],
                ],
                'notes' => 'Returns 403 if the code is invalid or expired.',
            ],
            [
                'method' => 'GET', 'path' => "$V4/initiate/get_pending_account", 'auth' => 'user',
                'summary' => 'List pending applications for the staff member\'s location.',
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/search-customer", 'auth' => 'user',
                'summary' => 'Search applications.',
                'body' => [
                    ['query', 'string', true, 'Min 3 characters.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/process_account", 'auth' => 'user', 'multipart' => true,
                'summary' => 'DTM validation of a premises: assign location, DSS and tariff, and capture a site picture.',
                'body' => $processAccountBody,
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/process_account_dte", 'auth' => 'app', 'multipart' => true,
                'summary' => 'Same handler and fields as /process_account, but without a user token.',
                'body' => $processAccountBody,
                'notes' => 'Prefer /process_account or /v5/dtm_customer_validation, which identify the staff member.',
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/v5/dtm_customer_validation", 'auth' => 'user',
                'summary' => 'DTM validation (v5): assign location, DSS and tariff and sync the account to MSMS. No picture required.',
                'body' => [
                    ['id', 'string', true, 'Premises (upload_houses) ID.'],
                    ['tracking_id', 'string', true, 'Application tracking ID.'],
                    ['region', 'string', true, 'Region.'],
                    ['business_hub', 'string', true, 'Business hub.'],
                    ['service_center', 'string', true, 'Service center.'],
                    ['dss', 'string', true, 'DSS asset ID.'],
                    ['tarrif', 'string', true, 'Tariff.'],
                    ['latitude', 'string', false, 'Latitude.'],
                    ['longitude', 'string', false, 'Longitude.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/approve_request", 'auth' => 'user',
                'summary' => 'Approve or reject a DTE request.',
                'body' => [
                    ['id', 'string', true, 'Premises (upload_houses) ID.'],
                    ['tracking_id', 'string', true, 'Application tracking ID.'],
                    ['comment', 'string', true, 'Reviewer comment.'],
                    ['type', 'string', true, '"approve" to approve. Any other value rejects.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/rejectform", 'auth' => 'user',
                'summary' => 'Reject an application form.',
                'body' => [
                    ['id', 'string', true, 'Premises (upload_houses) ID.'],
                    ['comment', 'string', true, 'Reason for rejection.'],
                ],
            ],
            [
                'method' => 'GET', 'path' => "$V4/initiate/get_region_pending_account", 'auth' => 'user',
                'summary' => 'List applications awaiting regional approval.',
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/post_region_pending_account", 'auth' => 'user',
                'summary' => 'Regional approval or rejection of premises.',
                'body' => [
                    ['id', 'integer | integer[]', true, 'Premises (upload_houses) ID or IDs.'],
                    ['tracking_id', 'string', true, 'Application tracking ID.'],
                    ['status', 'boolean', true, 'true approves, false rejects.'],
                    ['comment', 'string', false, 'Reviewer comment.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/change_account_location", 'auth' => 'app',
                'summary' => 'Move a premises to a different region, hub or service center.',
                'body' => [
                    ['id', 'string', true, 'Premises (upload_houses) ID.'],
                    ['tracking_id', 'string', true, 'Application tracking ID.'],
                    ['region', 'string', false, 'New region.'],
                    ['business_hub', 'string', false, 'New business hub.'],
                    ['service_center', 'string', false, 'New service center.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/change_status", 'auth' => 'app',
                'summary' => 'Change the status of one or more premises.',
                'body' => [
                    ['id', 'integer[]', true, 'Existing upload_houses IDs.'],
                    ['tracking_id', 'string', true, 'Application tracking ID.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/new/change_location_profile", 'auth' => 'user',
                'summary' => 'Change another staff user\'s role and location. Super admin only.',
                'body' => [
                    ['email', 'email', true, 'Email of the staff user to update.'],
                    ['region', 'string', false, 'Region.'],
                    ['business_hub', 'string', false, 'Business hub.'],
                    ['sc', 'string', false, 'Service center.'],
                    ['authority', 'string', false, 'Role (must be a valid role value).'],
                ],
                'notes' => 'Returns 403 unless the token belongs to a super admin.',
            ],
        ],
    ],

    [
        'id'    => 'nac-meter',
        'title' => 'NAC: meter programming & installation',
        'file'  => 'routes/account.php',
        'endpoints' => [
            [
                'method' => 'POST', 'path' => "$V4/initiate/new/meter_programming_decision_tree", 'auth' => 'app',
                'summary' => 'Check what programming step a MAP ID is at.',
                'body' => [
                    ['map_id', 'string', true, 'MAP ID allocated to the premises.'],
                ],
            ],
            [
                'method' => 'POST', 'path' => "$V4/initiate/new/meter_programming", 'auth' => 'app',
                'summary' => 'Program the meter for a MAP ID.',
                'body' => [
                    ['map_id', 'string', true, 'MAP ID allocated to the premises.'],
                ],
                'notes' => 'Returns 404 if the MAP ID is not allocated, and 400 if the meter is already programmed.',
            ],
            [
                'method' => 'POST', 'path' => '/webhook/meter-installed', 'auth' => 'none',
                'summary' => 'Webhook: notify IBEDC Pay that a meter has been installed.',
                'body' => [
                    ['meter_number', 'string', true, 'Installed meter number.'],
                    ['mapid', 'string', true, 'MAP ID.'],
                    ['tracking_id', 'string', true, 'Application tracking ID.'],
                    ['installed_at', 'date', true, 'Installation date/time.'],
                    ['installed_by', 'string', true, 'Installer name or ID.'],
                    ['latitude', 'string', true, 'Latitude.'],
                    ['longitude', 'string', true, 'Longitude.'],
                    ['install_status', 'string', true, 'Installation status.'],
                    ['payment_status', 'string', true, 'Payment status.'],
                    ['amount_paid', 'number', true, 'Amount paid.'],
                    ['payment_date', 'date', false, 'Payment date.'],
                ],
                'response' => '{ "status": "success" }',
            ],
        ],
    ],

];
