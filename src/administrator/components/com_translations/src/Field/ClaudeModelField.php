<?php

/**
 * @package     Joomla.Administrator
 * @subpackage  com_translations
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Component\Translations\Administrator\Field;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Field\GroupedlistField;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\Component\Translations\Administrator\Claude\AnthropicModelsApi;
use Joomla\Component\Translations\Administrator\Claude\CachedModelStore;
use Joomla\Component\Translations\Administrator\Claude\ClaudeModel;
use Joomla\Component\Translations\Administrator\Claude\ClaudeModelCatalogue;
use Joomla\Component\Translations\Administrator\Claude\ClaudeModelList;
use Joomla\Http\HttpFactory;

/**
 * Chooses a Claude model: the latest of a line, whichever that is, or one fixed version.
 *
 * The choices come from Anthropic, using the API key in the same form. The line named in the
 * field's "recommend" attribute is marked as recommended. Below the list it says when the chosen
 * version has a successor or is about to be retired.
 *
 * @since  4.1.0
 */
class ClaudeModelField extends GroupedlistField
{
    /**
     * The form field type.
     *
     * @var    string
     * @since  4.1.0
     */
    protected $type = 'ClaudeModel';

    /**
     * The models to choose from, once they have been asked for.
     *
     * @var    ClaudeModelList|null
     * @since  4.1.0
     */
    private ?ClaudeModelList $models = null;

    /**
     * Whether the models could not be fetched, so that the list may be out of date.
     *
     * @var    boolean
     * @since  4.1.0
     */
    private bool $failed = false;

    /**
     * The models to choose from: the latest of each line, then every version.
     *
     * @return  array[]
     *
     * @since   4.1.0
     */
    protected function getGroups()
    {
        $models    = $this->models();
        $value     = (string) $this->value;
        $chosen    = $models->find($value);
        $recommend = (string) $this->element['recommend'];
        $latest    = [];
        $fixed     = [];

        foreach ($models->lines() as $line) {
            $text = Text::sprintf('COM_TRANSLATIONS_CLAUDE_MODEL_LATEST_OF', ucfirst($line), $models->latest($line)->name);

            if ($line === $recommend) {
                $text = Text::sprintf('COM_TRANSLATIONS_CLAUDE_MODEL_RECOMMENDED', $text);
            }

            $latest[ClaudeModelList::LATEST . $line] = $text;
        }

        foreach ($models->all() as $model) {
            // A model stored under its id without a date stays chosen under that id.
            $fixed[$model === $chosen ? $value : $model->id] = $model->deprecated
                ? Text::sprintf('COM_TRANSLATIONS_CLAUDE_MODEL_DEPRECATED', $model->name)
                : $model->name;
        }

        // What the site is set to is always there, so that saving the form does not change it.
        if ($value !== '' && !isset($latest[$value]) && !isset($fixed[$value])) {
            $fixed[$value] = $value;
        }

        return [
            Text::_('COM_TRANSLATIONS_CLAUDE_MODEL_GROUP_LATEST') => self::options($latest),
            Text::_('COM_TRANSLATIONS_CLAUDE_MODEL_GROUP_FIXED')  => self::options($fixed),
        ];
    }

    /**
     * The list, with what there is to know about the choice below it.
     *
     * @return  string  The field input markup.
     *
     * @since   4.1.0
     */
    protected function getInput()
    {
        Factory::getApplication()->getLanguage()->load('com_translations', JPATH_ADMINISTRATOR);

        $html = parent::getInput();

        foreach ($this->notes() as [$class, $text]) {
            $html .= '<div class="' . $class . '">' . self::escape($text) . '</div>';
        }

        return $html;
    }

    /**
     * What there is to know about the list and the chosen model.
     *
     * @return  array<array{0: string, 1: string}>  The CSS class and the text of each note.
     *
     * @since   4.1.0
     */
    private function notes(): array
    {
        $plain   = 'form-text';
        $warning = 'alert alert-warning mt-2 mb-0';
        $value   = (string) $this->value;
        $models  = $this->models();
        $notes   = [];

        if ($this->apiKey() === '') {
            $notes[] = [$plain, Text::_('COM_TRANSLATIONS_CLAUDE_MODEL_NOTE_NO_KEY')];
        } elseif ($this->failed) {
            $notes[] = [$warning, Text::_('COM_TRANSLATIONS_CLAUDE_MODEL_NOTE_NOT_FETCHED')];
        }

        if ($value === '' || str_starts_with($value, ClaudeModelList::LATEST)) {
            return $notes;
        }

        $chosen = $models->find($value);

        if (!$chosen instanceof ClaudeModel) {
            // Only a list that was really fetched can say that a model is gone.
            if ($this->apiKey() !== '' && !$this->failed) {
                $notes[] = [$warning, Text::sprintf('COM_TRANSLATIONS_CLAUDE_MODEL_NOTE_UNLISTED', $value)];
            }

            return $notes;
        }

        if ($chosen->deprecated) {
            $notes[] = $chosen->retiresAt === null
                ? [$warning, Text::sprintf('COM_TRANSLATIONS_CLAUDE_MODEL_NOTE_DEPRECATED', $chosen->name)]
                : [
                    $warning,
                    Text::sprintf(
                        'COM_TRANSLATIONS_CLAUDE_MODEL_NOTE_RETIRES',
                        $chosen->name,
                        HTMLHelper::_('date', $chosen->retiresAt, Text::_('DATE_FORMAT_LC3'), 'UTC')
                    ),
                ];
        }

        $latest = $chosen->line === null ? null : $models->latest($chosen->line);

        if ($latest !== null && $latest->released > $chosen->released) {
            $notes[] = [
                $plain,
                Text::sprintf('COM_TRANSLATIONS_CLAUDE_MODEL_NOTE_NEWER', $latest->name, $chosen->name, ucfirst((string) $chosen->line)),
            ];
        }

        return $notes;
    }

    /**
     * The models to choose from.
     *
     * @return  ClaudeModelList
     *
     * @since   4.1.0
     */
    private function models(): ClaudeModelList
    {
        if ($this->models === null) {
            $catalogue = new ClaudeModelCatalogue(
                new AnthropicModelsApi((new HttpFactory())->getHttp()),
                new CachedModelStore(Factory::getContainer()->get(CacheControllerFactoryInterface::class))
            );

            $this->models = $catalogue->models($this->apiKey());
            $this->failed = $catalogue->failed();
        }

        return $this->models;
    }

    /**
     * The API key in the same form as this field.
     *
     * @return  string
     *
     * @since   4.1.0
     */
    private function apiKey(): string
    {
        return trim((string) $this->form->getValue('api_key', $this->group, ''));
    }

    /**
     * Make list options of values and texts.
     *
     * @param   array<string, string>  $texts  The text for each value.
     *
     * @return  object[]
     *
     * @since   4.1.0
     */
    private static function options(array $texts): array
    {
        $options = [];

        // The layout prints both as they are, and part of them comes from outside the site.
        foreach ($texts as $value => $text) {
            $options[] = HTMLHelper::_('select.option', self::escape((string) $value), self::escape($text));
        }

        return $options;
    }

    /**
     * Escape a text for the page.
     *
     * @param   string  $text  The text.
     *
     * @return  string
     *
     * @since   4.1.0
     */
    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}
