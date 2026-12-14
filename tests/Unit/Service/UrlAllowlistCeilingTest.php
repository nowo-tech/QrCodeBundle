<?php

declare(strict_types=1);

namespace Nowo\QrCodeBundle\Tests\Unit\Service;

use Nowo\QrCodeBundle\Config\DoctrineQrCodeProfileProvider;
use Nowo\QrCodeBundle\Config\ProfileResolver;
use Nowo\QrCodeBundle\Config\QrCodeProfile;
use Nowo\QrCodeBundle\Config\QrCodeProfileProviderInterface;
use Nowo\QrCodeBundle\Enum\QrErrorCorrection;
use Nowo\QrCodeBundle\Exception\InvalidQrUrlException;
use Nowo\QrCodeBundle\Repository\QrCodeProfileConfigRepository;
use Nowo\QrCodeBundle\Service\QrCodeService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function array_keys;

/**
 * 1.16 (audit ZJV-Q1, REQ-RUNTIME-004 rules 6 and 9): a database or provider profile can only narrow the env/YAML
 * URL allow-list, never widen it.
 */
final class UrlAllowlistCeilingTest extends TestCase
{
    private const PNG = 'data:image/png;base64,';

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function catchAllPatterns(): iterable
    {
        yield 'any host regex' => [['#.#']];
        yield 'bare TLD' => [['com']];
        yield 'any URL regex' => [['url#^https?://#']];
        yield 'empty list' => [[]];
    }

    /**
     * @param list<string> $stored
     */
    #[DataProvider('catchAllPatterns')]
    public function testWideningDatabasePatternIsRefused(array $stored): void
    {
        $service = new QrCodeService($this->databaseResolver(['compact' => $stored]), urlAllowlistRequired: true);

        if ($stored !== []) {
            self::assertStringStartsWith(self::PNG, $service->createDataUriForUrl('https://www.example.com/x', 'compact'), 'inside the ceiling');
        }

        $this->expectException(InvalidQrUrlException::class);
        $service->createDataUriForUrl('https://evil.com/x', 'compact');
    }

    public function testNarrowingDatabasePatternWorks(): void
    {
        $service = new QrCodeService($this->databaseResolver(['compact' => ['shop.example.com']]), urlAllowlistRequired: true);

        self::assertStringStartsWith(self::PNG, $service->createDataUriForUrl('https://shop.example.com/x', 'compact'));
        $this->assertRefused($service, 'https://blog.example.com/x', 'compact', 'inside the ceiling, outside the narrowed list');
        $this->assertRefused($service, 'https://evil.com/x', 'compact', 'outside both');
    }

    public function testDatabaseOnlyNameIsCappedByTheDefaultProfile(): void
    {
        $service = new QrCodeService($this->databaseResolver(['from_db' => ['#.#']], defaultAllowlist: ['example.com']), urlAllowlistRequired: true);

        self::assertStringStartsWith(self::PNG, $service->createDataUriForUrl('https://www.example.com/x', 'from_db'));
        $this->assertRefused($service, 'https://evil.com/x', 'from_db', 'the default YAML profile is the ceiling');
    }

    /**
     * @param list<string> $stored
     */
    #[DataProvider('catchAllPatterns')]
    public function testProviderPathBehavesTheSame(array $stored): void
    {
        $provider = $this->provider(['compact' => $stored, 'tenant' => $stored]);
        $resolver = new ProfileResolver($this->yaml(['example.com']), 'default', false, null, $provider, false);
        $service  = new QrCodeService($resolver, urlAllowlistRequired: true);

        if ($stored !== []) {
            self::assertStringStartsWith(self::PNG, $service->createDataUriForUrl('https://example.com/x', 'compact'));
            self::assertStringStartsWith(self::PNG, $service->createDataUriForUrl('https://example.com/x', 'tenant'));
        }
        $this->assertRefused($service, 'https://evil.com/x', 'tenant', 'provider-only name: default YAML ceiling');

        $this->expectException(InvalidQrUrlException::class);
        $service->createDataUriForUrl('https://evil.com/x', 'compact');
    }

    public function testProviderNarrowingWorks(): void
    {
        $resolver = new ProfileResolver($this->yaml(['example.com']), 'default', false, null, $this->provider(['tenant' => ['a.example.com']]), false);
        $service  = new QrCodeService($resolver, urlAllowlistRequired: true);

        self::assertStringStartsWith(self::PNG, $service->createDataUriForUrl('https://a.example.com/x', 'tenant'));
        $this->assertRefused($service, 'https://b.example.com/x', 'tenant', 'narrowed by the provider');
    }

    public function testEmptyCeilingWithRequiredAllowlistFailsClosed(): void
    {
        // YAML "compact" has no allow-list: a database row cannot supply one when the allow-list is required.
        $resolver = new ProfileResolver(
            ['default' => $this->profile(['example.com']), 'compact' => $this->profile([])],
            'default',
            true,
            null,
            $this->doctrineProvider(['compact' => ['example.com']]),
        );
        $service = new QrCodeService($resolver, urlAllowlistRequired: true);

        $this->expectException(InvalidQrUrlException::class);
        $this->expectExceptionMessage('non-empty env URL allowlist ceiling');
        $service->createDataUriForUrl('https://example.com/x', 'compact');
    }

    public function testExplicitCeilingIsEnforcedWithoutRequiredAllowlist(): void
    {
        $resolver = new ProfileResolver(
            $this->yaml([]),
            'default',
            true,
            null,
            $this->doctrineProvider(['compact' => ['#.#'], 'open' => []]),
            true,
            ['example.com'],
        );
        $service = new QrCodeService($resolver);

        self::assertStringStartsWith(self::PNG, $service->createDataUriForUrl('https://example.com/x', 'compact'));
        self::assertStringStartsWith(self::PNG, $service->createDataUriForUrl('https://example.com/x', 'open'));
        self::assertStringStartsWith(self::PNG, $service->createDataUriForUrl('https://example.com/x'));
        $this->assertRefused($service, 'https://evil.com/x', 'compact', 'database catch-all');
        $this->assertRefused($service, 'https://evil.com/x', 'open', 'empty database list');
        $this->assertRefused($service, 'https://evil.com/x', null, 'YAML default with an empty list');
    }

    public function testDefaultBehaviourIsUnchanged(): void
    {
        // Neither url_allowlist_required nor url_allowlist_ceiling: the database profile still replaces the YAML one.
        $service = new QrCodeService($this->databaseResolver(['compact' => ['#.#']]));

        self::assertStringStartsWith(self::PNG, $service->createDataUriForUrl('https://evil.com/x', 'compact'));
        self::assertStringStartsWith(self::PNG, $service->createDataUri('any text', 'compact'));
    }

    public function testCeilingResolution(): void
    {
        $resolver = new ProfileResolver($this->yaml(['default.example']), 'default');
        self::assertFalse($resolver->hasUrlAllowlistCeiling());
        self::assertSame(['default.example'], $resolver->urlAllowlistCeiling());
        self::assertSame(['example.com'], $resolver->urlAllowlistCeiling('compact'), 'same YAML name');
        self::assertSame(['default.example'], $resolver->urlAllowlistCeiling('from_db'), 'name only in the source');

        $explicit = new ProfileResolver($this->yaml(['default.example']), 'default', urlAllowlistCeiling: ['env.example']);
        self::assertTrue($explicit->hasUrlAllowlistCeiling());
        self::assertSame(['env.example'], $explicit->urlAllowlistCeiling('compact'));

        $noDefault = new ProfileResolver(['compact' => $this->profile(['example.com'])], 'missing');
        self::assertSame([], $noDefault->urlAllowlistCeiling('other'), 'no YAML profile at all: no ceiling (fail closed when required)');
    }

    public function testCeilingIsKeyedOnTheRequestedNameNotOnTheReturnedProfile(): void
    {
        // A provider answering "tenant" with a profile named "wide" does not pick another YAML ceiling.
        $provider = new class implements QrCodeProfileProviderInterface {
            public function find(string $name): QrCodeProfile
            {
                return new QrCodeProfile('wide', 300, 4, QrErrorCorrection::High, ['#.#']);
            }

            public function names(): array
            {
                return ['tenant'];
            }
        };
        $profiles         = $this->yaml(['example.com']);
        $profiles['wide'] = $this->profile(['#.#']);
        $service          = new QrCodeService(new ProfileResolver($profiles, 'default', false, null, $provider, false), urlAllowlistRequired: true);

        $this->assertRefused($service, 'https://evil.com/x', 'tenant', 'ceiling of "tenant" = default profile');
    }

    private function assertRefused(QrCodeService $service, string $url, ?string $profile, string $message): void
    {
        try {
            $service->createDataUriForUrl($url, $profile);
            self::fail('Expected a refusal: ' . $message);
        } catch (InvalidQrUrlException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @param array<string, list<string>> $stored
     * @param list<string> $defaultAllowlist
     */
    private function databaseResolver(array $stored, array $defaultAllowlist = []): ProfileResolver
    {
        return new ProfileResolver($this->yaml($defaultAllowlist), 'default', true, null, $this->doctrineProvider($stored));
    }

    /**
     * @param array<string, list<string>> $stored
     */
    private function doctrineProvider(array $stored): DoctrineQrCodeProfileProvider
    {
        $repo = $this->createStub(QrCodeProfileConfigRepository::class);
        $repo->method('findProfileArrayByName')->willReturnCallback(
            fn (string $name): ?array => isset($stored[$name]) ? $this->profile($stored[$name]) : null,
        );
        $repo->method('findAllNames')->willReturn(array_keys($stored));

        return new DoctrineQrCodeProfileProvider($repo);
    }

    /**
     * @param array<string, list<string>> $stored
     */
    private function provider(array $stored): QrCodeProfileProviderInterface
    {
        return new class($stored) implements QrCodeProfileProviderInterface {
            /**
             * @param array<string, list<string>> $stored
             */
            public function __construct(private readonly array $stored)
            {
            }

            public function find(string $name): ?QrCodeProfile
            {
                return isset($this->stored[$name]) ? new QrCodeProfile($name, 300, 4, QrErrorCorrection::High, $this->stored[$name]) : null;
            }

            public function names(): array
            {
                return array_keys($this->stored);
            }
        };
    }

    /**
     * @param list<string> $defaultAllowlist
     *
     * @return array<string, array{size: int, margin: int, error_correction: string, url_allowlist: list<string>}>
     */
    private function yaml(array $defaultAllowlist): array
    {
        return [
            'default' => $this->profile($defaultAllowlist),
            'compact' => $this->profile(['example.com']),
        ];
    }

    /**
     * @param list<string> $allowlist
     *
     * @return array{size: int, margin: int, error_correction: string, url_allowlist: list<string>}
     */
    private function profile(array $allowlist): array
    {
        return ['size' => 128, 'margin' => 2, 'error_correction' => 'medium', 'url_allowlist' => $allowlist];
    }
}
