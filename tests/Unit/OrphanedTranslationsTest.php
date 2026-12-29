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

use Joomla\Component\Translations\Administrator\Association\OrphanedTranslations;
use PHPUnit\Framework\TestCase;

final class OrphanedTranslationsTest extends TestCase
{
    public function testSortsOrphansLostAndUnassociatedArticles(): void
    {
        $article = static fn (int $id, string $language, string $title, ?string $key): object
            => (object) ['id' => $id, 'language' => $language, 'title' => $title, 'key' => $key];

        $sorted = OrphanedTranslations::sort(
            [
                $article(1, 'nl-NL', 'Weg', 'gone'),
                $article(2, 'de-DE', 'Fort', 'gone'),
                $article(3, 'nl-NL', 'Er nog', 'lost'),
                $article(4, 'de-DE', 'Noch da', 'lost'),
                $article(5, 'nl-NL', 'Alleen', null),
                $article(6, 'nl-NL', 'Los', null),
                // The same title in another language is another article.
                $article(7, 'fr-FR', 'Er nog', 'gone'),
            ],
            [
                ['language' => 'nl-NL', 'draftTitle' => 'Er nog'],
                ['language' => 'nl-NL', 'draftTitle' => 'Los'],
            ]
        );

        $this->assertSame([1, 2, 7], array_column($sorted[OrphanedTranslations::ORPHAN], 'id'));
        $this->assertSame([3, 4, 6], array_column($sorted[OrphanedTranslations::LOST], 'id'));
        $this->assertSame([5], array_column($sorted[OrphanedTranslations::ALONE], 'id'));
    }

    public function testNothingFoundGivesEmptyLists(): void
    {
        $this->assertSame(
            [OrphanedTranslations::ORPHAN => [], OrphanedTranslations::LOST => [], OrphanedTranslations::ALONE => []],
            OrphanedTranslations::sort([], [])
        );
    }
}
