<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AuditAction;
use App\Enums\AuditDataType;
use App\Enums\ConsentPurpose;
use App\Enums\DataSubjectRequestType;
use App\Http\Controllers\Controller;
use App\Models\DataSubjectRequest;
use App\Models\User;
use App\Services\Privacy\AuditLogger;
use App\Services\Privacy\ConsentRecorder;
use App\Services\Privacy\UserDataExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed-in user's consents and the copy of their data (Integration Contract section 15).
 */
class PrivacyController extends Controller
{
    public function __construct(
        private readonly ConsentRecorder $consents,
        private readonly AuditLogger $audit,
    ) {}

    // GET /api/v1/me/consents
    public function consents(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'consents' => array_map(
                fn (ConsentPurpose $purpose): array => $this->consents->state($user, $purpose),
                ConsentPurpose::cases(),
            ),
        ]);
    }

    // PUT /api/v1/me/consents/{purpose}
    // COMPLIANCE: CON-05 (withdrawn by the same call that gives it)
    public function updateConsent(Request $request, string $purpose): JsonResponse
    {
        $validated = $request->validate(['granted' => 'required|boolean']);

        /** @var User $user */
        $user = $request->user();
        $consentPurpose = ConsentPurpose::from($purpose);

        $this->consents->set($user, $consentPurpose, (bool) $validated['granted'], $request->ip());
        $this->audit->record($user, AuditAction::UPDATE, AuditDataType::CONSENTS, $user->id); // COMPLIANCE: SEC-04

        return response()->json($this->consents->state($user, $consentPurpose));
    }

    // GET /api/v1/me/export
    // COMPLIANCE: RGT-01 (a copy in a common format), RGT-04 (the request is logged)
    public function export(Request $request, UserDataExporter $exporter): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $data = $exporter->export($user);
        DataSubjectRequest::recordAnswered($user, DataSubjectRequestType::EXPORT);
        $this->audit->record($user, AuditAction::EXPORT, AuditDataType::ACCOUNT_DATA, $user->id); // COMPLIANCE: SEC-04

        return response()->json($data, 200, [
            'Content-Disposition' => 'attachment; filename="bayanuk-data-'.now()->format('Y-m-d').'.json"',
            'Cache-Control' => 'no-store',
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
}
