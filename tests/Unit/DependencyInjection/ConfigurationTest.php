<?php

declare(strict_types=1);

namespace Nowo\QrCodeBundle\Tests\Unit\DependencyInjection;

use Nowo\QrCodeBundle\DependencyInjection\Configuration;
use Nowo\QrCodeBundle\Enum\CssFramework;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;

final class ConfigurationTest extends TestCase
{
    private Configuration $configuration;
    private Processor $processor;

    protected function setUp(): void
    {
        $this->configuration = new Configuration();
        $this->processor     = new Processor();
    }

    public function testGetConfigTreeBuilder(): void
    {
        $treeBuilder = $this->configuration->getConfigTreeBuilder();
        $this->assertSame('nowo_qr_code', $treeBuilder->buildTree()->getName());
    }

    public function testDefaultConfiguration(): void
    {
        $config = $this->processor->processConfiguration($this->configuration, []);

        $this->assertSame('default', $config['default_profile']);
        $this->assertArrayHasKey('default', $config['profiles']);
        $this->assertSame(300, $config['profiles']['default']['size']);
        $this->assertSame(10, $config['profiles']['default']['margin']);
        $this->assertSame('high', $config['profiles']['default']['error_correction']);
        $this->assertSame([], $config['profiles']['default']['url_allowlist']);
        $this->assertFalse($config['url_allowlist_required']);
        $this->assertFalse($config['use_database_config']);
        $this->assertSame('', $config['doctrine']['table_prefix']);
        $this->assertSame(['ROLE_ADMIN'], $config['security']['access_roles']);
        $this->assertFalse($config['security']['allow_unauthenticated']);
        $this->assertNull($config['web_ui']['layout_template']);
        $this->assertSame([], $config['web_ui']['templates']);
        $this->assertNull($config['web_ui']['css_framework']);
    }

    public function testConflictResponseDefaultsToNullAndAccepts409Or503(): void
    {
        $config = $this->processor->processConfiguration($this->configuration, []);
        self::assertSame(['status' => null, 'retry_after' => null, 'commit_tracking' => 'bundle'], $config['conflict_response']);

        $config = $this->processor->processConfiguration($this->configuration, [['conflict_response' => ['status' => 503, 'retry_after' => 3, 'commit_tracking' => 'off']]]);
        self::assertSame(['status' => 503, 'retry_after' => 3, 'commit_tracking' => 'off'], $config['conflict_response']);
    }

    public function testConflictResponseRejectsOtherStatuses(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('must be 409 or 503');

        $this->processor->processConfiguration($this->configuration, [['conflict_response' => ['status' => 500]]]);
    }

    public function testCommitTrackingRejectsUnknownModes(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->processor->processConfiguration($this->configuration, [['conflict_response' => ['commit_tracking' => 'host']]]);
    }

    public function testTheRemoved1xDefaultLayoutMapsToTheUiKitLayout(): void
    {
        $config = $this->processor->processConfiguration($this->configuration, [[
            'web_ui' => ['layout_template' => Configuration::LEGACY_DEFAULT_LAYOUT],
        ]]);

        $this->assertNull($config['web_ui']['layout_template']);
    }

    public function testPerPageTemplateOverrides(): void
    {
        $config = $this->processor->processConfiguration($this->configuration, [[
            'web_ui' => ['templates' => ['index' => 'admin/qr/index.html.twig', 'form' => 'admin/qr/form.html.twig']],
        ]]);

        $this->assertSame(['index' => 'admin/qr/index.html.twig', 'form' => 'admin/qr/form.html.twig'], $config['web_ui']['templates']);
    }

    public function testUnknownPerPageTemplateIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Unknown web_ui.templates page(s) "show"; known: index, form.');

        $this->processor->processConfiguration($this->configuration, [[
            'web_ui' => ['templates' => ['show' => 'x.html.twig']],
        ]]);
    }

    public function testWebUiCssFrameworkAccepted(): void
    {
        $config = $this->processor->processConfiguration($this->configuration, [[
            'web_ui' => [
                'layout_template' => 'base.html.twig',
                'css_framework'   => CssFramework::Tailwind->value,
            ],
            'profiles' => [
                'default' => [],
            ],
        ]]);

        $this->assertSame('base.html.twig', $config['web_ui']['layout_template']);
        $this->assertSame(CssFramework::Tailwind->value, $config['web_ui']['css_framework']);
    }

    public function testInvalidCssFrameworkIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->processor->processConfiguration($this->configuration, [[
            'web_ui' => [
                'css_framework' => 'material',
            ],
            'profiles' => [
                'default' => [],
            ],
        ]]);
    }

    public function testDatabaseConfigOptions(): void
    {
        $config = $this->processor->processConfiguration($this->configuration, [[
            'use_database_config' => true,
            'doctrine'            => ['table_prefix' => 'nowo_'],
            'security'            => [
                'access_roles'          => ['ROLE_SUPER_ADMIN'],
                'allow_unauthenticated' => true,
            ],
            'profiles' => [
                'default' => [],
            ],
        ]]);

        $this->assertTrue($config['use_database_config']);
        $this->assertSame('nowo_', $config['doctrine']['table_prefix']);
        $this->assertSame(['ROLE_SUPER_ADMIN'], $config['security']['access_roles']);
        $this->assertTrue($config['security']['allow_unauthenticated']);
    }

    public function testFlatLegacyConfigurationIsNormalizedIntoDefaultProfile(): void
    {
        $config = $this->processor->processConfiguration($this->configuration, [[
            'size'             => 400,
            'margin'           => 5,
            'error_correction' => 'medium',
            'url_allowlist'    => ['example.com'],
        ]]);

        $this->assertSame('default', $config['default_profile']);
        $this->assertSame(400, $config['profiles']['default']['size']);
        $this->assertSame(5, $config['profiles']['default']['margin']);
        $this->assertSame('medium', $config['profiles']['default']['error_correction']);
        $this->assertSame(['example.com'], $config['profiles']['default']['url_allowlist']);
    }

    public function testNamedProfiles(): void
    {
        $config = $this->processor->processConfiguration($this->configuration, [[
            'default_profile' => 'compact',
            'profiles'        => [
                'default' => [
                    'size' => 300,
                ],
                'compact' => [
                    'size'             => 128,
                    'margin'           => 2,
                    'error_correction' => 'low',
                    'url_allowlist'    => ['nowo.tech'],
                ],
            ],
        ]]);

        $this->assertSame('compact', $config['default_profile']);
        $this->assertSame(128, $config['profiles']['compact']['size']);
        $this->assertSame(['nowo.tech'], $config['profiles']['compact']['url_allowlist']);
    }

    public function testUrlAllowlistRequiredFlag(): void
    {
        $config = $this->processor->processConfiguration($this->configuration, [[
            'url_allowlist_required' => true,
        ]]);

        $this->assertTrue($config['url_allowlist_required']);
    }

    public function testUrlAllowlistCeilingDefaultsToEmptyAndAcceptsPatterns(): void
    {
        self::assertSame([], $this->processor->processConfiguration($this->configuration, [])['url_allowlist_ceiling']);

        $config = $this->processor->processConfiguration($this->configuration, [['url_allowlist_ceiling' => ['example.com', '#^cdn\\.example\\.org$#']]]);
        self::assertSame(['example.com', '#^cdn\\.example\\.org$#'], $config['url_allowlist_ceiling']);
    }

    public function testUrlAllowlistCeilingRejectsInvalidPatterns(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->processor->processConfiguration($this->configuration, [['url_allowlist_ceiling' => ['url#evil#']]]);
    }

    public function testUnknownDefaultProfileIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('default_profile "missing" must exist under profiles.');

        $this->processor->processConfiguration($this->configuration, [[
            'default_profile' => 'missing',
            'profiles'        => [
                'default' => [],
            ],
        ]]);
    }

    public function testProfileProviderAndDatabaseConfigAreExclusive(): void
    {
        self::assertSame('app.qr_profiles', $this->processor->processConfiguration($this->configuration, [['profile_provider' => 'app.qr_profiles']])['profile_provider']);

        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('profile_provider and use_database_config are exclusive');

        $this->processor->processConfiguration($this->configuration, [['profile_provider' => 'app.qr_profiles', 'use_database_config' => true]]);
    }

    public function testSizeMustBeWithinBounds(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->processor->processConfiguration($this->configuration, [[
            'profiles' => [
                'default' => ['size' => 32],
            ],
        ]]);
    }

    public function testInvalidErrorCorrectionIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->processor->processConfiguration($this->configuration, [[
            'profiles' => [
                'default' => ['error_correction' => 'invalid'],
            ],
        ]]);
    }

    public function testValidRegexAllowlistPatternsAreAccepted(): void
    {
        $patterns = ['#^cdn\\.example\\.com$#', 'url#^https://cdn\\.example\\.com/passes/#', 'example.com', 'example.com/app/'];
        $config   = $this->processor->processConfiguration($this->configuration, [[
            'url_allowlist' => $patterns,
        ]]);

        $this->assertSame($patterns, $config['profiles']['default']['url_allowlist']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function invalidRegexPatterns(): iterable
    {
        yield 'host regex with a slash' => ['#^https://good\\.com/#', 'match the host only'];
        yield 'unanchored full-URL regex' => ['url#good\\.com#', 'must use the # delimiter and be anchored'];
        yield 'host regex does not compile' => ['#^(cdn#', 'Invalid regex pattern'];
        yield 'nested quantifier' => ['#^(a+)+$#', 'Invalid regex pattern'];
        yield 'full-URL regex does not compile' => ['url#^(good#', 'Invalid regex pattern'];
    }

    #[DataProvider('invalidRegexPatterns')]
    public function testInvalidRegexAllowlistPatternsAreRejected(string $pattern, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->processor->processConfiguration($this->configuration, [[
            'profiles' => [
                'default' => ['url_allowlist' => ['example.com', $pattern]],
            ],
        ]]);
    }
}
