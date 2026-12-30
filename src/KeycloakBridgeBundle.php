<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle;

use Apacheborys\KeycloakBridgeCore\Bootstrap\KeycloakBootstrapper;
use Apacheborys\KeycloakBridgeCore\Callsign\CallsignValuePrefixer;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfig;
use Apacheborys\KeycloakBridgeCore\Config\UserEntityConfigFactory;
use Apacheborys\KeycloakBridgeCore\Events\CacheCatchUpCursorStore;
use Apacheborys\KeycloakBridgeCore\Events\CacheJobStatusStore;
use Apacheborys\KeycloakBridgeCore\Events\CatchUpCursorStoreInterface;
use Apacheborys\KeycloakBridgeCore\Events\EventsCatchUp;
use Apacheborys\KeycloakBridgeCore\Events\EventsReconciler;
use Apacheborys\KeycloakBridgeCore\Events\JobRunner;
use Apacheborys\KeycloakBridgeCore\Events\JobStatusStoreInterface;
use Apacheborys\KeycloakBridgeCore\Events\KeycloakEventHandler;
use Apacheborys\KeycloakBridgeCore\Events\Psr14EventSink;
use Apacheborys\KeycloakBridgeCore\Events\WebhookRequestHandler;
use Apacheborys\KeycloakBridgeCore\Mapper\CallsignedLocalUserMapper;
use Apacheborys\KeycloakBridgeCore\Mapper\LocalEntityMapper;
use Apacheborys\KeycloakBridgeCore\SigningKeys\SigningKeyRefresher;
use Apacheborys\KeycloakPhpClient\Event\KeycloakEventFeed;
use Apacheborys\KeycloakPhpClient\Http\EventStoreHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClient;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientFactory;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtAcceptanceServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtVerificationService;
use Apacheborys\KeycloakPhpClient\Service\KeycloakJwtVerificationServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakOidcAuthenticationServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakRealmServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakService;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceFactory;
use Apacheborys\KeycloakPhpClient\Service\KeycloakServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserIdentifierAttributeServiceInterface;
use Apacheborys\KeycloakPhpClient\Service\KeycloakUserManagementServiceInterface;
use Apacheborys\KeycloakPhpClient\ValueObject\KeycloakClientConfig;
use Apacheborys\KeycloakPhpClient\ValueObject\SigningKeyCachePolicy;
use Apacheborys\KeycloakPhpClient\Webhook\WebhookSignatureVerifier;
use Apacheborys\SymfonyKeycloakBridgeBundle\CacheWarmer\SigningKeysCacheWarmer;
use Apacheborys\SymfonyKeycloakBridgeBundle\Command\BootstrapCommand;
use Apacheborys\SymfonyKeycloakBridgeBundle\Command\EventsCatchUpCommand;
use Apacheborys\SymfonyKeycloakBridgeBundle\Command\EventsReconcileCommand;
use Apacheborys\SymfonyKeycloakBridgeBundle\Command\EventsStatusCommand;
use Apacheborys\SymfonyKeycloakBridgeBundle\Command\RefreshSigningKeysCommand;
use Apacheborys\SymfonyKeycloakBridgeBundle\Controller\KeycloakEventWebhookController;
use Apacheborys\SymfonyKeycloakBridgeBundle\DependencyInjection\Compiler\PasswordHasherMapPass;
use Apacheborys\SymfonyKeycloakBridgeBundle\DependencyInjection\Compiler\SigningKeyCachePoolPass;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\JobRunnerFactory;
use Apacheborys\SymfonyKeycloakBridgeBundle\Event\MessengerEventSink;
use Apacheborys\SymfonyKeycloakBridgeBundle\Password\PasswordHashExporter;
use Apacheborys\SymfonyKeycloakBridgeBundle\Routing\EventsRouteLoader;
use Apacheborys\SymfonyKeycloakBridgeBundle\Security\KeycloakJwtAuthenticator;
use Override;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ReferenceConfigurator;
use Symfony\Component\DependencyInjection\Loader\Configurator\ServicesConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\inline_service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

/**
 * @phpstan-type BridgeConfig array{
 *  base_url: string,
 *  client_realm: string,
 *  client_id: string,
 *  client_secret: string,
 *  callsign: string,
 *  http_client_service: string|null,
 *  request_factory_service: string|null,
 *  stream_factory_service: string|null,
 *  cache_pool: string|null,
 *  logger_service: string|null,
 *  realm_list_ttl: int,
 *  signing_keys: array{
 *      ttl: int,
 *      refresh_interval: int,
 *      stale_grace: int,
 *      discovery_ttl: int,
 *      refresh_ahead_ratio: float,
 *      cold_start_wait_ms: int,
 *      warm_up: bool
 *  },
 *  security: array{
 *      allowed_issuers: list<string>,
 *      allowed_audiences: list<string>,
 *      expose_infrastructure_failure_status: bool
 *  },
 *  events: array{
 *      enabled: bool,
 *      path: string,
 *      secrets: list<string>,
 *      tolerance: int,
 *      dedupe_pool: string|null,
 *      dedupe_ttl: int,
 *      messenger_bus: string|null,
 *      lock_factory: string|null,
 *      lock_ttl: int,
 *      status_store: string|null,
 *      status_pool: string|null,
 *      catch_up: array{
 *          enabled: bool,
 *          realm: string|null,
 *          client_id: string|null,
 *          client_secret: string|null,
 *          overlap_ms: int,
 *          cursor_store: string|null,
 *          cursor_pool: string|null
 *      },
 *      reconcile: array{realm: string|null, local_user_iterator: string|null}
 *  },
 *  user_entities: array<string, array{
 *      realm: string,
 *      attributes_map: list<array{
 *          property: string,
 *          attribute_name: string|null,
 *          jwt_claim_name: string|null,
 *          create_if_missing: bool,
 *          required: array{roles?: list<string>, scopes?: list<string>}|bool|null
 *      }>,
 *      role: array{
 *          allow_creation: bool,
 *          prefix: string,
 *          suffix: string
 *      },
 *      mapper: string
 *  }>
 * }
 */
final class KeycloakBridgeBundle extends AbstractBundle
{
    private const string DEFAULT_CACHE_POOL = 'cache.app';

    #[Override]
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);

        $container->addCompilerPass(new SigningKeyCachePoolPass());
        $container->addCompilerPass(new PasswordHasherMapPass());
    }

    #[Override]
    public function configure(DefinitionConfigurator $definition): void
    {
        // Validate blank entries on the list, not on individual env placeholders.
        // Explicit string prototypes let Symfony validate dynamic value types.
        $definition
            ->rootNode()
            ->children()
                ->scalarNode('base_url')->isRequired()->cannotBeEmpty()->end()
                ->scalarNode('client_realm')->isRequired()->cannotBeEmpty()->end()
                ->scalarNode('client_id')->isRequired()->cannotBeEmpty()->end()
                ->scalarNode('client_secret')->isRequired()->cannotBeEmpty()->end()
                ->scalarNode('callsign')->isRequired()->cannotBeEmpty()->end()
                ->scalarNode('http_client_service')->defaultNull()->end()
                ->scalarNode('request_factory_service')->defaultNull()->end()
                ->scalarNode('stream_factory_service')->defaultNull()->end()
                ->scalarNode('cache_pool')->defaultValue(self::DEFAULT_CACHE_POOL)->end()
                ->scalarNode('logger_service')->defaultNull()->end()
                ->integerNode('realm_list_ttl')->min(0)->defaultValue(3600)->end()
                ->arrayNode('signing_keys')
                    ->info('Signing-key cache for JWT verification (ADR 0008). Seconds unless noted.')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->integerNode('ttl')
                            ->min(60)->max(86400)->defaultValue(SigningKeyCachePolicy::DEFAULT_JWKS_TTL)
                        ->end()
                        ->integerNode('refresh_interval')
                            ->min(1)->max(86400)->defaultValue(SigningKeyCachePolicy::DEFAULT_REFRESH_INTERVAL)
                        ->end()
                        ->integerNode('stale_grace')
                            ->min(0)->max(86400)->defaultValue(SigningKeyCachePolicy::DEFAULT_STALE_GRACE)
                        ->end()
                        ->integerNode('discovery_ttl')
                            ->min(60)->max(86400)->defaultValue(SigningKeyCachePolicy::DEFAULT_DISCOVERY_TTL)
                        ->end()
                        ->floatNode('refresh_ahead_ratio')
                            ->min(0.0)->max(0.5)->defaultValue(SigningKeyCachePolicy::DEFAULT_REFRESH_AHEAD_RATIO)
                        ->end()
                        ->integerNode('cold_start_wait_ms')
                            ->min(0)->max(5000)->defaultValue(SigningKeyCachePolicy::DEFAULT_COLD_START_WAIT_MS)
                        ->end()
                        ->booleanNode('warm_up')
                            ->info('Fetch the keys during cache:warmup / cache:clear (never fails the warm-up).')
                            ->defaultTrue()
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static fn(array $values): bool => $values['refresh_interval'] > $values['ttl'])
                        ->thenInvalid('signing_keys.refresh_interval must not be longer than signing_keys.ttl.')
                    ->end()
                ->end()
                ->arrayNode('security')
                    ->isRequired()
                    ->children()
                        ->arrayNode('allowed_issuers')
                            ->isRequired()
                            ->requiresAtLeastOneElement()
                            ->performNoDeepMerging()
                            ->validate()
                                ->ifTrue(static fn(array $values): bool => !array_is_list($values) || array_filter(
                                    $values,
                                    static fn(mixed $value): bool => !is_string($value) || trim($value) === '',
                                ) !== [])
                                ->thenInvalid('Expected a list of non-blank strings.')
                            ->end()
                            ->stringPrototype()->cannotBeEmpty()->end()
                        ->end()
                        ->arrayNode('allowed_audiences')
                            ->isRequired()
                            ->requiresAtLeastOneElement()
                            ->performNoDeepMerging()
                            ->validate()
                                ->ifTrue(static fn(array $values): bool => !array_is_list($values) || array_filter(
                                    $values,
                                    static fn(mixed $value): bool => !is_string($value) || trim($value) === '',
                                ) !== [])
                                ->thenInvalid('Expected a list of non-blank strings.')
                            ->end()
                            ->stringPrototype()->cannotBeEmpty()->end()
                        ->end()
                        ->booleanNode('expose_infrastructure_failure_status')->defaultTrue()->end()
                    ->end()
                ->end()
                ->append($this->eventsNode())
                ->arrayNode('user_entities')
                    ->useAttributeAsKey('class')
                    ->arrayPrototype()
                        ->children()
                            ->scalarNode('realm')->isRequired()->cannotBeEmpty()->end()
                            ->arrayNode('attributes_map')
                                ->arrayPrototype()
                                    ->children()
                                        ->scalarNode('property')->isRequired()->cannotBeEmpty()->end()
                                        ->scalarNode('attribute_name')->defaultNull()->end()
                                        ->scalarNode('jwt_claim_name')->defaultNull()->end()
                                        ->booleanNode('create_if_missing')->defaultFalse()->end()
                                        ->variableNode('required')->defaultNull()->end()
                                    ->end()
                                ->end()
                                ->defaultValue([])
                            ->end()
                            ->arrayNode('role')
                                ->addDefaultsIfNotSet()
                                ->children()
                                    ->booleanNode('allow_creation')->defaultFalse()->end()
                                    ->scalarNode('prefix')->defaultValue('')->end()
                                    ->scalarNode('suffix')->defaultValue('')->end()
                                ->end()
                            ->end()
                            ->scalarNode('mapper')->defaultValue(LocalEntityMapper::class)->cannotBeEmpty()->end()
                        ->end()
                    ->end()
                    ->defaultValue([])
                ->end()
            ->end()
        ;
    }

    /**
     * @param array<mixed> $config the processed configuration, shaped as BridgeConfig
     */
    #[Override]
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        /** @var BridgeConfig $config the Config component validated it against configure() */
        $services = $container->services();
        $httpClientRef = is_string($config['http_client_service'])
            ? service(serviceId: $config['http_client_service'])
            : service(serviceId: ClientInterface::class);

        $requestFactoryRef = is_string($config['request_factory_service'])
            ? service(serviceId: $config['request_factory_service'])
            : service(serviceId: RequestFactoryInterface::class);

        $streamFactoryRef = is_string($config['stream_factory_service'])
            ? service(serviceId: $config['stream_factory_service'])
            : service(serviceId: StreamFactoryInterface::class);

        // The default pool may be absent (framework cache disabled): then fall back to no pool.
        // An explicitly configured pool must exist.
        $cacheRef = match ($config['cache_pool']) {
            null => null,
            self::DEFAULT_CACHE_POOL => service(serviceId: self::DEFAULT_CACHE_POOL)->nullOnInvalid(),
            default => service(serviceId: $config['cache_pool']),
        };
        $builder->setParameter('keycloak_bridge.cache_pool', $config['cache_pool']);

        $loggerRef = is_string($config['logger_service'])
            ? service(serviceId: $config['logger_service'])
            : null;

        $signingKeys = $config['signing_keys'];
        $services
            ->set(id: PasswordHashExporter::class)
            ->args(arguments: [[]]);

        $services
            ->set(id: SigningKeyCachePolicy::class)
            ->args(
                arguments: [
                    $signingKeys['ttl'],
                    $signingKeys['refresh_interval'],
                    $signingKeys['stale_grace'],
                    $signingKeys['discovery_ttl'],
                    $signingKeys['refresh_ahead_ratio'],
                    $signingKeys['cold_start_wait_ms'],
                ],
            );

        $services
            ->set(id: KeycloakClientConfig::class)
            ->args(
                arguments: [
                    $config['base_url'],
                    $config['client_realm'],
                    $config['client_id'],
                    $config['client_secret'],
                    $config['realm_list_ttl'],
                    service(serviceId: SigningKeyCachePolicy::class),
                ],
            );

        $services
            ->set(id: CallsignValuePrefixer::class)
            ->args(arguments: [$config['callsign']]);

        $services->set(id: KeycloakHttpClientFactory::class);

        $services
            ->set(id: KeycloakHttpClient::class)
            ->factory(factory: [service(serviceId: KeycloakHttpClientFactory::class), 'create'])
            ->args(
                arguments: [
                    service(serviceId: KeycloakClientConfig::class),
                    $httpClientRef,
                    $requestFactoryRef,
                    $streamFactoryRef,
                    $cacheRef,
                    $loggerRef,
                    service(serviceId: 'clock')->nullOnInvalid(),
                ],
            );

        $services->alias(id: KeycloakHttpClientInterface::class, referencedId: KeycloakHttpClient::class);

        $services
            ->set(id: SigningKeyRefresher::class)
            ->args(arguments: [
                service(serviceId: KeycloakHttpClientInterface::class),
                $config['security']['allowed_issuers'],
            ]);

        $services
            ->set(id: RefreshSigningKeysCommand::class)
            ->args(arguments: [service(serviceId: SigningKeyRefresher::class), $config['cache_pool'] !== null])
            ->tag(name: 'console.command');

        if ($signingKeys['warm_up']) {
            $services
                ->set(id: SigningKeysCacheWarmer::class)
                ->args(arguments: [
                    service(serviceId: SigningKeyRefresher::class),
                    $loggerRef,
                    $config['cache_pool'] !== null,
                ])
                ->tag(name: 'kernel.cache_warmer');
        }

        $services->set(id: KeycloakServiceFactory::class);

        $services
            ->set(id: KeycloakService::class)
            ->factory(factory: [service(serviceId: KeycloakServiceFactory::class), 'create'])
            ->args(
                arguments: [
                    service(serviceId: KeycloakHttpClientInterface::class),
                    tagged_iterator(tag: 'keycloak.local_user_mapper'),
                    $loggerRef,
                ],
            );

        $services->alias(id: KeycloakServiceInterface::class, referencedId: KeycloakService::class);
        $services->alias(id: KeycloakUserManagementServiceInterface::class, referencedId: KeycloakService::class);
        $services->alias(
            id: KeycloakUserIdentifierAttributeServiceInterface::class,
            referencedId: KeycloakService::class,
        );
        $services->alias(id: KeycloakOidcAuthenticationServiceInterface::class, referencedId: KeycloakService::class);
        $services->alias(id: KeycloakJwtAcceptanceServiceInterface::class, referencedId: KeycloakService::class);
        $services->set(id: KeycloakJwtVerificationService::class)
            ->args(arguments: [service(serviceId: KeycloakHttpClientInterface::class), $loggerRef]);
        $services->alias(
            id: KeycloakJwtVerificationServiceInterface::class,
            referencedId: KeycloakJwtVerificationService::class,
        );
        $services->alias(id: KeycloakRealmServiceInterface::class, referencedId: KeycloakService::class);

        $services
            ->set(id: KeycloakJwtAuthenticator::class)
            ->args(
                arguments: [
                    service(serviceId: KeycloakJwtAcceptanceServiceInterface::class),
                    $config['security']['allowed_issuers'],
                    $config['security']['allowed_audiences'],
                    tagged_iterator(tag: 'keycloak.user_entity_config'),
                    service(serviceId: CallsignValuePrefixer::class),
                    $config['security']['expose_infrastructure_failure_status'],
                    $loggerRef,
                ],
            );

        $services->alias(id: 'keycloak.jwt_authenticator', referencedId: KeycloakJwtAuthenticator::class);

        $services
            ->set(id: KeycloakBootstrapper::class)
            ->args(
                arguments: [
                    service(serviceId: KeycloakUserIdentifierAttributeServiceInterface::class),
                    tagged_iterator(tag: 'keycloak.user_entity_config'),
                ],
            );

        $services->alias(id: 'keycloak.bootstrapper', referencedId: KeycloakBootstrapper::class);

        $services
            ->set(id: BootstrapCommand::class)
            ->args(arguments: [service(serviceId: KeycloakBootstrapper::class)])
            ->tag(name: 'console.command');

        if ($config['events']['enabled']) {
            $this->loadEvents($config, $services);
        }

        if ($config['user_entities'] === []) {
            return;
        }

        $services->set(id: UserEntityConfigFactory::class);

        $configuredMapperClasses = [];
        foreach ($config['user_entities'] as $className => $userEntityConfig) {
            $normalizedClassName = str_replace('\\\\', '\\', $className);
            $mapperClass = str_replace('\\\\', '\\', $userEntityConfig['mapper']);

            $services
                ->set(
                    id: 'keycloak_bridge.user_entity_config.' . str_replace('\\', '_', $normalizedClassName),
                    class: UserEntityConfig::class,
                )
                // fromArray() holds the defaults; the tree above validates first, for its messages.
                ->factory(factory: [UserEntityConfig::class, 'fromArray'])
                ->args(
                    arguments: [
                        $normalizedClassName,
                        [
                            'realm' => $userEntityConfig['realm'],
                            'attributes_map' => $userEntityConfig['attributes_map'],
                            'role' => $userEntityConfig['role'],
                            'mapper' => $mapperClass,
                        ],
                    ],
                )
                ->tag(name: 'keycloak.user_entity_config');

            $configuredMapperClasses[$mapperClass] = true;
        }

        if (isset($configuredMapperClasses[LocalEntityMapper::class])) {
            $services
                ->set(id: LocalEntityMapper::class)
                ->args(
                    arguments: [
                        tagged_iterator(tag: 'keycloak.user_entity_config'),
                        $config['client_id'],
                        $config['client_secret'],
                        service(serviceId: CallsignValuePrefixer::class),
                    ],
                )
                ->tag(name: 'keycloak.local_user_mapper');
        }

        foreach (array_keys($configuredMapperClasses) as $mapperClass) {
            if ($mapperClass === LocalEntityMapper::class) {
                continue;
            }

            if ($builder->hasDefinition($mapperClass)) {
                $builder->getDefinition($mapperClass)->clearTag('keycloak.local_user_mapper');
            } elseif (!$builder->hasAlias($mapperClass)) {
                $services
                    ->set(id: $mapperClass, class: $mapperClass)
                    ->autowire()
                    ->autoconfigure();
            }

            $services
                ->set(
                    id: 'keycloak_bridge.callsigned_mapper.' . str_replace('\\', '_', $mapperClass),
                    class: CallsignedLocalUserMapper::class,
                )
                ->args(
                    arguments: [
                        service(serviceId: $mapperClass),
                        service(serviceId: CallsignValuePrefixer::class),
                    ],
                )
                ->tag(name: 'keycloak.local_user_mapper');
        }
    }

    private function eventsNode(): ArrayNodeDefinition
    {
        $node = new TreeBuilder('events')->getRootNode();
        $node
            ->info('Keycloak events from keycloak-event-delivery (TDD-004 §4.9). Off unless enabled.')
            ->canBeEnabled()
            ->children()
                ->scalarNode('path')->defaultValue('/keycloak/events')->cannotBeEmpty()->end()
                ->arrayNode('secrets')
                    ->info('Webhook secrets: the current one and, while rotating, the previous one. Empty: no route.')
                    ->performNoDeepMerging()
                    ->stringPrototype()->cannotBeEmpty()->end()
                    ->defaultValue([])
                ->end()
                ->integerNode('tolerance')->info('Replay window, seconds.')->min(1)->max(3600)->defaultValue(300)->end()
                ->scalarNode('dedupe_pool')->info('Cache pool for event ids. Default: cache_pool.')
                    ->defaultNull()
                ->end()
                ->integerNode('dedupe_ttl')
                    ->info('Seconds an id is remembered; longer than the extension retries (about 3 days).')
                    ->min(60)->defaultValue(KeycloakEventHandler::DEFAULT_DEDUPE_TTL)
                ->end()
                ->scalarNode('messenger_bus')
                    ->info('Dispatch events to this Messenger bus instead of the event dispatcher.')
                    ->defaultNull()
                ->end()
                ->scalarNode('lock_factory')
                    ->info('A symfony/lock LockFactory for catch-up and reconcile runs. Default: lock.factory if any.')
                    ->defaultNull()
                ->end()
                ->integerNode('lock_ttl')
                    ->info('Seconds a run holds its lock at most, so a crashed run does not hold it for ever.')
                    ->min(1)->defaultValue(900)
                ->end()
                ->scalarNode('status_store')->info('A JobStatusStoreInterface service for the last runs.')
                    ->defaultNull()
                ->end()
                ->scalarNode('status_pool')
                    ->info('Without status_store: a persistent cache pool. Default: catch_up.cursor_pool, cache_pool.')
                    ->defaultNull()
                ->end()
                ->arrayNode('catch_up')
                    ->info("keycloak:events:catch-up over Keycloak's stored events (ADR 0015, Keycloak 26.8+).")
                    ->canBeEnabled()
                    ->children()
                        ->scalarNode('realm')->info('Default: client_realm.')->defaultNull()->end()
                        ->scalarNode('client_id')->info('A client with only view-events (and kc-admin-api).')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('client_secret')->defaultNull()->end()
                        ->integerNode('overlap_ms')->min(0)->defaultValue(KeycloakEventFeed::DEFAULT_OVERLAP_MS)->end()
                        ->scalarNode('cursor_store')->info('A CatchUpCursorStoreInterface service.')
                            ->defaultNull()
                        ->end()
                        ->scalarNode('cursor_pool')
                            ->info('Without cursor_store: a persistent cache pool for the cursor. Default: cache_pool.')
                            ->defaultNull()
                        ->end()
                    ->end()
                    ->validate()
                        ->ifTrue(static fn(array $v): bool => $v['enabled'] === true
                            && (!is_string($v['client_id']) || $v['client_id'] === ''
                                || !is_string($v['client_secret']) || $v['client_secret'] === ''))
                        ->thenInvalid('events.catch_up needs client_id and client_secret.')
                    ->end()
                ->end()
                ->arrayNode('reconcile')
                    ->addDefaultsIfNotSet()
                    ->children()
                        ->scalarNode('realm')->info('Default: client_realm.')->defaultNull()->end()
                        ->scalarNode('local_user_iterator')->info('A LocalUserIteratorInterface service.')
                            ->defaultNull()
                        ->end()
                    ->end()
                ->end()
            ->end()
        ;

        return $node;
    }

    /**
     * @param BridgeConfig $config
     */
    private function loadEvents(array $config, ServicesConfigurator $services): void
    {
        $events = $config['events'];
        $pool = static function (?string $id) use ($config): ReferenceConfigurator {
            $id ??= $config['cache_pool'];
            if ($id === null) {
                throw new InvalidConfigurationException(
                    'keycloak_bridge.events needs a cache pool: set events.dedupe_pool, events.catch_up.cursor_pool '
                    . 'or cache_pool.',
                );
            }

            return service(serviceId: $id);
        };

        $sink = $events['messenger_bus'] !== null
            ? inline_service(class: MessengerEventSink::class)
                ->args(arguments: [service(serviceId: $events['messenger_bus'])])
            : inline_service(class: Psr14EventSink::class)
                ->args(arguments: [service(serviceId: 'event_dispatcher')]);
        $services
            ->set(id: KeycloakEventHandler::class)
            ->args(arguments: [$pool($events['dedupe_pool']), $sink, $events['dedupe_ttl']]);

        if ($events['secrets'] !== []) {
            $services
                ->set(id: WebhookRequestHandler::class)
                ->args(arguments: [
                    inline_service(class: WebhookSignatureVerifier::class)
                        ->args(arguments: [service(serviceId: 'clock')->nullOnInvalid(), $events['tolerance']]),
                    $events['secrets'],
                    service(serviceId: KeycloakEventHandler::class),
                    is_string($config['logger_service']) ? service(serviceId: $config['logger_service']) : null,
                ]);

            $services
                ->set(id: KeycloakEventWebhookController::class)
                ->args(arguments: [service(serviceId: WebhookRequestHandler::class)])
                ->public()
                ->tag(name: 'controller.service_arguments');

            $services
                ->set(id: EventsRouteLoader::class)
                ->args(arguments: [$events['path']])
                ->tag(name: 'routing.loader');
        }

        if ($events['status_store'] !== null) {
            $services->alias(id: JobStatusStoreInterface::class, referencedId: $events['status_store']);
        } else {
            $services
                ->set(id: CacheJobStatusStore::class)
                ->args(arguments: [$pool($events['status_pool'] ?? $events['catch_up']['cursor_pool'])]);
            $services->alias(id: JobStatusStoreInterface::class, referencedId: CacheJobStatusStore::class);
        }

        $services
            ->set(id: JobRunner::class)
            ->factory(factory: JobRunnerFactory::create(...))
            ->args(arguments: [
                service(serviceId: JobStatusStoreInterface::class),
                $events['lock_factory'] !== null
                    ? service(serviceId: $events['lock_factory'])
                    : service(serviceId: 'lock.factory')->nullOnInvalid(),
                $events['lock_ttl'],
                service(serviceId: 'clock')->nullOnInvalid(),
                service(serviceId: 'logger')->nullOnInvalid(),
            ]);

        $catchUpRealm = $events['catch_up']['realm'] ?? $config['client_realm'];
        $reconcileRealm = $events['reconcile']['realm'] ?? $config['client_realm'];
        $services
            ->set(id: EventsStatusCommand::class)
            ->args(arguments: [service(serviceId: JobRunner::class), $catchUpRealm, $reconcileRealm])
            ->tag(name: 'console.command');

        $services
            ->set(id: EventsReconciler::class)
            ->args(arguments: [
                service(serviceId: KeycloakHttpClientInterface::class),
                service(serviceId: KeycloakEventHandler::class),
                $events['reconcile']['local_user_iterator'] !== null
                    ? service(serviceId: $events['reconcile']['local_user_iterator'])
                    : null,
            ]);

        $services
            ->set(id: EventsReconcileCommand::class)
            ->args(arguments: [
                service(serviceId: EventsReconciler::class),
                $reconcileRealm,
                service(serviceId: JobRunner::class),
            ])
            ->tag(name: 'console.command');

        $catchUp = $events['catch_up'];
        if (!$catchUp['enabled']) {
            return;
        }

        $realm = $catchUpRealm;
        $services
            ->set(id: 'keycloak_bridge.events.store_client', class: EventStoreHttpClientInterface::class)
            ->factory(factory: [service(serviceId: KeycloakHttpClientFactory::class), 'createEventStoreHttpClient'])
            ->args(arguments: [
                inline_service(class: KeycloakClientConfig::class)->args(arguments: [
                    $config['base_url'],
                    $realm,
                    $catchUp['client_id'],
                    $catchUp['client_secret'],
                ]),
                $this->httpServiceRef($config['http_client_service'], ClientInterface::class),
                $this->httpServiceRef($config['request_factory_service'], RequestFactoryInterface::class),
                $this->httpServiceRef($config['stream_factory_service'], StreamFactoryInterface::class),
                $config['cache_pool'] !== null ? service(serviceId: $config['cache_pool'])->nullOnInvalid() : null,
            ]);

        $services
            ->set(id: KeycloakEventFeed::class)
            ->args(arguments: [service(serviceId: 'keycloak_bridge.events.store_client'), $catchUp['overlap_ms']]);

        if ($catchUp['cursor_store'] !== null) {
            $services->alias(id: CatchUpCursorStoreInterface::class, referencedId: $catchUp['cursor_store']);
        } else {
            $services
                ->set(id: CacheCatchUpCursorStore::class)
                ->args(arguments: [$pool($catchUp['cursor_pool'])]);
            $services->alias(id: CatchUpCursorStoreInterface::class, referencedId: CacheCatchUpCursorStore::class);
        }

        $services
            ->set(id: EventsCatchUp::class)
            ->args(arguments: [
                service(serviceId: KeycloakEventFeed::class),
                service(serviceId: CatchUpCursorStoreInterface::class),
                service(serviceId: KeycloakEventHandler::class),
            ]);

        $services
            ->set(id: EventsCatchUpCommand::class)
            ->args(arguments: [service(serviceId: EventsCatchUp::class), $realm, service(serviceId: JobRunner::class)])
            ->tag(name: 'console.command');
    }

    private function httpServiceRef(?string $configured, string $default): ReferenceConfigurator
    {
        return service(serviceId: $configured ?? $default);
    }
}
