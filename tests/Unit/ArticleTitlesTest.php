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

use Joomla\Component\Translations\Administrator\Title\ArticleTitles;
use PHPUnit\Framework\TestCase;

final class ArticleTitlesTest extends TestCase
{
    public function testAnUntranslatedTitleIsReplacedByThatOfTheMenuItem(): void
    {
        $this->assertSame(
            'Φιλοξενία DDEV',
            ArticleTitles::better('DDEV Hosting', 'DDEV Hosting', [['DDEV Hosting', 'Φιλοξενία DDEV']])
        );
    }

    public function testAMenuItemWithAnotherSourceTitleIsNotFollowed(): void
    {
        $title = 'Windows Environment Setup using XAMPP';

        $this->assertNull(ArticleTitles::better($title, $title, [['XAMPP', 'Εγκατάσταση XAMPP']]));
        $this->assertNull(ArticleTitles::better($title, $title, [['Windows Environment Setup', 'Windows einrichten']]));
        $this->assertNull(ArticleTitles::better('DDEV Hosting', 'DDEV Hosting', [['DDEV hosting', 'DDEV-hosting']]));
    }

    public function testATranslatedTitleStays(): void
    {
        $this->assertNull(ArticleTitles::better('DDEV Hosting', 'Hosting met DDEV', [['DDEV Hosting', 'DDEV-hosting']]));
    }

    public function testAnUntranslatedOrMissingMenuItemGivesNothing(): void
    {
        $this->assertNull(ArticleTitles::better('FatalError', 'FatalError', [['FatalError', 'FatalError']]));
        $this->assertNull(ArticleTitles::better('FatalError', 'FatalError', []));
    }
}
