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

use Joomla\CMS\Cache\CacheControllerFactoryInterface;

/**
 * Keeps the list of Claude models in Joomla's cache, also on a site that has caching switched off.
 *
 * Clearing the cache only means the list is fetched again.
 *
 * @since  4.1.0
 */
final class CachedModelStore implements ClaudeModelStore
{
    /**
     * Minutes to keep a list. Much longer than it is used for without asking again, so that there
     * is a last known list to fall back on while the API cannot be reached.
     *
     * @var    integer
     * @since  4.1.0
     */
    private const LIFETIME = 60 * 24 * 60;

    /**
     * Constructor.
     *
     * @param   CacheControllerFactoryInterface  $cacheFactory  Joomla's cache.
     *
     * @since   4.1.0
     */
    public function __construct(private readonly CacheControllerFactoryInterface $cacheFactory)
    {
    }

    /**
     * Read what was kept.
     *
     * @param   string  $id  What it was kept under.
     *
     * @return  array{next: int, body: string, failed: bool}|null  Null when nothing was kept.
     *
     * @since   4.1.0
     */
    public function read(string $id): ?array
    {
        try {
            $data = json_decode((string) $this->cache()->get($id), true);
        } catch (\RuntimeException) {
            return null;
        }

        return \is_array($data) && isset($data['next'], $data['body'], $data['failed']) ? $data : null;
    }

    /**
     * Keep a fetched list.
     *
     * @param   string                                        $id    What to keep it under.
     * @param   array{next: int, body: string, failed: bool}  $data  What to keep.
     *
     * @return  void
     *
     * @since   4.1.0
     */
    public function write(string $id, array $data): void
    {
        try {
            $this->cache()->store(json_encode($data), $id);
        } catch (\RuntimeException) {
            // A cache that does not work costs another fetch next time, not the translation.
        }
    }

    /**
     * The cache the list is kept in.
     *
     * @return  \Joomla\CMS\Cache\Controller\OutputController
     *
     * @since   4.1.0
     */
    private function cache()
    {
        /** @var \Joomla\CMS\Cache\Controller\OutputController $cache */
        $cache = $this->cacheFactory->createCacheController(
            'output',
            [
                'defaultgroup' => 'com_translations.claude',
                'caching'      => true,
                'lifetime'     => self::LIFETIME,
                // Joomla keeps a cache per language, and the list is the same in each of them.
                'language'     => '*',
            ]
        );

        return $cache;
    }
}
