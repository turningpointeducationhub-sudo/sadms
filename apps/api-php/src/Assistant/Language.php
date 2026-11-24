<?php declare(strict_types=1);

namespace App\Assistant;

/**
 * P22 — English / Hindi / Marathi. The user's choice always wins; detection is only the fallback when no choice was
 * saved. Devanagari text is Marathi when it carries Marathi-only function words, otherwise Hindi. Romanized text is
 * Marathi or Hindi by common words; anything else is English.
 */
final class Language
{
    public const SUPPORTED = ['en', 'hi', 'mr'];

    private const MR_DEVANAGARI = ['आहे', 'नाही', 'काय', 'करा', 'माझ्या', 'माझे', 'माझी', 'कसे', 'कशी', 'किती', 'पैकी', 'झाले', 'झाला', 'मला', 'तुम्ही', 'होत', 'दिसत', 'घेतले', 'पाहिजे', 'कुठे', 'आज', 'वर', 'आणि'];
    private const HI_DEVANAGARI = ['है', 'नहीं', 'क्या', 'करें', 'मेरे', 'मेरा', 'कैसे', 'कितना', 'में से', 'हुआ', 'मुझे', 'आप', 'क्यों', 'दिख', 'लिया', 'चाहिए', 'कहाँ', 'आज', 'पर', 'और'];
    private const MR_ROMAN = ['ahe', 'aahe', 'nahi ka', 'kay ', 'kara', 'majhe', 'mazha', 'mazhe', 'majha', 'kiti', 'paiki', 'zala', 'jhala', 'mala', 'tumhi', 'disat', 'ghetle', 'kuthe', 'ka nahi', 'hot nahi'];
    private const HI_ROMAN = ['hai', 'nahi', 'kya', 'kyu', 'kyon', 'karo', 'karein', 'mera', 'mere', 'kaise', 'kitna', 'kitne', 'mein se', 'hua', 'mujhe', 'aap', 'dikh', 'liya', 'chahiye', 'kahan', 'kaha', 'bataiye', 'batao'];

    public static function normalize(mixed $lang): ?string
    {
        $l = is_string($lang) ? strtolower(trim($lang)) : '';

        return in_array($l, self::SUPPORTED, true) ? $l : null;
    }

    public static function detect(string $text): string
    {
        $t = ' ' . mb_strtolower($text) . ' ';
        if (preg_match('/\p{Devanagari}/u', $text) === 1) {
            $mr = 0;
            $hi = 0;
            foreach (self::MR_DEVANAGARI as $w) { $mr += mb_substr_count($t, $w); }
            foreach (self::HI_DEVANAGARI as $w) { $hi += mb_substr_count($t, $w); }

            return $mr > $hi ? 'mr' : 'hi';
        }
        $mr = 0;
        $hi = 0;
        // Marathi Roman words are distinctive (Hindi shares "nahi", "ka"), so each counts double.
        foreach (self::MR_ROMAN as $w) { $mr += 2 * substr_count($t, ' ' . ltrim($w)); }
        foreach (self::HI_ROMAN as $w) { $hi += substr_count($t, ' ' . $w . ' ') + substr_count($t, ' ' . $w . '?'); }
        if ($mr === 0 && $hi === 0) {
            return 'en';
        }

        return $mr > $hi ? 'mr' : ($hi > 0 ? 'hi' : 'en');
    }

    public static function name(string $lang): string
    {
        return ['en' => 'English', 'hi' => 'Hindi (Devanagari script)', 'mr' => 'Marathi (Devanagari script)'][$lang] ?? 'English';
    }
}
