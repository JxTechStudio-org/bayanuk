<?php

namespace App\Console\Commands;

use App\Enums\DocumentStatus;
use App\Enums\FindingCategory;
use App\Jobs\Pipeline\ScanFile;
use App\Models\Document;
use App\Services\AI\BudgetGuard;
use App\Services\Analysis\QuoteVerifier;
use App\Services\Analysis\TermCatalog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Throwable;

/**
 * Runs the golden set through the real pipeline and the real AI provider, and reports accuracy
 * per field (Technical Plan section 9). Run it before every prompt or model change.
 *
 * The expected JSON format is described in tests/Golden/README.md.
 *
 * @phpstan-type Expected array{file: string, document_type: string, language: string, salary_mismatch?: bool, terms?: array<string, string|int|float|null>}
 */
class EvaluateGoldenSet extends Command
{
    /** MVP Definition section 11: 90% on core fields. */
    private const TARGET = 90.0;

    private const TRIES = 5;

    protected $signature = 'bayanuk:eval
        {--path= : Folder with the expected JSON files (default: tests/Golden)}
        {--only= : Run only the files whose name contains this text}
        {--delay=0 : Seconds to wait between documents, for the rate limit of a free API key}';

    protected $description = 'Run the golden set through the real pipeline and report accuracy (uses the AI budget)';

    /** @var array<string, array{correct: int, total: int}> */
    private array $fields = [];

    /** @var list<array{string, string, string, string}> */
    private array $mistakes = [];

    public function handle(BudgetGuard $budget, QuoteVerifier $quotes): int
    {
        if (app()->isProduction()) {
            $this->error('The golden set does not run in production.');

            return self::FAILURE;
        }

        $path = (string) ($this->option('path') ?: base_path('tests/Golden'));
        $files = array_values(array_filter(
            glob($path.'/*.json') ?: [],
            fn (string $file): bool => str_contains(basename($file), (string) $this->option('only')),
        ));

        if ($files === []) {
            $this->error("No golden documents found in {$path}.");

            return self::FAILURE;
        }

        // The whole pipeline runs here, one step after the other, instead of in Horizon.
        config(['queue.default' => 'sync']);

        $cost = 0.0;
        $unfinished = 0;

        foreach ($files as $index => $file) {
            if ($budget->isBudgetReached()) {
                $this->error('Daily AI budget reached. The evaluation stopped before the end.');
                $unfinished += count($files) - $index;
                break;
            }
            if ($index > 0) {
                Sleep::for((int) $this->option('delay'))->seconds();
            }

            $name = basename($file, '.json');
            /** @var Expected $expected */
            $expected = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

            $document = $this->runPipeline($path.'/'.$expected['file']);
            try {
                $finished = in_array($document->status, [DocumentStatus::READY, DocumentStatus::REJECTED], true);
                if ($finished) {
                    $this->score($name, $expected, $document, $quotes);
                } else {
                    $unfinished++;
                }

                $cost += (float) $document->analyses()->sum('cost_usd');
                $reason = $document->status_detail ?? '';
                $error = $finished ? '' : (string) $document->analyses()->latest('created_at')->value('error_code');
                $this->line(trim("{$name}: {$document->status->value} {$reason} {$error}"));
            } finally {
                Storage::disk('s3')->delete($document->storage_key);
                $document->delete();
            }
        }

        return $this->report($cost, $unfinished);
    }

    private function runPipeline(string $pdf): Document
    {
        $content = (string) file_get_contents($pdf);
        $key = 'documents/eval-'.Str::uuid().'.pdf';
        Storage::disk('s3')->put($key, $content);

        $document = Document::create([
            'original_filename' => basename($pdf),
            'mime_type' => 'application/pdf',
            'file_size' => strlen($content),
            'sha256' => hash('sha256', $content),
            'storage_key' => $key,
            'status' => DocumentStatus::UPLOADED,
            'summary_language' => 'ar',
            'expires_at' => now()->addHour(),
        ]);

        // The sync queue does not repeat a job, so a busy provider is tried again here.
        for ($try = 1; $try <= self::TRIES; $try++) {
            try {
                ScanFile::dispatch($document);
            } catch (Throwable) {
                // The job already saved the failure on the document.
            }

            $error = $document->refresh()->analyses()->latest('created_at')->value('error_code');
            if ($document->status !== DocumentStatus::FAILED || $error !== 'ai_unavailable') {
                break;
            }
            if ($try < self::TRIES) {
                Sleep::for(15)->seconds();
            }
        }

        return $document;
    }

    /**
     * @param  Expected  $expected
     */
    private function score(string $name, array $expected, Document $document, QuoteVerifier $quotes): void
    {
        $this->compare($name, 'document_type', $expected['document_type'], $document->document_type?->value);
        $this->compare($name, 'language', $expected['language'], $document->language?->value);

        $analysis = $document->latestAnalysis;
        $terms = $analysis?->extractedTerms->keyBy('key') ?? collect();

        foreach ($expected['terms'] ?? [] as $key => $value) {
            $term = $terms->get($key);
            $actual = $term?->found ? ($term->value_number ?? $term->value_text) : null;
            $this->compare($name, $key, $value, $actual);
        }

        if (isset($expected['salary_mismatch'])) {
            $found = $analysis?->findings->contains('category', FindingCategory::SALARY_MISMATCH) ?? false;
            $this->compare($name, 'salary_mismatch', $expected['salary_mismatch'] ? 'yes' : 'no', $found ? 'yes' : 'no');
        }

        // Definition of Done: every found value has a quote that exists in its page.
        $pages = $document->pages()->pluck('text', 'page_number');
        foreach ($terms->where('found', true) as $term) {
            $quoted = $quotes->exists((string) $term->source_quote, (string) $pages->get($term->page_number));
            $this->compare($name, 'quotes', 'in page', $quoted ? 'in page' : "missing: {$term->key}");
        }
    }

    private function compare(string $name, string $field, string|int|float|null $expected, string|int|float|null $actual): void
    {
        $correct = match (true) {
            $expected === null || $actual === null => $expected === $actual,
            is_numeric($expected) && is_numeric($actual) => abs((float) $expected - (float) $actual) < 0.01,
            // Free text is right when it contains the expected words.
            TermCatalog::isText($field) => Str::contains(Str::lower((string) $actual), Str::lower((string) $expected)),
            default => $expected === $actual,
        };

        $this->fields[$field] ??= ['correct' => 0, 'total' => 0];
        $this->fields[$field]['total']++;
        $this->fields[$field]['correct'] += $correct ? 1 : 0;

        if (! $correct) {
            $this->mistakes[] = [$name, $field, (string) ($expected ?? 'not found'), (string) ($actual ?? 'not found')];
        }
    }

    private function report(float $cost, int $unfinished): int
    {
        $percent = fn (int $correct, int $total): float => $total === 0 ? 0.0 : round(100 * $correct / $total, 1);

        $this->newLine();
        $this->table(['Field', 'Correct', 'Accuracy'], collect($this->fields)->map(fn (array $f, string $field) => [
            $field, "{$f['correct']}/{$f['total']}", $percent($f['correct'], $f['total']).'%',
        ])->values()->all());

        if ($this->mistakes !== []) {
            $this->table(['Document', 'Field', 'Expected', 'Got'], $this->mistakes);
        }

        // Quotes are checked on every found value, so they would hide wrong terms in the total.
        $scored = collect($this->fields)->except('quotes');
        $accuracy = $percent($scored->sum('correct'), $scored->sum('total'));
        $allRight = fn (string $field): bool => ! isset($this->fields[$field])
            || $this->fields[$field]['correct'] === $this->fields[$field]['total'];

        $this->line("Accuracy: {$accuracy}% (target ".self::TARGET.'%)');
        $this->line('Cost: $'.number_format($cost, 4));
        if ($unfinished > 0) {
            $this->error("{$unfinished} document(s) did not finish.");
        }

        return $unfinished === 0 && $accuracy >= self::TARGET && $allRight('document_type') && $allRight('quotes')
            ? self::SUCCESS
            : self::FAILURE;
    }
}
