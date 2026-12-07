<?php

namespace App\Jobs\Pipeline;

use App\Models\Analysis;
use App\Services\AI\AIService;
use App\Services\Indexing\TextChunker;
use Illuminate\Support\Facades\DB;

/**
 * Step 6 in the document processing pipeline (Technical Plan section 5).
 *
 * Saves the chunks and embeddings the chat searches in. A document without chunks has no chat.
 */
class IndexChunks extends FinishingJob
{
    protected function process(AIService $ai, Analysis $analysis): void
    {
        $model = (string) config('bayanuk.ai.embedding_model');
        if ($this->document->chunks()->where('embedding_model', $model)->exists()) {
            return;
        }

        $chunks = app(TextChunker::class)->chunk($this->pages());
        if ($chunks === []) {
            return;
        }

        $result = $ai->embed($this->document, array_column($chunks, 'content'));
        $this->addUsage($analysis, $result->tokens, 0, $result->costUsd);

        DB::transaction(function () use ($chunks, $result, $model): void {
            $this->document->chunks()->delete();
            foreach ($chunks as $i => $chunk) {
                $this->document->chunks()->create([
                    'page_number' => $chunk['page'],
                    'chunk_index' => $chunk['index'],
                    'content' => $chunk['content'],
                    'token_count' => $chunk['tokens'],
                    'embedding' => $result->vectors[$i],
                    'embedding_model' => $model,
                ]);
            }
        });
    }
}
