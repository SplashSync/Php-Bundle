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

namespace Splash\Bundle\Tests\Phpunit;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use PHPUnit\Framework\Assert;
use Splash\Bundle\Phpunit\ConnectorTestCase;
use Splash\Bundle\Services\Doctrine\DeferredCommitsQueue;
use Splash\Connectors\Faker\Entity\FakeEntity;
use Splash\Core\Components\CommitsManager;
use Splash\Core\Dictionary\SplOperations;

/**
 * Test Entity Listeners Commits are Deferred after Doctrine Flush & Transactions
 *
 * Uses the Faker Bundle Entity Listener, based on AbstractEntityListener.
 */
class T009DeferredCommitsTest extends ConnectorTestCase
{
    /**
     * Webservice ID of the Tested Server
     */
    const WEBSERVICE_ID = "ThisIsFaker1WsId";

    /**
     * Faker Object Type used for Entities
     */
    const OBJECT_TYPE = "short";

    /**
     * @inheritDoc
     */
    protected function setUp(): void
    {
        parent::setUp();

        Assert::assertNotEmpty(self::getConnectorsManager()->identify(self::WEBSERVICE_ID));
        $this->getQueue()->clear();
        CommitsManager::reset();
    }

    /**
     * Test Commits are Sent after Flush, Grouped in One Commit
     */
    public function testCommitsAreGroupedAfterFlush(): void
    {
        $entityManager = $this->getEntityManager();
        $entities = array($this->newEntity(), $this->newEntity(), $this->newEntity());
        $entityManager->flush();
        //====================================================================//
        // One Create Commit with All Ids, Queue is Empty
        Assert::assertSame(
            array(array(SplOperations::CREATE, $this->getIds($entities))),
            $this->getCommitted()
        );
        Assert::assertSame(0, $this->getQueue()->count());
    }

    /**
     * Test Commits Wait for the End of an Outer Transaction
     */
    public function testCommitsWaitOuterTransaction(): void
    {
        $entityManager = $this->getEntityManager();
        $entityManager->beginTransaction();
        $entity = $this->newEntity();
        $entityManager->flush();
        //====================================================================//
        // Updated in Same Transaction
        $entity->setData(array("name" => "Updated"));
        $entityManager->flush();
        //====================================================================//
        // Transaction Active => Nothing Sent, Create & Update are Waiting
        Assert::assertEmpty($this->getCommitted());
        Assert::assertSame(2, $this->getQueue()->count());
        //====================================================================//
        // Transaction Committed => Sent on Next Flush, Update is Merged in Create
        $entityManager->commit();
        $entityManager->flush();
        Assert::assertSame(
            array(array(SplOperations::CREATE, $this->getIds(array($entity)))),
            $this->getCommitted()
        );
    }

    /**
     * Test Commits Waiting at the End of the Request are Sent
     */
    public function testCommitsSentOnTerminate(): void
    {
        $entityManager = $this->getEntityManager();
        $entityManager->beginTransaction();
        $entity = $this->newEntity();
        $entityManager->flush();
        $entityManager->commit();
        Assert::assertEmpty($this->getCommitted());
        //====================================================================//
        // Request Ends
        $this->getQueue()->onTerminate();
        Assert::assertSame(
            array(array(SplOperations::CREATE, $this->getIds(array($entity)))),
            $this->getCommitted()
        );
    }

    /**
     * Test Delete Commits use Object Ids Read before Delete
     */
    public function testDeleteCommits(): void
    {
        $entityManager = $this->getEntityManager();
        $entity = $this->newEntity();
        $entityManager->flush();
        $objectIds = $this->getIds(array($entity));
        CommitsManager::reset();
        //====================================================================//
        // Delete Entity
        $entityManager->remove($entity);
        $entityManager->flush();
        Assert::assertSame(array(array(SplOperations::DELETE, $objectIds)), $this->getCommitted());
    }

    /**
     * Test Commits of a Failed Flush or Message are Dropped
     */
    public function testFailedCommitsAreDropped(): void
    {
        $queue = $this->getQueue();
        $flushArgs = new OnFlushEventArgs($this->getEntityManager());
        $comment = static fn (array $ids, string $action): string => implode(", ", $ids)." - ".$action;
        //====================================================================//
        // Flush Starts, Commit Collected, but Flush Never Ends
        $queue->onFlush($flushArgs);
        Assert::assertTrue($queue->isCollecting());
        $queue->add("node1", self::OBJECT_TYPE, array("failed"), SplOperations::UPDATE, "User", $comment);
        Assert::assertSame(1, $queue->count());
        //====================================================================//
        // Next Flush Drops Them
        $queue->onFlush($flushArgs);
        Assert::assertSame(0, $queue->count());
        //====================================================================//
        // Messenger Failure Drops Them
        $queue->add("node1", self::OBJECT_TYPE, array("failed"), SplOperations::UPDATE, "User", $comment);
        $queue->onFailure();
        Assert::assertSame(0, $queue->count());
        Assert::assertFalse($queue->isCollecting());
        Assert::assertEmpty($this->getCommitted());
    }

    /**
     * Get Deferred Commits Queue
     */
    private function getQueue(): DeferredCommitsQueue
    {
        $queue = self::getContainer()->get(DeferredCommitsQueue::class);
        Assert::assertInstanceOf(DeferredCommitsQueue::class, $queue);

        return $queue;
    }

    /**
     * Get Doctrine Entity Manager
     */
    private function getEntityManager(): EntityManagerInterface
    {
        $entityManager = self::getContainer()->get("doctrine.orm.entity_manager");
        Assert::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return $entityManager;
    }

    /**
     * Create & Persist a New Fake Entity for Tested Server
     */
    private function newEntity(): FakeEntity
    {
        $entity = new FakeEntity();
        $entity->setWebserviceId(self::WEBSERVICE_ID);
        $entity->setType(self::OBJECT_TYPE);
        $entity->setIdentifier(uniqid("deferred-", true));
        $entity->setData(array("name" => "Deferred"));
        $this->getEntityManager()->persist($entity);

        return $entity;
    }

    /**
     * Get Splash Ids of Fake Entities
     *
     * @param FakeEntity[] $entities
     *
     * @return string[]
     */
    private function getIds(array $entities): array
    {
        return array_map(static fn (FakeEntity $entity): string => $entity->getIdentifier(), $entities);
    }

    /**
     * Get Session Committed Actions & Ids
     *
     * @return array<array{0: string, 1: string[]}>
     */
    private function getCommitted(): array
    {
        return array_map(
            static fn (array $commit): array => array($commit["action"], (array) $commit["id"]),
            CommitsManager::getSessionCommitted()
        );
    }
}
