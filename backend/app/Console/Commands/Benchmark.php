<?php

namespace App\Console\Commands;

use App\Enums\DocumentStatus;
use App\Jobs\Pipeline\ScanFile;
use App\Models\Document;
use App\Models\UsageEvent;
use App\Services\Chat\DocumentChat;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Times one document through the real queue (Horizon) and the real AI provider, and optionally chat
 * answers (MVP Definition section 10: a 10-page text PDF in under 60 seconds, a chat answer in under 8).
 *
 * Without --file, it builds a PDF of --pages pages from a made-up contract, as text or as a scan.
 * Uses the AI budget. Only for made-up documents: never a real contract.
 */
class Benchmark extends Command
{
    private const TEXT_SOURCE = 'tests/Golden/ar-contract-fixed-term.pdf';

    private const SCANNED_SOURCE = 'tests/Fixtures/sample_contract_scanned.pdf';

    private const FINAL = [DocumentStatus::READY, DocumentStatus::REJECTED, DocumentStatus::FAILED];

    protected $signature = 'bayanuk:benchmark
        {--pages=10 : Pages of the built PDF}
        {--scanned : Build the PDF from a scanned page, so every page goes through OCR}
        {--file= : Time this PDF instead of a built one}
        {--question=* : Chat questions to time after the document is ready}
        {--timeout=600 : Seconds to wait for the document}';

    protected $description = 'Time a document through Horizon and the AI provider, and optionally chat answers (uses the AI budget)';

    public function handle(DocumentChat $chat): int
    {
        if (app()->isProduction()) {
            $this->error('The benchmark does not run in production.');

            return self::FAILURE;
        }

        $pdf = $this->option('file') ? (string) $this->option('file') : $this->buildPdf((int) $this->option('pages'), (bool) $this->option('scanned'));
        if (! is_file($pdf)) {
            $this->error('The PDF could not be found or built.');

            return self::FAILURE;
        }

        $document = $this->upload($pdf);
        try {
            $started = microtime(true);
            ScanFile::dispatch($document, 'ar');
            $steps = $this->follow($document, $started);
            $document->refresh();

            $this->table(['Step (status)', 'Seconds'], array_map(fn (string $step, float $seconds): array => [$step, number_format($seconds, 1)], array_keys($steps), $steps));
            $total = $document->processing_finished_at === null ? null : $document->created_at->diffInMilliseconds($document->processing_finished_at) / 1000;
            $this->line(sprintf(
                '%s, %d page(s), %s: %s',
                $document->original_filename,
                $document->page_count,
                trim($document->status->value.' '.$document->status_detail),
                $total === null ? 'did not finish' : number_format($total, 1).' s from upload to result',
            ));

            $this->showCost($document);
            if ($document->status === DocumentStatus::READY) {
                $this->timeQuestions($chat, $document);
            }
        } finally {
            Storage::disk('s3')->delete($document->storage_key);
            $document->delete();
            if (! $this->option('file')) {
                @unlink($pdf);
            }
        }

        return self::SUCCESS;
    }

    private function buildPdf(int $pages, bool $scanned): string
    {
        $pages = max(1, min($pages, (int) config('bayanuk.limits.max_pages')));
        $folder = sys_get_temp_dir().'/bayanuk-benchmark-'.Str::random(8);
        mkdir($folder);

        (new Process(['pdfseparate', base_path($scanned ? self::SCANNED_SOURCE : self::TEXT_SOURCE), "{$folder}/page-%d.pdf"]))->mustRun();
        $sources = glob("{$folder}/page-*.pdf") ?: [];
        natsort($sources);
        $sources = array_values($sources);

        $output = sys_get_temp_dir()."/benchmark-{$pages}-".($scanned ? 'scanned' : 'text').'-'.Str::random(6).'.pdf';
        $list = array_map(fn (int $i): string => $sources[$i % count($sources)], range(0, $pages - 1));
        (new Process(['pdfunite', ...$list, $output]))->mustRun();

        array_map('unlink', $sources);
        rmdir($folder);

        return $output;
    }

    private function upload(string $pdf): Document
    {
        $content = (string) file_get_contents($pdf);
        $key = 'documents/benchmark-'.Str::uuid().'.pdf';
        Storage::disk('s3')->put($key, $content);

        return Document::create([
            'original_filename' => basename($pdf),
            'mime_type' => 'application/pdf',
            'file_size' => strlen($content),
            'sha256' => hash('sha256', $content),
            'storage_key' => $key,
            // Its own guest hash, so the cost of this run can be found in usage_events.
            'guest_token_hash' => hash('sha256', Str::random(64)),
            'status' => DocumentStatus::UPLOADED,
            'expires_at' => now()->addHour(),
        ]);
    }

    /**
     * Polls the status, as the frontend does, and adds up the time spent at each one.
     *
     * @return array<string, float>
     */
    private function follow(Document $document, float $started): array
    {
        $steps = [];
        $current = 'uploaded';
        $since = $started;

        while (microtime(true) - $started < (int) $this->option('timeout')) {
            Sleep::for(250)->milliseconds();
            $document->refresh();
            $status = $document->status->value.($document->status_detail === 'ai_budget_reached' ? ' (paused)' : '');

            if ($status !== $current) {
                $steps[$current] = ($steps[$current] ?? 0) + microtime(true) - $since;
                [$current, $since] = [$status, microtime(true)];
            }
            if (in_array($document->status, self::FINAL, true) || $document->status_detail === 'ai_budget_reached') {
                break;
            }
        }

        return $steps;
    }

    private function showCost(Document $document): void
    {
        $rows = UsageEvent::query()
            ->where('guest_token_hash', $document->guest_token_hash)
            ->selectRaw("coalesce(task, '-') as task_name, count(*) as calls, sum(input_tokens) as input, sum(output_tokens) as output, sum(cost_usd) as cost")
            ->groupBy('task_name')
            ->toBase()
            ->get();

        $this->table(['Task', 'Calls', 'Input tokens', 'Output tokens', 'Cost (USD)'], $rows->map(fn (object $row): array => [
            $row->task_name, $row->calls, number_format((int) $row->input), number_format((int) $row->output), '$'.number_format((float) $row->cost, 4),
        ])->all());
        $this->line('Cost of this document: $'.number_format((float) $rows->sum('cost'), 4));
    }

    private function timeQuestions(DocumentChat $chat, Document $document): void
    {
        config(['bayanuk.chat.guest_max_questions' => 100]);

        foreach ((array) $this->option('question') as $question) {
            $started = microtime(true);
            try {
                $answer = $chat->ask($document, (string) $question);
                $result = $answer->answer_found ? 'answered' : 'not found';
            } catch (Throwable $e) {
                $result = 'error: '.class_basename($e);
            }
            $this->line(sprintf('Chat "%s": %s in %.1f s', $question, $result, microtime(true) - $started));
        }
    }
}
