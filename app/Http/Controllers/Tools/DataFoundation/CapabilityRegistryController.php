<?php

namespace App\Http\Controllers\Tools\DataFoundation;

use App\Amazon\Probe\CapabilityRegistry;
use App\Http\Controllers\Controller;
use Illuminate\View\View;

/**
 * The capability registry (spec 6 layer 2; screen inventory, Data): what
 * this Amazon account can call, as `amazon:probe` last found, what relies on
 * each capability and its fallback. Read-only, under the Data Reliability
 * permission. Nothing here calls Amazon.
 */
class CapabilityRegistryController extends Controller
{
    public function index(): View
    {
        $capabilities = CapabilityRegistry::all();

        return view('tools.data-reliability.capabilities', [
            'capabilities' => $capabilities,
            'counts' => [
                'pass' => $capabilities->where('status', 'pass')->count(),
                'partial' => $capabilities->whereIn('status', ['partial', 'empty'])->count(),
                'blocked' => $capabilities->whereIn('status', CapabilityRegistry::BLOCKED)->count(),
                'unanswered' => $capabilities->whereIn('status', CapabilityRegistry::UNANSWERED)->count(),
            ],
            'lastProbe' => $capabilities->pluck('probed_at')->filter()->max(),
        ]);
    }

    public function show(string $key): View
    {
        $capability = CapabilityRegistry::find($key);
        abort_if($capability === null, 404);

        return view('tools.data-reliability.capability', ['c' => $capability]);
    }
}
