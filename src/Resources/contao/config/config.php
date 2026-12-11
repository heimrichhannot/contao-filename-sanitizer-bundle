<?php

/*
 * Copyright (c) 2026 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

// The upload hook (postUpload) and the tl_files callbacks are registered by attributes (#[AsHook], #[AsCallback]).

\Contao\System::getContainer()->get(\HeimrichHannot\FilenameSanitizerBundle\DataContainer\SettingsContainer::class)->setDefaults();
