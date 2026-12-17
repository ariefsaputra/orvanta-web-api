<?php

namespace App\Http\Controllers;

use App\Http\Requests\Api\V1\WorkLocationRequest;
use App\Services\Attendance\AttendanceSchedulingService;
use App\Services\HrCore\OrganizationService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PortalWorkLocationController extends Controller
{
    public function store(WorkLocationRequest $request, string $tenant, OrganizationService $organization, AttendanceSchedulingService $scheduling): RedirectResponse
    {
        $attendance = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'geofence_radius_meters' => ['required', 'integer', 'between:1,100000'],
            'timezone' => ['required', 'string', 'max:64', 'timezone'],
        ]);
        DB::transaction(function () use ($request, $attendance, $organization, $scheduling): void {
            $location = $organization->createWorkLocation([...$request->validated(), 'is_active' => true]);
            $scheduling->saveLocationSettings($location->id, ['timezone' => $attendance['timezone']]);
        });

        return redirect()->route('portal.settings', ['tenant' => $tenant]);
    }

    public function reverseGeocode(Request $request): JsonResponse
    {
        $coordinates = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
        ]);
        $key = config('services.overpass.geocoding_key');
        if (! is_string($key) || trim($key) === '') {
            return response()->json(['message' => 'Kunci reverse geocoding belum dikonfigurasi.'], 503)->header('Cache-Control', 'private, no-store');
        }

        try {
            $response = Http::acceptJson()->withHeaders(['X-API-Key' => $key])->timeout(8)
                ->get('https://api.overpass.ch/v1/geocode/reverse', [
                    'lat' => $coordinates['latitude'], 'lon' => $coordinates['longitude'], 'lang' => 'en',
                ]);
        } catch (ConnectionException) {
            Log::warning('Overpass reverse geocoding connection failed.');

            return response()->json(['message' => 'Layanan pencarian alamat tidak dapat dihubungi.'], 502)->header('Cache-Control', 'private, no-store');
        }
        if (! $response->successful()) {
            Log::warning('Overpass reverse geocoding failed.', ['status' => $response->status()]);

            return response()->json(['message' => 'Layanan pencarian alamat gagal. Periksa konfigurasi dan coba lagi.'], 502)->header('Cache-Control', 'private, no-store');
        }
        $features = $response->json('features');
        if (! is_array($features) || ! array_is_list($features)
            || ($features !== [] && (! is_array($features[0]) || ! is_array($features[0]['properties'] ?? null)))) {
            Log::warning('Overpass reverse geocoding returned an invalid response.');

            return response()->json(['message' => 'Respons pencarian alamat tidak valid.'], 502)->header('Cache-Control', 'private, no-store');
        }
        $properties = $features[0]['properties'] ?? [];
        $properties = is_array($properties) ? $properties : [];
        $street = implode(' ', array_filter([$properties['street'] ?? null, $properties['housenumber'] ?? null], 'is_string'));
        $parts = array_filter([
            $properties['name'] ?? null, $street, $properties['district'] ?? null, $properties['city'] ?? null,
            $properties['state'] ?? null, $properties['postcode'] ?? null, $properties['country'] ?? null,
        ], fn ($part): bool => is_string($part) && trim($part) !== '');

        return response()->json(['address' => $parts === [] ? null : implode(', ', array_unique($parts))])
            ->header('Cache-Control', 'private, no-store');
    }
}
