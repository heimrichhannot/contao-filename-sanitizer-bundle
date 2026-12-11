<?php

/*
 * Copyright (c) 2026 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\FilenameSanitizerBundle\EventListener;

use Contao\CoreBundle\DependencyInjection\Attribute\AsHook;
use Contao\File;
use HeimrichHannot\FilenameSanitizerBundle\Util\FilenameSanitizerUtil;

/**
 * Sanitizes the names of files uploaded in the file manager. Contao 5 has no preUpload hook any more, so the files are
 * renamed after the upload (and the DBAFS sync), as postUpload always did.
 */
class HookListener
{
    public function __construct(private readonly FilenameSanitizerUtil $util)
    {
    }

    #[AsHook('postUpload')]
    public function sanitizeFilenames(array $files): void
    {
        foreach ($files as $path) {
            $this->util->sanitizeFile(new File($path));
        }
    }
}
