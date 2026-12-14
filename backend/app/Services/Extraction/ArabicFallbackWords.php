<?php

namespace App\Services\Extraction;

/**
 * Hand-written repairs for common Arabic words broken by reversed lam-alif ligatures.
 *
 * ArabicLigatureRepairer applies it on broken pages before the word list, so these words are repaired even
 * when no word list is installed (production today).
 */
class ArabicFallbackWords
{
    /**
     * Common broken words and their repair, applied on broken pages before the word list. Hand-written (not taken
     * from any third-party list) and limited to forms that are not real words, except those a broken page
     * makes unambiguous (ال, وال, فال). Applied to whole words, also after a clitic prefix (والعالوة).
     *
     * @var array<string, string>
     */
    private const WORDS = [
        'ال' => 'لا',
        'وال' => 'ولا',
        'فال' => 'فلا',
        'إال' => 'إلا',
        'خالل' => 'خلال',
        'ثالثين' => 'ثلاثين',
        'ألي' => 'لأي',
        'ألن' => 'لأن',
        'ألنه' => 'لأنه',
        'ألنظمة' => 'لأنظمة',
        'لاير' => 'ريال',
        'عالوة' => 'علاوة',
        'الئحة' => 'لائحة',
        'صالحية' => 'صلاحية',
        'صالحيات' => 'صلاحيات',
        'السالمة' => 'السلامة',
        'الخالف' => 'الخلاف',
        'إعالن' => 'إعلان',
        'الإعالن' => 'الإعلان',
        'مالحظة' => 'ملاحظة',
        'مالحظات' => 'ملاحظات',
        'عالقة' => 'علاقة',
        'العالج' => 'العلاج',
        'استالم' => 'استلام',
        'االستالم' => 'الاستلام',
        'االستقالة' => 'الاستقالة',
        'إخالء' => 'إخلاء',
        'إخالل' => 'إخلال',
        'الإخالل' => 'الإخلال',
        'االلتزام' => 'الالتزام',
        'االلتزامات' => 'الالتزامات',
        'الختبار' => 'لاختبار',
        'أعاله' => 'أعلاه',
        'اطالع' => 'اطلاع',
        'إبالغ' => 'إبلاغ',
        'الإبالغ' => 'الإبلاغ',
        'خالفات' => 'خلافات',
        'استقالل' => 'استقلال',
        'أخالق' => 'أخلاق',
        'تالعب' => 'تلاعب',
    ];

    /**
     * Clitics tried in front of a WORDS entry, longest first ("والعالوة" = "وال" + "عالوة").
     *
     * @var list<string>
     */
    private const PREFIXES = ['وبال', 'وال', 'فال', 'بال', 'لل', 'ال', 'وب', 'ول', 'فب', 'و', 'ف', 'ب', 'ل'];

    /**
     * The repair of one Arabic word, or the word unchanged when it is not a known broken word.
     */
    public function repairWord(string $word): string
    {
        if (isset(self::WORDS[$word])) {
            return self::WORDS[$word];
        }

        foreach (self::PREFIXES as $prefix) {
            if (! str_starts_with($word, $prefix)) {
                continue;
            }

            $rest = substr($word, strlen($prefix));

            if (mb_strlen($rest) >= 3 && isset(self::WORDS[$rest])) {
                return $prefix.self::WORDS[$rest];
            }
        }

        return $word;
    }
}
