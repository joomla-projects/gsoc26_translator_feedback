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

use Joomla\Http\Http;

/**
 * Fetches the list of Claude models from Anthropic's Models API. The request is free of charge.
 *
 * @since  4.1.0
 */
final class AnthropicModelsApi implements ClaudeModelSource
{
    /**
     * The Models API endpoint, asking for all models at once.
     *
     * @var    string
     * @since  4.1.0
     */
    private const ENDPOINT = 'https://api.anthropic.com/v1/models?limit=1000';

    /**
     * The API version whose reply ClaudeModelList reads.
     *
     * @var    string
     * @since  4.1.0
     */
    private const ANTHROPIC_VERSION = '2026-10-21';

    /**
     * Seconds to wait. Short, because a settings screen or a translation is waiting for it.
     *
     * @var    integer
     * @since  4.1.0
     */
    private const TIMEOUT = 10;

    /**
     * Constructor.
     *
     * @param   Http  $http  The HTTP client.
     *
     * @since   4.1.0
     */
    public function __construct(private readonly Http $http)
    {
    }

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
    public function fetch(string $apiKey): string
    {
        $response = $this->http->get(
            self::ENDPOINT,
            ['x-api-key' => $apiKey, 'anthropic-version' => self::ANTHROPIC_VERSION],
            self::TIMEOUT
        );

        if ($response->getStatusCode() !== 200) {
            throw new \RuntimeException(\sprintf('Claude API error (HTTP %d) when listing the models.', $response->getStatusCode()));
        }

        return (string) $response->getBody();
    }
}
