<?php

declare(strict_types=1);

namespace Nowo\QrCodeBundle\Tests\Unit\DependencyInjection;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use LogicException;
use Nowo\QrCodeBundle\Config\ProfileResolver;
use Nowo\QrCodeBundle\DependencyInjection\NowoQrCodeExtension;
use Nowo\QrCodeBundle\Enum\CssFramework;
use Nowo\QrCodeBundle\Service\QrCodeService;
use Nowo\QrCodeBundle\Twig\Component\QrCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Reference;

final class NowoQrCodeExtensionTest extends TestCase
{
    private NowoQrCodeExtension $extension;

    protected function setUp(): void
    {
        $this->extension = new NowoQrCodeExtension();
    }

    public function testAlias(): void
    {
        $this->assertSame('nowo_qr_code', $this->extension->getAlias());
    }

    public function testLoadRegistersServicesAndParameters(): void
    {
        $container = new ContainerBuilder();
        $this->extension->load([], $container);

        $this->assertTrue($container->hasDefinition(QrCodeService::class));
        $this->assertTrue($container->hasDefinition(ProfileResolver::class));
        $this->assertTrue($container->hasDefinition(QrCode::class));
        $this->assertSame('default', $container->getParameter('nowo_qr_code.default_profile'));
        $this->assertSame(300, $container->getParameter('nowo_qr_code.size'));
        $this->assertSame(10, $container->getParameter('nowo_qr_code.margin'));
        $this->assertSame('high', $container->getParameter('nowo_qr_code.error_correction'));
        $this->assertSame([], $container->getParameter('nowo_qr_code.url_allowlist'));
        $this->assertFalse($container->getParameter('nowo_qr_code.url_allowlist_required'));
        $this->assertSame([], $container->getParameter('nowo_qr_code.url_allowlist_ceiling'));
        $this->assertSame('%nowo_qr_code.url_allowlist_ceiling%', $container->getDefinition(ProfileResolver::class)->getArgument('$urlAllowlistCeiling'));
        $this->assertNull($container->getParameter('nowo_qr_code.web_ui.layout_template'));
        $this->assertSame([], $container->getParameter('nowo_qr_code.web_ui.templates'));
        $this->assertNull($container->getParameter('nowo_qr_code.web_ui.css_framework'));
    }

    public function testProfileProviderAndMappingSwitch(): void
    {
        $container = new ContainerBuilder();
        $this->extension->load([['profile_provider' => 'app.qr_profiles']], $container);

        $argument = $container->getDefinition(ProfileResolver::class)->getArgument('$profileProvider');
        $this->assertInstanceOf(Reference::class, $argument);
        $this->assertSame('app.qr_profiles', (string) $argument);
        $this->assertFalse($container->getDefinition(ProfileResolver::class)->getArgument('$yamlFallback'), 'host provider: fail closed');
        $this->assertFalse($container->hasParameter(NowoQrCodeExtension::MAPPING_ENABLED_PARAMETER), 'no Doctrine: the entity is not mapped');

        $withDoctrine = new ContainerBuilder();
        $withDoctrine->registerExtension(new class extends Extension {
            public function load(array $configs, ContainerBuilder $container): void
            {
            }

            public function getAlias(): string
            {
                return 'doctrine';
            }
        });
        $this->extension->load([], $withDoctrine);
        $this->assertNull($withDoctrine->getDefinition(ProfileResolver::class)->getArgument('$profileProvider'));
        $this->assertTrue($withDoctrine->getParameter(NowoQrCodeExtension::MAPPING_ENABLED_PARAMETER), 'standard host: mapped as before');

        // In a kernel load() runs in a container that holds only this extension: DoctrineBundle is seen in kernel.bundles.
        $kernelHost = new ContainerBuilder();
        $kernelHost->setParameter('kernel.bundles', ['DoctrineBundle' => DoctrineBundle::class]);
        $this->extension->load([], $kernelHost);
        $this->assertTrue($kernelHost->getParameter(NowoQrCodeExtension::MAPPING_ENABLED_PARAMETER), 'standard host with use_database_config off: mapped as before');
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function allowUnauthenticatedKernels(): iterable
    {
        yield 'dev debug' => ['dev', true, true];
        yield 'test without debug' => ['test', false, true];
        yield 'prod' => ['prod', true, false];
        yield 'staging without debug' => ['staging', false, false];
    }

    #[DataProvider('allowUnauthenticatedKernels')]
    public function testAllowUnauthenticatedIsRefusedInProduction(string $environment, bool $debug, bool $allowed): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', $environment);
        $container->setParameter('kernel.debug', $debug);
        if (!$allowed) {
            $this->expectException(LogicException::class);
            $this->expectExceptionMessage('dev/demo switch');
        }

        $this->extension->load([['use_database_config' => true, 'security' => ['allow_unauthenticated' => true]]], $container);

        $this->assertTrue($container->hasDefinition('nowo_qr_code.access_checker.allow_all'));
    }

    public function testLoadNormalizesBootstrapAliasToBootstrap5(): void
    {
        $container = new ContainerBuilder();
        $this->extension->load([[
            'web_ui' => [
                'css_framework' => 'bootstrap',
            ],
        ]], $container);

        $this->assertSame(CssFramework::Bootstrap5->value, $container->getParameter('nowo_qr_code.web_ui.css_framework'));
    }

    public function testPrependAddsTwigGlobals(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension($this->createExtension('twig'));
        $container->registerExtension(new NowoQrCodeExtension());
        $container->loadFromExtension('nowo_qr_code', [
            'web_ui' => [
                'layout_template' => 'base.html.twig',
                'css_framework'   => 'bootstrap5',
            ],
        ]);

        (new NowoQrCodeExtension())->prepend($container);

        self::assertSame([
            [
                'globals' => [
                    'nowo_qr_code_layout_template' => 'base.html.twig',
                    'nowo_qr_code_css_framework'   => 'bootstrap5',
                ],
            ],
        ], $container->getExtensionConfig('twig'));
    }

    public function testPrependEscapesAtSignInLayoutTemplateForDependencyInjection(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension($this->createExtension('twig'));
        $container->registerExtension(new NowoQrCodeExtension());
        $container->loadFromExtension('nowo_qr_code', [
            'web_ui' => [
                'layout_template' => '@App/admin/layout.html.twig',
            ],
        ]);

        (new NowoQrCodeExtension())->prepend($container);

        $twigConfig = $container->getExtensionConfig('twig');
        self::assertSame(
            '@@App/admin/layout.html.twig',
            $twigConfig[0]['globals']['nowo_qr_code_layout_template'],
        );
    }

    public function testPrependNormalizesBootstrapAliasInTwigGlobal(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension($this->createExtension('twig'));
        $container->registerExtension(new NowoQrCodeExtension());
        $container->loadFromExtension('nowo_qr_code', [
            'web_ui' => [
                'css_framework' => 'bootstrap',
            ],
        ]);

        (new NowoQrCodeExtension())->prepend($container);

        $twigConfig = $container->getExtensionConfig('twig');
        self::assertSame(
            CssFramework::Bootstrap5->value,
            $twigConfig[0]['globals']['nowo_qr_code_css_framework'],
        );
    }

    public function testPrependIsNoOpWithoutTwigExtension(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension(new NowoQrCodeExtension());
        $container->loadFromExtension('nowo_qr_code', []);

        (new NowoQrCodeExtension())->prepend($container);

        self::assertSame([], $container->getExtensionConfig('twig'));
    }

    public function testPrependSeedsFormKitDefaultsWhenMissing(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension($this->createExtension('nowo_form_kit'));
        $container->registerExtension(new NowoQrCodeExtension());
        $container->loadFromExtension('nowo_qr_code', []);
        $container->loadFromExtension('nowo_form_kit', [
            'profiles' => 'not-an-array',
        ]);

        (new NowoQrCodeExtension())->prepend($container);

        $seed = $container->getExtensionConfig('nowo_form_kit')[0];
        self::assertSame('bootstrap', $seed['css_framework']);
        self::assertArrayHasKey('qr_code', $seed['profiles']);
        self::assertSame('qr_code', $seed['profiles']['qr_code']['alias']);
        self::assertSame('NowoQrCodeBundle', $seed['profiles']['qr_code']['translation_domain']);
    }

    public function testPrependDoesNotOverrideHostFormKitCssOrQrCodeProfile(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension($this->createExtension('nowo_form_kit'));
        $container->registerExtension(new NowoQrCodeExtension());
        $container->loadFromExtension('nowo_qr_code', []);
        $container->loadFromExtension('nowo_form_kit', [
            'css_framework' => 'tailwind',
            'profiles'      => [
                'qr_code' => [
                    'alias' => 'host_qr',
                ],
            ],
        ]);

        (new NowoQrCodeExtension())->prepend($container);

        self::assertSame([
            [
                'css_framework' => 'tailwind',
                'profiles'      => [
                    'qr_code' => [
                        'alias' => 'host_qr',
                    ],
                ],
            ],
        ], $container->getExtensionConfig('nowo_form_kit'));
    }

    public function testPrependSeedsOnlyMissingFormKitProfileWhenCssIsSet(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension($this->createExtension('nowo_form_kit'));
        $container->registerExtension(new NowoQrCodeExtension());
        $container->loadFromExtension('nowo_qr_code', []);
        $container->loadFromExtension('nowo_form_kit', [
            'css_framework' => 'bootstrap5',
        ]);

        (new NowoQrCodeExtension())->prepend($container);

        $seed = $container->getExtensionConfig('nowo_form_kit')[0];
        self::assertArrayNotHasKey('css_framework', $seed);
        self::assertArrayHasKey('qr_code', $seed['profiles']);
    }

    public function testPrependSeedsUiKitDefaultsFromWebUi(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension($this->createExtension('nowo_ui_kit'));
        $container->registerExtension(new NowoQrCodeExtension());
        $container->loadFromExtension('nowo_qr_code', [
            'web_ui' => [
                'css_framework' => 'bootstrap',
            ],
        ]);
        // Non-array host entries are ignored when detecting existing UiKit keys.
        $extensionConfigs         = new ReflectionProperty(ContainerBuilder::class, 'extensionConfigs');
        $configs                  = $extensionConfigs->getValue($container);
        $configs['nowo_ui_kit'][] = 'not-an-array';
        $extensionConfigs->setValue($container, $configs);

        (new NowoQrCodeExtension())->prepend($container);

        self::assertSame(['css_framework' => 'bootstrap5'], $container->getExtensionConfig('nowo_ui_kit')[0]);
    }

    public function testPrependSeedsNothingWithoutTheDeprecatedCssFramework(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension($this->createExtension('nowo_ui_kit'));
        $container->registerExtension(new NowoQrCodeExtension());
        $container->loadFromExtension('nowo_qr_code', []);

        (new NowoQrCodeExtension())->prepend($container);

        self::assertSame([], $container->getExtensionConfig('nowo_ui_kit'));
    }

    public function testPrependKeepsTheHostUiKitCssFramework(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension($this->createExtension('nowo_ui_kit'));
        $container->registerExtension(new NowoQrCodeExtension());
        $container->loadFromExtension('nowo_qr_code', [
            'web_ui' => [
                'css_framework' => 'tailwind',
            ],
        ]);
        $container->loadFromExtension('nowo_ui_kit', [
            'css_framework' => 'tabler',
        ]);

        (new NowoQrCodeExtension())->prepend($container);

        self::assertSame([['css_framework' => 'tabler']], $container->getExtensionConfig('nowo_ui_kit'));
    }

    public function testPrependDoesNotOverrideHostUiKitWhenFullyConfigured(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension($this->createExtension('nowo_ui_kit'));
        $container->registerExtension(new NowoQrCodeExtension());
        $container->loadFromExtension('nowo_qr_code', []);
        $container->loadFromExtension('nowo_ui_kit', [
            'css_framework' => 'foundation',
            'icon_set'      => 'fontawesome',
        ]);

        (new NowoQrCodeExtension())->prepend($container);

        self::assertSame([
            [
                'css_framework' => 'foundation',
                'icon_set'      => 'fontawesome',
            ],
        ], $container->getExtensionConfig('nowo_ui_kit'));
    }

    public function testPrependSeedsOnlyMissingUiKitCssFramework(): void
    {
        $container = new ContainerBuilder();
        $container->registerExtension($this->createExtension('nowo_ui_kit'));
        $container->registerExtension(new NowoQrCodeExtension());
        $container->loadFromExtension('nowo_qr_code', [
            'web_ui' => [
                'css_framework' => 'custom',
            ],
        ]);
        $container->loadFromExtension('nowo_ui_kit', [
            'icon_set' => 'heroicons',
        ]);

        (new NowoQrCodeExtension())->prepend($container);

        self::assertSame(['css_framework' => 'custom'], $container->getExtensionConfig('nowo_ui_kit')[0]);
    }

    private function createExtension(string $alias): Extension
    {
        return new class($alias) extends Extension {
            public function __construct(private readonly string $aliasName)
            {
            }

            public function load(array $configs, ContainerBuilder $container): void
            {
            }

            public function getAlias(): string
            {
                return $this->aliasName;
            }
        };
    }

    public function testLoadFlatLegacyConfig(): void
    {
        $container = new ContainerBuilder();
        $this->extension->load([[
            'size'             => 256,
            'margin'           => 4,
            'error_correction' => 'low',
            'url_allowlist'    => ['nowo.tech'],
        ]], $container);

        $this->assertSame(256, $container->getParameter('nowo_qr_code.size'));
        $this->assertSame(4, $container->getParameter('nowo_qr_code.margin'));
        $this->assertSame('low', $container->getParameter('nowo_qr_code.error_correction'));
        $this->assertSame(['nowo.tech'], $container->getParameter('nowo_qr_code.url_allowlist'));

        /** @var array<string, array{url_allowlist: list<string>}> $profiles */
        $profiles = $container->getParameter('nowo_qr_code.profiles');
        $this->assertSame(['nowo.tech'], $profiles['default']['url_allowlist']);
    }

    public function testLoadNamedProfiles(): void
    {
        $container = new ContainerBuilder();
        $this->extension->load([[
            'default_profile' => 'wallet',
            'profiles'        => [
                'default' => ['size' => 300],
                'wallet'  => [
                    'size'          => 200,
                    'url_allowlist' => ['pay.google.com'],
                ],
            ],
        ]], $container);

        $this->assertSame('wallet', $container->getParameter('nowo_qr_code.default_profile'));
        $this->assertSame(200, $container->getParameter('nowo_qr_code.size'));
        $this->assertSame(['pay.google.com'], $container->getParameter('nowo_qr_code.url_allowlist'));
    }

    public function testLoadSetsUrlAllowlistRequiredParameter(): void
    {
        $container = new ContainerBuilder();
        $this->extension->load([['url_allowlist_required' => true]], $container);

        $this->assertTrue($container->getParameter('nowo_qr_code.url_allowlist_required'));
    }
}
