<?php

declare(strict_types=1);

namespace EventOS\Modules\Wallet\Http\Controllers;

use EventOS\Modules\Wallet\Models\Wallet;
use EventOS\Modules\Wallet\WalletStatement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Transaction history of the visitor's own wallet (from the wallet sub-ledger). */
final class WalletTransactionController
{
    public function index(Request $request, Wallet $wallet, WalletStatement $statement): JsonResponse
    {
        $data = $request->validate([
            'before' => ['nullable', 'uuid'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($statement->page($wallet, $data['before'] ?? null, (int) ($data['limit'] ?? 50)));
    }
}
