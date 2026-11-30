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
use Splash\Bundle\Dictionary\SplashBundleRoutes;
use Splash\Bundle\Phpunit\ConnectorTestCase;
use Splash\Validator\Phpunit\TestSequences;

/**
 * Test the Debug Page of the SOAP Controller: the same page as the PHP module (splash/phpcore)
 */
class T007DebugPageTest extends ConnectorTestCase
{
    /**
     * Test the debug page of a known server
     *
     * @dataProvider serverIdProvider
     */
    public function testDebugPage(string $sequence, string $serverId): void
    {
        TestSequences::configure($sequence);
        $webserviceId = $this->getConnector($serverId)->getWebserviceId();
        $html = $this->getSoapPage(array("node" => $webserviceId));

        Assert::assertStringStartsWith("<!DOCTYPE html>", $html);
        Assert::assertStringContainsString("<title>Splash Debug</title>", $html);
        foreach (array("Server", "Module", "Features", "Extensions", "Logs") as $title) {
            Assert::assertStringContainsString('<div class="card-header fw-bold">'.$title.'</div>', $html);
        }
        Assert::assertStringNotContainsString("Debug page failed", $html);
    }

    /**
     * Test an unknown server: no debug page
     */
    public function testUnknownServer(): void
    {
        $html = $this->getSoapPage(array("node" => "ThisIsNotAWsId"));

        Assert::assertStringNotContainsString("<!DOCTYPE html>", $html);
        Assert::assertStringContainsString("This WebService Provide no Description.", $html);
    }

    /**
     * Load the SOAP route without a SOAP client: debug page or description
     *
     * @param array<string, string> $query
     */
    private function getSoapPage(array $query): string
    {
        $client = $this->getTestClient();
        $client->request("GET", $this->getRouter()->generate(SplashBundleRoutes::SOAP, $query));
        $response = $client->getResponse();
        Assert::assertTrue($response->isSuccessful());

        return (string) $response->getContent();
    }
}
