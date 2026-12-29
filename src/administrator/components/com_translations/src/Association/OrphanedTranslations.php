<?php

/**
 * @package     Joomla.Administrator
 * @subpackage  com_translations
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

namespace Joomla\Component\Translations\Administrator\Association;
use Joomla\Component\Translations\Administrator\Helper\ContentTypesHelper;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Finds the translated articles whose original is gone.
 *
 * Deleting an original deletes its translations, but not when the plugin that does so was off, or
 * when a translation had been taken out of the trash. What is left is a group of associated
 * articles without one in the source language. The same is seen when only the association with an
 * existing original was lost, so an article the queue still knows a source for is told apart.
 *
 * An article without any association may as well have been written in its language, so it is only
 * reported.
 *
 * @since  4.1.1
 */
final class OrphanedTranslations
{
    /**
     * The article belongs to a group of translations without an original.
     *
     * @var    string
     * @since  4.1.1
     */
    public const ORPHAN = 'orphan';

    /**
     * The original of the article, or of one in its group, seems to exist: only the association is lost.
     *
     * @var    string
     * @since  4.1.1
     */
    public const LOST = 'lost';

    /**
     * The article has no association at all, so nothing tells whether it is a translation.
     *
     * @var    string
     * @since  4.1.1
     */
    public const ALONE = 'alone';

    /**
     * The content type that is cleaned up.
     *
     * @var    string
     * @since  4.1.1
     */
    public const CONTENT_TYPE = 'com_content.article';

    /**
     * Constructor.
     *
     * @param   DatabaseInterface  $database        The site's database.
     * @param   string             $sourceLanguage  The language the originals are written in.
     *
     * @since   4.1.1
     */
    public function __construct(private readonly DatabaseInterface $database, private readonly string $sourceLanguage)
    {
    }

    /**
     * Find the articles in another language than the source that have no original, leaving out the trashed.
     *
     * An original in the trash is still an original: it can be restored, with its translations.
     *
     * @return  array<string, array<int, array{id: int, title: string, language: string}>>
     *          The articles by outcome: ORPHAN, LOST and ALONE.
     *
     * @since   4.1.1
     */
    public function find(): array
    {
        $articles = $this->withoutOriginal();
        $lost     = $articles === [] ? [] : (new LostTranslations($this->database))->restore(true);

        return self::sort($articles, array_filter($lost, static fn (array $one): bool => $one['type'] === self::CONTENT_TYPE));
    }

    /**
     * Sort the articles without an original by what can be said of them.
     *
     * @param   object[]  $articles  Each with id, title, language, and the key of its association group or null.
     * @param   array     $lost      The lost translations, as LostTranslations::restore() returns them.
     *
     * @return  array<string, array<int, array{id: int, title: string, language: string}>>
     *
     * @since   4.1.1
     */
    public static function sort(array $articles, array $lost): array
    {
        $lostTitles = [];

        foreach ($lost as $one) {
            $lostTitles[$one['language']][$one['draftTitle']] = true;
        }

        $isLost = static fn (object $article): bool => isset($lostTitles[$article->language][trim((string) $article->title)]);
        $keys   = [];

        // One article with an original speaks for its whole group.
        foreach ($articles as $article) {
            if ($article->key !== null && $isLost($article)) {
                $keys[$article->key] = true;
            }
        }

        $sorted = [self::ORPHAN => [], self::LOST => [], self::ALONE => []];

        foreach ($articles as $article) {
            $outcome = match (true) {
                $isLost($article) || ($article->key !== null && isset($keys[$article->key])) => self::LOST,
                $article->key === null => self::ALONE,
                default                => self::ORPHAN,
            };

            $sorted[$outcome][] = [
                'id'       => (int) $article->id,
                'title'    => (string) $article->title,
                'language' => (string) $article->language,
            ];
        }

        return $sorted;
    }

    /**
     * Whether an article is in the trash.
     *
     * @param   integer  $id  The article's id.
     *
     * @return  boolean
     *
     * @since   4.1.1
     */
    public function isTrashed(int $id): bool
    {
        $db    = $this->database;
        $query = $db->getQuery(true)
            ->select($db->quoteName('state'))
            ->from($db->quoteName('#__content'))
            ->where($db->quoteName('id') . ' = :id')
            ->bind(':id', $id, ParameterType::INTEGER);

        return (int) $db->setQuery($query)->loadResult() === -2;
    }

    /**
     * The articles in another language that are not associated with one in the source language.
     *
     * @return  object[]  Each with id, title, language, and the key of its association group or null.
     *
     * @since   4.1.1
     */
    private function withoutOriginal(): array
    {
        $db       = $this->database;
        $context  = (string) ContentTypesHelper::getProperties(self::CONTENT_TYPE)['context_associations'];
        $language = $this->sourceLanguage;

        $keys = $db->getQuery(true)
            ->select('DISTINCT ' . $db->quoteName('association.key'))
            ->from($db->quoteName('#__associations', 'association'))
            ->join('INNER', $db->quoteName('#__content', 'source'), $db->quoteName('source.id') . ' = ' . $db->quoteName('association.id'))
            ->where($db->quoteName('association.context') . ' = :context')
            ->where($db->quoteName('source.language') . ' = :language')
            ->bind(':context', $context, ParameterType::STRING)
            ->bind(':language', $language, ParameterType::STRING);
        $withOriginal = array_flip($db->setQuery($keys)->loadColumn());

        $query = $db->getQuery(true)
            ->select($db->quoteName(['article.id', 'article.title', 'article.language', 'association.key']))
            ->from($db->quoteName('#__content', 'article'))
            ->join(
                'LEFT',
                $db->quoteName('#__associations', 'association'),
                $db->quoteName('association.id') . ' = ' . $db->quoteName('article.id')
                . ' AND ' . $db->quoteName('association.context') . ' = :context'
            )
            ->where($db->quoteName('article.state') . ' <> -2')
            ->whereNotIn($db->quoteName('article.language'), ['*', $language], ParameterType::STRING)
            ->order($db->quoteName('article.id'))
            ->bind(':context', $context, ParameterType::STRING);

        return array_values(array_filter(
            $db->setQuery($query)->loadObjectList(),
            static fn (object $article): bool => $article->key === null || !isset($withOriginal[$article->key])
        ));
    }
}
