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

namespace Splash\Bundle\Dictionary;

/**
 * Dictionary of Symfony Events used to Send Deferred Commits
 *
 * Names are given as strings, so optional components
 * (Console, Messenger) are not required to be installed.
 */
class DeferredCommitsEvents
{
    /**
     * Http Kernel Terminate: Response was sent
     */
    const KERNEL_TERMINATE = "kernel.terminate";

    /**
     * Console Terminate: Command was executed
     */
    const CONSOLE_TERMINATE = "console.terminate";

    /**
     * Messenger Worker: Message was handled
     */
    const MESSAGE_HANDLED = "Symfony\\Component\\Messenger\\Event\\WorkerMessageHandledEvent";

    /**
     * Messenger Worker: Message handling failed
     */
    const MESSAGE_FAILED = "Symfony\\Component\\Messenger\\Event\\WorkerMessageFailedEvent";
}
