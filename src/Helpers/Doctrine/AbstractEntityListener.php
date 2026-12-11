<?php

/*
 *  This file is part of SplashSync Project.
 *
 *  Copyright (C) Splash Sync  <www.splashsync.com>
 *
 *  This program is distributed in the hope that it will be useful,
 *  but WITHOUT ANY WARRANTY; without even the implied warranty of
 *  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.
 *
 *  For the full copyright and license information, please view the LICENSE
 *  file that was distributed with this source code.
 */

namespace Splash\Bundle\Helpers\Doctrine;

use Doctrine\ORM\Events;
use Splash\Bundle\Models\AbstractConnector;
use Splash\Bundle\Models\Events\AbstractChangesListener;
use Splash\Bundle\Services\Doctrine\DeferredCommitsQueue;
use Splash\Core\Dictionary\SplOperations;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Listen to Doctrine Entity Listeners Events & Commit Objects Changes.
 *
 * Use this class when using #[AsEntityListener(entity: MyClass::class)]
 *
 * Commits are deferred after the Doctrine flush & transaction,
 * so Splash never reads objects before changes are saved.
 * Set $deferredCommits to false to send commits immediately.
 */
abstract class AbstractEntityListener extends AbstractChangesListener
{
    /**
     * Defer Commits after Doctrine Transactions
     *
     * @var bool
     */
    protected static bool $deferredCommits = true;

    /**
     * Deferred Commits Queue
     *
     * @var null|DeferredCommitsQueue
     */
    private ?DeferredCommitsQueue $commitsQueue = null;

    //====================================================================//
    //  Services Injection
    //====================================================================//

    /**
     * Inject Deferred Commits Queue
     */
    #[Required]
    public function setCommitsQueue(DeferredCommitsQueue $commitsQueue): void
    {
        $this->commitsQueue = $commitsQueue;
    }

    //====================================================================//
    //  Events Actions
    //====================================================================//

    /**
     * On Entity Created Doctrine Event
     */
    public function postPersist(object $subject): void
    {
        $this->doEventAction(
            Events::postPersist,
            new GenericEvent($subject),
            SplOperations::CREATE
        );
    }

    /**
     * On Entity Updated Doctrine Event
     */
    public function postUpdate(object $subject): void
    {
        $this->doEventAction(
            Events::postUpdate,
            new GenericEvent($subject),
            SplOperations::UPDATE
        );
    }

    /**
     * On Entity Before Deleted Doctrine Event
     */
    public function preRemove(object $subject): void
    {
        $this->doEventAction(
            Events::preRemove,
            new GenericEvent($subject),
            SplOperations::DELETE
        );
    }

    //====================================================================//
    //  Commits Management
    //====================================================================//

    /**
     * Push Commit to Deferred Queue while a Doctrine flush is in progress
     *
     * @inheritDoc
     */
    protected function pushCommit(
        AbstractConnector $connector,
        string $serverId,
        string $objectType,
        array $objectIds,
        string $action
    ): void {
        //====================================================================//
        // Deferred Commits Disabled or Outside a Doctrine Flush
        if (!static::$deferredCommits || !$this->commitsQueue || !$this->commitsQueue->isCollecting()) {
            parent::pushCommit($connector, $serverId, $objectType, $objectIds, $action);

            return;
        }
        //====================================================================//
        // Add Commit to Deferred Queue
        $this->commitsQueue->add(
            $serverId,
            $objectType,
            $objectIds,
            $action,
            static::getUsername(),
            static fn (array $ids, string $action): string => static::getComment($ids, $action)
        );
    }
}
