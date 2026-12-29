<?php

/**
 * @package     Joomla.Tests
 * @subpackage  com_translations
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

declare(strict_types=1);

namespace Joomla\Component\Translations\Tests\Unit;

use Joomla\Component\Translations\Administrator\Helper\StringTranslator;
use PHPUnit\Framework\TestCase;

/**
 * What a provider answers is only kept where it can belong to the string it answers.
 *
 * A provider is asked for several strings at once and answers them keyed, and nothing downstream
 * questions which answer belongs to which key. On guide.joomla.org a request carrying an article's
 * title beside the first fragment of its body came back with the two the wrong way round: the
 * draft took a body for its title, and Joomla was asked to build a URL alias out of it.
 *
 * @since  1.4.4
 */
final class StringTranslatorTest extends TestCase
{
    /**
     * A body answered under a title's key is refused.
     *
     * @return  void
     *
     * @since   1.4.4
     */
    public function testABodyAnsweredAsATitleIsRefused(): void
    {
        $strings = [
            'title'       => 'Image margin problem',
            'introtext#1' => str_repeat('<p>A paragraph of the body text.</p>', 40),
        ];

        $answered = self::keep($strings, [
            'title'       => str_repeat('<p>Um paragrafo do texto do corpo.</p>', 40),
            'introtext#1' => 'Problema de margem na imagem',
        ]);

        $this->assertSame([], $answered, 'neither half of a swap is kept');
    }

    /**
     * An ordinary translation is kept, however much the language stretches it.
     *
     * @return  void
     *
     * @since   1.4.4
     */
    public function testAnOrdinaryTranslationIsKept(): void
    {
        $strings = [
            'title'    => 'Image margin problem',
            'metadesc' => 'How to set the border colour of an image in an article.',
            'note'     => '',
        ];

        $translated = [
            // German compounds and Portuguese articles make a short string longer; neither is a swap.
            'title'    => 'Problema da margem da imagem no editor de artigos',
            'metadesc' => 'Wie die Rahmenfarbe eines Bildes in einem Artikel festgelegt wird.',
            'note'     => '',
        ];

        $this->assertSame($translated, self::keep($strings, $translated));
    }

    /**
     * A long text whose translation is a normal size is kept.
     *
     * @return  void
     *
     * @since   1.4.4
     */
    public function testALongTextTranslatedToALongTextIsKept(): void
    {
        $source = str_repeat('<p>A paragraph of the body text.</p>', 40);
        $answer = str_repeat('<p>Um paragrafo do texto do corpo, mais longo.</p>', 40);

        $this->assertSame(['introtext#1' => $answer], self::keep(['introtext#1' => $source], ['introtext#1' => $answer]));
    }

    /**
     * Short strings are never judged by length, where translation stretches most.
     *
     * @return  void
     *
     * @since   1.4.4
     */
    public function testShortStringsAreNotJudgedByLength(): void
    {
        $translated = ['title' => str_repeat('a', StringTranslator::SHORT_ENOUGH)];

        $this->assertSame($translated, self::keep(['title' => 'OK'], $translated));
    }

    /**
     * An answer under a key that was never sent is judged against nothing and goes.
     *
     * @return  void
     *
     * @since   1.4.4
     */
    public function testAnAnswerToAKeyThatWasNeverSentIsRefused(): void
    {
        $kept = self::keep(['title' => 'Image margin problem'], ['fulltext' => str_repeat('b', 900)]);

        $this->assertSame([], $kept);
    }

    /**
     * A part held from an earlier run is checked like a fresh answer.
     *
     * This is where it matters most. A fresh answer that cannot belong is asked for again, while
     * a stored one is reused without a request, so an item answered wrong once went on failing
     * the same way every time it was tried - which is what item 375 on guide.joomla.org did.
     *
     * @return  void
     *
     * @since   1.4.5
     */
    public function testAStoredPartIsCheckedLikeAFreshAnswer(): void
    {
        $sources = [
            'title'       => 'Image test',
            'introtext#1' => str_repeat('<p>A paragraph of the body text.</p>', 40),
            'introtext#2' => str_repeat('<p>Another paragraph of the body.</p>', 40),
        ];

        $stored = [
            'title'       => str_repeat('<p>Um paragrafo do texto do corpo.</p>', 40),
            'introtext#1' => 'Prueba de imagen',
            'introtext#2' => str_repeat('<p>Outro paragrafo do corpo.</p>', 40),
        ];

        $this->assertSame(
            ['introtext#2' => $stored['introtext#2']],
            self::keep($sources, $stored),
            'the swapped pair goes, the part that belongs stays'
        );
    }

    /**
     * The text in code elements is not sent, and comes back as it was.
     *
     * @return  void
     *
     * @since   1.6.0
     */
    public function testCodeIsNotSentAndComesBackAsItWas(): void
    {
        $strings = [
            'title'       => 'Mail Templates Tags',
            'introtext#1' => '<tr><th scope="row"><code>NAME</code></th><td>X</td></tr>'
                . '<p>Use <kbd>Ctrl</kbd> and the <code class="x">{MESSAGES}</code> tag, not <code> </code>.</p>',
        ];

        [$sent, $held] = StringTranslator::holdUntranslated($strings);

        $this->assertSame('Mail Templates Tags', $sent['title']);
        $this->assertStringNotContainsString('NAME', $sent['introtext#1']);
        $this->assertStringNotContainsString('MESSAGES', $sent['introtext#1']);
        $this->assertStringContainsString('<code class="x">{{keep:2}}</code>', $sent['introtext#1']);
        $this->assertStringContainsString('<code> </code>', $sent['introtext#1'], 'an empty element is left alone');
        $this->assertSame(['{{keep:0}}' => 'NAME', '{{keep:1}}' => 'Ctrl', '{{keep:2}}' => '{MESSAGES}'], $held);

        // A provider may move the elements around in a sentence.
        $answer = [
            'title'       => 'Schlagwörter der E-Mail-Vorlagen',
            'introtext#1' => '<tr><th scope="row"><code>{{keep:0}}</code></th><td>X</td></tr>'
                . '<p>Verwenden Sie das Tag <code class="x">{{keep:2}}</code> mit <kbd>{{keep:1}}</kbd>,'
                . ' nicht <code> </code>.</p>',
        ];

        $this->assertSame([
            'title'       => 'Schlagwörter der E-Mail-Vorlagen',
            'introtext#1' => '<tr><th scope="row"><code>NAME</code></th><td>X</td></tr>'
                . '<p>Verwenden Sie das Tag <code class="x">{MESSAGES}</code> mit <kbd>Ctrl</kbd>,'
                . ' nicht <code> </code>.</p>',
        ], StringTranslator::restoreUntranslated($sent, $answer, $held));
    }

    /**
     * An answer that lost or doubled a placeholder is left out, to be asked for again.
     *
     * @return  void
     *
     * @since   1.6.0
     */
    public function testAnAnswerWithoutItsPlaceholdersIsLeftOut(): void
    {
        $strings = [
            'introtext#1' => '<p>The <code>NAME</code> and <code>DATE</code> tags.</p>',
            'introtext#2' => '<p>The <code>EMAIL</code> tag.</p>',
            'introtext#3' => '<p>No code here.</p>',
        ];

        [$sent, $held] = StringTranslator::holdUntranslated($strings);

        $answer = [
            'introtext#1' => '<p>Les balises <code>NOM</code> et <code>{{keep:1}}</code>.</p>',
            'introtext#2' => '<p>La balise <code>{{keep:2}}</code> et <code>{{keep:2}}</code>.</p>',
            'introtext#3' => '<p>Pas de code ici.</p>',
        ];

        $this->assertSame(
            ['introtext#3' => '<p>Pas de code ici.</p>'],
            StringTranslator::restoreUntranslated($sent, $answer, $held)
        );
    }

    /**
     * A part that starts or ends inside a code sample holds that piece of code back too, so a part
     * that is nothing but the end of a sample can come back as it was.
     *
     * @return  void
     *
     * @since   4.0.4
     */
    public function testCodeCutOffAtEitherEndOfAPartIsHeldBack(): void
    {
        $strings = [
            'introtext#6' => '<p>The <code>config</code> section:</p>' . "\n"
                . '<pre><code class="language-xml">&lt;config&gt;' . "\n" . '    &lt;fields name="params"&gt;' . "\n",
            'introtext#7' => '                type="radio"' . "\n" . '                label="TPL_CASSIOPEIA_FLUID_LABEL"' . "\n"
                . '            &lt;/fieldset&gt;' . "\n" . '&lt;/extension&gt;' . "\n" . '</code></pre>',
            'introtext#8' => '<pre>Run <code>php cli/joomla.php</code> first,' . "\n" . 'then',
        ];

        [$sent, $held] = StringTranslator::holdUntranslated($strings);

        $this->assertSame('<p>The <code>{{keep:0}}</code> section:</p>' . "\n" . '<pre>{{keep:1}}', $sent['introtext#6']);
        $this->assertSame('{{keep:2}}</code></pre>', $sent['introtext#7']);
        $this->assertSame('<pre>{{keep:4}}', $sent['introtext#8'], 'a whole element inside a cut-off one goes with it');
        $this->assertSame('Run <code>php cli/joomla.php</code> first,' . "\n" . 'then', $held['{{keep:4}}']);

        $this->assertSame(
            ['introtext#7' => $sent['introtext#7']],
            StringTranslator::translatedAtAll($sent, ['introtext#7' => $sent['introtext#7']], 'en-GB', 'pl-PL'),
            'code alone that comes back as it was is a translation'
        );

        $answer = [
            'introtext#6' => '<p>Sekcja <code>{{keep:0}}</code>:</p>' . "\n" . '<pre>{{keep:1}}',
            'introtext#7' => $sent['introtext#7'],
            'introtext#8' => $sent['introtext#8'],
        ];
        $restored = StringTranslator::restoreUntranslated($sent, $answer, $held);

        $this->assertSame(
            '<p>Sekcja <code>config</code>:</p>' . "\n"
                . '<pre><code class="language-xml">&lt;config&gt;' . "\n" . '    &lt;fields name="params"&gt;' . "\n",
            $restored['introtext#6']
        );
        $this->assertSame($strings['introtext#7'], $restored['introtext#7']);
        $this->assertSame($strings['introtext#8'], $restored['introtext#8']);
    }

    /**
     * A sentence sent back as it was is no translation; a name, or a text between two variants of
     * one language, can be.
     *
     * @return  void
     *
     * @since   3.0.0
     */
    public function testASourceTextSentBackIsNoTranslation(): void
    {
        $strings = [
            'title'     => 'Joomla Extensions Directory',
            'introtext' => '<p>Privacy workflow lets a site owner handle the requests of its users.</p>',
            'fulltext'  => '<p>Run <code>{{keep:0}}</code> and then <code>{{keep:1}}</code>, then <code>{{keep:2}}</code>.</p>',
        ];
        $answer = $strings;

        $this->assertSame(
            ['title' => $strings['title'], 'fulltext' => $strings['fulltext']],
            StringTranslator::translatedAtAll($strings, $answer, 'en-GB', 'pt-PT'),
            'only the sentence of eight words or more is refused; code is not counted'
        );
        $this->assertSame($answer, StringTranslator::translatedAtAll($strings, $answer, 'en-GB', 'en-US'));

        $answer['introtext'] = '<p>O fluxo de privacidade permite ao dono do site tratar os pedidos.</p>';
        $this->assertSame($answer, StringTranslator::translatedAtAll($strings, $answer, 'en-GB', 'pt-PT'));
    }

    /**
     * A pasted image's data is held back, leaving a placeholder, and the text around it stays. On
     * guide.joomla.org five such images were 96% of an article.
     *
     * @return  void
     *
     * @since   4.0.3
     */
    public function testImageDataIsHeldBack(): void
    {
        $png     = 'data:image/png;base64,' . str_repeat('iVBORw0KGgoAAAANSUhEUg+/', 400) . '==';
        $jpeg    = "data:image/jpeg;base64,/9j/4AAQ\r\nSkZJRgABAQ==";
        $strings = [
            'title'     => 'Using Module Inheritance',
            'introtext' => '<p>Before <img src="' . $png . '" alt="Menu"> and <img src=\'' . $jpeg . '\'> after.</p>',
            'fulltext'  => '<p>A link to data: only words, no data here.</p>',
        ];

        [$sent, $held] = StringTranslator::holdImageData($strings);

        $this->assertSame('<p>Before <img src="{{image:0}}" alt="Menu"> and <img src=\'{{image:1}}\'> after.</p>', $sent['introtext']);
        $this->assertSame(['{{image:0}}' => $png, '{{image:1}}' => $jpeg], $held);
        $this->assertSame($strings['title'], $sent['title']);
        $this->assertSame($strings['fulltext'], $sent['fulltext'], 'the word "data:" alone is no data');
    }

    /**
     * The data goes back in place of each placeholder, in whatever string the translation has it.
     *
     * @return  void
     *
     * @since   4.0.3
     */
    public function testImageDataGoesBack(): void
    {
        $held       = ['{{image:0}}' => 'data:image/png;base64,AAAA', '{{image:1}}' => 'data:image/gif;base64,BBBB'];
        $translated = [
            'title'     => 'Dziedziczenie modułów',
            'introtext' => '<p>Przed <img src="{{image:0}}" alt="Menu"> i <img src="{{image:1}}"> po.</p>',
        ];

        $this->assertSame(
            ['title' => 'Dziedziczenie modułów', 'introtext' => '<p>Przed <img src="data:image/png;base64,AAAA" alt="Menu"> i <img src="data:image/gif;base64,BBBB"> po.</p>'],
            StringTranslator::restoreImageData($translated, $held)
        );
        $this->assertSame($translated, StringTranslator::restoreImageData($translated, []), 'nothing held, nothing changed');
    }

    /**
     * A translation that lost an image's placeholder, or has one twice, is refused as a whole:
     * an image would be lost or repeated.
     *
     * @return  void
     *
     * @since   4.0.3
     */
    public function testATranslationThatLostAnImageIsRefused(): void
    {
        $held = ['{{image:0}}' => 'data:image/png;base64,AAAA', '{{image:1}}' => 'data:image/png;base64,BBBB'];

        $this->assertNull(StringTranslator::restoreImageData(['introtext' => '<img src="{{image:0}}">'], $held));
        $this->assertNull(StringTranslator::restoreImageData(['introtext' => '<img src="{{image:0}}"><img src="{{image:0}}"><img src="{{image:1}}">'], $held));
    }

    /**
     * The headings left in the source language are asked for on their own, and go into their places.
     * On guide.joomla.org the steps of the DDEV article stayed English in ten of twelve languages.
     *
     * @return  void
     *
     * @since   4.1.1
     */
    public function testHeadingsLeftInTheSourceLanguageAreAskedForAgain(): void
    {
        $strings = [
            'articletext#2' => '<h3 id="a">2. Confirm docker is installed</h3><p>Text.</p><h3>Add-ons</h3>'
                . "<h3>Run <code>{{keep:0}}</code>\nfirst</h3><p>More.</p><h2>5. Make a directory</h2>",
            'articletext#3' => '<h2>2. Confirm docker is installed</h2>',
        ];
        $answer = [
            'articletext#2' => '<h3 id="a">2. Confirm docker is installed</h3><p>Größerer Text.</p><h3>Add-ons</h3>'
                . '<h3>Run <code>{{keep:0}}</code> first</h3><p>Mehr.</p><h2>5. Verzeichnis anlegen</h2>',
            'articletext#3' => '<h2>2. Confirm docker is installed</h2>',
        ];
        $asked = [];

        $result = StringTranslator::translateHeadingsLeft($strings, $answer, static function (array $headings) use (&$asked): array {
            $asked[] = $headings;

            return ['heading 1' => '2. Prüfen, ob Docker installiert ist', 'heading 2' => 'Zuerst <code>{{keep:0}}</code> ausführen'];
        });

        $this->assertSame(
            [['heading 1' => '2. Confirm docker is installed', 'heading 2' => "Run <code>{{keep:0}}</code>\nfirst"]],
            $asked,
            'one request, each heading once, without the translated one and the single word'
        );
        $this->assertSame(
            [
                'articletext#2' => '<h3 id="a">2. Prüfen, ob Docker installiert ist</h3><p>Größerer Text.</p><h3>Add-ons</h3>'
                    . '<h3>Zuerst <code>{{keep:0}}</code> ausführen</h3><p>Mehr.</p><h2>5. Verzeichnis anlegen</h2>',
                'articletext#3' => '<h2>2. Prüfen, ob Docker installiert ist</h2>',
            ],
            $result
        );
    }

    /**
     * Nothing is asked when every heading is translated, or when the headings cannot be paired.
     *
     * @return  void
     *
     * @since   4.1.1
     */
    public function testNoRequestIsMadeWithoutAHeadingToAskFor(): void
    {
        $ask     = fn (array $headings): array => $this->fail('no request is needed');
        $strings = ['title' => 'Local Setup', 'introtext' => '<h2>Install Joomla</h2><p>Text.</p><h2>DDevUI</h2>'];

        foreach (['<h2>Joomla installieren</h2><p>Text.</p><h2>DDevUI</h2>', '<h2>Install Joomla</h2><p>Text.</p>'] as $text) {
            $answer = ['title' => 'Local Setup', 'introtext' => $text];

            $this->assertSame($answer, StringTranslator::translateHeadingsLeft($strings, $answer, $ask));
        }
    }

    /**
     * A name that comes back the same again stays, and an answer that cannot be used or a request
     * that fails leaves the translation as it was.
     *
     * @return  void
     *
     * @since   4.1.1
     */
    public function testAHeadingThatCannotBeTranslatedIsKept(): void
    {
        $strings = ['introtext' => '<h2>Joomla <em>Extensions</em> Directory</h2><p>Text.</p>'];
        $answer  = ['introtext' => '<h2>Joomla <em>Extensions</em> Directory</h2><p>Tekst.</p>'];

        $replies = [
            'the same again' => ['heading 1' => 'Joomla <em>Extensions</em> Directory'],
            'missing'        => [],
            'empty'          => ['heading 1' => ' '],
            'a tag lost'     => ['heading 1' => 'Joomla-extensiegids'],
            'a tag added'    => ['heading 1' => '<h2>Joomla <em>extensie</em>gids</h2>'],
        ];

        foreach ($replies as $case => $reply) {
            $this->assertSame($answer, StringTranslator::translateHeadingsLeft($strings, $answer, static fn (): array => $reply), $case);
        }

        $fails = static fn (): array => throw new \RuntimeException('Claude API error (HTTP 529): Overloaded');

        $this->assertSame($answer, StringTranslator::translateHeadingsLeft($strings, $answer, $fails));
    }

    /**
     * Run the provider's answer through the check.
     *
     * @param   array  $strings       The source strings.
     * @param   array  $translations  What the provider answered.
     *
     * @return  array  What is kept.
     *
     * @since   1.4.4
     */
    private static function keep(array $strings, array $translations): array
    {
        return StringTranslator::ofTheirSources($strings, $translations);
    }
}
