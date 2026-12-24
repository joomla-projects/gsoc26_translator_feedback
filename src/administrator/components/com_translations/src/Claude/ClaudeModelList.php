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
 * The Claude models a site can choose from.
 *
 * Read from Anthropic's Models API, which says of each model which line it belongs to, whether it
 * is deprecated and what it can do. Nothing is read from the model ids, whose form has changed
 * before.
 *
 * @since  4.1.0
 */
final class ClaudeModelList
{
    /**
     * What a model setting starts with that follows a line instead of naming a model.
     *
     * @var    string
     * @since  4.1.0
     */
    public const LATEST = 'latest:';

    /**
     * The models, the most recently released first.
     *
     * @var    ClaudeModel[]
     * @since  4.1.0
     */
    private array $models;

    /**
     * Constructor.
     *
     * @param   ClaudeModel[]  $models  The models.
     *
     * @since   4.1.0
     */
    public function __construct(array $models)
    {
        usort($models, static fn(ClaudeModel $a, ClaudeModel $b): int => $b->released <=> $a->released);

        $this->models = $models;
    }

    /**
     * Read the list from a reply of the Models API.
     *
     * A model without structured outputs is left out: both plugins ask for their answer that way.
     *
     * @param   string  $body  The response body.
     *
     * @return  self
     *
     * @throws  \RuntimeException  When the reply holds no usable model.
     *
     * @since   4.1.0
     */
    public static function fromApi(string $body): self
    {
        $decoded = json_decode($body, true);
        $entries = \is_array($decoded) ? ($decoded['data'] ?? null) : null;
        $models  = [];

        foreach (\is_array($entries) ? $entries : [] as $entry) {
            $id = \is_array($entry) ? ($entry['id'] ?? null) : null;

            if (!\is_string($id) || $id === '' || ($entry['lifecycle'] ?? 'active') === 'retired') {
                continue;
            }

            if (!($entry['capabilities']['structured_outputs']['supported'] ?? false)) {
                continue;
            }

            $efforts = array_filter(
                ['low', 'medium', 'high'],
                static fn(string $level): bool => (bool) ($entry['capabilities']['effort'][$level]['supported'] ?? false)
            );

            $models[] = new ClaudeModel(
                $id,
                (string) ($entry['display_name'] ?? $id),
                isset($entry['line']) ? (string) $entry['line'] : null,
                (int) strtotime((string) ($entry['created_at'] ?? '')),
                ($entry['lifecycle'] ?? 'active') === 'deprecated',
                isset($entry['retires_at']) ? (string) $entry['retires_at'] : null,
                array_values($efforts)
            );
        }

        if ($models === []) {
            throw new \RuntimeException('The Claude API returned no usable list of models.');
        }

        return new self($models);
    }

    /**
     * The models known when this version was released, for as long as the API has not been asked.
     *
     * @return  self
     *
     * @since   4.1.0
     */
    public static function shipped(): self
    {
        $released = static fn(string $date): int => (int) strtotime($date . ' UTC');

        return new self(
            [
                new ClaudeModel('claude-opus-5-6', 'Claude Opus 5.6', 'opus', $released('2026-12-21')),
                new ClaudeModel('claude-sonnet-5-6', 'Claude Sonnet 5.6', 'sonnet', $released('2026-12-21')),
                new ClaudeModel('claude-fable-5-2', 'Claude Fable 5.2', 'fable', $released('2026-11-09')),
                new ClaudeModel('claude-haiku-5-5', 'Claude Haiku 5.5', 'haiku', $released('2026-10-07')),
                new ClaudeModel('claude-sonnet-5', 'Claude Sonnet 5', 'sonnet', $released('2026-06-30')),
                new ClaudeModel('claude-opus-4-8', 'Claude Opus 4.8', 'opus', $released('2026-05-28')),
                new ClaudeModel('claude-haiku-4-5', 'Claude Haiku 4.5', 'haiku', $released('2025-10-15'), false, null, []),
            ]
        );
    }

    /**
     * The models, the most recently released first.
     *
     * @return  ClaudeModel[]
     *
     * @since   4.1.0
     */
    public function all(): array
    {
        return $this->models;
    }

    /**
     * The lines the models belong to, from the lightest to the most capable; a line that is new
     * since this was written comes last.
     *
     * @return  string[]
     *
     * @since   4.1.0
     */
    public function lines(): array
    {
        $lines = array_values(array_unique(array_filter(array_map(static fn(ClaudeModel $model): ?string => $model->line, $this->models))));
        $known = ['haiku', 'sonnet', 'opus', 'fable'];

        return array_merge(array_values(array_intersect($known, $lines)), array_values(array_diff($lines, $known)));
    }

    /**
     * Find a model by the id it was chosen under.
     *
     * The API lists some older models under an id that ends in a date, while they are also known
     * by the id without it, which is how earlier versions of the plugins stored them.
     *
     * @param   string  $id  The model id.
     *
     * @return  ClaudeModel|null
     *
     * @since   4.1.0
     */
    public function find(string $id): ?ClaudeModel
    {
        foreach ($this->models as $model) {
            if ($model->id === $id || preg_replace('/-\d{8}$/', '', $model->id) === $id) {
                return $model;
            }
        }

        return null;
    }

    /**
     * The latest model of a line, passing over deprecated ones while there is another.
     *
     * @param   string  $line  The line, such as "sonnet".
     *
     * @return  ClaudeModel|null
     *
     * @since   4.1.0
     */
    public function latest(string $line): ?ClaudeModel
    {
        $inLine = array_filter($this->models, static fn(ClaudeModel $model): bool => $model->line === $line);
        $active = array_filter($inLine, static fn(ClaudeModel $model): bool => !$model->deprecated);

        return array_values($active ?: $inLine)[0] ?? null;
    }
}
