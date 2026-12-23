<?php

/**
 * @package     Joomla.Administrator
 * @subpackage  com_translations
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Component\Translations\Administrator\Claude;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Where the fetched list of Claude models is kept between requests.
 *
 * @since  4.1.0
 */
interface ClaudeModelStore
{
    /**
     * Read what was kept.
     *
     * @param   string  $id  What it was kept under.
     *
     * @return  array{next: int, body: string, failed: bool}|null  Null when nothing was kept.
     *
     * @since   4.1.0
     */
    public function read(string $id): ?array;

    /**
     * Keep a fetched list.
     *
     * @param   string                                        $id    What to keep it under.
     * @param   array{next: int, body: string, failed: bool}  $data  When to fetch again, the last good
     *                                                               reply, and whether the last fetch failed.
     *
     * @return  void
     *
     * @since   4.1.0
     */
    public function write(string $id, array $data): void;
}
