<?php

/**
 * @package     Joomla.Administrator
 * @subpackage  com_translations
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Component\Translations\Administrator\Exception;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * A translation provider's answer was cut off: the translation did not fit in what one answer may hold.
 *
 * Sending the same request again gets the same answer, so a provider throws this rather than a
 * plain RuntimeException, and the item is cut into smaller parts for its next attempt.
 *
 * @since  4.0.2
 */
class AnswerTooLongException extends \RuntimeException
{
}
