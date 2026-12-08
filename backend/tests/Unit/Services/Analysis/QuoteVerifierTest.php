<?php

use App\Services\Analysis\QuoteVerifier;

it('finds a quote that is in the page', function (string $quote, string $page) {
    expect((new QuoteVerifier)->exists($quote, $page))->toBeTrue();
})->with([
    'exact Arabic' => ['الراتب الأساسي 8,000 ريال', 'البند الثالث: الراتب الأساسي 8,000 ريال شهرياً.'],
    'line break in the page' => ['فترة تجربة مدتها تسعون يوماً', "يخضع الموظف إلى فترة تجربة\n مدتها تسعون   يوماً"],
    'Arabic numerals' => ['مدة الإشعار ٦٠ يوماً', 'مدة الإشعار 60 يوماً'],
    'diacritics and tatweel' => ['يُحتسب العمل الإضافي', 'يحتسب العمـــل الإضافي وفق النظام'],
    'alef and yaa forms' => ['الى الطرف الاول', 'يقدم إلى الطرف الأول'],
    'letter case and punctuation' => ['Probation period of three (3) months', 'a probation period of three "3" months.'],
    'angle brackets replaced before the AI call' => ['الموظف ‹أحمد›', 'الموظف <أحمد>'],
]);

it('does not find a quote that is not in the page', function (string $quote, string $page) {
    expect((new QuoteVerifier)->exists($quote, $page))->toBeFalse();
})->with([
    'invented' => ['فترة التجربة 180 يوماً', 'فترة التجربة 90 يوماً'],
    'joined from two places' => ['الراتب الأساسي 8000 بدل سكن 2000', 'الراتب الأساسي 8000 ريال، بدل سكن 2000 ريال'],
    'part of a longer number' => ['الراتب 800', 'الراتب 8000 ريال'],
    'number before a decimal' => ['rate 30', 'rate 30.5'],
    'number before a thousands group' => ['salary 8', 'salary 8,000'],
    'decimal is not a whole number' => ['15 hours', '1.5 hours'],
    'empty' => ['', 'أي نص'],
    'punctuation only' => ['...', 'نص ...'],
    'pattern characters are plain text' => ['.*', 'any text'],
]);
