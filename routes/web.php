<?php

use App\Models\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rule;

$reservedSubdomains = ['www', 'api', 'admin', 'mail', 'localhost', 'central', 'app', 'reverb', 'static', 'assets'];

foreach (['localhost', '127.0.0.1'] as $domain) {
    Route::domain($domain)->group(function () use ($reservedSubdomains) {
        Route::get('/', function () {
            return view('welcome_central');
        });

        Route::post('/register-tenant', function (Request $request) use ($reservedSubdomains) {
            $request->merge([
                'company' => strtolower(trim((string) $request->input('company'))),
            ]);

            $request->validate([
                'company' => [
                    'required',
                    'string',
                    'min:2',
                    'max:50',
                    'regex:/^[a-z0-9](?:[a-z0-9-]{0,48}[a-z0-9])?$/',
                    Rule::notIn($reservedSubdomains),
                    'unique:tenants,id',
                ],
                'email' => 'required|email|max:255',
            ]);

            $id = $request->string('company')->toString();

            // Create tenant
            $tenant = Tenant::create(['id' => $id]);
            $domain = "{$id}.localhost";
            $tenant->domains()->create(['domain' => $domain]);

            $port = $request->getPort();
            $portStr = ($port && $port != 80 && $port != 443) ? ":{$port}" : '';

            return response()->json([
                'success' => true,
                'domain' => $domain,
                'redirect_url' => "http://{$domain}{$portStr}/register",
            ]);
        })->middleware('throttle:tenant-registration');

        Route::get('/check-tenant', function (Request $request) {
            $request->merge([
                'company' => strtolower(trim((string) $request->input('company'))),
            ]);

            $request->validate([
                'company' => [
                    'required',
                    'string',
                    'min:2',
                    'max:50',
                    'regex:/^[a-z0-9](?:[a-z0-9-]{0,48}[a-z0-9])?$/',
                ],
            ]);

            $id = $request->string('company')->toString();
            $tenant = Tenant::find($id);

            if (! $tenant) {
                return response()->json([
                    'message' => 'This business domain does not exist.',
                ], 404);
            }

            $port = $request->getPort();
            $portStr = ($port && $port != 80 && $port != 443) ? ":{$port}" : '';

            return response()->json([
                'success' => true,
                'redirect_url' => "http://{$id}.localhost{$portStr}/login",
            ]);
        })->middleware('throttle:tenant-lookup');
    });
}
