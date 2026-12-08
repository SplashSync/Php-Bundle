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

use PHPUnit\Framework\Assert;
use Splash\Bundle\Phpunit\ConnectorTestCase;
use Splash\Core\Client\Splash;
use Splash\Core\Components\CommitsManager;
use Splash\Core\Dictionary\SplOperations;

/**
 * Test Server Identification keeps the Splash Core State of the Active Server
 *
 * identify() runs before every commit: rebooting the core for the server
 * already active cleared the session commits and the objects locks.
 */
class T008ConnectorIdentifyTest extends ConnectorTestCase
{
    /**
     * Webservice ID of the Faker Connector Server
     */
    const WEBSERVICE_ID = "ThisIsFaker3WsId";

    /**
     * Second Webservice ID, for another Server
     */
    const OTHER_WEBSERVICE_ID = "ThisIsFaker1WsId";

    /**
     * Object Type used for Commits & Locks
     */
    const OBJECT_TYPE = "short";

    /**
     * Test identifying the active server again keeps commits and locks
     */
    public function testIdentifySameServerKeepsCoreState(): void
    {
        $manager = $this->getConnectorsManager();
        $serverId = $manager->identify(self::WEBSERVICE_ID);
        Assert::assertNotEmpty($serverId);
        CommitsManager::reset();
        //====================================================================//
        // Lock an Object & Commit a First Object
        Assert::assertTrue(Splash::object(self::OBJECT_TYPE)->lock("locked"));
        Splash::commit(self::OBJECT_TYPE, "first", SplOperations::UPDATE);
        //====================================================================//
        // Identify Same Server, as Done before Each Commit
        Assert::assertSame($serverId, $manager->identify(self::WEBSERVICE_ID));
        Splash::commit(self::OBJECT_TYPE, "second", SplOperations::UPDATE);
        //====================================================================//
        // Both Commits & the Lock are Kept
        Assert::assertSame(
            array(array("first"), array("second")),
            array_column(CommitsManager::getSessionCommitted(), "id")
        );
        Assert::assertTrue(Splash::object(self::OBJECT_TYPE)->isLocked("locked"));
    }

    /**
     * Test identifying another server still reboots the core
     */
    public function testIdentifyOtherServerRebootsCore(): void
    {
        $manager = $this->getConnectorsManager();
        Assert::assertNotEmpty($manager->identify(self::WEBSERVICE_ID));
        Splash::commit(self::OBJECT_TYPE, "first", SplOperations::UPDATE);
        Assert::assertNotEmpty(CommitsManager::getSessionCommitted());
        //====================================================================//
        // Switch to Another Server
        $otherId = $manager->identify(self::OTHER_WEBSERVICE_ID);
        Assert::assertNotEmpty($otherId);
        Assert::assertEmpty(CommitsManager::getSessionCommitted());
        Assert::assertSame(self::OTHER_WEBSERVICE_ID, Splash::configuration()["WsIdentifier"] ?? null);
    }
}
