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
 * Where the list of Claude models comes from.
 *
 * @since  4.1.0
 */
interface ClaudeModelSource
{
    /**
     * Fetch the list of models an API key can use.
     *
     * @param   string  $apiKey  The Anthropic API key.
     *
     * @return  string  The body of the Models API's reply.
     *
     * @throws  \RuntimeException  When the list cannot be fetched.
     *
     * @since   4.1.0
     */
    public function fetch(string $apiKey): string;
}
