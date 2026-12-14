<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\AskQuestionRequest;
use App\Models\ChatMessage;
use App\Models\Document;
use App\Policies\DocumentPolicy;
use App\Services\Chat\DocumentChat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Ask your document" (Integration Contract sections 8 and 14).
 */
class ChatController extends Controller
{
    public function __construct(
        private readonly DocumentChat $chat,
        private readonly DocumentPolicy $policy,
    ) {}

    /**
     * GET /api/v1/documents/{id}/chat
     */
    public function show(Request $request, string $id): JsonResponse
    {
        $document = $this->findDocument($request, $id);
        $messages = ChatMessage::query()
            ->whereIn('chat_session_id', $document->chatSessions()->select('id'))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        return response()->json([
            'messages' => $messages->map(fn (ChatMessage $message): array => [
                'role' => $message->role,
                'content' => $message->content,
                'citations' => $this->citations($message),
                'answer_found' => $message->answer_found,
                'created_at' => $message->created_at?->toIso8601String(),
            ])->all(),
            'remaining_questions' => $this->chat->remaining($document),
        ]);
    }

    /**
     * POST /api/v1/documents/{id}/chat
     */
    public function store(AskQuestionRequest $request, string $id): JsonResponse
    {
        $document = $this->findDocument($request, $id);
        $answer = $this->chat->ask($document, $request->string('question')->value());

        return response()->json([
            'answer' => $answer->content,
            'citations' => $this->citations($answer),
            'answer_found' => $answer->answer_found,
            'remaining_questions' => $this->chat->remaining($document),
        ]);
    }

    private function findDocument(Request $request, string $id): Document
    {
        $document = Document::find($id) ?? throw new ApiException('document_not_found', 404);
        $this->policy->authorize($request, $document);

        return $document;
    }

    /**
     * Without chunk_id, which the frontend does not need.
     *
     * @return list<array{page: int, quote: string}>
     */
    private function citations(ChatMessage $message): array
    {
        return array_map(
            fn (array $citation): array => ['page' => $citation['page'], 'quote' => $citation['quote']],
            $message->citations ?? [],
        );
    }
}
