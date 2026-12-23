<?php

namespace App\Services\Privacy;

use App\Models\Analysis;
use App\Models\AnalysisFeedback;
use App\Models\ChatMessage;
use App\Models\Consent;
use App\Models\DataSubjectRequest;
use App\Models\Document;
use App\Models\DocumentPage;
use App\Models\ExtractedTerm;
use App\Models\Finding;
use App\Models\UsageEvent;
use App\Models\User;
use DateTimeInterface;

/**
 * A copy of everything Bayanuk keeps about one user, in JSON (COMPLIANCE: RGT-01).
 * Left out: embeddings (numbers made from the page text, which is included) and the hashed
 * guest token and IP. The files themselves are downloaded from GET /documents/{id}/file.
 */
class UserDataExporter
{
    /**
     * @return array<string, mixed>
     */
    public function export(User $user): array
    {
        $documents = $user->documents()
            ->with(['pages', 'analyses.extractedTerms', 'analyses.findings', 'analyses.feedback', 'chatSessions.messages'])
            ->orderBy('created_at')
            ->get();

        return [
            'exported_at' => now()->toIso8601String(),
            'account' => [
                'id' => $user->id,
                'email' => $user->email,
                'name' => $user->name,
                'locale' => $user->locale,
                'signed_in_with_google' => $user->google_id !== null,
                'terms_version' => $user->terms_version,
                'terms_accepted_at' => $this->date($user->terms_accepted_at),
                'email_verified_at' => $this->date($user->email_verified_at),
                'created_at' => $this->date($user->created_at),
                'last_active_at' => $this->date($user->last_active_at),
                'kept_documents_warned_at' => $this->date($user->kept_documents_warned_at),
            ],
            'consents' => $user->consents()->orderBy('granted_at')->get()->map(fn (Consent $consent): array => [
                'purpose' => $consent->purpose->value,
                'text_version' => $consent->text_version,
                'granted_at' => $this->date($consent->granted_at),
                'withdrawn_at' => $this->date($consent->withdrawn_at),
            ])->all(),
            'documents' => $documents->map(fn (Document $document): array => $this->document($document))->all(),
            'usage' => UsageEvent::query()->where('user_id', $user->id)->orderBy('created_at')->get()
                ->map(fn (UsageEvent $event): array => [
                    'event' => $event->event,
                    'created_at' => $this->date($event->created_at),
                ])->all(),
            'requests' => DataSubjectRequest::query()->where('user_id', $user->id)->orderBy('received_at')->get()
                ->map(fn (DataSubjectRequest $request): array => [
                    'type' => $request->type->value,
                    'received_at' => $this->date($request->received_at),
                    'closed_at' => $this->date($request->closed_at),
                ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function document(Document $document): array
    {
        return [
            'id' => $document->id,
            'original_filename' => $document->original_filename,
            'status' => $document->status->value,
            'status_detail' => $document->status_detail,
            'document_type' => $document->document_type?->value,
            'language' => $document->language?->value,
            'page_count' => $document->page_count,
            'created_at' => $this->date($document->created_at),
            'expires_at' => $this->date($document->expires_at),
            'pages' => $document->pages->sortBy('page_number')->values()->map(fn (DocumentPage $page): array => [
                'page' => $page->page_number,
                'text' => $page->text,
            ])->all(),
            'analyses' => $document->analyses->sortBy('created_at')->values()
                ->map(fn (Analysis $analysis): array => $this->analysis($analysis))->all(),
            'chat' => $document->chatSessions->flatMap->messages->sortBy('created_at')->values()
                ->map(fn (ChatMessage $message): array => [
                    'role' => $message->role,
                    'content' => $message->content,
                    'citations' => $message->citations,
                    'answer_found' => $message->answer_found,
                    'created_at' => $this->date($message->created_at),
                ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function analysis(Analysis $analysis): array
    {
        return [
            'id' => $analysis->id,
            'status' => $analysis->status->value,
            'summary' => $analysis->summary,
            'summary_language' => $analysis->summary_language,
            'created_at' => $this->date($analysis->created_at),
            'terms' => $analysis->extractedTerms->map(fn (ExtractedTerm $term): array => [
                'key' => $term->key,
                'value_text' => $term->value_text,
                'value_number' => $term->value_number,
                'unit' => $term->unit,
                'found' => $term->found,
                'page' => $term->page_number,
                'quote' => $term->source_quote,
            ])->all(),
            'findings' => $analysis->findings->map(fn (Finding $finding): array => [
                'category' => $finding->category->value,
                'severity' => $finding->severity->value,
                'title' => $finding->title,
                'explanation' => $finding->explanation,
                'page' => $finding->page_number,
                'quote' => $finding->source_quote,
            ])->all(),
            'feedback' => $analysis->feedback->map(fn (AnalysisFeedback $feedback): array => [
                'rating' => $feedback->rating,
                'field_key' => $feedback->field_key,
                'comment' => $feedback->comment,
                'created_at' => $this->date($feedback->created_at),
            ])->all(),
        ];
    }

    private function date(mixed $value): ?string
    {
        return $value instanceof DateTimeInterface ? $value->format(DATE_ATOM) : null;
    }
}
