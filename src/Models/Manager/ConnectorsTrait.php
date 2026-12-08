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

namespace Splash\Bundle\Models\Manager;

use Exception;
use Splash\Bundle\Models\AbstractConnector as Connector;
use Splash\Core\Client\Splash;
use Splash\Local\Local;

/**
 * Splash Connector Services Management
 */
trait ConnectorsTrait
{
    /**
     * Splash Connectors Service Array
     *
     * @var array
     */
    private array $connectors;

    /**
     * Server ID the Splash Core was last booted for by identify()
     */
    private ?string $identifiedServerId = null;

    /**
     * Add a Connector Service to Manager
     *
     * @throws Exception
     */
    public function registerConnectorService(Connector $connectorService): self
    {
        //====================================================================//
        // Read Connector Profile
        $profile = $connectorService->getProfile();
        //====================================================================//
        // Safety Check - Connector must Provide a Name
        if (!isset($profile["name"]) || empty($profile["connector"])) {
            throw new Exception("Connector Service Must provide its name in Profile Array['name'].");
        }
        //====================================================================//
        // Safety Check - Connector Name is Unique
        if ($this->has($profile["name"])) {
            throw new Exception("Connector Name Must be Unique.");
        }
        //====================================================================//
        // Register Connector
        $this->connectors[$profile["name"]] = $connectorService;

        return $this;
    }

    /**
     * Check if Connector Exists
     */
    public function has(string $connectorName) : bool
    {
        return isset($this->connectors[$connectorName]);
    }

    /**
     * Get Connector Service & Pass Configuration for a Specified Server
     *
     * @param string $serverId      Server ID or Splash Webservice ID
     * @param array  $configuration
     *
     * @return null|Connector
     */
    public function get(string $serverId, array $configuration = array()): ?Connector
    {
        //====================================================================//
        // Identify Requested Connection by Webservice Id
        if ($this->hasWebserviceConfiguration($serverId)) {
            $serverId = $this->hasWebserviceConfiguration($serverId);
        }
        //====================================================================//
        // Safety Check - Server ID Exists
        if (!$serverId || !$this->hasServerConfiguration($serverId)) {
            return null;
        }
        //====================================================================//
        // Safety Check - Connector Service Found
        if (!$this->has((string) $this->getConnectorName($serverId))) {
            return null;
        }
        //====================================================================//
        // Load Connector Service
        $connector = $this->connectors[$this->getConnectorName($serverId)];
        //====================================================================//
        // Setup Connector Configuration
        $connector->configure(
            $serverId,
            $this->getWebserviceId($serverId),
            array_replace_recursive($this->getServerConfiguration($serverId), $configuration)
        );

        //====================================================================//
        // Return Connector
        return $connector;
    }

    /**
     * Get Raw Connector Service without Configuration
     *              Used only to Serve Master Connector Request
     *
     * @param string $connectorName
     *
     * @return null|Connector
     */
    public function getRawConnector(string $connectorName): ?Connector
    {
        //====================================================================//
        // Safety Check - Connector Service Found
        if (!$this->has($connectorName)) {
            return null;
        }

        return $this->connectors[$connectorName];
    }

    /**
     * Identify Connector Service for a Specified WebService ID
     *
     * @param string $webserviceId Splash WebService ID
     *
     * @return null|string
     */
    public function identify(string $webserviceId): ?string
    {
        //====================================================================//
        // Search for This Connection in Local Configuration
        $serverId = $this->hasWebserviceConfiguration($webserviceId);
        //====================================================================//
        // Safety Check - Connector Exists
        if (!$serverId) {
            return null;
        }

        //====================================================================//
        // Setup Splash Local Class & Core Module for this Server
        return $this->bootServer($serverId) ? $serverId : null;
    }

    /**
     * Identify Connector Service for a Specified Hostname
     *
     * @param string $connectorType Connector Type Name
     * @param string $hostname      Server Hostname
     *
     * @return null|string
     */
    public function identifyByHost(string $connectorType, string $hostname): ?string
    {
        $serverId = null;
        //====================================================================//
        // Walk on All Local Connections
        foreach ($this->getConnectorConfigurations($connectorType) as $index => $config) {
            if (($config["WsHost"] ?? $config["config"]["WsHost"] ?? null) == $hostname) {
                $serverId = (string) $index;

                break;
            }
        }
        //====================================================================//
        // Safety Check - Connector Exists
        if (!$serverId) {
            return null;
        }

        //====================================================================//
        // Setup Splash Local Class & Core Module for this Server
        return $this->bootServer($serverId) ? $serverId : null;
    }

    /**
     * Get List of Connectors Service that Implements Tracking Interface
     * Used only to Set up Periodic Analyzes
     *
     * @return array<string, Connector>
     */
    public function getTrackingConnectors(): array
    {
        $response = array();
        //====================================================================//
        // Walk on Available Connectors
        foreach ($this->connectors as $name => $connector) {
            if (!$connector->isTrackingConnector()) {
                continue;
            }
            $response[$name] = $connector;
        }

        return $response;
    }

    /**
     * Setup Splash Local Class, Logger & Core Module for a Server
     *
     * The core is rebooted only when switching to another server. Rebooting
     * it again for the server already active would clear the session
     * commits, the objects locks and the logs: identify() runs before every
     * commit, so a single Doctrine flush committing two objects lost the
     * first commit and the locks set by the caller.
     *
     * @param string $serverId Server ID
     *
     * @return bool False if Splash Local Class is not available
     */
    private function bootServer(string $serverId): bool
    {
        //====================================================================//
        // Setup Splash Local Class
        try {
            $local = Splash::local();
        } catch (Exception $e) {
            return false;
        }
        //====================================================================//
        // Same Server Already Active => Nothing to Reboot
        $isActive = ($local instanceof Local)
            && ($this->identifiedServerId === $serverId)
            && ($local->getServerId() === $serverId)
        ;
        if ($local instanceof Local) {
            $local->setServerId($serverId);
        }
        //====================================================================//
        // Setup Splash Logger
        Splash::log()->setPrefix((string) $this->getServerName($serverId));
        if ($isActive) {
            return true;
        }
        //====================================================================//
        // Reboot Splash Core Module
        Splash::reboot();
        $this->identifiedServerId = $serverId;

        return true;
    }
}
