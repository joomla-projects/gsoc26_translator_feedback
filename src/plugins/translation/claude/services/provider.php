<?php

/**
 * @package     Joomla.Plugin
 * @subpackage  Translation.claude
 *
 * @copyright   (C) 2026 Open Source Matters, Inc. <https://www.joomla.org>
 * @license     GNU General Public License version 2 or later; see LICENSE.txt
 */

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

use Joomla\CMS\Cache\CacheControllerFactoryInterface;
use Joomla\CMS\Extension\PluginInterface;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Component\Translations\Administrator\Claude\AnthropicModelsApi;
use Joomla\Component\Translations\Administrator\Claude\CachedModelStore;
use Joomla\Component\Translations\Administrator\Claude\ClaudeModelCatalogue;
use Joomla\DI\Container;
use Joomla\DI\ServiceProviderInterface;
use Joomla\Http\HttpFactory;
use Joomla\Plugin\Translation\Claude\Extension\Claude;

return new class () implements ServiceProviderInterface {
    /**
     * Registers the service provider with a DI container.
     *
     * @param   Container  $container  The DI container.
     *
     * @return  void
     *
     * @since   0.4.0
     */
    public function register(Container $container)
    {
        $container->set(
            PluginInterface::class,
            function (Container $container) {
                $http = (new HttpFactory())->getHttp();

                return new Claude(
                    (array) PluginHelper::getPlugin('translation', 'claude'),
                    $http,
                    new ClaudeModelCatalogue(
                        new AnthropicModelsApi($http),
                        new CachedModelStore($container->get(CacheControllerFactoryInterface::class))
                    )
                );
            }
        );
    }
};
