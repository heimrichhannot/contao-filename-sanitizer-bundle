<?php

/*
 * Copyright (c) 2026 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\FilenameSanitizerBundle\DataContainer;

use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Contao\DataContainer;
use Contao\File;
use Contao\Folder;
use HeimrichHannot\FilenameSanitizerBundle\Util\FilenameSanitizerUtil;

class FilesContainer
{
    public function __construct(
        private readonly FilenameSanitizerUtil $util,
        private readonly string $projectDir,
    ) {
    }

    /**
     * Saving a file or folder in the file manager sanitizes its name, also when the name field did not change (the
     * name's save_callback only runs on a change). After a rename the old path is gone; the save_callback below has
     * sanitized the new name already.
     */
    #[AsCallback(table: 'tl_files', target: 'config.onsubmit')]
    public function sanitizeFilename(DataContainer $dc): void
    {
        $path = (string) $dc->id;

        if ('' === $path || str_contains($path, '__new__') || !file_exists($this->projectDir.'/'.$path)) {
            return;
        }

        if (is_dir($this->projectDir.'/'.$path)) {
            $this->util->sanitizeFolder(new Folder($path));
        } else {
            $this->util->sanitizeFile(new File($path));
        }
    }

    #[AsCallback(table: 'tl_files', target: 'fields.name.save')]
    public function sanitizeFilenameOnSave(mixed $value, DataContainer $dc): string
    {
        return $this->util->sanitizeString((string) $value);
    }
}
