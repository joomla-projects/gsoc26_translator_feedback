<?php

/**
 * @package     Joomla.Administrator
 * @subpackage  com_translations
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Component\Translations\Administrator\Helper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Component\Translations\Administrator\Event\TranslateEvent;
use Joomla\Event\DispatcherInterface;

/**
 * Asks the "translation" plugin group to translate a collection of strings.
 *
 * The whole collection goes over as one onTranslate event so a provider keeps the context
 * between the strings, and the first provider to answer wins. The rules to steer it with are
 * a parameter rather than something looked up here, because the two callers want different
 * things: translating an item applies what has been learned, while measuring a translation
 * against one that already exists has to ask for an unaided one.
 *
 * @since  1.0.0
 */
class StringTranslator
{
    /**
     * The length up to which a translation is never judged by how much longer it is than its source.
     *
     * A short string is where translation stretches most - a word becomes a phrase, an English
     * label becomes a German compound sentence - and the whole of that happens well inside this.
     *
     * @var    integer
     * @since  1.4.4
     */
    public const SHORT_ENOUGH = 200;

    /**
     * How many times its source a longer translation may be before it is not one.
     *
     * @var    integer
     * @since  1.4.4
     */
    public const FACTOR = 4;

    /**
     * How many words a text needs before an answer that is the same text counts as not translated.
     *
     * A name, a product or a short title can stay as it is in another language; a sentence cannot.
     *
     * @var    integer
     * @since  3.0.0
     */
    public const UNCHANGED_WORDS = 8;

    /**
     * How many words a heading needs before it is asked for again when it came back as it was.
     *
     * One word is a name or a word both languages share too often to be worth a request.
     *
     * @var    integer
     * @since  4.1.1
     */
    public const HEADING_WORDS = 2;

    /**
     * A heading, with its level in the first group and what it holds in the second.
     *
     * @var    string
     * @since  4.1.1
     */
    private const HEADING = '#<h([1-6])\b[^>]*>(.*?)</h\1\s*>#is';

    /**
     * The elements whose text is never translated: code, keyboard input, program output.
     *
     * In the user guide these hold what a reader types or reads on the screen exactly as it is - a
     * mail template's {USERNAME} tag, a file name, a command - and a translated one is wrong.
     *
     * @var    string
     * @since  1.6.0
     */
    private const UNTRANSLATED = '#(<(code|kbd|samp|pre)\b[^>]*>)(.*?)(</\2\s*>)#is';

    /**
     * The end of an element that is not translated, at the start of a part that begins inside it:
     * everything before its closing tag, with no such element opened before that.
     *
     * @var    string
     * @since  4.0.4
     */
    private const UNTRANSLATED_START = '#\A((?:(?!<(?:code|kbd|samp|pre)\b).)*?)(</(?:code|kbd|samp|pre)\s*>)#is';

    /**
     * The start of an element that is not translated, at the end of a part that stops inside it:
     * an opening tag that is not closed before the end.
     *
     * @var    string
     * @since  4.0.4
     */
    private const UNTRANSLATED_END = '#(<(code|kbd|samp|pre)\b[^>]*>)((?:(?!</\2\s*>).)*)\z#is';

    /**
     * What a placeholder for held-back text looks like.
     *
     * @var    string
     * @since  1.6.0
     */
    private const PLACEHOLDER = '/\{\{keep:\d+\}\}/';

    /**
     * An embedded file: a data: URI with base64 data, as an editor makes of a pasted image.
     *
     * @var    string
     * @since  4.0.3
     */
    private const IMAGE_DATA = '#data:[a-z0-9.+-]+/[a-z0-9.+-]+(?:;[a-z0-9.+=-]+)*;base64,[A-Za-z0-9+/=]+(?:[\r\n]+[A-Za-z0-9+/=]+)*#i';

    /**
     * Translate a collection of strings.
     *
     * @param   DispatcherInterface  $dispatcher      The dispatcher to raise the event on.
     * @param   array                $strings         The source strings, keyed by the caller.
     * @param   string               $sourceLanguage  The source language code.
     * @param   string               $targetLanguage  The target language code.
     * @param   array                $rules           The rules to steer the provider with, empty for an unaided translation.
     *
     * @return  array  The translated strings, keyed as given.
     *
     * @throws  \RuntimeException  When no translation provider returns a translation.
     *
     * @since   1.0.0
     */
    public static function translate(
        DispatcherInterface $dispatcher,
        array $strings,
        string $sourceLanguage,
        string $targetLanguage,
        array $rules
    ): array {
        return self::translateInDocument($dispatcher, $strings, $sourceLanguage, $targetLanguage, $rules, '', [])['strings'];
    }

    /**
     * Translate strings that are one part of a longer document.
     *
     * An item too long for one request is translated in several, and each of those needs to know
     * what it is part of: what the document is about, and the terms its earlier parts were
     * already translated with. What the provider reports back about the terms it chose comes
     * with the translation, to be carried into the request after it.
     *
     * @param   DispatcherInterface    $dispatcher       The dispatcher to raise the event on.
     * @param   array                  $strings          The source strings, keyed by the caller.
     * @param   string                 $sourceLanguage   The source language code.
     * @param   string                 $targetLanguage   The target language code.
     * @param   array                  $rules            The rules to steer the provider with, empty for an unaided translation.
     * @param   string                 $documentContext  What the document is about, empty when the strings are all of it.
     * @param   array<string, string>  $terminology      The terms earlier parts were translated with.
     *
     * @return  array{strings: array, glossary: array<string, string>}  The translations, and the terms the provider chose.
     *
     * @throws  \RuntimeException  When no translation provider returns a translation.
     *
     * @since   1.4.0
     */
    public static function translateInDocument(
        DispatcherInterface $dispatcher,
        array $strings,
        string $sourceLanguage,
        string $targetLanguage,
        array $rules,
        string $documentContext,
        array $terminology
    ): array {
        // No strings means nothing for a provider to translate.
        if ($strings === []) {
            return ['strings' => $strings, 'glossary' => []];
        }

        PluginHelper::importPlugin('translation', null, true, $dispatcher);

        [$sent, $held] = self::holdUntranslated($strings);

        $ask = static function (array $strings, string $context) use (
            $dispatcher,
            $sourceLanguage,
            $targetLanguage,
            $rules,
            $terminology
        ): array {
            $event = new TranslateEvent('onTranslate', [
                'sourceStrings'   => $strings,
                'sourceLanguage'  => $sourceLanguage,
                'targetLanguage'  => $targetLanguage,
                'rules'           => $rules,
                'documentContext' => $context,
                'terminology'     => $terminology,
            ]);
            $dispatcher->dispatch('onTranslate', $event);

            // Use the first provider that returned translations.
            foreach ((array) $event->getArgument('result', []) as $providerResult) {
                if (\is_array($providerResult) && $providerResult !== []) {
                    return ['strings' => self::ofTheirSources($strings, $providerResult), 'glossary' => $event->getGlossary()];
                }
            }

            throw new \RuntimeException('No translation provider is enabled. Enable a translation plugin to translate content.');
        };

        $answer     = $ask($sent, $documentContext);
        $translated = self::translatedAtAll($sent, $answer['strings'], $sourceLanguage, $targetLanguage);

        // The headings go without the context of the document: its outline, with the headings in the
        // source language, is what probably makes a provider take them for names.
        if (strtok($sourceLanguage, '-') !== strtok($targetLanguage, '-')) {
            $translated = self::translateHeadingsLeft(
                $sent,
                $translated,
                static fn (array $headings): array => $ask($headings, '')['strings']
            );
        }

        return [
            'strings'  => self::restoreUntranslated($sent, $translated, $held),
            'glossary' => $answer['glossary'],
        ];
    }

    /**
     * Ask once more for the headings that came back in the source language.
     *
     * On guide.joomla.org five step headings of the DDEV article stayed English in ten of twelve
     * languages, with the text under them translated: a long article is sent in parts, and one
     * part left all its headings as they were. A heading that is a name, such as "Joomla Extensions
     * Directory", may stay as it is and cannot be told from one that was forgotten. So the
     * headings are asked for on their own, once, and one that comes back the same again is kept.
     *
     * The rest of the answer is good and paid for, so it is kept as well when this request fails or
     * its answer cannot be used: the heading then stays in the source language.
     *
     * @param   array                    $strings       The strings as they were sent.
     * @param   array                    $translations  What the provider answered, keyed the same.
     * @param   callable(array): array   $ask           Translates strings, returning them keyed as given.
     *
     * @return  array  The answers, with the headings that were translated after all.
     *
     * @since   4.1.1
     */
    public static function translateHeadingsLeft(array $strings, array $translations, callable $ask): array
    {
        $left  = [];
        $asked = [];

        foreach ($translations as $key => $translation) {
            $sources = self::headingsOf((string) ($strings[$key] ?? ''));
            $answers = self::headingsOf((string) $translation);

            // With another number of headings the pairs cannot be told.
            if (\count($sources) !== \count($answers)) {
                continue;
            }

            foreach ($sources as $index => [$source]) {
                if (self::plain($source) !== self::plain($answers[$index][0]) || self::words($source) < self::HEADING_WORDS) {
                    continue;
                }

                // The same heading twice is asked for once.
                $name = array_search($source, $asked, true);

                if ($name === false) {
                    $name         = 'heading ' . (\count($asked) + 1);
                    $asked[$name] = $source;
                }

                $left[$key][] = [$answers[$index], $name];
            }
        }

        if ($asked === []) {
            return $translations;
        }

        try {
            $fresh = $ask($asked);
        } catch (\RuntimeException) {
            return $translations;
        }

        foreach ($left as $key => $headings) {
            $text = (string) $translations[$key];

            // From the last to the first, so the places of those before it stay right.
            foreach (array_reverse($headings) as [[$old, $at], $name]) {
                $new = trim((string) ($fresh[$name] ?? ''));

                if (self::plain($new) !== '' && self::markup($new) === self::markup($asked[$name])) {
                    $text = substr_replace($text, $new, $at, \strlen($old));
                }
            }

            $translations[$key] = $text;
        }

        return $translations;
    }

    /**
     * What each heading in a text holds, with its place in the text, in order.
     *
     * @param   string  $text  The text.
     *
     * @return  array<int, array{0: string, 1: int}>
     *
     * @since   4.1.1
     */
    private static function headingsOf(string $text): array
    {
        preg_match_all(self::HEADING, $text, $found, PREG_OFFSET_CAPTURE);

        return $found[2];
    }

    /**
     * A heading as a reader sees it, to compare two of them.
     *
     * @param   string  $heading  What the heading holds.
     *
     * @return  string
     *
     * @since   4.1.1
     */
    private static function plain(string $heading): string
    {
        $text = html_entity_decode(strip_tags($heading), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * The tags and the placeholders in a text, sorted as a translation may move them.
     *
     * @param   string  $text  The text.
     *
     * @return  string[]
     *
     * @since   4.1.1
     */
    private static function markup(string $text): array
    {
        preg_match_all('#</?[a-z][^>]*>|\{\{keep:\d+\}\}#i', $text, $found);
        sort($found[0]);

        return $found[0];
    }

    /**
     * Keep only the translations that can be translations of the strings they came back under.
     *
     * A provider answers in a keyed object, and a key says which source string an answer belongs
     * to. On guide.joomla.org a request carrying an article's title beside the first fragment of
     * its body came back with the fragment under the title's key, and nothing noticed: the draft
     * took a body for its title and Joomla was asked to build an alias out of it.
     *
     * A translation is not the same length as its source, and for a short string it can be several
     * times as long, so this only refuses what no language stretches to: an answer that differs
     * from its source by more than FACTOR either way, once either of them is past SHORT_ENOUGH.
     * Both halves of a swap go: the body that came back as a title, and the title that came back
     * as the body. An answer that is refused is simply absent, which the callers already handle -
     * a field keeps its source text, and a fragment that never arrived stops the item, so it is
     * tried again rather than saved wrong.
     *
     * @param   array  $strings       The source strings, keyed by the caller.
     * @param   array  $translations  What the provider answered, keyed the same.
     *
     * Parts held from an earlier run go through this as well, and matter more: a fresh answer that
     * cannot belong is asked for again, while a stored one is reused on every attempt, so an item
     * that was once answered wrong fails the same way for as long as it is kept.
     *
     * @return  array  The answers that can belong to their key.
     *
     * @since   1.4.4
     */
    public static function ofTheirSources(array $strings, array $translations): array
    {
        $kept = [];

        foreach ($translations as $key => $translation) {
            $source    = mb_strlen((string) ($strings[$key] ?? ''));
            $translated = mb_strlen((string) $translation);

            // Both ends of a swap are refused: the body that came back as a title is too long for
            // it, and the title that came back as the body is as far too short.
            if (max($source, $translated) > self::SHORT_ENOUGH
                && ($translated > $source * self::FACTOR || $source > $translated * self::FACTOR)) {
                continue;
            }

            $kept[$key] = $translation;
        }

        return $kept;
    }

    /**
     * Keep only the answers that are translations at all, not their source text sent back.
     *
     * On guide.joomla.org a Portuguese article came back exactly as the English one, and was saved
     * as its translation. An answer that is its source text unchanged, for a text of at least
     * UNCHANGED_WORDS words, is left out, so it is asked for again, as a refused answer is. What is
     * held back as code is not counted, and between two variants of one language, such as en-GB
     * and en-US, a text may well stay as it is, so then every answer is kept.
     *
     * @param   array   $strings         The strings as they were sent.
     * @param   array   $translations    What the provider answered, keyed the same.
     * @param   string  $sourceLanguage  The source language code.
     * @param   string  $targetLanguage  The target language code.
     *
     * @return  array  The answers that are translations.
     *
     * @since   3.0.0
     */
    public static function translatedAtAll(array $strings, array $translations, string $sourceLanguage, string $targetLanguage): array
    {
        if (strtok($sourceLanguage, '-') === strtok($targetLanguage, '-')) {
            return $translations;
        }

        foreach ($translations as $key => $translation) {
            $source = (string) ($strings[$key] ?? '');

            if (trim((string) $translation) === trim($source) && self::words($source) >= self::UNCHANGED_WORDS) {
                unset($translations[$key]);
            }
        }

        return $translations;
    }

    /**
     * How many words a text has, leaving out its markup and the text held back.
     *
     * @param   string  $text  The text as sent.
     *
     * @return  integer
     *
     * @since   3.0.0
     */
    private static function words(string $text): int
    {
        $text = html_entity_decode(strip_tags((string) preg_replace(self::PLACEHOLDER, ' ', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return (int) preg_match_all("/\\p{L}[\\p{L}\\p{M}'’-]*/u", $text);
    }

    /**
     * Take the data of embedded files - data: URIs, such as a pasted screenshot - out of an item's
     * strings, leaving a numbered placeholder.
     *
     * On guide.joomla.org an article of 12,000 characters of text held five pasted screenshots of
     * 310,000 characters of base64 between them. Each went whole into a part, and the provider was
     * asked to write it back: runs used up their time, or the web request its limit, on one item
     * in eight languages. The data is no text; the item is cut into parts and translated without
     * it, and it goes back in once the translation is complete.
     *
     * @param   array  $strings  The source strings of one item, keyed by the caller.
     *
     * @return  array{0: array, 1: array<string, string>}  The strings without the data, and the data by placeholder.
     *
     * @since   4.0.3
     */
    public static function holdImageData(array $strings): array
    {
        $held = [];

        foreach ($strings as $key => $string) {
            if (!\is_string($string) || stripos($string, 'data:') === false) {
                continue;
            }

            $strings[$key] = preg_replace_callback(
                self::IMAGE_DATA,
                static function (array $m) use (&$held): string {
                    $placeholder        = '{{image:' . \count($held) . '}}';
                    $held[$placeholder] = $m[0];

                    return $placeholder;
                },
                $string
            ) ?? $string;
        }

        return [$strings, $held];
    }

    /**
     * Put the image data held back by holdImageData() in place of its placeholders.
     *
     * Each placeholder has to be in the translation exactly once; a translation that lost one,
     * or doubled it, would lose or repeat an image, so it is refused as a whole.
     *
     * @param   array                  $translated  The translated strings, with the placeholders.
     * @param   array<string, string>  $held        The image data, by placeholder.
     *
     * @return  array|null  The translated strings with their images, or null when a placeholder is missing or doubled.
     *
     * @since   4.0.3
     */
    public static function restoreImageData(array $translated, array $held): ?array
    {
        if ($held === []) {
            return $translated;
        }

        $all = implode("\n", array_map('strval', $translated));

        foreach (array_keys($held) as $placeholder) {
            if (substr_count($all, $placeholder) !== 1) {
                return null;
            }
        }

        return array_map(static fn ($text) => \is_string($text) ? strtr($text, $held) : $text, $translated);
    }

    /**
     * Take the text out of the elements that are not translated, leaving a numbered placeholder.
     *
     * Asking a provider to leave the text alone is not enough: a column of mail template tags -
     * NAME, DATE, MESSAGE - reads like words, and a provider translates words. What it never sees
     * it cannot translate. The element itself stays, so the provider still knows something is
     * there and keeps it in its place in the sentence.
     *
     * @param   array  $strings  The source strings, keyed by the caller.
     *
     * @return  array{0: array, 1: array<string, string>}  The strings to send, and the text held back by placeholder.
     *
     * @since   1.6.0
     */
    public static function holdUntranslated(array $strings): array
    {
        $held = [];
        $hold = static function (string $text) use (&$held): string {
            // A cut-off element can hold a whole one held already; its text goes back in here, as
            // a placeholder inside held text would never be replaced.
            $placeholder        = '{{keep:' . \count($held) . '}}';
            $held[$placeholder] = $held === [] ? $text : strtr($text, $held);

            return $placeholder;
        };

        foreach ($strings as $key => $string) {
            if (!\is_string($string) || stripos($string, '<') === false) {
                continue;
            }

            $string = preg_replace_callback(
                self::UNTRANSLATED,
                static fn (array $m): string => trim($m[3]) === '' ? $m[0] : $m[1] . $hold($m[3]) . $m[4],
                $string
            ) ?? $string;

            // A code sample longer than a part is cut at a line break, so a part can start inside
            // one or end inside one, and the element is then not whole in it. On guide.joomla.org
            // the last part of an article on templateDetails.xml was nothing but the end of an XML
            // sample: sent as text, it came back as it was, which counts as refused, and the item
            // failed in Polish on every attempt.
            $string = preg_replace_callback(
                self::UNTRANSLATED_START,
                static fn (array $m): string => trim($m[1]) === '' ? $m[0] : $hold($m[1]) . $m[2],
                $string
            ) ?? $string;

            $strings[$key] = preg_replace_callback(
                self::UNTRANSLATED_END,
                static fn (array $m): string => trim($m[3]) === '' ? $m[0] : $m[1] . $hold($m[3]),
                $string
            ) ?? $string;
        }

        return [$strings, $held];
    }

    /**
     * Put the held-back text in place of its placeholders.
     *
     * An answer has to come back with exactly the placeholders its string was sent with, each
     * once. One that lost a placeholder, doubled one or took another string's is left out: the
     * callers treat a missing answer as one still to be asked for, which is better than a
     * translation with a hole where the code was.
     *
     * @param   array                  $sent          The strings as they were sent, with their placeholders.
     * @param   array                  $translations  What the provider answered, keyed the same.
     * @param   array<string, string>  $held          The text held back, by placeholder.
     *
     * @return  array  The answers with their held-back text back in place.
     *
     * @since   1.6.0
     */
    public static function restoreUntranslated(array $sent, array $translations, array $held): array
    {
        if ($held === []) {
            return $translations;
        }

        $placeholders = static function (string $text): array {
            preg_match_all(self::PLACEHOLDER, $text, $found);
            sort($found[0]);

            return $found[0];
        };

        $restored = [];

        foreach ($translations as $key => $translation) {
            $translation = (string) $translation;

            if ($placeholders($translation) !== $placeholders((string) ($sent[$key] ?? ''))) {
                continue;
            }

            $restored[$key] = strtr($translation, $held);
        }

        return $restored;
    }
}
