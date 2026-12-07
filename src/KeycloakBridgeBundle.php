<?php

declare(strict_types=1);

namespace Apacheborys\SymfonyKeycloakBridgeBundle;

use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClient;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientFactory;
use Apacheborys\KeycloakPhpClient\Http\KeycloakHttpClientInterface;
use Apacheborys\KeycloakPhpClient\Mapper\LocalKeycloakUserBridgeMapperInterface;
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
use Apacheborys\SymfonyKeycloakBridgeBundle\Factory\UserEntityConfigFactory;
use Apacheborys\SymfonyKeycloakBridgeBundle\Mapper\CallsignedLocalUserMapper;
use Apacheborys\SymfonyKeycloakBridgeBundle\Mapper\LocalEntityMapper;
use Apacheborys\SymfonyKeycloakBridgeBundle\Model\UserEntityConfig;
use Apacheborys\SymfonyKeycloakBridgeBundle\Security\KeycloakJwtAuthenticator;
use Apacheborys\SymfonyKeycloakBridgeBundle\Service\Internal\CallsignValuePrefixer;
use Apacheborys\SymfonyKeycloakBridgeBundle\Service\KeycloakBootstrapper;
use Override;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;
use function Symfony\Component\DependencyInjection\Loader\Configurator\tagged_iterator;

final class KeycloakBridgeBundle extends AbstractBundle
{
    #[Override]
    public function configure(DefinitionConfigurator $definition): void
    {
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
                ->scalarNode('cache_pool')->defaultNull()->end()
                ->scalarNode('logger_service')->defaultNull()->end()
                ->integerNode('realm_list_ttl')->min(0)->defaultValue(3600)->end()
                ->arrayNode('security')
                    ->isRequired()
                    ->children()
                        ->arrayNode('allowed_issuers')
                            ->isRequired()
                            ->requiresAtLeastOneElement()
                            ->performNoDeepMerging()
                            ->validate()
                                ->ifTrue(static fn (array $values): bool => !array_is_list($values))
                                ->thenInvalid('Expected a list of strings.')
                            ->end()
                            ->variablePrototype()
                                ->validate()
                                    ->ifTrue(
                                        static fn (mixed $value): bool => !is_string($value) || trim($value) === '',
                                    )
                                    ->thenInvalid('Expected a non-blank string.')
                                ->end()
                            ->end()
                        ->end()
                        ->arrayNode('allowed_audiences')
                            ->isRequired()
                            ->requiresAtLeastOneElement()
                            ->performNoDeepMerging()
                            ->validate()
                                ->ifTrue(static fn (array $values): bool => !array_is_list($values))
                                ->thenInvalid('Expected a list of strings.')
                            ->end()
                            ->variablePrototype()
                                ->validate()
                                    ->ifTrue(
                                        static fn (mixed $value): bool => !is_string($value) || trim($value) === '',
                                    )
                                    ->thenInvalid('Expected a non-blank string.')
                                ->end()
                            ->end()
                        ->end()
                        ->booleanNode('expose_infrastructure_failure_status')->defaultTrue()->end()
                    ->end()
                ->end()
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
     * @param array{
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
     *  security: array{
     *      allowed_issuers: list<string>,
     *      allowed_audiences: list<string>,
     *      expose_infrastructure_failure_status: bool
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
     * } $config
     */
    #[Override]
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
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

        $cacheRef = is_string($config['cache_pool'])
            ? service(serviceId: $config['cache_pool'])
            : null;

        $loggerRef = is_string($config['logger_service'])
            ? service(serviceId: $config['logger_service'])
            : null;

        $services
            ->set(id: KeycloakClientConfig::class)
            ->args(
                arguments: [
                    $config['base_url'],
                    $config['client_realm'],
                    $config['client_id'],
                    $config['client_secret'],
                    $config['realm_list_ttl'],
                ]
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
                ]
            );

        $services->alias(id: KeycloakHttpClientInterface::class, referencedId: KeycloakHttpClient::class);

        $services->set(id: KeycloakServiceFactory::class);

        $services
            ->set(id: KeycloakService::class)
            ->factory(factory: [service(serviceId: KeycloakServiceFactory::class), 'create'])
            ->args(
                arguments: [
                    service(serviceId: KeycloakHttpClientInterface::class),
                    tagged_iterator(tag: 'keycloak.local_user_mapper'),
                    $loggerRef,
                ]
            );

        $services->alias(id: KeycloakServiceInterface::class, referencedId: KeycloakService::class);
        $services->alias(id: KeycloakUserManagementServiceInterface::class, referencedId: KeycloakService::class);
        $services->alias(
            id: KeycloakUserIdentifierAttributeServiceInterface::class,
            referencedId: KeycloakService::class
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
                ]
            );

        $services->alias(id: 'keycloak.jwt_authenticator', referencedId: KeycloakJwtAuthenticator::class);

        $services
            ->set(id: KeycloakBootstrapper::class)
            ->args(
                arguments: [
                    service(serviceId: KeycloakUserIdentifierAttributeServiceInterface::class),
                    service(serviceId: KeycloakHttpClientInterface::class),
                    tagged_iterator(tag: 'keycloak.user_entity_config'),
                ]
            );

        $services->alias(id: 'keycloak.bootstrapper', referencedId: KeycloakBootstrapper::class);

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
                    class: UserEntityConfig::class
                )
                ->factory(factory: [service(serviceId: UserEntityConfigFactory::class), 'create'])
                ->args(
                    arguments: [
                        $userEntityConfig['realm'],
                        $normalizedClassName,
                        $userEntityConfig['role']['allow_creation'],
                        $userEntityConfig['role']['prefix'],
                        $userEntityConfig['role']['suffix'],
                        $mapperClass,
                        $userEntityConfig['attributes_map'],
                    ]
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
                    ]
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
                    class: CallsignedLocalUserMapper::class
                )
                ->args(
                    arguments: [
                        service(serviceId: $mapperClass),
                        service(serviceId: CallsignValuePrefixer::class),
                    ]
                )
                ->tag(name: 'keycloak.local_user_mapper');
        }
    }
}
