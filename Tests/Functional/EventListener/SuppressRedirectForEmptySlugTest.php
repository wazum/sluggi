<?php

declare(strict_types=1);

namespace Wazum\Sluggi\Tests\Functional\EventListener;

use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Core\Localization\LanguageServiceFactory;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;
use Wazum\Sluggi\Compatibility\Typo3Compatibility;

final class SuppressRedirectForEmptySlugTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = [
        'wazum/sluggi',
    ];

    protected array $coreExtensionsToLoad = [
        'redirects',
    ];

    protected array $configurationToUseInTestInstance = [
        'EXTENSIONS' => [
            'sluggi' => [
                'synchronize' => '1',
                'exclude_doktypes' => '199,254,255',
            ],
        ],
    ];

    #[Test]
    public function savingASlugOnAPageWithoutSlugCreatesNoRedirectFromTheSiteRoot(): void
    {
        $this->saveFields(2, ['slug' => '/former-folder']);

        self::assertSame(
            '/former-folder',
            $this->fetchSlug(2),
            'The slug must be saved, otherwise this test proves nothing',
        );
        self::assertSame(0, $this->countAllRedirects());
    }

    #[Test]
    public function turningAFolderIntoAPagePrefixesItsChildrenAndRedirectsOnlyTheirOldPaths(): void
    {
        $this->saveFields(4, ['doktype' => 1]);

        self::assertSame('/folder', $this->fetchSlug(4));
        self::assertSame('/folder/child', $this->fetchSlug(5));
        self::assertSame(['/child'], $this->fetchRedirectSourcePaths());
    }

    #[Test]
    public function renamingARegularPageStillCreatesARedirect(): void
    {
        $this->saveFields(3, ['slug' => '/regular-page-renamed']);

        self::assertSame(1, $this->countAllRedirects());
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->importCSVDataSet(__DIR__ . '/Fixtures/pages_for_empty_slug_redirect_test.csv');
        $this->setUpSite();
        $this->setUpBackendUser(1);
        $GLOBALS['LANG'] = GeneralUtility::makeInstance(LanguageServiceFactory::class)->create('default');
    }

    private function setUpSite(): void
    {
        Typo3Compatibility::writeSiteConfiguration('test', [
            'rootPageId' => 1,
            'base' => '/',
            'languages' => [[
                'languageId' => 0,
                'title' => 'English',
                'locale' => 'en_US.UTF-8',
                'base' => '/',
            ]],
            'settings' => [
                'redirects' => [
                    'autoUpdateSlugs' => true,
                    'autoCreateRedirects' => true,
                ],
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function saveFields(int $pageId, array $fields): void
    {
        $dataHandler = GeneralUtility::makeInstance(DataHandler::class);
        $dataHandler->start(['pages' => [$pageId => $fields]], []);
        $dataHandler->process_datamap();
    }

    private function fetchSlug(int $pageId): string
    {
        return (string)$this->getConnectionPool()
            ->getConnectionForTable('pages')
            ->select(['slug'], 'pages', ['uid' => $pageId])
            ->fetchOne();
    }

    /**
     * @return list<string>
     */
    private function fetchRedirectSourcePaths(): array
    {
        return array_map(
            strval(...),
            $this->getConnectionPool()
                ->getConnectionForTable('sys_redirect')
                ->select(['source_path'], 'sys_redirect')
                ->fetchFirstColumn(),
        );
    }

    private function countAllRedirects(): int
    {
        return (int)$this->getConnectionPool()
            ->getConnectionForTable('sys_redirect')
            ->count('*', 'sys_redirect', []);
    }
}
