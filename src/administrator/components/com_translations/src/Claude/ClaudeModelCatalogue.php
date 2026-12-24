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
 * Knows which Claude models there are, and which one a model setting stands for.
 *
 * The list is fetched from Anthropic at most once a day. When that fails, the last list fetched is
 * used, or the one shipped with this version: not knowing the newest models is no reason to stop
 * translating.
 *
 * @since  4.1.0
 */
final class ClaudeModelCatalogue
{
    /**
     * Seconds before a fetched list is fetched again.
     *
     * @var    integer
     * @since  4.1.0
     */
    private const REFRESH = 86400;

    /**
     * Seconds before trying again after a failure, so that a run of requests does not wait for the
     * API each time.
     *
     * @var    integer
     * @since  4.1.0
     */
    private const RETRY = 600;

    /**
     * Whether the last attempt to fetch the list failed.
     *
     * @var    boolean
     * @since  4.1.0
     */
    private bool $failed = false;

    /**
     * What was read or fetched during this run, so that a store that keeps nothing does not
     * make every request fetch the list.
     *
     * @var    array<string, array{next: int, body: string, failed: bool}>
     * @since  4.1.0
     */
    private array $kept = [];

    /**
     * Constructor.
     *
     * @param   ClaudeModelSource  $source  Where the list comes from.
     * @param   ClaudeModelStore   $store   Where it is kept.
     *
     * @since   4.1.0
     */
    public function __construct(private readonly ClaudeModelSource $source, private readonly ClaudeModelStore $store)
    {
    }

    /**
     * The models an API key can use.
     *
     * @param   string        $apiKey  The Anthropic API key, empty when there is none yet.
     * @param   integer|null  $now     The time it is, for a test.
     *
     * @return  ClaudeModelList
     *
     * @since   4.1.0
     */
    public function models(string $apiKey, ?int $now = null): ClaudeModelList
    {
        $this->failed = false;

        if ($apiKey === '') {
            return ClaudeModelList::shipped();
        }

        $now ??= time();
        $id    = 'models-' . hash('sha256', $apiKey);
        $kept  = $this->kept[$id] ?? $this->store->read($id);

        if ($kept === null || $kept['next'] <= $now) {
            $kept = $this->fetch($apiKey, $kept['body'] ?? '', $now);
            $this->store->write($id, $kept);
        }

        $this->kept[$id] = $kept;
        $this->failed    = $kept['failed'];

        return $kept['body'] === '' ? ClaudeModelList::shipped() : ClaudeModelList::fromApi($kept['body']);
    }

    /**
     * Whether the list last asked for is an older one because fetching it failed.
     *
     * @return  boolean
     *
     * @since   4.1.0
     */
    public function failed(): bool
    {
        return $this->failed;
    }

    /**
     * The model a setting stands for.
     *
     * @param   string        $setting  A model id, or "latest:" and a line.
     * @param   string        $apiKey   The Anthropic API key.
     * @param   integer|null  $now      The time it is, for a test.
     *
     * @return  ClaudeModel
     *
     * @throws  \RuntimeException  When the line has no model.
     *
     * @since   4.1.0
     */
    public function modelFor(string $setting, string $apiKey, ?int $now = null): ClaudeModel
    {
        $models = $this->models($apiKey, $now);

        if (!str_starts_with($setting, ClaudeModelList::LATEST)) {
            return $models->find($setting) ?? ClaudeModel::unlisted($setting);
        }

        $line = substr($setting, \strlen(ClaudeModelList::LATEST));

        return $models->latest($line)
            ?? throw new \RuntimeException(\sprintf('There is no Claude model in the line "%s" for this API key.', $line));
    }

    /**
     * Fetch the list, keeping the last good one when that fails.
     *
     * @param   string   $apiKey  The Anthropic API key.
     * @param   string   $last    The last good reply, empty when there is none.
     * @param   integer  $now     The time it is.
     *
     * @return  array{next: int, body: string, failed: bool}
     *
     * @since   4.1.0
     */
    private function fetch(string $apiKey, string $last, int $now): array
    {
        try {
            $body = $this->source->fetch($apiKey);

            // Only a reply that can be read replaces the one before it.
            ClaudeModelList::fromApi($body);
        } catch (\RuntimeException) {
            return ['next' => $now + self::RETRY, 'body' => $last, 'failed' => true];
        }

        return ['next' => $now + self::REFRESH, 'body' => $body, 'failed' => false];
    }
}
