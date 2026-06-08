<?php

namespace App\Http\Controllers;

use App\Domains\Vault\ManageVault\Web\ViewHelpers\VaultIndexViewHelper;
use App\Models\Vault;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ImportWebController extends Controller
{
    /**
     * Show the import dashboard.
     */
    public function show(Request $request, Vault $vault): Response
    {
        return Inertia::render('Vault/Import/Index', [
            'layoutData' => VaultIndexViewHelper::layoutData($vault),
            'vault' => [
                'id' => $vault->id,
                'name' => $vault->name,
            ],
        ]);
    }
}
