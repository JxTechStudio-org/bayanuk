<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AuditAction;
use App\Enums\AuditDataType;
use App\Enums\ConsentPurpose;
use App\Enums\DataSubjectRequestType;
use App\Enums\DeletedDataCategory;
use App\Enums\DeletionMethod;
use App\Enums\DeletionReason;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\DataSubjectRequest;
use App\Models\UsageEvent;
use App\Models\User;
use App\Services\Privacy\AccountDeletionCodes;
use App\Services\Privacy\AuditLogger;
use App\Services\Privacy\ConsentRecorder;
use App\Services\Privacy\DeletionLogger;
use App\Services\Privacy\DocumentEraser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class UserController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    // GET /api/v1/me
    public function show(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'id' => $user->id,
            'email' => $user->email,
            'name' => $user->name,
            'locale' => $user->locale,
            'keep_documents' => $user->keep_documents,
            'created_at' => $user->created_at,
        ]);
    }

    // PATCH /api/v1/me
    public function update(Request $request, ConsentRecorder $consents): JsonResponse
    {
        $validated = $request->validate([
            // COMPLIANCE: RGT-01 (correction). Sent, it cannot be empty; 120 is the size of the column.
            'name' => 'sometimes|required|string|max:120',
            'locale' => 'sometimes|in:ar,en',
            'keep_documents' => 'sometimes|boolean',
        ]);

        /** @var User $user */
        $user = $request->user();

        $user->update(array_intersect_key($validated, ['name' => true, 'locale' => true]));

        // keep_documents is a consent: it is recorded and can be withdrawn (COMPLIANCE: CON-03, CON-05).
        if (array_key_exists('keep_documents', $validated)) {
            $consents->set($user, ConsentPurpose::KEEP_DOCUMENTS, (bool) $validated['keep_documents'], $request->ip());
            $user->refresh();
        }

        // COMPLIANCE: SEC-04
        if ($validated !== []) {
            $this->audit->record($user, AuditAction::UPDATE, AuditDataType::ACCOUNT, $user->id);
        }

        return response()->json([
            'id' => $user->id,
            'name' => $user->name,
            'locale' => $user->locale,
            'keep_documents' => $user->keep_documents,
        ]);
    }

    // POST /api/v1/me/deletion-code
    // COMPLIANCE: RGT-03. Emails the one-time code that DELETE /me asks for.
    public function sendDeletionCode(Request $request, AccountDeletionCodes $codes): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $code = $codes->send($user);

        return response()->json([
            'message' => __('messages.deletion_code_sent'),
            'expires_at' => $code->expires_at->toIso8601String(),
        ]);
    }

    // DELETE /api/v1/me
    public function destroy(Request $request, AccountDeletionCodes $codes, DocumentEraser $eraser, DeletionLogger $deletions): JsonResponse
    {
        $validated = $request->validate(['code' => ['required', 'string', 'size:6']]);

        /** @var User $user */
        $user = $request->user();

        // 0. The code emailed by POST /me/deletion-code proves who is asking (COMPLIANCE: RGT-03).
        $codes->verify($user, $validated['code']);

        // 1. Remove every document file from RustFS first. A database row is only removed after its
        //    file is confirmed gone, so a storage failure stops here and the account stays intact.
        $deletedDocumentIds = [];

        foreach ($user->documents as $document) {
            if (! $eraser->deleteFile($document)) {
                report(new RuntimeException("Account deletion stopped: file of document {$document->id} could not be removed."));

                throw new ApiException('server_error', 500);
            }

            $deletedDocumentIds[] = $document->id;
        }

        // 2. Log the request (COMPLIANCE: RGT-04). user_id has no foreign key, so the record stays.
        DataSubjectRequest::recordAnswered($user, DataSubjectRequestType::DELETE);

        // 3. Delete the database records and log each deletion (COMPLIANCE: RET-04, RET-05). The cascade
        //    removes documents, analyses, chunks, chats, feedback, consents and the deletion code.
        DB::transaction(function () use ($user, $deletedDocumentIds, $deletions) {
            foreach ($deletedDocumentIds as $documentId) {
                $deletions->document($documentId, DeletionReason::ACCOUNT_DELETED);
            }

            // Usage rows stay for cost reporting, without the link to the person (deleted after a year).
            $unlinked = UsageEvent::query()->where('user_id', $user->id)->update(['user_id' => null]);
            $deletions->record(DeletedDataCategory::USAGE_EVENTS, DeletionReason::ACCOUNT_DELETED, DeletionMethod::UNLINK, $unlinked);

            if (config('session.driver') === 'database') {
                DB::table(config('session.table', 'sessions'))->where('user_id', $user->id)->delete();
            }

            $user->delete();

            $deletions->record(DeletedDataCategory::ACCOUNT, DeletionReason::USER_REQUEST);
            $this->audit->record($user, AuditAction::DELETE, AuditDataType::ACCOUNT, $user->id);
        });

        // 4. End this browser's session (SPA cookie). There are no personal access tokens in this project.
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(null, 204);
    }
}
