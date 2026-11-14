<?php

/**
 * This file is part of the PropelBundle package.
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * @license MIT License
 */

namespace Propel\Bundle\PropelBundle;

use Exception;
use Propel\Bundle\PropelBundle\DependencyInjection\Security\UserProvider\PropelFactory;
use Propel\Runtime\Connection\ConnectionManagerInterface;
use Propel\Runtime\Connection\ConnectionManagerPrimaryReplica;
use Propel\Runtime\Connection\ConnectionManagerSingle;
use Propel\Runtime\Propel;
use Propel\Runtime\ServiceContainer\StandardServiceContainer;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;
use function array_merge;
use function dirname;
use function file_exists;
use function in_array;
use function is_readable;
use function key;

/**
 * PropelBundle
 *
 * @author William DURAND <william.durand1@gmail.com>
 */
class PropelBundle extends Bundle
{
    /**
     * The connection managers the bundle registered, by connection name, with the configuration they were built from.
     *
     * @var array<string, array{configuration: array<mixed>, manager: \Propel\Runtime\Connection\ConnectionManagerInterface}>
     */
    private static array $connectionManagers = [];

    /**
     * @return string
     */
    public function getPath(): string
    {
        return dirname(__DIR__);
    }

    /**
     * {@inheritdoc}
     */
    public function boot(): void
    {
        $this->configureConnections();

        // the container only resets the services it has instantiated
        if ($this->container->has('propel.instance_pool_resetter')) {
            $this->container->get('propel.instance_pool_resetter');
        }

        if ($this->container->getParameter('propel.logging')) {
            try {
                $this->configureLogging();
            } catch (Exception $e) {
                // debug-mode logging opens the connections eagerly, and the database may not exist yet when the propel:* commands set it up
                $this->getLogger()?->warning('Propel query logging could not be enabled: ' . $e->getMessage(), ['exception' => $e]);
            }
        }
    }

    /**
     * {@inheritdoc}
     */
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        if ($container->hasExtension('security')) {
            /** @var \Symfony\Bundle\SecurityBundle\DependencyInjection\SecurityExtension $securityExtension */
            $securityExtension = $container->getExtension('security');
            $securityExtension->addUserProviderFactory(new PropelFactory('propel', 'propel.security.user.provider'));
        }
    }

    /**
     * @return void
     */
    protected function configureConnections(): void
    {
        $config = $this->container->getParameter('propel.configuration');
        $defaultConnection = !empty($config['runtime']['defaultConnection']) ? $config['runtime']['defaultConnection'] : key($config['database']['connections']);

        /** @var \Propel\Runtime\ServiceContainer\StandardServiceContainer $serviceContainer */
        $serviceContainer = Propel::getServiceContainer();
        $serviceContainer->setDefaultDatasource($defaultConnection);

        foreach ($config['database']['connections'] as $name => $connection) {
            $serviceContainer->setAdapterClass($name, $connection['adapter']);

            // replacing a manager closes its connections, so an unchanged one is kept across kernel boots
            if (!self::isRegistered($serviceContainer, $name, $connection)) {
                $manager = self::createConnectionManager($name, $connection);
                $serviceContainer->setConnectionManager($manager);
                self::$connectionManagers[$name] = ['configuration' => $connection, 'manager' => $manager];
            }

            // load database maps
            if (file_exists($config['paths']['loaderScriptDir'] . '/loadDatabase.php') && is_readable($config['paths']['loaderScriptDir'] . '/loadDatabase.php')) {
                require_once($config['paths']['loaderScriptDir'] . '/loadDatabase.php');
            }
        }
    }

    /**
     * Whether the service container holds the manager the bundle built from this configuration.
     *
     * @param \Propel\Runtime\ServiceContainer\StandardServiceContainer $serviceContainer
     * @param string $name
     * @param array<mixed> $connection
     *
     * @return bool
     */
    private static function isRegistered(StandardServiceContainer $serviceContainer, string $name, array $connection): bool
    {
        $registered = self::$connectionManagers[$name] ?? null;

        return $registered !== null
            && $registered['configuration'] === $connection
            && $serviceContainer->hasConnectionManager($name)
            && $serviceContainer->getConnectionManager($name) === $registered['manager'];
    }

    /**
     * @param string $name
     * @param array<mixed> $connection
     *
     * @return \Propel\Runtime\Connection\ConnectionManagerInterface
     */
    private static function createConnectionManager(string $name, array $connection): ConnectionManagerInterface
    {
        if (!empty($connection['slaves'])) {
            $manager = new ConnectionManagerPrimaryReplica($name);

            // configure the master (write) connection
            $manager->setWriteConfiguration($connection);

            // configure the slave (read) connections
            $slaveConnections = [];
            foreach ($connection['slaves'] as $slave) {
                $slaveConnections[] = array_merge($connection, [
                    'dsn' => $slave['dsn'],
                    'slaves' => null,
                ]);
            }

            $manager->setReadConfiguration($slaveConnections);

            return $manager;
        }

        $manager = new ConnectionManagerSingle($name);
        $manager->setConfiguration($connection);

        return $manager;
    }

    /**
     * @return void
     */
    protected function configureLogging(): void
    {
        /** @var \Propel\Runtime\ServiceContainer\StandardServiceContainer $serviceContainer */
        $serviceContainer = Propel::getServiceContainer();
        $serviceContainer->setLogger('defaultLogger', $this->container->get('propel.logger'));

        foreach ($serviceContainer->getConnectionManagers() as $manager) {
            $adapter = $serviceContainer->getAdapter($manager->getName());

            /** @var \Propel\Runtime\Connection\ConnectionWrapper $connection */
            foreach ([$manager->getReadConnection($adapter), $manager->getWriteConnection($adapter)] as $connection) {
                if (!in_array('prepare', $connection->getLogMethods(), true)) {
                    $connection->setLogMethods(array_merge($connection->getLogMethods(), ['prepare']));
                }
            }
        }
    }

    /**
     * The application logger, which is a private service, so the bundle reaches it through a locator.
     *
     * @return \Psr\Log\LoggerInterface|null
     */
    private function getLogger(): ?LoggerInterface
    {
        if (!$this->container->has('propel.logger_locator')) {
            return null;
        }

        /** @var \Psr\Container\ContainerInterface $locator */
        $locator = $this->container->get('propel.logger_locator');

        return $locator->has('logger') ? $locator->get('logger') : null;
    }
}
