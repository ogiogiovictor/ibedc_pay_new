<?php

namespace App\Http\Controllers;

class ApiDocsController extends Controller
{
    /**
     * Developer documentation for the endpoints in routes/api.php and routes/account.php.
     * Endpoint definitions live in resources/api-docs/endpoints.php.
     */
    public function index()
    {
        $sections = require resource_path('api-docs/endpoints.php');

        return response()
            ->view('api-docs.index', [
                'sections' => $sections,
                'baseUrl'  => rtrim(url('/api'), '/'),
            ])
            ->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
