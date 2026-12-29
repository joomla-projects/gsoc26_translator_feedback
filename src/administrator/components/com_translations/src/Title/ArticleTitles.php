<?php

/**
 * @package     Joomla.Administrator
 * @subpackage  com_translations
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Component\Translations\Administrator\Title;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Extension\ComponentInterface;
use Joomla\CMS\MVC\Factory\MVCFactoryServiceInterface;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\Component\Translations\Administrator\Helper\ContentTypesHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

/**
 * Gives a translated article whose title was left in the source language the title of its menu item.
 *
 * An article and the menu item that opens it are translated one after the other. When the title of
 * the first came back untranslated, the second gets a translation of its own, and the first kept its
 * source title: on guide.joomla.org "DDEV Hosting" above an article under the menu item "Φιλοξενία
 * DDEV". A menu item may well have another title than its article, mostly a shorter one, so its
 * translation is taken over only when the two have the same title in the source language.
 *
 * An article whose translation a translator approved keeps its title: it was left like that on purpose.
 *
 * @since  4.3.0
 */
final class ArticleTitles
{
    /**
     * The content type whose titles are looked at.
     *
     * @var    string
     * @since  4.3.0
     */
    public const CONTENT_TYPE = 'com_content.article';

    /**
     * Constructor.
     *
     * @param   DatabaseInterface                                              $database    The site's database.
     * @param   \Closure(int, string, string): array<array{0: string, 1: string}>  $menuTitles  Given an article's id, its
     *          language and a target language: the source title and the translated title of each menu item that opens it.
     *
     * @since   4.3.0
     */
    public function __construct(private readonly DatabaseInterface $database, private readonly \Closure $menuTitles)
    {
    }

    /**
     * The title a translated article should take over, or null when it keeps the one it has.
     *
     * @param   string                              $source       The article's title in the source language.
     * @param   string                              $translation  The title of the translated article.
     * @param   array<array{0: string, 1: string}>  $menuTitles   Per menu item its source title and its translated title.
     *
     * @return  string|null
     *
     * @since   4.3.0
     */
    public static function better(string $source, string $translation, array $menuTitles): ?string
    {
        if (trim($translation) !== trim($source)) {
            return null;
        }

        // Only a menu item with the same source title, and with a translated one, gives a title here.
        return RelatedTitles::known($source, $menuTitles)['title'];
    }

    /**
     * Find the translated articles that should take over the title of their menu item.
     *
     * @param   string       $sourceLanguage  The language the originals are written in.
     * @param   string[]     $leaveOut        Source titles to leave as they are, such as names.
     * @param   integer      $sourceId        Only the translations of this article; 0 for all.
     * @param   string       $language        Only the translations into this language; empty for all.
     *
     * @return  array<int, array{id: int, catid: int, language: string, title: string, newTitle: string, stateId: int}>
     *
     * @since   4.3.0
     */
    public function find(string $sourceLanguage, array $leaveOut = [], int $sourceId = 0, string $language = ''): array
    {
        $leaveOut = array_map(static fn (string $title): string => mb_strtolower(trim($title)), $leaveOut);
        $found    = [];

        foreach ($this->withSourceTitle($sourceLanguage, $sourceId, $language) as $row) {
            $title = (string) $row->title;

            if (\in_array(mb_strtolower(trim($title)), $leaveOut, true)) {
                continue;
            }

            $newTitle = self::better(
                (string) $row->source_title,
                $title,
                ($this->menuTitles)((int) $row->source_id, $sourceLanguage, (string) $row->language)
            );

            if ($newTitle !== null) {
                $found[] = [
                    'id'       => (int) $row->id,
                    'catid'    => (int) $row->catid,
                    'language' => (string) $row->language,
                    'title'    => $title,
                    'newTitle' => $newTitle,
                    'stateId'  => (int) $row->state_id,
                ];
            }
        }

        return $found;
    }

    /**
     * Give an article its new title, through com_content, so that it gets a version and its events run.
     *
     * Its alias stays: it may be part of an address in use. The machine's own draft gets the title too,
     * so it is not taken for a translator's correction.
     *
     * @param   array{id: int, catid: int, language: string, title: string, newTitle: string, stateId: int}  $article  As found by find().
     * @param   CMSApplicationInterface                                                                      $application  Used to boot com_content.
     *
     * @return  boolean  False when somebody has the article open, or com_content refuses to save it.
     *
     * @since   4.3.0
     */
    public function take(array $article, CMSApplicationInterface $application): bool
    {
        if ($this->isOpen($article['id'])) {
            return false;
        }

        /** @var ComponentInterface&MVCFactoryServiceInterface $component */
        $component = $application->bootComponent('com_content');

        /** @var AdminModel $model */
        $model = $component->getMVCFactory()->createModel('Article', 'Administrator', ['ignore_request' => true]);
        $saved = $model->save([
            'id'           => $article['id'],
            'catid'        => $article['catid'],
            'title'        => $article['newTitle'],
            'version_note' => 'Title of the menu item',
        ]);

        if (!$saved) {
            return false;
        }

        if ($article['stateId'] !== 0) {
            $this->titleDraft($article['stateId'], $article['title'], $article['newTitle']);
        }

        return true;
    }

    /**
     * The translated articles that carry the title of their original.
     *
     * @param   string   $sourceLanguage  The language the originals are written in.
     * @param   integer  $sourceId        Only the translations of this article; 0 for all.
     * @param   string   $language        Only the translations into this language; empty for all.
     *
     * @return  object[]  Each with id, catid, title, language, source_id, source_title and state_id.
     *
     * @since   4.3.0
     */
    private function withSourceTitle(string $sourceLanguage, int $sourceId, string $language): array
    {
        $db      = $this->database;
        $context = (string) ContentTypesHelper::getProperties(self::CONTENT_TYPE)['context_associations'];
        $type    = self::CONTENT_TYPE;

        $query = $db->getQuery(true)
            ->select($db->quoteName(['article.id', 'article.catid', 'article.title', 'article.language']))
            ->select($db->quoteName(['source.id', 'source.title', 'state.id'], ['source_id', 'source_title', 'state_id']))
            ->from($db->quoteName('#__content', 'source'))
            ->join('INNER', $db->quoteName('#__associations', 'own'), $db->quoteName('own.id') . ' = ' . $db->quoteName('source.id'))
            ->join(
                'INNER',
                $db->quoteName('#__associations', 'other'),
                $db->quoteName('other.key') . ' = ' . $db->quoteName('own.key')
                . ' AND ' . $db->quoteName('other.context') . ' = ' . $db->quoteName('own.context')
            )
            ->join(
                'INNER',
                $db->quoteName('#__content', 'article'),
                $db->quoteName('article.id') . ' = ' . $db->quoteName('other.id')
                . ' AND ' . $db->quoteName('article.title') . ' = ' . $db->quoteName('source.title')
            )
            ->join(
                'LEFT',
                $db->quoteName('#__translations_queue', 'queue'),
                $db->quoteName('queue.content_id') . ' = ' . $db->quoteName('source.id')
                . ' AND ' . $db->quoteName('queue.content_type') . ' = :type'
            )
            ->join(
                'LEFT',
                $db->quoteName('#__translations_queue_states', 'state'),
                $db->quoteName('state.queue_id') . ' = ' . $db->quoteName('queue.id')
                . ' AND ' . $db->quoteName('state.target_language') . ' = ' . $db->quoteName('article.language')
            )
            ->where($db->quoteName('own.context') . ' = :context')
            ->where($db->quoteName('source.language') . ' = :sourceLanguage')
            ->where($db->quoteName('source.state') . ' <> -2')
            ->where($db->quoteName('article.state') . ' <> -2')
            ->where($db->quoteName('article.language') . ' <> ' . $db->quoteName('source.language'))
            ->where(
                '(' . $db->quoteName('state.translation_state') . ' IS NULL OR '
                . $db->quoteName('state.translation_state') . ' NOT IN (' . $db->quote('approved') . ', ' . $db->quote('published') . '))'
            )
            ->order($db->quoteName(['source.title', 'article.language']))
            ->bind(':type', $type, ParameterType::STRING)
            ->bind(':context', $context, ParameterType::STRING)
            ->bind(':sourceLanguage', $sourceLanguage, ParameterType::STRING);

        if ($sourceId !== 0) {
            $query->where($db->quoteName('source.id') . ' = :sourceId')
                ->bind(':sourceId', $sourceId, ParameterType::INTEGER);
        }

        if ($language !== '') {
            $query->where($db->quoteName('article.language') . ' = :language')
                ->bind(':language', $language, ParameterType::STRING);
        }

        return $db->setQuery($query)->loadObjectList();
    }

    /**
     * Whether somebody has the article open in the editor.
     *
     * @param   integer  $id  The article's id.
     *
     * @return  boolean
     *
     * @since   4.3.0
     */
    private function isOpen(int $id): bool
    {
        $db    = $this->database;
        $query = $db->getQuery(true)
            ->select($db->quoteName('checked_out'))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        return (int) $db->setQuery($query)->loadResult() !== 0;
    }

    /**
     * Put the new title in the machine's draft, when that still has the old one.
     *
     * @param   integer  $stateId   The id of the translation's queue state.
     * @param   string   $title     The title the article had.
     * @param   string   $newTitle  The title it has now.
     *
     * @return  void
     *
     * @since   4.3.0
     */
    private function titleDraft(int $stateId, string $title, string $newTitle): void
    {
        $db    = $this->database;
        $query = $db->getQuery(true)
            ->select($db->quoteName('machine_draft'))
            ->from($db->quoteName('#__translations_queue_states'))
            ->where($db->quoteName('id') . ' = :stateId')
            ->bind(':stateId', $stateId, ParameterType::INTEGER);
        $draft = json_decode((string) $db->setQuery($query)->loadResult(), true);

        if (!\is_array($draft) || ($draft['title'] ?? null) !== $title) {
            return;
        }

        $draft['title'] = $newTitle;
        $json           = (string) json_encode($draft);
        $update         = $db->getQuery(true)
            ->update($db->quoteName('#__translations_queue_states'))
            ->set($db->quoteName('machine_draft') . ' = :draft')
            ->where($db->quoteName('id') . ' = :stateId')
            ->bind(':draft', $json, ParameterType::STRING)
            ->bind(':stateId', $stateId, ParameterType::INTEGER);
        $db->setQuery($update)->execute();
    }
}
