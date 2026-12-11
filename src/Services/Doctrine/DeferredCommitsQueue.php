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

namespace Splash\Bundle\Services\Doctrine;

use Closure;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;
use Exception;
use Splash\Bundle\Dictionary\DeferredCommitsEvents;
use Splash\Bundle\Services\ConnectorsManager;
use Splash\Core\Client\Splash;
use Splash\Core\Dictionary\SplOperations;
use Splash\Local\Local;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Queue of Splash Commits Deferred after Doctrine Transactions
 *
 * Doctrine fires postPersist, postUpdate & preRemove before the SQL COMMIT.
 * Commits collected during a flush are only sent once the flush succeeded
 * and no transaction is active anymore, so Splash never reads outdated data.
 *
 * - Commits collected during a failed flush are dropped.
 * - Commits waiting for an outer transaction are sent on the next flush
 *   outside a transaction, or when the request, command or message ends.
 * - Commits are grouped: one commit per server, object type & action.
 *
 * @phpstan-type Commit array{
 *     serverId: string,
 *     objectType: string,
 *     userName: string,
 *     comment: Closure,
 *     ids: array<string, string>
 * }
 * @phpstan-type Queue array<string, array<string, Commit>>
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
class DeferredCommitsQueue implements EventSubscriberInterface
{
    /**
     * Commits Sending Order
     */
    const ACTIONS = array(SplOperations::CREATE, SplOperations::UPDATE, SplOperations::DELETE);

    /**
     * Commits collected during the current flush
     *
     * @var Queue
     */
    private array $current = array();

    /**
     * Commits of completed flushes, waiting to be sent
     *
     * @var Queue
     */
    private array $pending = array();

    /**
     * Is a Doctrine flush in progress?
     */
    private bool $flushing = false;

    //====================================================================//
    //  CONSTRUCTOR
    //====================================================================//

    /**
     * Service Constructor
     */
    public function __construct(
        private readonly ConnectorsManager $connectorsManager
    ) {
    }

    //====================================================================//
    //  Symfony Events
    //====================================================================//

    /**
     * @inheritDoc
     */
    public static function getSubscribedEvents(): array
    {
        return array(
            DeferredCommitsEvents::KERNEL_TERMINATE => "onTerminate",
            DeferredCommitsEvents::CONSOLE_TERMINATE => "onTerminate",
            DeferredCommitsEvents::MESSAGE_HANDLED => "onTerminate",
            DeferredCommitsEvents::MESSAGE_FAILED => "onFailure",
        );
    }

    /**
     * Request, Command or Message Done: Send Waiting Commits
     */
    public function onTerminate(): void
    {
        $this->dropCurrent();
        $this->send();
    }

    /**
     * Message Handling Failed: Drop Waiting Commits
     */
    public function onFailure(): void
    {
        $this->clear();
    }

    //====================================================================//
    //  Doctrine Events
    //====================================================================//

    /**
     * Doctrine Flush Starts: Commits from a failed flush are dropped
     *
     * @SuppressWarnings(UnusedFormalParameter)
     */
    public function onFlush(OnFlushEventArgs $eventArgs): void
    {
        $this->dropCurrent();
        $this->flushing = true;
    }

    /**
     * Doctrine Flush Done: Send Commits if no Transaction is Active
     */
    public function postFlush(PostFlushEventArgs $eventArgs): void
    {
        //====================================================================//
        // Move Flush Commits to Waiting Queue
        $this->flushing = false;
        $this->pending = self::merge($this->pending, $this->current);
        $this->current = array();
        //====================================================================//
        // An Outer Transaction is Active => Wait
        if ($eventArgs->getObjectManager()->getConnection()->isTransactionActive()) {
            return;
        }
        $this->send();
    }

    //====================================================================//
    //  Queue Management
    //====================================================================//

    /**
     * Check if Commits are Collected (a Doctrine flush is in progress)
     */
    public function isCollecting(): bool
    {
        return $this->flushing;
    }

    /**
     * Add an Objects Commit to the Queue
     *
     * @param string   $serverId   Target Server ID
     * @param string   $objectType Splash Object Type
     * @param string[] $objectIds  List of Splash Objects IDs
     * @param string   $action     Committed Action Name
     * @param string   $userName   Username for Commit
     * @param Closure  $comment    Comment Builder: fn(string[] $objectIds, string $action): string
     */
    public function add(
        string $serverId,
        string $objectType,
        array $objectIds,
        string $action,
        string $userName,
        Closure $comment
    ): void {
        $key = implode("|", array($serverId, $objectType, $userName));
        $this->current[$key][$action] ??= array(
            "serverId" => $serverId,
            "objectType" => $objectType,
            "userName" => $userName,
            "comment" => $comment,
            "ids" => array(),
        );
        foreach ($objectIds as $objectId) {
            $this->current[$key][$action]["ids"][$objectId] = $objectId;
        }
    }

    /**
     * Count Objects Commits Waiting in Queue
     */
    public function count(): int
    {
        $count = 0;
        foreach (array($this->current, $this->pending) as $queue) {
            foreach ($queue as $actions) {
                $count += count($actions);
            }
        }

        return $count;
    }

    /**
     * Drop all Waiting Commits
     */
    public function clear(): void
    {
        $this->current = array();
        $this->pending = array();
        $this->flushing = false;
    }

    /**
     * Send all Waiting Commits
     */
    public function send(): void
    {
        //====================================================================//
        // Take Waiting Commits
        $pending = $this->pending;
        $this->pending = array();
        if (empty($pending)) {
            return;
        }
        //====================================================================//
        // Walk on Grouped Commits
        foreach ($pending as $actions) {
            foreach (self::ACTIONS as $action) {
                $ids = self::getActionIds($actions, $action);
                if (empty($ids) || !isset($actions[$action])) {
                    continue;
                }
                $this->sendCommit($actions[$action], $ids, $action);
            }
        }

        //====================================================================//
        // Restore Configuration to Current Connector
        try {
            $local = Splash::local();
            if (($local instanceof Local) && !empty($local->getServerId())) {
                $this->connectorsManager->get($local->getServerId());
            }
        } catch (Exception $e) {
            Splash::log()->report($e);
        }
        //====================================================================//
        // Catch Splash Logs
        $this->connectorsManager->pushLogToSession(true);
    }

    //====================================================================//
    //  Private Methods
    //====================================================================//

    /**
     * Drop Commits Collected by a Failed Flush
     */
    private function dropCurrent(): void
    {
        $this->current = array();
        $this->flushing = false;
    }

    /**
     * Execute an Objects Commit using Target Server Connector
     *
     * @param Commit   $commit
     * @param string[] $ids
     * @param string   $action
     */
    private function sendCommit(array $commit, array $ids, string $action): void
    {
        try {
            $connector = $this->connectorsManager->get($commit["serverId"]);
            if (null === $connector) {
                return;
            }
            $connector->commit(
                $commit["objectType"],
                $ids,
                $action,
                $commit["userName"],
                (string) ($commit["comment"])($ids, $action),
            );
        } catch (Exception $e) {
            Splash::log()->report($e);
        }
    }

    /**
     * Get Objects IDs to Commit for an Action
     *
     * Objects created or deleted in the same queue are not updated.
     *
     * @param array<string, Commit> $actions
     *
     * @return string[]
     */
    private static function getActionIds(array $actions, string $action): array
    {
        $ids = $actions[$action]["ids"] ?? array();
        if (SplOperations::UPDATE == $action) {
            $ids = array_diff_key(
                $ids,
                $actions[SplOperations::CREATE]["ids"] ?? array(),
                $actions[SplOperations::DELETE]["ids"] ?? array(),
            );
        }

        return array_values($ids);
    }

    /**
     * Merge Commits Queues
     *
     * @param Queue $queue
     * @param Queue $commits
     *
     * @return Queue
     */
    private static function merge(array $queue, array $commits): array
    {
        foreach ($commits as $key => $actions) {
            foreach ($actions as $action => $commit) {
                if (isset($queue[$key][$action])) {
                    $queue[$key][$action]["ids"] += $commit["ids"];

                    continue;
                }
                $queue[$key][$action] = $commit;
            }
        }

        return $queue;
    }
}
