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
 * One Claude model, as far as the Claude plugins need to know it.
 *
 * @since  4.1.0
 */
final class ClaudeModel
{
    /**
     * Constructor.
     *
     * @param   string       $id          The model id a request names.
     * @param   string       $name        The name to show.
     * @param   string|null  $line        The line it belongs to, such as "sonnet"; null for none.
     * @param   integer      $released    When it was released, as a Unix timestamp.
     * @param   boolean      $deprecated  Whether it is on its way to retirement.
     * @param   string|null  $retiresAt   The date it is planned to retire, null when none is set.
     * @param   string[]     $efforts     The effort levels it takes, empty when it takes none.
     *
     * @since   4.1.0
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly ?string $line,
        public readonly int $released,
        public readonly bool $deprecated = false,
        public readonly ?string $retiresAt = null,
        public readonly array $efforts = ['low', 'medium', 'high']
    ) {
    }

    /**
     * A model the site is set to that is not in the list, such as one that has been retired.
     *
     * It is still asked for as it was set, so that the API can say what is wrong with it.
     *
     * @param   string  $id  The model id.
     *
     * @return  self
     *
     * @since   4.1.0
     */
    public static function unlisted(string $id): self
    {
        return new self($id, $id, null, 0);
    }

    /**
     * Whether a request to this model may ask for an effort level.
     *
     * @param   string  $effort  The effort level.
     *
     * @return  boolean
     *
     * @since   4.1.0
     */
    public function takesEffort(string $effort): bool
    {
        return \in_array($effort, $this->efforts, true);
    }
}
