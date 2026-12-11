<?php

/*
 * Copyright (c) 2026 Heimrich & Hannot GmbH
 *
 * @license LGPL-3.0-or-later
 */

namespace HeimrichHannot\FilenameSanitizerBundle\Util;

use Contao\Config;
use Contao\Controller;
use Contao\Dbafs;
use Contao\File;
use Contao\Folder;
use Contao\Message;
use Contao\StringUtil;
use HeimrichHannot\FilenameSanitizerBundle\DataContainer\SettingsContainer;
use HeimrichHannot\FilenameSanitizerBundle\Event\AfterFilenameSanitizationEvent;
use HeimrichHannot\FilenameSanitizerBundle\Event\AfterFolderSanitizationEvent;
use HeimrichHannot\FilenameSanitizerBundle\Event\AfterStringSanitizationEvent;
use HeimrichHannot\FilenameSanitizerBundle\Event\BeforeFilenameSanitizationEvent;
use HeimrichHannot\FilenameSanitizerBundle\Event\BeforeFolderSanitizationEvent;
use HeimrichHannot\FilenameSanitizerBundle\Event\BeforeStringSanitizationEvent;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

class FilenameSanitizerUtil
{
    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly RequestStack $requestStack,
        private readonly string $projectDir,
    ) {
    }

    public function sanitizeString(string $string): string
    {
        $event = $this->eventDispatcher->dispatch(new BeforeStringSanitizationEvent($string), BeforeStringSanitizationEvent::NAME);

        // needed for macOS...
        $string = normalizer_normalize($event->getString()) ?: $event->getString();

        $regExp = '';
        $alphabets = StringUtil::deserialize(Config::get('fs_validAlphabets'), true);

        if (Config::get('fs_charReplacements')) {
            foreach (StringUtil::deserialize(Config::get('fs_charReplacements'), true) as $replacement) {
                $source = $replacement['source'];

                $regExpDelimiter = false === strpos($source, '@') ? '@' : '/';
                $pattern = $regExpDelimiter.$source.$regExpDelimiter.(!empty($replacement['ignoreCase']) ? 'iu' : 'u');

                $string = preg_replace($pattern, $replacement['target'], $string);
            }
        }

        if (\in_array(SettingsContainer::SMALL_LETTERS, $alphabets) && \in_array(SettingsContainer::CAPITAL_LETTERS, $alphabets)) {
            $regExp .= 'a-zA-Z';
        }

        if (!\in_array(SettingsContainer::SMALL_LETTERS, $alphabets) && \in_array(SettingsContainer::CAPITAL_LETTERS, $alphabets)) {
            $string = mb_strtoupper($string);
            $regExp .= 'A-Z';
        }

        if (\in_array(SettingsContainer::SMALL_LETTERS, $alphabets) && !\in_array(SettingsContainer::CAPITAL_LETTERS, $alphabets)) {
            $string = mb_strtolower($string);
            $regExp .= 'a-z';
        }

        if (\in_array(SettingsContainer::NUMBERS, $alphabets)) {
            $regExp .= '0-9';
        }

        if (\in_array(SettingsContainer::SPECIAL_CHARS, $alphabets)) {
            $regExp .= preg_quote((string) Config::get('fs_validSpecialChars'), '/');
        }

        if (!$regExp) {
            return $string;
        }

        $string = preg_replace('/[^'.$regExp.']/u', (string) Config::get('fs_replaceChar'), $string);

        if (Config::get('fs_condenseSeparators')) {
            foreach (SettingsContainer::DOUBLE_SEPARATORS as $doubleSeperator) {
                while (false !== strpos($string, $doubleSeperator)) {
                    $string = str_replace($doubleSeperator, substr($doubleSeperator, 0, 1), $string);
                }
            }
        }

        if (Config::get('fs_trim')) {
            // in any case trim spaces and the replace character
            $string = trim($string);
            $string = trim($string, (string) Config::get('fs_replaceChar'));

            $string = trim($string, (string) Config::get('fs_trimChars'));
        }

        $event = $this->eventDispatcher->dispatch(new AfterStringSanitizationEvent($string), AfterStringSanitizationEvent::NAME);

        return $event->getString();
    }

    public function sanitizeFile(File $file): void
    {
        if (!$file->exists()) {
            return;
        }

        $event = $this->eventDispatcher->dispatch(new BeforeFilenameSanitizationEvent($file), BeforeFilenameSanitizationEvent::NAME);

        /** @var File $file */
        $file = $event->getFile();

        $folder = str_replace($this->projectDir.'/', '', $file->dirname);
        $path = $folder.'/'.$this->sanitizeString($file->filename).($file->extension ? '.'.$file->extension : '');

        // if the file's name already had been sane, we're finished here
        if ($path === $file->path) {
            return;
        }

        $fileExisted = file_exists($this->projectDir.'/'.$path);

        $file->renameTo($path);

        if ($fileExisted) {
            // remove the double model
            $file->getModel()->delete();

            // recalculate hash (file content might have changed)
            Dbafs::addResource($path);
        }

        $this->eventDispatcher->dispatch(new AfterFilenameSanitizationEvent($path), AfterFilenameSanitizationEvent::NAME);
    }

    public function sanitizeFolder(Folder $folder): void
    {
        $event = $this->eventDispatcher->dispatch(new BeforeFolderSanitizationEvent($folder), BeforeFolderSanitizationEvent::NAME);

        /** @var Folder $folder */
        $folder = $event->getFolder();

        $parentFolder = str_replace($this->projectDir.'/', '', $folder->dirname);
        $sanitizedName = $this->sanitizeString($folder->basename);
        $path = $parentFolder.'/'.$sanitizedName;

        // if the folder's name already had been sane, we're finished here
        if ($path === $folder->path) {
            return;
        }

        if (file_exists($this->projectDir.'/'.$path)) {
            $folder->delete();
            Message::addError(sprintf($GLOBALS['TL_LANG']['ERR']['fileExists'], $sanitizedName));

            Controller::redirect($this->currentUrlWithout(['act', 'mode', 'rt']));
        }

        $folder->renameTo($path);

        $this->eventDispatcher->dispatch(new AfterFolderSanitizationEvent($path), AfterFolderSanitizationEvent::NAME);
    }

    private function currentUrlWithout(array $parameters): string
    {
        $request = $this->requestStack->getCurrentRequest();

        if (null === $request) {
            return '';
        }

        $query = array_diff_key($request->query->all(), array_flip($parameters));

        return $request->getSchemeAndHttpHost().$request->getBaseUrl().$request->getPathInfo().($query ? '?'.http_build_query($query) : '');
    }
}
