<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\AnalysisFeedbackRequest;
use App\Models\Analysis;
use App\Policies\DocumentPolicy;
use Illuminate\Http\Response;

class AnalysisFeedbackController extends Controller
{
    /**
     * POST /api/v1/analyses/{id}/feedback
     *
     * Thumbs up or down on a result, with an optional term and comment (Integration Contract section 13).
     */
    public function store(AnalysisFeedbackRequest $request, string $id, DocumentPolicy $policy): Response
    {
        $analysis = Analysis::with('document')->find($id);
        if ($analysis === null || $analysis->document === null) {
            throw new ApiException('document_not_found', 404);
        }
        $policy->authorize($request, $analysis->document);

        $analysis->feedback()->create($request->validated());

        return response()->noContent(201);
    }
}
