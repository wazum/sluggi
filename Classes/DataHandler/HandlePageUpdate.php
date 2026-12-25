<?php

declare(strict_types=1);

namespace Wazum\Sluggi\DataHandler;

use TYPO3\CMS\Backend\Utility\BackendUtility;
use TYPO3\CMS\Core\DataHandling\DataHandler;
use TYPO3\CMS\Redirects\RedirectUpdate\SlugRedirectChangeItemFactory;
use TYPO3\CMS\Redirects\Service\SlugService;
use Wazum\Sluggi\Configuration\ExtensionConfiguration;
use Wazum\Sluggi\Service\HierarchyPermissionService;
use Wazum\Sluggi\Service\ReservedPathService;
use Wazum\Sluggi\Service\SlugGeneratorService;
use Wazum\Sluggi\Service\SlugLockService;
use Wazum\Sluggi\Service\SlugSyncService;
use Wazum\Sluggi\Utility\DataHandlerUtility;

final readonly class HandlePageUpdate
{
    public function __construct(
        private SlugSyncService $syncService,
        private SlugLockService $lockService,
        private SlugGeneratorService $generatorService,
        private SlugRedirectChangeItemFactory $changeItemFactory,
        private SlugService $slugService,
        private ReservedPathService $reservedPathService,
        private HierarchyPermissionService $hierarchyPermissionService,
        private ExtensionConfiguration $extensionConfiguration,
    ) {
    }

    /**
     * @param array<string, mixed> $fieldArray
     */
    public function processDatamap_postProcessFieldArray(
        string $status,
        string $table,
        string|int $id,
        array &$fieldArray,
        DataHandler $dataHandler,
    ): void {
        if ($status !== 'update' || $table !== 'pages') {
            return;
        }

        if (DataHandlerUtility::isNestedSlugUpdate($dataHandler)) {
            return;
        }

        $record = BackendUtility::getRecordWSOL($table, (int)$id);
        if ($record === null) {
            return;
        }

        $merged = array_merge($record, $fieldArray);

        // Evaluate lock/sync against the final state of this save so a same-save
        // toggle (e.g. lock activated together with a title change) wins over the
        // pre-save DB value.
        $isPending = $this->isMissingSlug($merged)
            || ($this->lockService->isSlugGenerationPending($record)
                && $this->syncService->hasPrimarySourceValueChanged($table, $record, $merged));

        if (!$isPending) {
            if ($this->lockService->isLocked($merged)) {
                return;
            }

            if (!$this->syncService->shouldSync($merged)) {
                return;
            }

            if (!$this->syncService->hasSourceFieldChanged($table, $fieldArray)) {
                return;
            }
        }

        if (!$this->syncService->hasNonEmptySourceFieldValue($table, $merged)) {
            return;
        }

        $languageId = (int)($record['sys_language_uid'] ?? 0);
        $parentSlug = $this->generatorService->getParentSlug((int)$record['pid'], $languageId);
        $generatedSlug = $this->generatorService->generate($merged, (int)$record['pid']);
        $newSlug = $this->generatorService->combineWithParent(
            $parentSlug,
            $generatedSlug,
            $merged,
            (int)$record['pid'],
        );

        if ($this->isReservedForSite((int)$id, $newSlug)) {
            DataHandlerUtility::logSlugValidationError($dataHandler, (int)$id, 'error.reservedPath');

            return;
        }

        if ($this->wouldCrossHierarchyLock((int)$id, $newSlug, (string)$record['slug'])) {
            return;
        }

        $fieldArray['slug'] = $newSlug;

        if ($newSlug !== $record['slug'] && !$this->coreWillCascadeChildSlugs($dataHandler, (int)$id)) {
            $this->rebuildChildSlugs((int)$id, $record, $fieldArray, $dataHandler);
        }
    }

    /**
     * An empty slug resolves to the site root, so a redirect created from it would hijack the home page.
     *
     * @param array<string, mixed> $record
     */
    private function isMissingSlug(array $record): bool
    {
        return ($record['slug'] ?? '') === ''
            && !$this->extensionConfiguration->isPageTypeExcluded((int)($record['doktype'] ?? 1));
    }

    /**
     * When the slug was explicitly submitted (browser sends both title and slug),
     * the core's DataHandlerSlugUpdateHook will cascade child slug updates in
     * afterDatabaseOperations. Sluggi must not also cascade, or children get
     * a duplicated path segment.
     */
    private function coreWillCascadeChildSlugs(DataHandler $dataHandler, int $pageId): bool
    {
        return isset($dataHandler->datamap['pages'][$pageId]['slug']);
    }

    private function isReservedForSite(int $pageId, string $slug): bool
    {
        $site = $this->reservedPathService->findSiteForPage($pageId);
        if ($site === null) {
            return false;
        }

        $patterns = $this->reservedPathService->getReservedPathsForSite($site);
        if ($patterns === []) {
            return false;
        }

        return $this->reservedPathService->isReserved($slug, $patterns);
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $fieldArray
     */
    private function rebuildChildSlugs(int $pageId, array $record, array $fieldArray, DataHandler $dataHandler): void
    {
        $changeItem = $this->changeItemFactory->create($pageId);
        if ($changeItem === null) {
            return;
        }

        $correlationId = $dataHandler->getCorrelationId();
        if ($correlationId === null) {
            return;
        }

        $changeItem = $changeItem->withChanged(array_merge($record, $fieldArray));
        $this->slugService->rebuildSlugsForSlugChange($pageId, $changeItem, $correlationId);
    }

    private function wouldCrossHierarchyLock(int $id, string $newSlug, string $existingSlug): bool
    {
        $backendUser = $GLOBALS['BE_USER'] ?? null;
        if ($backendUser === null || $backendUser->isAdmin()) {
            return false;
        }
        if ($this->extensionConfiguration->isLastSegmentOnlyEnabled()) {
            return false;
        }
        $lockedPrefix = $this->hierarchyPermissionService->getLockedPrefixForPage($id, $existingSlug);
        if ($lockedPrefix === '') {
            return false;
        }

        return !$this->hierarchyPermissionService->validateSlugChange($lockedPrefix, $newSlug);
    }
}
