<?php

namespace App\Modules\Website\Content;

use App\Core\Support\SiteLanguage;

/**
 * The website document in the language of the page: on the English site every text field takes the English words
 * the owner wrote for it (the document's `en` part, kept by SiteDocument). A field the owner has not written in
 * English yet shows the site's own English for a standard phrase (a default heading, a button: lang/en.json), else
 * its Arabic, so no part of the page is left empty. A field empty in Arabic is empty in English too. The Arabic site
 * is the document as it is.
 *
 * The Urdu site (#280) takes the document's `ur` part first, then its `en` part, then the standard phrase in Urdu
 * (lang/ur.json) or English, then the Arabic.
 */
final class SiteTranslation
{
    /** The parts of the document holding a language's words, the first that has a field winning. */
    private const WORDS = ['en' => ['en'], 'ur' => ['ur', 'en']];

    /**
     * @param  array<string, mixed>  $doc
     * @return array<string, mixed>
     */
    public static function apply(array $doc, string $locale): array
    {
        if ($locale === SiteLanguage::DEFAULT) {
            return $doc;
        }
        $sets = array_map(fn (string $part) => is_array($doc[$part] ?? null) ? $doc[$part] : [], self::WORDS[$locale] ?? ['en']);
        $doc['pages'] = SitePages::of($doc);
        foreach (SiteDocument::chromeFields() as $part => $fields) {
            if (is_array($doc[$part] ?? null)) {
                $doc[$part] = self::merge($fields, $doc[$part], array_map(fn ($w) => $w[$part] ?? [], $sets), $locale);
            }
        }
        $doc['announcement'] = self::pick((string) ($doc['announcement'] ?? ''), array_map(fn ($w) => $w['announcement'] ?? null, $sets), $locale);
        foreach ($doc['sections'] ?? [] as $i => $section) {
            $schema = SectionTypes::get((string) ($section['type'] ?? ''));
            if ($schema && is_array($section['data'] ?? null)) {
                $doc['sections'][$i]['data'] = self::merge($schema['fields'], $section['data'], array_map(fn ($w) => $w['sections'][$section['id'] ?? ''] ?? [], $sets), $locale);
            }
        }

        return $doc;
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $base
     * @param  list<mixed>  $sets  the words for this part in each language part, the first winning
     * @return array<string, mixed>
     */
    private static function merge(array $fields, array $base, array $sets, string $locale): array
    {
        $sets = array_map(fn ($w) => is_array($w) ? $w : [], $sets);
        foreach ($fields as $field) {
            $key = $field['key'];
            if (! array_key_exists($key, $base)) {
                continue;
            }
            $value = $base[$key];
            $mine = array_map(fn ($w) => $w[$key] ?? null, $sets);
            $base[$key] = match ($field['type']) {
                'text', 'textarea' => self::pick((string) $value, $mine, $locale),
                'link' => is_array($value) ? ['label' => self::pick((string) ($value['label'] ?? ''), array_map(fn ($m) => is_array($m) ? ($m['label'] ?? null) : null, $mine), $locale)] + $value : $value,
                'group' => is_array($value) ? self::merge($field['fields'], $value, $mine, $locale) : $value,
                'list' => is_array($value) ? array_map(fn ($item) => is_array($item) ? self::merge($field['fields'], $item, array_map(fn ($m) => is_array($m) ? ($m[$item['id'] ?? ''] ?? []) : [], $mine), $locale) : $item, $value) : $value,
                default => $value,
            };
        }

        return $base;
    }

    /**
     * The Arabic decides whether a text is there at all (an emptied button label hides the button in every language).
     *
     * @param  list<mixed>  $mine  the owner's words in each language part, the first winning
     */
    private static function pick(string $arabic, array $mine, string $locale): string
    {
        if ($arabic === '') {
            return '';
        }
        foreach ($mine as $words) {
            if (is_string($words) && trim($words) !== '') {
                return $words;
            }
        }

        return SiteLanguage::in($locale, fn () => SiteLanguage::word($arabic));
    }
}
