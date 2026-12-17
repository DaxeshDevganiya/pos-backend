<?php

namespace App\Http\Controllers;

use App\Jobs\ParseExpenseWithAI;
use App\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ExpenseParseController extends Controller
{
    /** Send `text` (voice transcript) or `photo`; poll GET /expenses/parse/{id} for the suggestion. */
    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'text' => ['required_without:photo', 'nullable', 'string', 'max:500'],
            'photo' => ['required_without:text', 'nullable', 'image', 'max:8192'],
        ]);
        $tenantId = (int) TenantContext::current();
        $id = (string) Str::uuid7();
        Cache::put(ParseExpenseWithAI::key($tenantId, $id), ['status' => 'processing'], 3600);

        $photo = $request->file('photo');
        $photo
            ? ParseExpenseWithAI::dispatch($tenantId, $id, 'photo', (string) $photo->store("expense-photos/{$tenantId}", 'local'))
            : ParseExpenseWithAI::dispatch($tenantId, $id, 'text', (string) $request->input('text'));

        return response()->json(['data' => ['id' => $id] + Cache::get(ParseExpenseWithAI::key($tenantId, $id))], 202);
    }

    public function show(string $id): JsonResponse
    {
        $state = Cache::get(ParseExpenseWithAI::key((int) TenantContext::current(), $id));

        if (! $state) {
            throw new NotFoundHttpException;
        }

        return response()->json(['data' => ['id' => $id] + $state]);
    }
}
