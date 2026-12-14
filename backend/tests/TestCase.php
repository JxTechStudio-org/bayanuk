<?php

namespace Tests;

use App\Services\Security\VirusScanner;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Mockery;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // ClamAvScanner fails closed when ClamAV is unreachable (as in CI), which would reject
        // every upload as unsafe_file. Default to a clean scan; tests that need another result
        // bind their own mock with app()->instance(), which replaces this one.
        $scanner = Mockery::mock(VirusScanner::class);
        $scanner->shouldReceive('isSafe')->andReturn(true);
        $this->app->instance(VirusScanner::class, $scanner);

        // Tests never reach a real AI provider, also when backend/.env has a real key.
        config(['prism.providers.gemini.api_key' => 'test-key', 'prism.providers.gemini.url' => 'http://ai.invalid']);
        config(['services.voyage.key' => 'test-key', 'prism.providers.voyageai.url' => 'http://ai.invalid']);

        // Use the small hand-written test word list so ligature repair never depends on an installed list.
        config(['bayanuk.extraction.wordlist_path' => base_path('tests/Fixtures/arabic_wordlist_test.tsv')]);
    }
}
