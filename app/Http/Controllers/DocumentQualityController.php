<?php

namespace App\Http\Controllers;

use App\Http\Requests\DocumentQualityRequest;
use App\Services\DocumentQualityLinks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

final class DocumentQualityController extends Controller
{
    public function search(DocumentQualityRequest $request, DocumentQualityLinks $links): JsonResponse
    {
        return response()->json($links->choices($request->user(), $request->validated()))->header('Cache-Control', 'private, no-store');
    }

    public function store(DocumentQualityRequest $request, DocumentQualityLinks $links): RedirectResponse
    {
        $links->record($request->user(), $request->validated());

        return back()->with('success', match ($request->validated('operation')) {
            'withdraw' => 'Ligação retirada. O histórico foi conservado.',
            'respond' => 'Resposta ao pedido documental registada.',
            default => $request->validated('purpose') === 'change' ? 'Pedido de revisão documental registado.' : 'Revisão associada ao registo da qualidade.',
        });
    }
}
