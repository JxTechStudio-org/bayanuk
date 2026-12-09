<?php

use App\Services\Indexing\TextChunker;

it('never mixes two pages in one chunk and skips empty pages', function () {
    $chunks = (new TextChunker)->chunk([1 => 'فترة الإشعار 30 يوماً', 2 => " \n", 3 => 'Annual leave is 21 days']);

    expect(array_column($chunks, 'page'))->toBe([1, 3])
        ->and(array_column($chunks, 'index'))->toBe([0, 1])
        ->and($chunks[0]['content'])->toBe('فترة الإشعار 30 يوماً');
});

it('splits a long page into chunks of about 500 tokens that overlap', function () {
    $words = array_map(fn (int $n): string => "كلمة{$n}", range(1, 600));
    $chunks = (new TextChunker)->chunk([1 => implode(' ', $words)]);

    expect(count($chunks))->toBeGreaterThan(2)
        ->and(max(array_column($chunks, 'tokens')))->toBeLessThanOrEqual(500);

    $first = explode(' ', $chunks[0]['content']);
    $second = explode(' ', $chunks[1]['content']);
    $shared = array_intersect($first, $second);
    expect(mb_strlen(implode(' ', $shared)))->toBeGreaterThan(180)->toBeLessThanOrEqual(225)
        ->and(array_values(array_unique(array_merge(...array_map(fn ($c) => explode(' ', $c['content']), $chunks)))))->toBe($words);
});

it('cuts text that has no spaces', function () {
    $chunks = (new TextChunker)->chunk([1 => str_repeat('ا', 4000)]);

    expect(max(array_column($chunks, 'tokens')))->toBeLessThanOrEqual(500);
});
