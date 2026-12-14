<?php

declare(strict_types=1);

namespace Nowo\QrCodeBundle\DependencyInjection;

use LogicException;
use Nowo\QrCodeBundle\Config\ProfileResolver;
use Nowo\QrCodeBundle\Controller\QrCodeProfileAdminController;
use Nowo\QrCodeBundle\DependencyInjection\Compiler\CommitTrackingPass;
use Nowo\QrCodeBundle\Enum\CssFramework;
use Nowo\QrCodeBundle\EventListener\QrCodeProfileConflictListener;
use Nowo\QrCodeBundle\Persistence\QrCodeProfileWriteUnit;
use Nowo\QrCodeBundle\Security\AllowAllQrCodeAccessChecker;
use Nowo\QrCodeBundle\Security\ConfigurableQrCodeAccessChecker;
use Nowo\QrCodeBundle\Security\QrCodeAccessCheckerInterface;
use Nowo\QrCodeBundle\Service\QrCodeProfileAdminService;
use Nowo\TransactionDoctrine\Symfony\Conflict\ConflictResponsePolicy;
use Nowo\TransactionDoctrine\WriteUnit\CommitLedger;
use Nowo\TransactionDoctrine\WriteUnit\Dbal\CommitTrackingMiddleware;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

use function array_key_exists;
use function class_exists;
use function is_array;
use function is_string;
use function sprintf;
use function str_starts_with;
use function trim;

/**
 * Dependency injection extension for the QR Code bundle.
 */
final class NowoQrCodeExtension extends Extension implements PrependExtensionInterface
{
    public function prepend(ContainerBuilder $container): void
    {
        $this->prependFormKitDefaults($container);
        if ($container->hasExtension('twig')) {
            $configs = $container->getExtensionConfig($this->getAlias());
            $config  = $this->processConfiguration(new Configuration(), $configs);

            $layoutTemplate = $config['web_ui']['layout_template'];
            // Escape leading "@" so DI does not treat Twig logical names as service refs.
            if (is_string($layoutTemplate) && str_starts_with($layoutTemplate, '@')) {
                $layoutTemplate = '@' . $layoutTemplate;
            }

            // Deprecated since 1.11 (REQ-UI-003: the pages extend UiKit scaffolds and read neither); kept for one minor
            // for host templates that still reference them.
            $container->prependExtensionConfig('twig', [
                'globals' => [
                    'nowo_qr_code_layout_template' => $layoutTemplate,
                    'nowo_qr_code_css_framework'   => $this->cssFramework($config['web_ui']['css_framework']) ?? CssFramework::Custom->value,
                ],
            ]);
        }

        $this->prependUiKitDefaults($container);
    }

    /**
     * When FormKit is installed, register the qr_code profile. Forms select it via #[FormKitConfig].
     */
    private function prependFormKitDefaults(ContainerBuilder $container): void
    {
        if (!$container->hasExtension('nowo_form_kit')) {
            return;
        }

        $hostHasCssFramework = false;
        $hostHasProfile      = false;
        foreach ($container->getExtensionConfig('nowo_form_kit') as $cfg) {
            /** @var array<string, mixed> $cfg */
            if (array_key_exists('css_framework', $cfg)) {
                $hostHasCssFramework = true;
            }
            $profiles = $cfg['profiles'] ?? null;
            if (is_array($profiles) && array_key_exists('qr_code', $profiles)) {
                $hostHasProfile = true;
            }
        }

        $seed = [];

        if (!$hostHasCssFramework) {
            $seed['css_framework'] = 'bootstrap';
        }

        if (!$hostHasProfile) {
            $seed['profiles'] = [
                'qr_code' => [
                    'alias'              => 'qr_code',
                    'translation_domain' => 'NowoQrCodeBundle',
                    // Placeholder / help convention keys only where the catalogue has them (no raw keys).
                    'convention_requires_translation' => true,
                    // REQ-UI-003: no framework utility classes in bundle markup; the host form theme (or this profile,
                    // which the host may redefine) styles the fields. `nowo-ui-input` is the UiKit semantic hook.
                    'defaults' => [
                        'attr'     => ['class' => 'nowo-ui-input'],
                        'row_attr' => [],
                    ],
                ],
            ];
        }

        if ($seed !== []) {
            $container->prependExtensionConfig('nowo_form_kit', $seed);
        }
    }

    /**
     * When UiKit is installed and the host set the deprecated web_ui.css_framework (REQ-UI-003: the CSS stack is
     * inherited from nowo_ui_kit), copy it to nowo_ui_kit.css_framework unless the host set that key there.
     */
    private function prependUiKitDefaults(ContainerBuilder $container): void
    {
        if (!$container->hasExtension('nowo_ui_kit')) {
            return;
        }

        foreach ($container->getExtensionConfig('nowo_ui_kit') as $cfg) {
            if (is_array($cfg) && array_key_exists('css_framework', $cfg)) {
                return;
            }
        }

        $config    = $this->processConfiguration(new Configuration(), $container->getExtensionConfig($this->getAlias()));
        $framework = $this->cssFramework($config['web_ui']['css_framework']);
        if ($framework !== null) {
            $container->prependExtensionConfig('nowo_ui_kit', ['css_framework' => $framework]);
        }
    }

    /**
     * Normalised deprecated web_ui.css_framework (bootstrap => bootstrap5), null when not set.
     */
    private function cssFramework(mixed $value): ?string
    {
        return is_string($value) ? CssFramework::from($value)->normalized()->value : null;
    }

    /** 1.15: real commits counted by {@see self::COMMIT_TRACKING_MIDDLEWARE}, read by the conflict answer. */
    public const COMMIT_LEDGER_SERVICE = 'nowo_qr_code.commit_ledger';

    /** 1.15: transaction-doctrine's commit-tracking DBAL middleware (scoped by {@see CommitTrackingPass}). */
    public const COMMIT_TRACKING_MIDDLEWARE = 'nowo_qr_code.commit_tracking_middleware';

    /** 1.15: container parameter holding `conflict_response.commit_tracking` (bundle, all or off). */
    public const COMMIT_TRACKING_PARAMETER = 'nowo_qr_code.conflict_response.commit_tracking';

    /** Defined when the bundle entity is mapped (1.13): Symfony's mapping pass is skipped otherwise. */
    public const MAPPING_ENABLED_PARAMETER = 'nowo_qr_code.doctrine.mapping_enabled';

    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config        = $this->processConfiguration($configuration, $configs);

        $defaultProfile = $config['default_profile'];
        $default        = $config['profiles'][$defaultProfile];
        $cssFramework   = $this->cssFramework($config['web_ui']['css_framework']);

        $config['web_ui']['css_framework'] = $cssFramework;

        $container->setParameter('nowo_qr_code.config', $config);
        $container->setParameter('nowo_qr_code.default_profile', $defaultProfile);
        $container->setParameter('nowo_qr_code.profiles', $config['profiles']);
        $container->setParameter('nowo_qr_code.size', $default['size']);
        $container->setParameter('nowo_qr_code.margin', $default['margin']);
        $container->setParameter('nowo_qr_code.error_correction', $default['error_correction']);
        $container->setParameter('nowo_qr_code.url_allowlist', $default['url_allowlist']);
        $container->setParameter('nowo_qr_code.url_allowlist_required', $config['url_allowlist_required']);
        $container->setParameter('nowo_qr_code.url_allowlist_ceiling', $config['url_allowlist_ceiling']);
        $container->setParameter('nowo_qr_code.use_database_config', $config['use_database_config']);
        $container->setParameter('nowo_qr_code.doctrine.table_prefix', $config['doctrine']['table_prefix']);
        $container->setParameter('nowo_qr_code.doctrine.entity_manager', $config['doctrine']['entity_manager']);
        $container->setParameter('nowo_qr_code.security.access_roles', $config['security']['access_roles']);
        $container->setParameter('nowo_qr_code.security.access_checker', $config['security']['access_checker']);
        $container->setParameter('nowo_qr_code.security.allow_unauthenticated', $config['security']['allow_unauthenticated']);
        $container->setParameter('nowo_qr_code.web_ui.layout_template', $config['web_ui']['layout_template']);
        $container->setParameter('nowo_qr_code.web_ui.templates', $config['web_ui']['templates']);
        $container->setParameter('nowo_qr_code.web_ui.css_framework', $cssFramework);
        $container->setParameter('nowo_qr_code.web_ui.list_page_size', $config['web_ui']['list_page_size']);

        $loader = new YamlFileLoader($container, new FileLocator(__DIR__ . '/../Resources/config'));
        $loader->load('services.yaml');

        if (class_exists(AsTwigComponent::class)) {
            $loader->load('services_twig_component.yaml');
        }

        // 1.13 (rule 8): the bundle entity is mapped only when Doctrine ORM is configured (standard hosts: unchanged)
        // or the profile table is used; a host without DoctrineBundle boots even with doctrine/orm installed.
        if ($config['use_database_config'] || $this->hasDoctrineBundle($container)) {
            $container->setParameter(self::MAPPING_ENABLED_PARAMETER, true);
        }

        $profileProvider = $config['profile_provider'];
        if (is_string($profileProvider) && trim($profileProvider) !== '') {
            // 1.13 (rule 8): profiles from the host's port, no Doctrine.
            // Fail closed (audit LR-Q-L1): a name the provider does not return never falls back to a YAML profile.
            $container->getDefinition(ProfileResolver::class)
                ->setArgument('$profileProvider', new Reference($profileProvider))
                ->setArgument('$yamlFallback', false);
        }

        if ($config['use_database_config']) {
            if (
                !$config['security']['allow_unauthenticated']
                && !$this->isSecurityBundleAvailable($container)
            ) {
                throw new LogicException('NowoQrCodeBundle admin UI requires symfony/security-bundle when security.allow_unauthenticated is false.');
            }

            // Requires doctrine/orm + doctrine/doctrine-bundle (see composer suggest).
            $loader->load('services_database.yaml');
            $this->registerAccessChecker($container, $config['security']);

            $entityManager = $config['doctrine']['entity_manager'];
            if (is_string($entityManager)) {
                // 1.12.0 (audit LD-QR-M1): the admin reads and writes profile rows through their own manager.
                $reference = new Reference(sprintf('doctrine.orm.%s_entity_manager', $entityManager));
                $container->getDefinition(QrCodeProfileAdminService::class)->setArgument('$entityManager', $reference);
                $container->getDefinition(QrCodeProfileAdminController::class)->setArgument('$entityManager', $reference);
                $container->getDefinition(QrCodeProfileWriteUnit::class)->setArgument('$entityManager', $reference);
            }

            $this->registerConflictAnswer($container, $config['conflict_response']);

            $tablePrefix = (string) $config['doctrine']['table_prefix'];
            if ($tablePrefix !== '') {
                $definition = new Definition(TablePrefixListener::class, [$tablePrefix]);
                $definition->addTag('doctrine.event_listener', ['event' => 'loadClassMetadata']);
                $container->setDefinition(TablePrefixListener::class, $definition);
            }
        }
    }

    /**
     * 1.15 (REQ-RUNTIME-003 rule 6): 409 (or 503) + CONFLICT_001 / CONFLICT_002 instead of a 500 for lock conflicts on
     * the profile admin. Unset options follow transaction-doctrine's policy service when its bundle is registered.
     *
     * Commit tracking (`conflict_response.commit_tracking`): `bundle` (default) and `all` register transaction-doctrine's
     * commit-tracking middleware; {@see CommitTrackingPass} scopes it to the bundle's connection (`bundle`), or drops it
     * and reuses transaction-doctrine's own ledger when that bundle's `commit_detection` is on. `off` registers neither
     * the ledger nor the middleware.
     *
     * @param array{status: int|null, retry_after: int|null, commit_tracking: string} $conflictResponse
     */
    private function registerConflictAnswer(ContainerBuilder $container, array $conflictResponse): void
    {
        $container->setParameter(self::COMMIT_TRACKING_PARAMETER, $conflictResponse['commit_tracking']);
        $tracking = $conflictResponse['commit_tracking'] !== 'off';
        if ($tracking) {
            $container->setDefinition(self::COMMIT_LEDGER_SERVICE, new Definition(CommitLedger::class));
            $container->setDefinition(self::COMMIT_TRACKING_MIDDLEWARE, (new Definition(CommitTrackingMiddleware::class, [new Reference(self::COMMIT_LEDGER_SERVICE)]))
                ->addTag('doctrine.middleware'));
        }

        $policy = $conflictResponse['status'] === null && $conflictResponse['retry_after'] === null
            ? new Reference(ConflictResponsePolicy::class, ContainerInterface::NULL_ON_INVALID_REFERENCE)
            : new Definition(ConflictResponsePolicy::class, [
                $conflictResponse['status'] ?? ConflictResponsePolicy::STATUS_CONFLICT,
                $conflictResponse['retry_after'] ?? ConflictResponsePolicy::DEFAULT_RETRY_AFTER,
            ]);

        $container->setDefinition(QrCodeProfileConflictListener::class, (new Definition(QrCodeProfileConflictListener::class, [
            $policy,
            $tracking ? new Reference(self::COMMIT_LEDGER_SERVICE) : null,
            new Reference('request_stack', ContainerInterface::NULL_ON_INVALID_REFERENCE),
        ]))
            ->addTag('kernel.event_listener', ['event' => KernelEvents::REQUEST, 'method' => 'onRequest', 'priority' => QrCodeProfileConflictListener::REQUEST_PRIORITY])
            ->addTag('kernel.event_listener', ['event' => KernelEvents::EXCEPTION, 'method' => 'onException', 'priority' => QrCodeProfileConflictListener::PRIORITY]));
    }

    /**
     * DoctrineBundle is registered (`kernel.bundles`; load() runs in a container holding only this extension).
     */
    private function hasDoctrineBundle(ContainerBuilder $container): bool
    {
        $bundles = $container->hasParameter('kernel.bundles') ? $container->getParameter('kernel.bundles') : [];

        return (is_array($bundles) && isset($bundles['DoctrineBundle'])) || $container->hasExtension('doctrine');
    }

    public function getAlias(): string
    {
        return 'nowo_qr_code';
    }

    /**
     * @param array{access_checker: ?string, access_roles: list<string>, allow_unauthenticated: bool} $security
     */
    private function registerAccessChecker(ContainerBuilder $container, array $security): void
    {
        if ($security['allow_unauthenticated']) {
            $this->refuseAllowUnauthenticatedInProduction($container);
            $accessCheckerId = 'nowo_qr_code.access_checker.allow_all';
            $container->setDefinition($accessCheckerId, new Definition(AllowAllQrCodeAccessChecker::class));
            $container->setAlias(QrCodeAccessCheckerInterface::class, $accessCheckerId);

            return;
        }

        $accessCheckerId = $security['access_checker'] ?? null;
        if (is_string($accessCheckerId) && $accessCheckerId !== '') {
            $container->setAlias(QrCodeAccessCheckerInterface::class, $accessCheckerId);

            return;
        }

        $hasAuthorizationChecker = $container->hasDefinition('security.authorization_checker')
            || $container->hasAlias('security.authorization_checker');

        $accessCheckerId = 'nowo_qr_code.access_checker.default';
        $definition      = new Definition(ConfigurableQrCodeAccessChecker::class);
        $definition->setArgument('$accessRoles', $security['access_roles']);
        if ($hasAuthorizationChecker) {
            $definition->setArgument('$authorizationChecker', new Reference('security.authorization_checker'));
        } else {
            $definition->setAutowired(true);
        }
        $container->setDefinition($accessCheckerId, $definition);
        $container->setAlias(QrCodeAccessCheckerInterface::class, $accessCheckerId);
    }

    /**
     * Prefer kernel.bundles: ContainerBuilder::hasExtension() can be false while SecurityBundle
     * is already registered (e.g. during early Flex cache:clear boots).
     */
    private function isSecurityBundleAvailable(ContainerBuilder $container): bool
    {
        if ($container->hasExtension('security')) {
            return true;
        }

        if (!$container->hasParameter('kernel.bundles')) {
            return false;
        }

        /** @var array<string, class-string> $bundles */
        $bundles = $container->getParameter('kernel.bundles');

        return isset($bundles['SecurityBundle']);
    }

    /**
     * `allow_unauthenticated` opens the QR code profile admin to anonymous users: a dev / demo switch, refused in the prod environment and in
     * any non-debug kernel outside the test environments (test*), as in ContactFormBundle.
     */
    private function refuseAllowUnauthenticatedInProduction(ContainerBuilder $container): void
    {
        $environment = $container->hasParameter('kernel.environment') ? $container->getParameter('kernel.environment') : '';
        $environment = is_string($environment) ? $environment : '';
        $debug       = $container->hasParameter('kernel.debug') ? (bool) $container->getParameter('kernel.debug') : true;

        if ($environment === 'prod' || (!$debug && !str_starts_with($environment, 'test'))) {
            throw new LogicException('nowo_qr_code.security.allow_unauthenticated is a dev/demo switch: it opens the QR code profile admin to anonymous users and is refused in the prod environment and in non-debug kernels (test* environments excepted).');
        }
    }
}
