<?php

declare(strict_types=1);

namespace Wazum\Sluggi\EventListener;

use TYPO3\CMS\Redirects\Event\SlugRedirectChangeItemCreatedEvent;
use TYPO3\CMS\Redirects\RedirectUpdate\RedirectSourceCollection;

/**
 * An empty slug resolves to the site root, so a redirect from it would make the home page unreachable.
 */
final readonly class SuppressRedirectForEmptySlug
{
    public function __invoke(SlugRedirectChangeItemCreatedEvent $event): void
    {
        $changeItem = $event->getSlugRedirectChangeItem();
        if (($changeItem->getOriginal()['slug'] ?? '') !== '') {
            return;
        }

        $event->setSlugRedirectChangeItem(
            $changeItem->withSourcesCollection(new RedirectSourceCollection()),
        );
    }
}
